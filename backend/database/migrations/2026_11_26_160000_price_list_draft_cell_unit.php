<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each vendor may sell an item in its own unit (KG at one, PCS at another): the unit of one crossing of the matrix.
 * Null = the item's purchase unit in the draft (as before). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_list_draft_cells', function (Blueprint $table) {
            $table->foreignId('unit_id')->nullable()->after('price')->constrained('units')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('price_list_draft_cells', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
        });
    }
};
