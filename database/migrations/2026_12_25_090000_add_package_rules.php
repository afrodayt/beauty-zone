<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Confirmed package rules. Only additions, nothing is filled in for old rows: a package without purchased_on,
 * a payment without client_package_id and a deduction with covers_charge = false keep the old accounting.
 *
 * package_operations is append-only. package_redemptions still holds only the deductions in force.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_packages', function (Blueprint $table): void {
            $table->foreignId('service_id')->nullable()->constrained('services')->restrictOnDelete();
            // Salon calendar day and the template's term, as they were at the sale.
            $table->date('purchased_on')->nullable();
            $table->unsignedSmallInteger('validity_days')->nullable();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('client_package_id')->nullable()->constrained('client_packages')->restrictOnDelete();
        });

        Schema::table('package_redemptions', function (Blueprint $table): void {
            // True: the package settles the visit, its price is not charged to the client's balance.
            $table->boolean('covers_charge')->default(false);
        });

        Schema::create('package_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_package_id')->constrained('client_packages')->restrictOnDelete();
            $table->string('type', 20);
            $table->integer('procedures')->default(0);
            $table->unsignedInteger('remaining_after');
            $table->foreignId('visit_id')->nullable()->constrained('visits')->restrictOnDelete();
            // The deduction's id, start and service are copies: that row goes away with a return.
            $table->unsignedBigInteger('package_redemption_id')->nullable()->index();
            $table->dateTime('visit_starts_at')->nullable();
            $table->string('service_name')->nullable();
            $table->string('note')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_operations');
        Schema::table('package_redemptions', fn (Blueprint $table) => $table->dropColumn('covers_charge'));
        Schema::table('payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('client_package_id'));
        Schema::table('client_packages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('service_id');
            $table->dropColumn(['purchased_on', 'validity_days']);
        });
    }
};
