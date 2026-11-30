<?php

use App\Support\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock Adjustment as a document of its own (until now only a Stock Opname could adjust stock):
 * DRAFT → SUBMITTED → APPROVED → POSTED, or REJECTED / CANCELLED (App\Services\StockAdjustmentService).
 *
 * Only adds. The stock itself stays where it is (inventory + stock_movements, written by StockLedgerService), and what
 * a posting did is still one stock_adjustments row per line, as the opname writes: stock_adjustment_line_id (unique)
 * says which line made it, so a line can never be posted twice.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['adjustment.view', 'adjustment.create', 'adjustment.approve', 'adjustment.post'];

    public function up(): void
    {
        Schema::create('stock_adjustment_docs', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->date('adjustment_date');
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('reason', 30);                       // StockAdjustmentDoc::REASONS
            $table->text('notes')->nullable();
            $table->string('status', 12)->default('DRAFT')->index();
            $table->foreignId('reversal_of_id')->nullable()->constrained('stock_adjustment_docs')->restrictOnDelete();
            $table->foreignId('stock_opname_id')->nullable()->constrained()->nullOnDelete(); // the opname it corrects
            foreach (['created', 'submitted', 'approved', 'rejected', 'posted', 'cancelled', 'accurate_recorded'] as $step) {
                $table->foreignId("{$step}_by")->nullable()->constrained('users')->nullOnDelete();
                if ($step !== 'created') {
                    $table->timestamp("{$step}_at")->nullable();
                }
            }
            $table->string('approval_note', 500)->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->uuid('posting_batch')->nullable()->unique(); // one posting, ever
            $table->timestamps();
            $table->index(['adjustment_date', 'id']);
        });

        Schema::create('stock_adjustment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_doc_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('system_qty', 14, 2);               // the stock when the line was saved
            $table->decimal('actual_qty', 14, 2);               // what was found
            $table->decimal('difference', 14, 2);               // actual − system
            $table->string('note', 255)->nullable();
            // what the posting did
            $table->decimal('stock_before', 14, 2)->nullable();
            $table->decimal('stock_after', 14, 2)->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->timestamps();
            $table->unique(['stock_adjustment_doc_id', 'item_id'], 'stock_adj_lines_doc_item_unique');
        });

        // append-only: who did what, when, from → to
        Schema::create('stock_adjustment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_doc_id')->constrained()->restrictOnDelete();
            $table->string('event', 30);
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12)->nullable();
            $table->string('note', 500)->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at');
            $table->index(['stock_adjustment_doc_id', 'id'], 'stock_adj_events_doc_index');
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->foreignId('stock_adjustment_line_id')->nullable()->after('stock_opname_item_id')->constrained()->restrictOnDelete();
            $table->unique('stock_adjustment_line_id');
        });

        $this->grant();
    }

    /** the new permissions, to the roles that hold them in Rbac::MATRIX (a role's other permissions stay as they are) */
    private function grant(): void
    {
        DB::transaction(function () {
            $names = Rbac::PERMISSIONS['stock_adjustment'];
            foreach (self::PERMISSIONS as $slug) {
                DB::table('permissions')->updateOrInsert(['slug' => $slug], ['name' => $names[$slug], 'group' => 'stock_adjustment', 'updated_at' => now(), 'created_at' => now()]);
            }
            $ids = DB::table('permissions')->whereIn('slug', self::PERMISSIONS)->pluck('id', 'slug');
            foreach (array_keys(Rbac::ROLES) as $role) {
                $roleId = DB::table('roles')->where('slug', $role)->value('id');
                foreach (array_intersect(self::PERMISSIONS, Rbac::permissionsForRole($role)) as $slug) {
                    if ($roleId && ! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $ids[$slug]])->exists()) {
                        DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $ids[$slug]]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', self::PERMISSIONS)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        Schema::table('stock_adjustments', function (Blueprint $table) {
            // MySQL keeps the unique index for the foreign key: the key goes first
            $table->dropForeign(['stock_adjustment_line_id']);
            $table->dropUnique(['stock_adjustment_line_id']);
            $table->dropColumn('stock_adjustment_line_id');
        });
        Schema::dropIfExists('stock_adjustment_events');
        Schema::dropIfExists('stock_adjustment_lines');
        Schema::dropIfExists('stock_adjustment_docs');
    }
};
