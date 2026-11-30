<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a Sales Order's goods reach the customer, set when it is made: delivered by us, picked up by the customer, or
 * sent as a parcel (courier). The warehouse goes by it at the handover. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->string('delivery_method', 20)->nullable()->after('delivery_address'); // DELIVERY | PICKUP | COURIER
            $table->string('delivery_note', 150)->nullable()->after('delivery_method');   // e.g. the courier, who picks it up
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn(['delivery_method', 'delivery_note']));
    }
};
