<?php

namespace App\Services\Shop;

use App\Models\ShopProduct;
use Illuminate\Support\Facades\DB;

/**
 * Manual changes of the physical stock: a sale at the counter, a restock, or a recount.
 *
 * Each adjustment is based on the lock_version the admin saw, so the same adjustment repeated after a
 * lost answer is refused instead of applied twice. The stock never goes below the held units.
 */
final class ProductStock
{
    public const SALE = 'sale';

    public const RESTOCK = 'restock';

    public const COUNT = 'count';

    /**
     * @throws ShopRefusedException
     */
    public function adjust(int $id, string $operation, int $quantity, int $lockVersion): ShopProduct
    {
        return DB::transaction(function () use ($id, $operation, $quantity, $lockVersion): ShopProduct {
            $product = ShopProduct::query()->lockForUpdate()->findOrFail($id);

            if ($product->lock_version !== $lockVersion) {
                throw $this->stale();
            }

            $stock = match ($operation) {
                self::SALE => $product->stock_quantity - $quantity,
                self::RESTOCK => $product->stock_quantity + $quantity,
                self::COUNT => $quantity,
            };

            if ($stock < $product->held_quantity) {
                throw new ShopRefusedException(
                    'below_held',
                    "Остаток не изменён: {$product->held_quantity} шт. отложено по подтверждённым резервам, "
                    ."свободно {$product->availableQuantity()} шт."
                );
            }
            if ($stock > ShopProduct::STOCK_MAX) {
                throw new ShopRefusedException(
                    'too_many',
                    'Остаток не изменён: он не может быть больше '.ShopProduct::STOCK_MAX.' шт.'
                );
            }

            $saved = ShopProduct::query()
                ->whereKey($id)
                ->where('lock_version', $lockVersion)
                ->where('held_quantity', '<=', $stock)
                ->increment('lock_version', 1, ['stock_quantity' => $stock]);
            if ($saved !== 1) {
                throw $this->stale();
            }

            return $product->refresh();
        }, 3);
    }

    private function stale(): ShopRefusedException
    {
        return new ShopRefusedException(
            'stale',
            'Товар уже изменился, остаток не тронут. Показаны актуальные данные — проверьте их и повторите, если нужно.'
        );
    }
}
