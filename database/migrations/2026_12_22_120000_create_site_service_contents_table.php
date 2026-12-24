<?php

use App\Services\Site\ServiceCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Public Slovak texts of the site services, edited in the admin ("Услуги и цены" → "Описания").
 *
 * - service_id: a service id from config/site_catalog.php. Not related to the internal `services` table.
 * - summary, description: plain text; NULL means "use the text from the config".
 * - lock_version: grows with every admin save; a save based on an older version is refused.
 *
 * Starts empty: until a text is saved, the site shows the same texts as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_service_contents', function (Blueprint $table): void {
            $table->string('service_id', ServiceCatalog::ID_MAX)->primary();
            $table->string('summary', ServiceCatalog::TEXT_MAX)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_service_contents');
    }
};
