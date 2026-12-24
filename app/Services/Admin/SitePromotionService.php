<?php

namespace App\Services\Admin;

use App\Models\SitePrice;
use App\Models\SitePromotion;
use App\Services\Site\PromotionPeriod;
use App\Services\Site\PromotionPricing;
use App\Services\Site\ServiceCatalog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Saves promotions from the admin ("Акции").
 *
 * Every save runs in a transaction that first locks the price item (then the promotion), so saves of one
 * item never interleave: the regular price is compared with the promotion price as it is at that moment,
 * and an item gets at most one enabled promotion that has not ended (active or scheduled).
 *
 * The clock is read only after the locks are held. A save that waited for another one therefore sees the
 * moment it actually writes: across midnight it cannot extend a promotion that has ended meanwhile (and
 * whose place another save may already have given to a new promotion). Every write path that leaves a
 * promotion enabled makes it hold its item's place (open_slot); the unique index on site_promotions
 * (price_id, open_slot) refuses a second holder even if two saves still met.
 *
 * A save based on an older version of the promotion is refused with PromotionStaleException. A save that
 * keeps losing against concurrent saves (lock timeouts, SQLite "database is locked", the unique index)
 * is retried a few times and then refused with PromotionBusyException; nothing is written.
 *
 * A save is also refused (PromotionPriceChangedException) when the item's regular price is no longer the one
 * the admin saw. A repeat after a lost answer is recognised before any other check: "create" by its
 * idempotency key, the other saves by the promotion already being what was asked for.
 */
final class SitePromotionService
{
    use DetectsConcurrencyErrors;

    // The last day of a promotion may lie at most this far ahead.
    public const HORIZON_YEARS = 2;

    // Attempts of a whole save against concurrent saves, with a short growing pause in between.
    private const ATTEMPTS = 6;

    private const BACKOFF_MS = 40;

    public function __construct(private readonly ServiceCatalog $catalog) {}

