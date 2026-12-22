<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The physical device a service cannot be done without (e.g. the only laser). Null: no such device,
 * visits keep their optional, manually chosen device. Configured in the admin (Оборудование).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->foreignId('required_device_id')->nullable()->constrained('devices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('required_device_id');
        });
    }
};
