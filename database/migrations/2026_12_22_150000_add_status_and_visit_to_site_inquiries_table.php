<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Admin handling of site inquiries. Inquiries received so far become NEW; visits are not touched.
 *
 * - status: App\Enums\InquiryStatus.
 * - visit_id: the one visit made from the inquiry. Unique: a visit belongs to at most one inquiry. The link stays
 *   when the visit is canceled or (softly) deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->string('status', 20)->default('NEW')->index();
            $table->foreignId('visit_id')->nullable()->unique()->constrained('visits')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->dropForeign(['visit_id']);
            $table->dropUnique(['visit_id']);
            $table->dropIndex(['status']);
            $table->dropColumn(['visit_id', 'status']);
        });
    }
};
