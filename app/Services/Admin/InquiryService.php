<?php

namespace App\Services\Admin;

use App\DTO\Admin\VisitData;
use App\Enums\InquiryStatus;
use App\Models\Client;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\Visit;
use App\Services\Site\InquiryWeekLock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Admin handling of site inquiries: draft for the visit form, manual status, booking.
 */
class InquiryService
{
    /** A deadlock inside VisitService rolls back everything, so the whole booking is restarted here. */
    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(private readonly VisitService $visits, private readonly InquiryWeekLock $weeks) {}

    /**
     * What the visit form can be filled in with. Reads only.
     *
     * @return array{service_id: ?int, price: ?float, client_id: ?int, clients: list<array<string, mixed>>}
     */
    public function draft(SiteInquiry $inquiry): array
    {
        $clients = $this->clientsByPhone($inquiry->phone);
        $only = $clients->count() === 1 ? $clients->first() : null;

        return [
            // services.code is unique; only a code equal to the public service id is a reliable match.
            'service_id' => Service::query()
                ->where('code', $inquiry->service_id)
                ->where('is_active', true)
                ->value('id'),
            'price' => $inquiry->price_cents === null ? null : $inquiry->price_cents / 100,
            // Preselected only if it is the only candidate and its number is the same without guessing the country.
            'client_id' => $only !== null && self::normalizePhone($only->phone) === self::normalizePhone($inquiry->phone)
                ? $only->id
                : null,
            'clients' => $clients->map->only(['id', 'full_name', 'phone'])->values()->all(),
        ];
    }

    /**
     * $expected is the status the admin saw. Compared under the lock: a click in an outdated list must not
     * bring back an inquiry that someone else has closed meanwhile.
     */
    public function changeStatus(SiteInquiry $inquiry, InquiryStatus $expected, InquiryStatus $status): SiteInquiry
    {
        return DB::transaction(function () use ($inquiry, $expected, $status): SiteInquiry {
            $this->weeks->lock($inquiry->preferred_date?->toDateString());
            $inquiry = SiteInquiry::query()->lockForUpdate()->findOrFail($inquiry->id);
            abort_if($inquiry->status === InquiryStatus::BOOKED, 409, 'По заявке уже создан визит, её статус не меняется.');
            abort_if($inquiry->status !== $expected, 409, 'Статус заявки уже изменил другой пользователь. Проверьте его и повторите.');

            $this->save($inquiry, ['status' => $status]);

            return $inquiry;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Saves the visit and links it to the inquiry, or does neither. The inquiry is locked first, so of two
     * simultaneous saves the second one waits, sees BOOKED and gets 409 instead of another visit.
     */
    public function book(SiteInquiry $inquiry, VisitData $data): Visit
    {
        return DB::transaction(function () use ($inquiry, $data): Visit {
            $this->weeks->lockVisit($data->startsAtUtc, $inquiry->preferred_date?->toDateString());
            $inquiry = SiteInquiry::query()->lockForUpdate()->findOrFail($inquiry->id);
            // Also when that visit was canceled or deleted: a second one is never made from the same inquiry.
            abort_if($inquiry->status === InquiryStatus::BOOKED, 409, 'По этой заявке визит уже создан. Второй визит не создан.');
            abort_if($inquiry->status === InquiryStatus::CLOSED, 409, 'Заявка закрыта. Сначала верните её в работу.');

            $visit = $this->visits->create($data);
            $this->save($inquiry, ['status' => InquiryStatus::BOOKED, 'visit_id' => $visit->id]);

            return $visit;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Eloquent returns false when a model listener refuses the save. Only an exception rolls the transaction back.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function save(SiteInquiry $inquiry, array $attributes): void
    {
        if (! $inquiry->forceFill($attributes)->save()) {
            throw new RuntimeException("Site inquiry {$inquiry->id} was not saved.");
        }
    }

    /**
     * Not deleted clients who may have this phone number, whatever format it was typed in.
     *
     * @return Collection<int, Client>
     */
    private function clientsByPhone(string $phone): Collection
    {
        $key = self::looseKey($phone);

        // The database only narrows the list (last digits in this order, anything between them).
        return Client::query()
            ->where('phone', 'like', '%'.implode('%', str_split(substr($key, -6))).'%')
            ->orderBy('id')
            ->get(['id', 'full_name', 'phone'])
            ->filter(static fn (Client $client): bool => self::looseKey($client->phone) === $key)
            ->values();
    }

    /**
     * "+421 (0) 900 000 001" and "00421900000001" become "+421900000001"; "0900 000 001" stays "0900000001".
     */
    private static function normalizePhone(string $phone): string
    {
        $phone = (string) preg_replace(['/\(\s*0\s*\)/', '/[^\d+]/', '/(?!^)\+/'], '', $phone);

        return str_starts_with($phone, '00') ? '+'.substr($phone, 2) : $phone;
    }

    /**
     * Digits only, a national number read as a Slovak one. A guess: good for a suggestion, not for a preselection.
     */
    private static function looseKey(string $phone): string
    {
        $phone = self::normalizePhone($phone);

        return str_starts_with($phone, '0') ? '421'.substr($phone, 1) : ltrim($phone, '+');
    }
}
