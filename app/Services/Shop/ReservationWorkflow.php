<?php

namespace App\Services\Shop;

use App\Enums\ShopReservationStatus;
use App\Models\ShopProduct;
use App\Models\ShopReservation;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Admin actions on a reservation. Allowed transitions: ShopReservationStatus::next().
 *
 * - confirm: holds the units (held_quantity + n), only while stock_quantity - held_quantity >= n;
 * - cancel: a confirmed reservation releases its units, a pending one held none;
 * - hand over: takes the units out of both stock_quantity and held_quantity.
 *
 * Every action runs in one transaction that locks the product first and the reservation second (the
 * same order everywhere). Each write is also conditional on the state it was decided on, so a repeated
 * or concurrent action changes nothing and is refused instead of reported as done.
 */
final class ReservationWorkflow
{
    /**
     * @param  int  $seenPriceCents  the product's current price the admin saw when confirming
     *
     * @throws ShopRefusedException
     */
    public function confirm(int $id, int $seenPriceCents, ?string $pickupUntil): ShopReservation
    {
        return $this->transition(
            $id,
            ShopReservationStatus::PENDING,
            ShopReservationStatus::CONFIRMED,
            ['confirmed_at' => now(), 'pickup_until' => $pickupUntil],
            function (ShopProduct $product, ShopReservation $reservation) use ($seenPriceCents): void {
                if ($product->price_cents !== $seenPriceCents) {
                    throw new ShopRefusedException(
                        'price_changed',
                        'Цена товара только что изменилась. Проверьте её и подтвердите ещё раз.'
                    );
                }

                $held = ShopProduct::query()
                    ->whereKey($product->id)
                    ->whereRaw('stock_quantity >= held_quantity + ?', [$reservation->quantity])
                    ->increment('held_quantity', $reservation->quantity);

                if ($held !== 1) {
                    throw new ShopRefusedException(
                        'not_enough_stock',
                        'Недостаточно свободного товара: резерв не подтверждён. Пополните остаток или отмените заявку.'
                    );
                }
            }
        );
    }

    /**
     * @param  ShopReservationStatus  $seenStatus  the status the admin saw: cancelling a request that was
     *                                             confirmed meanwhile needs a new decision
     *
     * @throws ShopRefusedException
     */
    public function cancel(int $id, ShopReservationStatus $seenStatus): ShopReservation
    {
        return $this->transition(
            $id,
            $seenStatus,
            ShopReservationStatus::CANCELLED,
            ['cancelled_at' => now()],
            function (ShopProduct $product, ShopReservation $reservation) use ($seenStatus): void {
                if ($seenStatus !== ShopReservationStatus::CONFIRMED) {
                    return;
                }

                $this->expectOneRow(ShopProduct::query()
                    ->whereKey($product->id)
                    ->where('held_quantity', '>=', $reservation->quantity)
                    ->decrement('held_quantity', $reservation->quantity));
            }
        );
    }

    /**
     * @throws ShopRefusedException
     */
    public function handOver(int $id): ShopReservation
    {
        return $this->transition(
            $id,
            ShopReservationStatus::CONFIRMED,
            ShopReservationStatus::HANDED_OVER,
            ['handed_over_at' => now()],
            function (ShopProduct $product, ShopReservation $reservation): void {
                $this->expectOneRow(ShopProduct::query()
                    ->whereKey($product->id)
                    ->where('held_quantity', '>=', $reservation->quantity)
                    ->where('stock_quantity', '>=', $reservation->quantity)
                    ->toBase()
                    ->decrementEach(
                        ['stock_quantity' => $reservation->quantity, 'held_quantity' => $reservation->quantity],
                        ['lock_version' => $product->lock_version + 1, 'updated_at' => now()]
                    ));
            }
        );
    }

    /**
     * The pickup date is a manual note: it never cancels or releases anything.
     *
     * @param  int  $lockVersion  the version of the reservation the admin saw
     *
     * @throws ShopRefusedException
     */
    public function setPickupUntil(int $id, ?string $pickupUntil, int $lockVersion): ShopReservation
    {
        return DB::transaction(function () use ($id, $pickupUntil, $lockVersion): ShopReservation {
            $reservation = ShopReservation::query()->lockForUpdate()->findOrFail($id);
            if ($reservation->status !== ShopReservationStatus::CONFIRMED) {
                throw $this->stale();
            }
            // Nothing to change, e.g. a repeat after a lost answer.
            if ($reservation->pickup_until?->toDateString() === $pickupUntil) {
                return $reservation;
            }

            $changed = ShopReservation::query()
                ->whereKey($id)
                ->where('status', ShopReservationStatus::CONFIRMED->value)
                ->where('lock_version', $lockVersion)
                ->increment('lock_version', 1, ['pickup_until' => $pickupUntil]);
            if ($changed !== 1) {
                throw new ShopRefusedException(
                    'pickup_changed',
                    'Срок не сохранён: его уже изменили в другом окне.'
                );
            }

            return $reservation->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  callable(ShopProduct, ShopReservation): void  $moveStock
     */
    private function transition(
        int $id,
        ShopReservationStatus $from,
        ShopReservationStatus $to,
        array $values,
        callable $moveStock,
    ): ShopReservation {
        if (! $from->canBecome($to)) {
            throw $this->stale();
        }

        // Read before the transaction: product_id never changes, and the product is locked first.
        $productId = ShopReservation::query()->findOrFail($id, ['id', 'product_id'])->product_id;

        return DB::transaction(function () use ($id, $productId, $from, $to, $values, $moveStock): ShopReservation {
            $product = ShopProduct::query()->lockForUpdate()->findOrFail($productId);
            $reservation = ShopReservation::query()->lockForUpdate()->findOrFail($id);

            $changed = ShopReservation::query()
                ->whereKey($id)
                ->where('status', $from->value)
                ->increment('lock_version', 1, ['status' => $to->value, ...$values]);
            if ($changed !== 1) {
                throw $this->stale();
            }

            // A refusal here rolls the status back too.
            $moveStock($product, $reservation);

            return $reservation->refresh();
        }, 3);
    }

    private function stale(): ShopRefusedException
    {
        return new ShopRefusedException(
            'stale',
            'Статус резерва уже изменился, действие не выполнено. Показано актуальное состояние.'
        );
    }

    /**
     * The held units of a confirmed reservation must exist: otherwise the data is broken and nothing is saved.
     */
    private function expectOneRow(int $affected): void
    {
        if ($affected !== 1) {
            throw new LogicException('Held stock does not match the confirmed reservation.');
        }
    }
}
