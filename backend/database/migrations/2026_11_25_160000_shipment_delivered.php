<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A shipment of a Sales Order: when and by whom at the customer it was received (its photo is a tracking photo). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_request_fulfillments', function (Blueprint $table) {
            $table->date('delivered_on')->nullable()->after('note');
            $table->string('delivered_to', 150)->nullable()->after('delivered_on');
            $table->string('delivered_note', 255)->nullable()->after('delivered_to');
            $table->foreignId('delivered_by')->nullable()->after('delivered_note')->constrained('users')->nullOnDelete();
            $table->timestamp('delivered_recorded_at')->nullable()->after('delivered_by');
        });
    }

    public function down(): void
    {
        Schema::table('item_request_fulfillments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivered_by');
            $table->dropColumn(['delivered_on', 'delivered_to', 'delivered_note', 'delivered_recorded_at']);
        });
    }
};
