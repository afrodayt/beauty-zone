<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // NULL means unrestricted (including existing masters), not "no working days".
            $table->json('weekly_schedule')->nullable();
            $table->json('schedule_exceptions')->nullable();
            $table->unsignedInteger('schedule_version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['weekly_schedule', 'schedule_exceptions', 'schedule_version']);
        });
    }
};
