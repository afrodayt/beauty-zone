<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_inquiry_weeks', function (Blueprint $table): void {
            $table->date('week_start')->primary();
        });
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->index(['preferred_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->dropIndex(['preferred_date', 'status']);
        });
        Schema::dropIfExists('site_inquiry_weeks');
    }
};