    /**
     * @param  array{promo_price_cents: int, expected_regular_price_cents: int, starts_on: string, ends_on: string}  $data
     *
     * @throws ValidationException
     * @throws PromotionPriceChangedException
     * @throws PromotionKeyUsedException
     * @throws PromotionBusyException
     */
    public function create(string $priceId, array $data, string $key): SitePromotion
    {
        $hash = hash('sha256', json_encode([
            $priceId, $data['promo_price_cents'], $data['expected_regular_price_cents'], $data['starts_on'], $data['ends_on'],
        ], JSON_THROW_ON_ERROR));

        // Answered from the saved row even if the item, its price or the date has changed since.
        $saved = $this->findCreated($key, $hash);
        if ($saved !== null) {
            return $saved;
        }

        return $this->saving(function () use ($priceId, $data, $key, $hash): SitePromotion {
            $price = $this->lockPrice($priceId);
            // The first request may have been saved while this repeat waited for the lock.
            $saved = $this->findCreated($key, $hash);
            if ($saved !== null) {
                return $saved;
            }

            $this->checkRegularPrice($price, $data['expected_regular_price_cents']);
            $this->refuseHidden($price);
            $today = PromotionPeriod::localDate($this->now());
            $this->checkDates($data, $today, null);
            $this->checkPrice($data['promo_price_cents'], $price);
            $this->takeSlot($price, $today, null);

            return SitePromotion::query()->create([
                'idempotency_key' => $key,
                'request_hash' => $hash,
                'price_id' => $price->getKey(),
                'promo_price_cents' => $data['promo_price_cents'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'is_enabled' => true,
                'open_slot' => SitePromotion::SLOT,
            ]);
        });
    }

    /**
     * @param  array{promo_price_cents: int, expected_regular_price_cents: int, starts_on: string, ends_on: string}  $data
     *
     * @throws ValidationException
     * @throws PromotionStaleException
     * @throws PromotionBusyException
     */
    public function update(int $id, array $data, int $lockVersion): SitePromotion
    {
        $priceId = $this->priceIdOf($id);

        return $this->saving(function () use ($id, $priceId, $data, $lockVersion): SitePromotion {
            [$promotion, $price] = $this->lockPromotion($id, $priceId);
            $period = $promotion->period();
            if ([$promotion->promo_price_cents, $period->startsOn, $period->endsOn]
                === [$data['promo_price_cents'], $data['starts_on'], $data['ends_on']]) {
                return $promotion;
            }

            $this->checkVersion($promotion, $lockVersion);
            $this->checkRegularPrice($price, $data['expected_regular_price_cents'], $promotion);
            $now = $this->now();
            $today = PromotionPeriod::localDate($now);
            $this->refuseEnded($promotion, $now);
            $this->checkDates($data, $today, $promotion);
            $this->checkPrice($data['promo_price_cents'], $price);

            // An enabled promotion always holds its item's place. If it lost it (it never should), it takes it
            // back only when no other promotion holds it.
            if ($promotion->is_enabled && $promotion->open_slot === null) {
                $this->takeSlot($price, $today, $promotion->id);
                $promotion->open_slot = SitePromotion::SLOT;
            }

            $promotion->fill([
                'promo_price_cents' => $data['promo_price_cents'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
            ]);
            $promotion->lock_version++;
            $promotion->save();

            return $promotion;
        });
    }

    /**
     * Switches a promotion off (it stops at once and frees its item) or on again (only if it has not ended,
     * still costs less than the item, and the item is visible and has no other open promotion). Switching on
     * needs the regular price the admin saw.
     *
     * @throws ValidationException
     * @throws PromotionStaleException
     * @throws PromotionPriceChangedException
     * @throws PromotionBusyException
     */
    public function setEnabled(int $id, bool $enabled, int $lockVersion, ?int $expectedRegularCents = null): SitePromotion
    {
        $priceId = $this->priceIdOf($id);

        return $this->saving(function () use ($id, $priceId, $enabled, $lockVersion, $expectedRegularCents): SitePromotion {
            [$promotion, $price] = $this->lockPromotion($id, $priceId);

            if ($promotion->is_enabled === $enabled) {
                return $promotion;
            }
            $this->checkVersion($promotion, $lockVersion);

            if ($enabled) {
                $this->checkRegularPrice($price, $expectedRegularCents, $promotion);
                $now = $this->now();
                $this->refuseEnded($promotion, $now);
                $this->refuseHidden($price);
                $this->checkPrice($promotion->promo_price_cents, $price);
                $this->takeSlot($price, PromotionPeriod::localDate($now), $promotion->id);
            }

            $promotion->is_enabled = $enabled;
            $promotion->open_slot = $enabled ? SitePromotion::SLOT : null;
            $promotion->lock_version++;
            $promotion->save();

            return $promotion;
        });
    }

    /**
     * The current moment, read inside a save after its locks are held.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }

    /**
     * Runs a save in a transaction. A save that lost against a concurrent one (deadlock, lock timeout,
     * SQLite "database is locked", or a collision on the unique index) runs again after a short pause;
     * the next run sees what the other save wrote and answers as usual (for example "already has a
     * promotion"). After the last attempt it gives up with PromotionBusyException.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     *
     * @throws PromotionBusyException
     */
    private function saving(Closure $save): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($save);
            } catch (Throwable $exception) {
                $known = $exception instanceof UniqueConstraintViolationException || $this->causedByConcurrencyError($exception);
                if (! $known) {
                    throw $exception;
                }
                if ($attempt >= self::ATTEMPTS) {
                    throw new PromotionBusyException($exception);
                }
                usleep(self::BACKOFF_MS * $attempt * 1000 + random_int(0, self::BACKOFF_MS * 1000));
            }
        }
    }

    private function lockPrice(string $priceId): SitePrice
    {
        $price = SitePrice::query()->whereKey($priceId)->lockForUpdate()->first();

        // Items of a service that left the catalog are not on the site at all.
        if ($price === null || $this->catalog->findService($price->service_id) === null) {
            throw ValidationException::withMessages(['price_id' => 'Такой позиции прайса нет. Обновите страницу.']);
        }

        return $price;
    }

    /**
     * The promotion this key has already created, or null.
     *
     * @throws PromotionKeyUsedException when it was created from other data
     */
    private function findCreated(string $key, string $hash): ?SitePromotion
    {
        $promotion = SitePromotion::query()->where('idempotency_key', $key)->first();
        if ($promotion !== null && ! hash_equals($promotion->request_hash, $hash)) {
            throw new PromotionKeyUsedException;
        }

        return $promotion;
    }

    /**
     * The promotion's item, which never changes. Read before the transaction, whose first read has to be the
     * item lock: after a plain read MariaDB with snapshot isolation refuses to lock a row being changed.
     */
    private function priceIdOf(int $id): string
    {
        $priceId = SitePromotion::query()->whereKey($id)->value('price_id');
        abort_if($priceId === null, 404);

        return $priceId;
    }

    /**
     * Locks the item first and the promotion second, in the same order as create().
     *
     * @return array{0: SitePromotion, 1: SitePrice}
     */
    private function lockPromotion(int $id, string $priceId): array
    {
        $price = SitePrice::query()->whereKey($priceId)->lockForUpdate()->firstOrFail();
        $promotion = SitePromotion::query()->whereKey($id)->lockForUpdate()->firstOrFail();

        return [$promotion, $price];
    }

    private function checkVersion(SitePromotion $promotion, int $lockVersion): void
    {
        if ($promotion->lock_version !== $lockVersion) {
            throw new PromotionStaleException($promotion);
        }
    }

    private function checkRegularPrice(SitePrice $price, ?int $expectedCents, ?SitePromotion $promotion = null): void
    {
        if ($price->price_cents !== $expectedCents) {
            throw new PromotionPriceChangedException($price, $promotion);
        }
    }

    private function refuseHidden(SitePrice $price): void
    {
        if ($price->is_hidden) {
            throw ValidationException::withMessages([
                'price_id' => 'Позиция скрыта на сайте. Сначала покажите её в «Услуги и цены».',
            ]);
        }
    }

    private function refuseEnded(SitePromotion $promotion, CarbonInterface $now): void
    {
        if ($promotion->period()->stateAt($now) === PromotionPeriod::ENDED) {
            throw ValidationException::withMessages([
                'promotion' => 'Акция уже закончилась — её нельзя изменить или включить. Создайте новую акцию.',
            ]);
        }
    }

    /**
     * Today is the salon's date. A new start may not lie in the past; the start of a running promotion
     * may stay as it is. The end may not lie in the past or too far ahead.
     *
     * @param  array{promo_price_cents: int, expected_regular_price_cents: int, starts_on: string, ends_on: string}  $data
     */
    private function checkDates(array $data, string $today, ?SitePromotion $current): void
    {
        $errors = [];
        $startChanged = $current === null || $current->period()->startsOn !== $data['starts_on'];

        if ($startChanged && $data['starts_on'] < $today) {
            $errors['starts_on'] = 'Начало не может быть раньше сегодняшнего дня ('.self::formatDate($today).', время салона).';
        }

        $horizon = CarbonImmutable::createFromFormat('!Y-m-d', $today)->addYears(self::HORIZON_YEARS)->toDateString();
        if ($data['ends_on'] < $today) {
            $errors['ends_on'] = 'Окончание не может быть раньше сегодняшнего дня ('.self::formatDate($today).'). Чтобы остановить акцию сейчас, выключите её.';
        } elseif ($data['ends_on'] > $horizon) {
            $errors['ends_on'] = 'Окончание — не позже '.self::formatDate($horizon).'.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function checkPrice(int $promoCents, SitePrice $price): void
    {
        if ($promoCents <= 0) {
            throw ValidationException::withMessages(['promo_price' => 'Акционная цена должна быть больше нуля.']);
        }

        if (! PromotionPricing::isApplicable($price->price_cents, $promoCents)) {
            throw ValidationException::withMessages([
                'promo_price' => 'Акционная цена должна быть ниже обычной: сейчас позиция стоит od '
                    .ServiceCatalog::formatEuroCents($price->price_cents).'.',
            ]);
        }
    }

    /**
     * Frees the place of the item's ended promotions, then refuses if another promotion still holds it.
     */
    private function takeSlot(SitePrice $price, string $today, ?int $exceptId): void
    {
        // toBase(): bookkeeping only, not an admin edit (no new version, updated_at unchanged).
        SitePromotion::query()
            ->where('price_id', $price->getKey())
            ->whereNotNull('open_slot')
            ->where('ends_on', '<', $today)
            ->toBase()
            ->update(['open_slot' => null]);

        $holder = SitePromotion::query()
            ->where('price_id', $price->getKey())
            ->whereNotNull('open_slot')
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))
            // As it is now, not as this transaction's snapshot shows it.
            ->lockForUpdate()
            ->first();

        if ($holder !== null) {
            $period = $holder->period();
            $state = $period->startsOn <= $today ? 'активная' : 'запланированная';

            throw ValidationException::withMessages([
                'price_id' => "У этой позиции уже есть {$state} акция: od "
                    .ServiceCatalog::formatEuroCents($holder->promo_price_cents)
                    .' с '.self::formatDate($period->startsOn).' по '.self::formatDate($period->endsOn)
                    .'. Одновременно допускается одна: выключите её или дождитесь её окончания.',
            ]);
        }
    }

    private static function formatDate(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('d.m.Y');
    }
}
