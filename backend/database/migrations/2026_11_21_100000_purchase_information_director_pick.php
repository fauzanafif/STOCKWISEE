<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase Information is decided by the Direktur (2026-11-21): a Draft PI goes to the Direktur (status WAITING),
 * who picks one vendor per item and approves it; then its prices go to the Master and the picked one is the item's
 * preferred price. The Price Quotation then needs no approval of its own: the PO is made from the picked price and
 * approved as a PO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_list_drafts', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('status');
            $table->foreignId('submitted_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            $table->string('return_note', 500)->nullable()->after('submitted_by');
        });
        Schema::table('price_list_draft_cells', function (Blueprint $table) {
            // the Direktur's pick of this item in the draft (one per item)
            $table->boolean('chosen')->default(false)->after('price');
        });
        Schema::table('vendor_prices', function (Blueprint $table) {
            // the Direktur's pick for the item (one current price per item): the vendor a PO goes to by default
            $table->boolean('is_preferred')->default(false)->after('status');
            $table->index(['item_id', 'is_preferred']);
        });
    }

    public function down(): void
    {
        Schema::table('vendor_prices', function (Blueprint $table) {
            $table->dropIndex(['item_id', 'is_preferred']);
            $table->dropColumn('is_preferred');
        });
        Schema::table('price_list_draft_cells', function (Blueprint $table) {
            $table->dropColumn('chosen');
        });
        Schema::table('price_list_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropColumn(['submitted_at', 'return_note']);
        });
    }
};
