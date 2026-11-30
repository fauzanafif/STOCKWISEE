<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An order without a Purchase Request (non-PR) keeps who asked for it and their division, like a Purchase Request. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('requester_name', 150)->nullable()->after('notes');
            $table->string('divisi', 100)->nullable()->after('requester_name');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn(['requester_name', 'divisi']));
    }
};
