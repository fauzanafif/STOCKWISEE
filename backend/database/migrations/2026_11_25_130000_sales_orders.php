<?php

use App\Support\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales Order: a customer's order, approved by the Manager then the Direktur; its goods leave through Item Request →
 * Delivery Order (warehouse_gate_links, owner SO). A new role, Sales, makes them. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('address', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('tax_no', 40)->nullable(); // NPWP
        });

        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique(); // SO/26/XI/001
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('customer_name', 200); // as it was when ordered
            $table->string('customer_po', 60)->nullable();
            $table->date('order_date');
            $table->date('delivery_date')->nullable();
            $table->string('delivery_address', 255)->nullable();
            $table->string('payment_terms', 100)->nullable();
            $table->decimal('ppn_rate', 5, 2)->default(0); // 0 / 11 / 12
            $table->text('notes')->nullable();
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('ppn_amount', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->string('status', 12)->default('DRAFT')->index(); // DRAFT / WAITING / CONFIRMED / DONE / CANCELLED
            $table->string('approval_stage', 10)->nullable();
            $table->string('return_note', 500)->nullable();
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            foreach (['submitted', 'approved_manager', 'approved_director', 'confirmed', 'done', 'cancelled'] as $step) {
                $table->timestamp("{$step}_at")->nullable();
                $table->foreignId("{$step}_by")->nullable()->constrained('users')->nullOnDelete();
            }
            $table->string('close_reason', 255)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('sales_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
            $table->string('item_code', 60)->nullable();
            $table->string('description', 400)->nullable();
            $table->decimal('qty', 18, 6); // as ordered, in `unit`
            $table->string('unit', 20)->nullable();
            $table->decimal('unit_ratio', 18, 6)->default(1); // frozen
            $table->decimal('base_qty', 14, 2); // what the warehouse hands over
            $table->string('base_unit', 20)->nullable();
            $table->decimal('price', 18, 2)->default(0); // per `unit`
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('line_total', 18, 2)->default(0);
            $table->string('note', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['sales_order_id', 'item_id'], 'so_lines_item_unique');
        });

        Schema::create('sales_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('action', 30);
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['sales_order_id', 'id'], 'so_events_order_idx');
        });

        $this->grant();
    }

    private function grant(): void
    {
        DB::transaction(function () {
            $now = now();
            foreach (Rbac::PERMISSIONS['sales'] as $slug => $name) {
                DB::table('permissions')->updateOrInsert(['slug' => $slug], ['name' => $name, 'group' => 'sales', 'updated_at' => $now]);
            }
            DB::table('permissions')->whereNull('created_at')->update(['created_at' => $now]);
            [$name, $description] = Rbac::ROLES['sales'];
            DB::table('roles')->updateOrInsert(['slug' => 'sales'], ['name' => $name, 'description' => $description, 'is_system' => true, 'updated_at' => $now]);
            DB::table('roles')->whereNull('created_at')->update(['created_at' => $now]);
            $new = array_keys(Rbac::PERMISSIONS['sales']);
            foreach (array_keys(Rbac::ROLES) as $role) {
                $roleId = DB::table('roles')->where('slug', $role)->value('id');
                // the new role gets all of its matrix; the others only the new permissions
                $want = $role === 'sales' ? Rbac::permissionsForRole('sales') : array_intersect($new, Rbac::permissionsForRole($role));
                foreach (DB::table('permissions')->whereIn('slug', $want)->pluck('id') as $permissionId) {
                    if ($roleId && ! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $permissionId])->exists()) {
                        DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_events');
        Schema::dropIfExists('sales_order_lines');
        Schema::dropIfExists('sales_orders');
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['address', 'phone', 'email', 'tax_no']));
        $ids = DB::table('permissions')->where('group', 'sales')->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        $roleId = DB::table('roles')->where('slug', 'sales')->value('id');
        if ($roleId && ! DB::table('role_user')->where('role_id', $roleId)->exists()) {
            DB::table('permission_role')->where('role_id', $roleId)->delete();
            DB::table('roles')->where('id', $roleId)->delete();
        }
    }
};
