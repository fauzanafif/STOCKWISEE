<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per crossing of a Purchase Information (item × vendor): how much of the item's stock unit one purchase unit holds,
 * as the vendor says it ("1 KG → 7 PCS"), where the item has no fixed conversion for that unit yet. It goes with the
 * approved price; the PO made from it saves it as the item's conversion (the reference of the receipt), marked in
 * Master UOM as coming from the Purchase Information (its PI and PO numbers). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_list_draft_cells', function (Blueprint $table) {
            $table->decimal('ratio', 18, 6)->nullable()->after('unit_id');
        });
        Schema::table('item_unit_conversions', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('mode');      // null = set in Master UOM; PI = from a Purchase Information, by its PO
            $table->string('source_ref', 120)->nullable()->after('source'); // e.g. "PI/26/XI/005 · PO/26/XI/012"
        });
    }

    public function down(): void
    {
        Schema::table('item_unit_conversions', fn (Blueprint $table) => $table->dropColumn(['source', 'source_ref']));
        Schema::table('price_list_draft_cells', fn (Blueprint $table) => $table->dropColumn('ratio'));
    }
};
