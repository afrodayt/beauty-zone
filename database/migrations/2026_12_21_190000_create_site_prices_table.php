<?php

use App\Services\Site\ServiceCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Public price list (Cenník and the order form), edited in the admin.
 *
 * - id: the public price item id (?polozka=, site_inquiries.price_id). Never changes once created.
 * - service_id: a service id from config/site_catalog.php (the catalog itself stays in the config).
 * - price_cents: integer euro cents.
 * - lock_version: grows with every admin save; a save based on an older version is refused.
 *
 * Site inquiries keep their own snapshot of the label and amount, so editing a price here
 * never changes requests that were already received. Visits, packages and the internal
 * `services.base_price` are separate and are not touched.
 *
 * The default items from config('site_catalog.default_prices') are copied once, with their ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_prices', function (Blueprint $table): void {
            $table->string('id', ServiceCatalog::ID_MAX)->primary();
            $table->string('service_id', ServiceCatalog::ID_MAX);
            $table->string('label');
            $table->unsignedInteger('price_cents');
            $table->boolean('is_hidden')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->index(['service_id', 'sort_order']);
        });

        $defaults = config('site_catalog.default_prices', []);
        // Validates the defaults against the catalog before anything is copied.
        new ServiceCatalog(config('site_catalog', []), $defaults);

        $now = now();
        foreach (array_values($defaults) as $index => $price) {
            DB::table('site_prices')->insert([
                'id' => $price['id'],
                'service_id' => $price['service_id'],
                // Trimmed like labels entered in the admin.
                'label' => trim($price['label']),
                'price_cents' => $price['price_cents'],
                'is_hidden' => $price['hidden'] ?? false,
                'sort_order' => ($index + 1) * 10,
                'lock_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_prices');
    }
};
