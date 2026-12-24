<?php

use App\Services\Site\ServiceCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Promotions ("Акции") of public price items, edited in the admin. The public site reads them only through
 * App\Services\Site\PromotionPricing; without this table it shows and accepts the regular prices.
 *
 * - idempotency_key / request_hash: one key per "create" attempt; a repeat after a lost answer returns the
 *   saved promotion instead of a second one.
 * - price_id: the site_prices item. Its regular price is read from that item, never copied here.
 * - promo_price_cents: integer euro cents, above zero; applies only while below the item's current price.
 * - starts_on / ends_on: salon-local dates (Europe/Bratislava), both included. The period runs from
 *   00:00 of starts_on to the midnight after ends_on (exclusive), see App\Services\Site\PromotionPeriod.
 * - is_enabled: false = switched off by an admin. Promotions are switched off, never deleted.
 * - open_slot: 1 while the promotion holds its item's only place for an enabled promotion that has not
 *   ended, NULL otherwise. The unique index keeps that place single even under concurrent saves
 *   (NULLs do not collide); saves free the place of ended promotions first.
 * - lock_version: grows with every admin save; a save based on an older version is refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_promotions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->string('price_id', ServiceCatalog::ID_MAX);
            $table->unsignedInteger('promo_price_cents');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_enabled')->default(true);
            $table->unsignedTinyInteger('open_slot')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->foreign('price_id')->references('id')->on('site_prices')->restrictOnDelete();
            $table->unique(['price_id', 'open_slot']);
            $table->index(['is_enabled', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_promotions');
    }
};
