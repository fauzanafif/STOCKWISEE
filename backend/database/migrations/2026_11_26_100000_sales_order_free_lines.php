<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Sales Order line may be typed freely (admin sales does not know the warehouse's item names): no item yet, matched
 * by admin gudang when verifying its Item Request (item_request_line_id). Additive: existing lines keep their item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable()->change();
            $table->unsignedBigInteger('item_request_line_id')->nullable()->after('item_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->dropIndex(['item_request_line_id']);
            $table->dropColumn('item_request_line_id');
        });
    }
};
