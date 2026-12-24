<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * <title> and meta description of the public pages, edited in the admin ("Услуги и цены" → "SEO").
 *
 * - page: a key from App\Services\Site\SeoPages ("home", "pricing", "service-hifu", ...).
 * - title, description: plain text; NULL means "use the default one".
 * - lock_version: grows with every admin save; a save based on an older version is refused.
 *
 * Starts empty: until a text is saved, the pages keep their default titles and descriptions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_seo_texts', function (Blueprint $table): void {
            $table->string('page', 80)->primary();
            $table->string('title', 100)->nullable();
            $table->string('description', 300)->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_seo_texts');
    }
};
