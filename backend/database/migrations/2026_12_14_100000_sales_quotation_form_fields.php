<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reworked Sales Quotation form (2026-12-14): business unit, contact person, workshop, sender, terms & conditions,
 * RFQ reference, and sections on the lines; Sales Information rows written by an approved quotation (its history). Additive only; existing quotations keep their values (new fields empty).
 * LIQUID as a third product kind needs no column change (items.product_kind is a string).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_quotations', function (Blueprint $table) {
            $table->string('business_unit', 100)->nullable();
            $table->string('contact_person', 150)->nullable();
            $table->foreignId('workshop_id')->nullable()->constrained('workshops')->nullOnDelete();
            $table->string('sender_name', 150)->nullable(); // Pengirim
            $table->text('terms_conditions')->nullable();
            $table->string('rfq_reference', 100)->nullable();
        });

        Schema::table('sales_quotation_lines', function (Blueprint $table) {
            $table->string('section', 100)->nullable(); // null: no section
        });

        // an approved quotation writes its lines to Sales Information: what was quoted to which customer, at what price
        Schema::table('sales_informations', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_quotation_id')->nullable()->index();
            $table->decimal('qty', 18, 6)->nullable();
            $table->decimal('discount_pct', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_informations', function (Blueprint $table) {
            $table->dropIndex(['sales_quotation_id']);
            $table->dropColumn(['sales_quotation_id', 'qty', 'discount_pct']);
        });
        Schema::table('sales_quotation_lines', fn (Blueprint $table) => $table->dropColumn('section'));
        Schema::table('sales_quotations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workshop_id');
            $table->dropColumn(['business_unit', 'contact_person', 'sender_name', 'terms_conditions', 'rfq_reference']);
        });
    }
};
