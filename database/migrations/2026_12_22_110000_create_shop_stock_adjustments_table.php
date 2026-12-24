<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Protection against repeated and outdated admin changes.
 *
 * shop_stock_adjustments: every APPLIED manual stock change, one row per idempotency key. A repeated
 * change is recognised by its key, whatever version of the product the admin has seen since. Rows are never deleted.
 *
 * shop_reservations.lock_version: grows with every status or pickup date change.
 *
 * The column is added first: EnsureShopTables takes the new table as the sign that this migration has finished.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_reservations', function (Blueprint $table): void {
            $table->unsignedInteger('lock_version')->default(1);
        });

        Schema::create('shop_stock_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('product_id')->constrained('shop_products')->restrictOnDelete();
            $table->string('operation', 20);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('stock_before');
            $table->unsignedInteger('stock_after');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_stock_adjustments');

        Schema::table('shop_reservations', function (Blueprint $table): void {
            $table->dropColumn('lock_version');
        });
    }
};
