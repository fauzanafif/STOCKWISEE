<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a receipt really made in stock (5 KG = 110 PCS), kept on the receipt itself: never a factor of the item.
 * Additive; the rows that exist keep their values (stock_qty null = quantity × unit_ratio, as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ri', function (Blueprint $table) {
            $table->decimal('stock_qty', 14, 2)->nullable()->after('base_satuan'); // what the ledger took, in the item's own unit
            $table->string('conversion_mode', 10)->nullable()->after('stock_qty'); // FIXED / VARIABLE / MANUAL
            $table->string('conversion_note', 255)->nullable()->after('conversion_mode');
            $table->string('client_key', 64)->nullable()->unique()->after('created_by'); // a resent form is not received twice
        });

        // optional: the count of each package (1 KG = 20, 1 KG = 22 …); the receipt's totals are their sums
        Schema::create('ri_package_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ri_id')->constrained('ri')->cascadeOnDelete();
            $table->unsignedSmallInteger('seq');
            $table->decimal('qty', 18, 4);        // in the receipt's unit
            $table->decimal('counted', 14, 2);    // in the item's own unit
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['ri_id', 'seq']);
        });

        Schema::table('purchase_order_items', function (Blueprint $table) {
            // what was requested, in the item's own unit, when the PO orders it in another (32 PCS ordered as 5 KG)
            $table->decimal('requested_base_qty', 14, 2)->nullable()->after('base_unit');
        });

        Schema::table('item_unit_conversions', function (Blueprint $table) {
            // FIXED / VARIABLE set for this item; null = by the kind of units (KG against PCS varies, a pack does not)
            $table->string('mode', 10)->nullable()->after('ratio');
        });

        // a price per a unit whose content varies has no ratio at all
        Schema::table('vendor_prices', function (Blueprint $table) {
            $table->decimal('unit_ratio', 18, 6)->nullable()->default(1)->change();
        });
    }

    public function down(): void
    {
        // vendor_prices.unit_ratio stays nullable: a price without a ratio may exist
        Schema::table('purchase_order_items', fn (Blueprint $table) => $table->dropColumn('requested_base_qty'));
        Schema::table('item_unit_conversions', fn (Blueprint $table) => $table->dropColumn('mode'));
        Schema::dropIfExists('ri_package_counts');
        Schema::table('ri', function (Blueprint $table) {
            $table->dropUnique(['client_key']);
            $table->dropColumn(['stock_qty', 'conversion_mode', 'conversion_note', 'client_key']);
        });
    }
};
