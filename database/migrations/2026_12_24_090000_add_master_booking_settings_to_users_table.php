<?php

use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_bookable')->default(false);
            $table->boolean('all_services')->default(true);
            $table->json('qualified_service_ids')->nullable();
            $table->unsignedInteger('booking_version')->default(1);
        });

        // Existing MASTER accounts keep their existing booking access. ADMIN credentials
        // alone never grant booking eligibility; an administrator may explicitly opt in.
        DB::table('users')->where('role', UserRole::MASTER->value)->update(['is_bookable' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['is_bookable', 'all_services', 'qualified_service_ids', 'booking_version']);
        });
    }
};
