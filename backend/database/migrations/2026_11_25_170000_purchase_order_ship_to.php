<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A PO keeps the supplier's address and where the goods are sent to, as they were when it was made. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('supplier_address', 255)->nullable()->after('vendor_id');
            $table->string('ship_to_name', 150)->nullable()->after('supplier_address');
            $table->string('ship_to_address', 255)->nullable()->after('ship_to_name');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn(['supplier_address', 'ship_to_name', 'ship_to_address']));
    }
};
