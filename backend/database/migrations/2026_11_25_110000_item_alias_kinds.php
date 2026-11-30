<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The names an item goes by: technical, the vendor's, the warehouse admin's. The same name may belong to several
 * items (and kinds), so it is unique per item and kind only (the table was empty when this was written).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_aliases', function (Blueprint $table) {
            $table->dropUnique(['alias_normalized']);
            $table->string('kind', 10)->default('GUDANG')->after('item_id'); // TEKNIS / VENDOR / GUDANG
            $table->foreignId('vendor_id')->nullable()->after('kind')->constrained('vendors')->nullOnDelete(); // VENDOR: whose name it is
            $table->index(['item_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::table('item_aliases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_id');
            // the foreign key of item_id needs an index of its own before this one goes
            $table->index('item_id');
            $table->dropIndex(['item_id', 'kind']);
            $table->dropColumn('kind');
        });
        // the unique name comes back only when no name is used twice
        if (! \Illuminate\Support\Facades\DB::table('item_aliases')->groupBy('alias_normalized')->havingRaw('COUNT(*) > 1')->exists()) {
            Schema::table('item_aliases', fn (Blueprint $table) => $table->unique(['alias_normalized']));
        }
    }
};
