<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The regular price of the item when the inquiry was sent, saved together with price_cents and only if that was
 * a promotion price. NULL: no promotion, or received before this column; such rows are never filled in later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->unsignedInteger('regular_price_cents')->nullable()->after('price_cents');
        });
    }

    public function down(): void
    {
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->dropColumn('regular_price_cents');
        });
    }
};
