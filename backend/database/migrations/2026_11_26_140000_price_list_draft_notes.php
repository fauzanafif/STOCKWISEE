<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A note on one crossing of a Draft Purchase Information (item × vendor), with or without a price. New table, additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_list_draft_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_draft_id')->constrained('price_list_drafts')->cascadeOnDelete();
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('vendor_id');
            $table->string('note', 500);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['price_list_draft_id', 'item_id', 'vendor_id'], 'pl_draft_notes_cell');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_list_draft_notes');
    }
};
