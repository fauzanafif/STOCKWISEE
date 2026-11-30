<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many of the product one BoM makes (its components are for that many). Additive: every BoM there is makes 1. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mrp_boms', function (Blueprint $table) {
            $table->decimal('output_qty', 14, 2)->default(1)->after('base_unit');
        });
    }

    public function down(): void
    {
        Schema::table('mrp_boms', fn (Blueprint $table) => $table->dropColumn('output_qty'));
    }
};
