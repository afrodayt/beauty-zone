<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Only additions, nothing is filled in for existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A return deletes the deduction's row. For a deduction made before the log that row is the only trace of when
        // it was recorded, so the return copies the time.
        Schema::table('package_operations', fn (Blueprint $table) => $table->dateTime('deducted_at')->nullable());

        // Grows with every deduction and return. After both a visit looks as before, but a late retry of the first
        // edit must not pass for a current one.
        Schema::table('visits', fn (Blueprint $table) => $table->unsignedInteger('package_changes')->default(0));
    }

    public function down(): void
    {
        Schema::table('visits', fn (Blueprint $table) => $table->dropColumn('package_changes'));
        Schema::table('package_operations', fn (Blueprint $table) => $table->dropColumn('deducted_at'));
    }
};
