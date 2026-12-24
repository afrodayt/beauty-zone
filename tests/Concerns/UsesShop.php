<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\ShopProduct;
use App\Models\ShopReservation;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Synthetic products and reservations. Needs RefreshDatabase.
 */
trait UsesShop
{
    protected function product(array $overrides = []): ShopProduct
    {
        $product = new ShopProduct;
        $product->forceFill([
            'title' => 'Testovací krém',
            'price_cents' => 2550,
            'stock_quantity' => 5,
            'is_published' => true,
            ...$overrides,
        ])->save();

        return $product->refresh();
    }

    protected function pendingReservation(ShopProduct $product, int $quantity = 1): ShopReservation
    {
        return ShopReservation::query()->create([
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'product_id' => $product->id,
            'product_title' => $product->title,
            'price_cents' => $product->price_cents,
            'quantity' => $quantity,
            'name' => 'Testovacie Meno',
            'phone' => '+421900000001',
        ])->refresh();
    }

    protected function user(UserRole $role = UserRole::ADMIN): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    /**
     * @param  array{0: int, 1: int}  $expected  physical stock and held units
     */
    protected function assertStock(array $expected, ShopProduct $product): void
    {
        $current = $product->fresh();

        $this->assertSame($expected, [$current->stock_quantity, $current->held_quantity]);
        // The held units are always exactly those of the confirmed reservations.
        $this->assertSame(
            $current->held_quantity,
            (int) ShopReservation::query()->where('product_id', $product->id)->where('status', 'CONFIRMED')->sum('quantity')
        );
    }
}
