<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            // No backfill: the real cohort/channel cannot be inferred from dates, phone or status.
            $table->string('cohort', 32)->nullable();
            $table->string('acquisition_source', 32)->nullable();
            $table->index('cohort');
            $table->index('acquisition_source');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropIndex(['cohort']);
            $table->dropIndex(['acquisition_source']);
            $table->dropColumn(['cohort', 'acquisition_source']);
        });
    }
};
