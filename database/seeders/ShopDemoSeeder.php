<?php

namespace Database\Seeders;

use App\Models\ShopProduct;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Made-up products for a manual check on a disposable SQLite file. Never called by DatabaseSeeder:
 * php artisan db:seed --class=ShopDemoSeeder
 */
class ShopDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || app()->isProduction()) {
            throw new RuntimeException('ShopDemoSeeder runs only on a disposable SQLite database.');
        }
        if (ShopProduct::query()->exists()) {
            throw new RuntimeException('ShopDemoSeeder needs an empty shop_products table.');
        }

        $products = [
            ['title' => 'DEMO Hydratačný krém', 'price_cents' => 2550, 'stock_quantity' => 5, 'is_published' => true],
            ['title' => 'DEMO Sérum – posledný kus', 'price_cents' => 3900, 'stock_quantity' => 1, 'is_published' => true],
            ['title' => 'DEMO Vypredaný tonik', 'price_cents' => 1200, 'stock_quantity' => 0, 'is_published' => true],
            ['title' => 'DEMO Skrytý produkt', 'price_cents' => 1800, 'stock_quantity' => 3, 'is_published' => false],
        ];
        foreach ($products as $product) {
            ShopProduct::query()->create([...$product, 'description' => 'Vymyslený produkt na testovanie.']);
        }
    }
}
