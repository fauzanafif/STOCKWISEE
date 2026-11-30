<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leftover material of production ("sisa material") that goes back to the warehouse with a Receipt, like the output:
 *   mrp_bom_leftovers          the recipe: what is left over for output_qty of the product (Base UOM of the item)
 *   mrp_production_leftovers   copied into an MO from its BoM (× the planned quantity), then changed, added or taken
 *                              out on the MO as it really is (qty_per_unit 0 = added on the MO)
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mrp_bom_leftovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mrp_bom_id')->constrained('mrp_boms')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->decimal('qty', 18, 6);
            $table->string('base_unit', 20)->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['mrp_bom_id', 'item_id']);
        });
        Schema::create('mrp_production_leftovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mrp_production_id')->constrained('mrp_productions')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->string('product_code', 60)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('base_unit', 20)->nullable();
            $table->decimal('qty_per_unit', 18, 6)->default(0); // from the BoM, per 1 product; 0 = added on the MO
            $table->decimal('planned_qty', 18, 6)->default(0);  // what the BoM gives for the planned quantity
            $table->decimal('qty', 18, 6);                       // what comes back: the plan, as changed on the MO
            $table->string('note', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['mrp_production_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mrp_production_leftovers');
        Schema::dropIfExists('mrp_bom_leftovers');
    }
};
