<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Draft Purchase Information item may be priced in the unit the vendors sell it in (2026-11-23): an item
 * stocked in PCS but sold per KG is priced per KG. Null = the item's own unit, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_list_draft_items', function (Blueprint $table) {
            $table->foreignId('unit_id')->nullable()->after('item_id')->constrained('units')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('price_list_draft_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
        });
    }
};
