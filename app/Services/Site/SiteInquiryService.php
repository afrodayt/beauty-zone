<?php

namespace App\Services\Site;

use App\Http\Requests\Site\SiteInquiryRequest;
use App\Models\SiteInquiry;
use App\Models\SitePrice;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves a contact request from the public order form.
 *
 * The browser sends one idempotency key per submit attempt: repeating the same attempt
 * (double click, retry after a timeout) returns the saved request instead of a second row.
 * Service and price are checked against the server catalog; the amount and the item label the
 * visitor saw must match the current ones, otherwise nothing is saved and the current item is returned.
 * The current amount is the promotion price while a promotion applies: its start, end or change has to be
 * confirmed like any other price change. The saved amount, with the regular price of a promoted item next to it,
 * is a snapshot and never follows later changes.
 *
 * No notification, payment or confirmed appointment is created here.
 */
final class SiteInquiryService
{
    public const SERVICE_UNAVAILABLE = 'Vybraná služba nie je dostupná. Vyberte inú službu.';

    public const DATE_PAST = 'Preferovaný dátum nemôže byť v minulosti.';

    public const DATE_TOO_FAR = 'Vyberte dátum najviac rok dopredu.';

    public const PRICE_UNAVAILABLE = 'Vybraná položka cenníka už nie je dostupná. Vyberte inú položku alebo pokračujte bez nej.';

    public const DATE_UNAVAILABLE = 'Tento deň už nie je dostupný. Vyberte, prosím, iný zelený deň alebo nás kontaktujte.';

    public function __construct(private readonly ServiceCatalog $catalog, private readonly ClusteredInquiryAvailability $availability, private readonly InquiryWeekLock $weeks, private readonly PromotionPricing $pricing) {}

