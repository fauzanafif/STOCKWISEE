<?php

use App\Support\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales as in Odoo: Sales Quotation (approved by the Direktur, sent to the customer with a Quotation Link) → the
 * customer's PO, checked against the approved version → one Sales Order → warehouse (Item Request → Delivery Order,
 * partial deliveries / backorders). Each approved version of a quotation is kept: a revision is a new row.
 * Sales Information (SI): reference data per customer / item, not a stage between SQ and SO.
 *
 * Additive only: existing Sales Orders keep working as legacy orders (no quotation).
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = ['sq.view', 'sq.create', 'sq.approve', 'si.view', 'si.manage'];

    public function up(): void
    {
        Schema::create('sales_quotations', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40); // SQ/XI/26/001, the same for every revision
            $table->unsignedSmallInteger('revision')->default(0);
            $table->unsignedBigInteger('root_id')->nullable()->index(); // revision 0: link, files and the one Sales Order belong to it
            $table->foreignId('previous_id')->nullable()->constrained('sales_quotations')->nullOnDelete();
            $table->string('revision_reason', 500)->nullable();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('customer_name', 200);
            $table->date('quotation_date');
            $table->date('valid_until');
            $table->string('delivery_address', 255)->nullable();
            $table->string('delivery_method', 12)->nullable();
            $table->string('delivery_note', 150)->nullable();
            $table->string('delivery_terms', 255)->nullable();
            $table->string('payment_terms', 100)->nullable();
            $table->decimal('ppn_rate', 5, 2)->default(0);
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('ppn_amount', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->text('notes')->nullable();
            // DRAFT / WAITING / REVISION / APPROVED / REJECTED / CONFIRMED / SUPERSEDED / CANCELLED (expired is read from valid_until)
            $table->string('status', 12)->default('DRAFT')->index();
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            // the Direktur's last decision on this version
            $table->string('decision', 10)->nullable(); // APPROVED / REJECTED / REVISION
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approved_hash', 64)->nullable(); // the commercial content the Direktur approved
            // the customer's answer (Quotation Link or recorded by Sales)
            $table->string('link_token', 64)->nullable()->unique();
            $table->timestamp('link_created_at')->nullable();
            $table->timestamp('link_viewed_at')->nullable();
            $table->string('customer_response', 10)->nullable(); // ACCEPTED / CHANGES / DECLINED
            $table->string('customer_response_name', 150)->nullable();
            $table->string('customer_response_note', 1000)->nullable();
            $table->timestamp('customer_responded_at')->nullable();
            // the customer's PO, checked against this version
            $table->string('po_number', 60)->nullable();
            $table->date('po_date')->nullable();
            $table->string('po_status', 10)->nullable(); // VERIFIED / MISMATCH
            $table->text('po_mismatch')->nullable(); // json list of differences
            $table->timestamp('po_checked_at')->nullable();
            $table->foreignId('po_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sales_order_id')->nullable()->index();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['number', 'revision'], 'sq_number_revision_unique');
        });

        Schema::create('sales_quotation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_quotation_id')->constrained('sales_quotations')->cascadeOnDelete();
            $table->string('line_type', 6)->default('ITEM'); // ITEM (Product Master) / TEXT (service or description: no stock)
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->string('item_code', 60)->nullable();
            $table->string('description', 400)->nullable();
            $table->decimal('qty', 18, 6);
            $table->string('unit', 20)->nullable();
            $table->decimal('unit_ratio', 18, 6)->default(1);
            $table->decimal('base_qty', 14, 2)->default(0);
            $table->string('base_unit', 20)->nullable();
            $table->decimal('price', 18, 2)->default(0);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('line_total', 18, 2)->default(0);
            // what the customer's PO says for this line (null = not checked yet)
            $table->decimal('po_qty', 18, 6)->nullable();
            $table->decimal('po_price', 18, 2)->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('sales_quotation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_quotation_id')->constrained('sales_quotations')->cascadeOnDelete();
            $table->string('action', 30);
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 150)->nullable(); // the customer, through the Quotation Link
            $table->timestamp('created_at')->nullable();
            $table->index(['sales_quotation_id', 'id'], 'sq_events_quotation_idx');
        });

        Schema::create('sales_quotation_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_quotation_root_id')->index(); // shared by all revisions
            $table->string('kind', 10)->default('OTHER'); // PO (the customer's PO) / OTHER
            $table->string('path', 255);
            $table->string('original_name', 255);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploaded_by_name', 150)->nullable(); // the customer, through the Quotation Link
            $table->timestamps();
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_quotation_id')->nullable()->index(); // the version it was made from: never changes
            $table->unsignedBigInteger('quotation_version_id')->nullable(); // the version in force (a later revision applied)
            $table->boolean('review_required')->default(false);
            $table->string('review_note', 255)->nullable();
        });

        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->boolean('non_stock')->default(false); // a text line of the quotation: never asked from the warehouse
            $table->unsignedBigInteger('sales_quotation_line_id')->nullable();
        });

        Schema::create('sales_informations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 8)->default('PRICE'); // PRICE / SPEC / TERMS / NOTE
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete(); // null: every customer
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('title', 150);
            $table->text('content')->nullable();
            $table->decimal('price', 18, 2)->nullable();
            $table->string('unit', 20)->nullable();
            $table->string('payment_terms', 100)->nullable();
            $table->string('delivery_terms', 255)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'item_id'], 'si_customer_item_idx');
        });

        Schema::create('sales_information_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_information_id')->constrained('sales_informations')->cascadeOnDelete();
            $table->string('action', 20);
            $table->text('changes')->nullable(); // json: field => [before, after]
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        $this->grant();
    }

    /** The new permissions, given to the roles the matrix gives them to (nothing else is touched). */
    private function grant(): void
    {
        DB::transaction(function () {
            $now = now();
            foreach (Rbac::PERMISSIONS as $group => $slugs) {
                foreach (array_intersect_key($slugs, array_flip(self::NEW_PERMISSIONS)) as $slug => $name) {
                    DB::table('permissions')->updateOrInsert(['slug' => $slug], ['name' => $name, 'group' => $group, 'updated_at' => $now]);
                }
            }
            DB::table('permissions')->whereNull('created_at')->update(['created_at' => $now]);
            foreach (array_keys(Rbac::ROLES) as $role) {
                $roleId = DB::table('roles')->where('slug', $role)->value('id');
                if (! $roleId) {
                    continue;
                }
                $want = $role === 'super_admin' ? self::NEW_PERMISSIONS : array_intersect(self::NEW_PERMISSIONS, Rbac::permissionsForRole($role));
                foreach (DB::table('permissions')->whereIn('slug', $want)->pluck('id') as $permissionId) {
                    if (! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $permissionId])->exists()) {
                        DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_information_events');
        Schema::dropIfExists('sales_informations');
        Schema::table('sales_order_lines', fn (Blueprint $table) => $table->dropColumn(['non_stock', 'sales_quotation_line_id']));
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropIndex(['sales_quotation_id']);
            $table->dropColumn(['sales_quotation_id', 'quotation_version_id', 'review_required', 'review_note']);
        });
        Schema::dropIfExists('sales_quotation_attachments');
        Schema::dropIfExists('sales_quotation_events');
        Schema::dropIfExists('sales_quotation_lines');
        Schema::dropIfExists('sales_quotations');
        $ids = DB::table('permissions')->whereIn('slug', self::NEW_PERMISSIONS)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
