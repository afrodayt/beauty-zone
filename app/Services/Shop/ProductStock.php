<?php

namespace App\Services\Shop;

use App\Models\ShopProduct;
use App\Models\ShopStockAdjustment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Manual changes of the physical stock: a sale at the counter, a restock, or a recount.
 *
 * The browser sends one idempotency key per change. An applied change is recorded with its key in the same
 * transaction, so repeating it after a lost answer returns the recorded result, also when the repeat carries
 * a newer lock_version. A change that was not applied yet still needs the version the admin saw.
 * The stock never goes below the held units.
 */
final class ProductStock
{
    public const SALE = 'sale';

    public const RESTOCK = 'restock';

    public const COUNT = 'count';

    /**
     * @throws ShopRefusedException
     */
    public function adjust(int $id, string $key, string $operation, int $quantity, int $lockVersion): StockAdjustmentResult
    {
        try {
            return DB::transaction(function () use ($id, $key, $operation, $quantity, $lockVersion): StockAdjustmentResult {
                // Locked before the key is looked up: a repeat waits for the first request and then finds its row.
                $product = ShopProduct::query()->lockForUpdate()->findOrFail($id);

                $applied = ShopStockAdjustment::query()->where('idempotency_key', $key)->first();
                if ($applied !== null) {
                    if ([$applied->product_id, $applied->operation, $applied->quantity] !== [$id, $operation, $quantity]) {
                        throw $this->keyUsed($applied);
                    }

                    return new StockAdjustmentResult($product, $applied, replayed: true);
                }

                return $this->apply($product, $key, $operation, $quantity, $lockVersion);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // The same key arrived for another product at the same moment; this change was rolled back.
            throw $this->keyUsed(ShopStockAdjustment::query()->where('idempotency_key', $key)->firstOrFail());
        }
    }

    private function apply(ShopProduct $product, string $key, string $operation, int $quantity, int $lockVersion): StockAdjustmentResult
    {
        if ($product->lock_version !== $lockVersion) {
            throw $this->stale();
        }

        $before = $product->stock_quantity;
        $after = match ($operation) {
            self::SALE => $before - $quantity,
            self::RESTOCK => $before + $quantity,
            self::COUNT => $quantity,
        };

        if ($after < $product->held_quantity) {
            throw new ShopRefusedException(
                'below_held',
                "Остаток не изменён: {$product->held_quantity} шт. отложено по подтверждённым резервам, "
                ."свободно {$product->availableQuantity()} шт."
            );
        }
        if ($after > ShopProduct::STOCK_MAX) {
            throw new ShopRefusedException(
                'too_many',
                'Остаток не изменён: он не может быть больше '.ShopProduct::STOCK_MAX.' шт.'
            );
        }

        $saved = ShopProduct::query()
            ->whereKey($product->id)
            ->where('lock_version', $lockVersion)
            ->where('held_quantity', '<=', $after)
            ->increment('lock_version', 1, ['stock_quantity' => $after]);
        if ($saved !== 1) {
            throw $this->stale();
        }

        $adjustment = ShopStockAdjustment::query()->create([
            'idempotency_key' => $key,
            'product_id' => $product->id,
            'operation' => $operation,
            'quantity' => $quantity,
            'stock_before' => $before,
            'stock_after' => $after,
        ]);

        return new StockAdjustmentResult($product->refresh(), $adjustment, replayed: false);
    }

    private function stale(): ShopRefusedException
    {
        return new ShopRefusedException(
            'stale',
            'Изменение НЕ применено: товар успел измениться. Сверьте остаток и, если нужно, введите изменение заново.'
        );
    }

    private function keyUsed(ShopStockAdjustment $applied): ShopRefusedException
    {
        return new ShopRefusedException(
            'key_used',
            "Это изменение НЕ применено: раньше уже прошло предыдущее из этой формы ({$applied->stock_before} → "
            ."{$applied->stock_after} шт.). Сверьте остаток и, если нужно, введите изменение заново."
        );
    }
}