    /**
     * @param  array{idempotency_key: string, service_id: string, price_id: ?string, expected_price_cents: ?int, expected_price_label?: ?string, name: string, phone: string, preferred_date: ?string, comment: ?string}  $data
     *
     * @throws ValidationException when the service or price item is not available or the date is out of range
     * @throws InquiryPriceChangedException when the amount or the item label differs from what the visitor confirmed
     * @throws InquiryConflictException when the key was already used for different data
     */
    public function submit(array $data): SiteInquiryResult
    {
        $hash = self::requestHash($data);

        // A repeated attempt is answered from the saved row, even if the catalog or the date has changed since.
        $existing = $this->findByKey($data['idempotency_key']);
        if ($existing !== null) {
            return $this->replay($existing, $hash);
        }

        if ($data['preferred_date'] === null) {
            $this->checkPreferredDate(null);
        }

        return DB::transaction(function () use ($data, $hash): SiteInquiryResult {
            $this->weeks->lock($data['preferred_date']);
            // Locked before the first plain read of this transaction: MariaDB with snapshot isolation answers a
            // locking read of a row changed after such a read with an error instead of waiting for the change.
            $price = $data['price_id'] === null ? null : $this->currentPrice($data['service_id'], $data['price_id']);
            // Same-week concurrent retry must replay before any fresh capacity rejection.
            $existing = $this->findByKey($data['idempotency_key']);
            if ($existing !== null) {
                return $this->replay($existing, $hash);
            }
            $this->checkPreferredDate($data['preferred_date']);

            $service = $this->catalog->findService($data['service_id']);
            if ($service === null) {
                throw ValidationException::withMessages(['service_id' => self::SERVICE_UNAVAILABLE]);
            }

            if ($data['price_id'] !== null) {
                if ($price === null) {
                    throw ValidationException::withMessages(['price_id' => self::PRICE_UNAVAILABLE]);
                }
                // The admin can rename an item: the visitor must not get another procedure than the one they chose.
                // Compared after trimming, like Laravel trims the request (TrimStrings).
                $label = $data['expected_price_label'] ?? null;
                $labelChanged = $label !== null && trim($label) !== trim($price['label']);
                if ($labelChanged || $data['expected_price_cents'] !== $price['price_cents']) {
                    throw new InquiryPriceChangedException($price, $labelChanged);
                }
            }

            $week = InquiryWeekLock::monday($data['preferred_date']);
            if (! in_array($data['preferred_date'], $this->availability->dates($data['service_id'], $week, locked: true), true)) {
                throw ValidationException::withMessages(['preferred_date' => self::DATE_UNAVAILABLE]);
            }

            try {
                $inquiry = SiteInquiry::query()->create([
                    'idempotency_key' => $data['idempotency_key'],
                    'request_hash' => $hash,
                    'service_id' => $service['id'],
                    'service_name' => $service['name'],
                    'price_id' => $price['id'] ?? null,
                    'price_label' => $price['label'] ?? null,
                    'price_cents' => $price['price_cents'] ?? null,
                    // From the same locked read as the amount, never from the browser; only with a promotion.
                    ...(($price['promotion_ends_on'] ?? null) === null ? [] : ['regular_price_cents' => $price['regular_price_cents']]),
                    'name' => $data['name'],
                    'phone' => $data['phone'],
                    'preferred_date' => $data['preferred_date'],
                    'comment' => $data['comment'],
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                // A different week can still race on the global idempotency key.
                // The locking read sees the actual winning row, not the old snapshot.
                $existing = SiteInquiry::query()->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
                if ($existing === null) {
                    throw $exception;
                }

                return $this->replay($existing, $hash);
            }

            return new SiteInquiryResult($inquiry, replayed: false);
        }, 3);
    }

    /**
     * The visible item with its price at this moment. The injected catalog was read when the request came in;
     * the request may since have waited for the week lock while an admin changed the price or a promotion
     * started or ended. The item stays locked until the inquiry is saved.
     *
     * @return array{id: string, service_id: string, label: string, price_cents: int, regular_price_cents: int, promotion_ends_on: ?string, hidden: bool}|null
     */
    private function currentPrice(string $serviceId, string $priceId): ?array
    {
        if ($this->catalog->findService($serviceId) === null) {
            return null;
        }
        // Before the site_prices migration the price list is the config one: no locks, no promotions.
        if (! SitePrice::tableExists()) {
            return $this->catalog->findVisiblePrice($serviceId, $priceId);
        }

        $rows = SitePrice::catalogRows([$serviceId], lockId: $priceId);

        // The clock is read after the lock, like in the admin saves.
        return $this->catalog
            ->withPrices($this->pricing->withPromotions($rows, CarbonImmutable::now(), lock: true))
            ->findVisiblePrice($serviceId, $priceId);
    }

    /**
     * Fingerprint of what the visitor asked for, including the amount and label they confirmed.
     * Without a label the fingerprint is the same as before the label existed, so an attempt
     * saved earlier and repeated by a page opened before that is still recognised.
     *
     * @param  array<string, mixed>  $data
     */
    public static function requestHash(array $data): string
    {
        $fields = [
            $data['service_id'],
            $data['price_id'],
            $data['expected_price_cents'],
            $data['name'],
            $data['phone'],
            $data['preferred_date'],
            $data['comment'],
        ];
        if (($data['expected_price_label'] ?? null) !== null) {
            $fields[] = $data['expected_price_label'];
        }

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * The preferred date is a wish within the next year, by the salon's local date.
     */
    private function checkPreferredDate(?string $date): void
    {
        if ($date === null) {
            throw ValidationException::withMessages(['preferred_date' => 'Vyberte dostupný deň v kalendári.']);
        }
        $today = SiteInquiryRequest::today();
        if ($date < $today->toDateString()) {
            throw ValidationException::withMessages(['preferred_date' => self::DATE_PAST]);
        }
        if ($date > $today->addYear()->toDateString()) {
            throw ValidationException::withMessages(['preferred_date' => self::DATE_TOO_FAR]);
        }
    }

    private function findByKey(string $key): ?SiteInquiry
    {
        return SiteInquiry::query()->where('idempotency_key', $key)->first();
    }

    private function replay(SiteInquiry $inquiry, string $hash): SiteInquiryResult
    {
        if (! hash_equals($inquiry->request_hash, $hash)) {
            throw new InquiryConflictException;
        }

        return new SiteInquiryResult($inquiry, replayed: true);
    }
}
