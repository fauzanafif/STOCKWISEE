<?php

use App\Support\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manufacturing and Disassembly Orders: approved by the Manager, then the Direktur, before anything starts, and an
 * order may be made without a BoM (its materials are typed in). Additive: orders already confirmed stay as they are.
 */
return new class extends Migration
{
    private const TABLES = ['mrp_productions', 'disassembly_orders'];

    /** group => the new permissions */
    private const PERMISSIONS = [
        'mrp' => ['mrp.approve_manager', 'mrp.approve_director'],
        'disassembly' => ['disassembly.approve_manager', 'disassembly.approve_director'],
    ];

    /** the Manager has to open what they approve */
    private const MANAGER_VIEW = ['mrp.view', 'disassembly.view'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('mrp_bom_id')->nullable()->change();
                $table->string('bom_code', 40)->nullable()->change();
                $table->unsignedInteger('bom_revision')->nullable()->change();
            });
            Schema::table($name, function (Blueprint $table) {
                $table->string('approval_stage', 10)->nullable()->after('status'); // MANAGER / DIREKTUR while WAITING
                foreach (['submitted', 'approved_manager', 'approved_director'] as $step) {
                    $table->timestamp("{$step}_at")->nullable();
                    $table->foreignId("{$step}_by")->nullable()->constrained('users')->nullOnDelete();
                }
                $table->string('return_note', 500)->nullable();
            });
        }
        $this->grant();
    }

    private function grant(): void
    {
        DB::transaction(function () {
            foreach (self::PERMISSIONS as $group => $slugs) {
                foreach ($slugs as $slug) {
                    DB::table('permissions')->updateOrInsert(['slug' => $slug], ['name' => Rbac::PERMISSIONS[$group][$slug], 'group' => $group, 'updated_at' => now(), 'created_at' => now()]);
                }
            }
            $new = array_merge(...array_values(self::PERMISSIONS));
            $ids = DB::table('permissions')->whereIn('slug', [...$new, ...self::MANAGER_VIEW])->pluck('id', 'slug');
            foreach (array_keys(Rbac::ROLES) as $role) {
                $roleId = DB::table('roles')->where('slug', $role)->value('id');
                if (! $roleId) {
                    continue;
                }
                $grant = array_intersect($new, Rbac::permissionsForRole($role));
                foreach ($role === 'manager' ? [...$grant, ...self::MANAGER_VIEW] : $grant as $slug) {
                    if (isset($ids[$slug]) && ! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $ids[$slug]])->exists()) {
                        DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $ids[$slug]]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_merge(...array_values(self::PERMISSIONS)))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        foreach (self::TABLES as $name) {
            // an order waiting goes back to draft; the BoM columns stay nullable (an order without one may exist)
            DB::table($name)->where('status', 'WAITING')->update(['status' => 'DRAFT']);
            Schema::table($name, function (Blueprint $table) {
                foreach (['submitted', 'approved_manager', 'approved_director'] as $step) {
                    $table->dropConstrainedForeignId("{$step}_by");
                    $table->dropColumn("{$step}_at");
                }
                $table->dropColumn(['approval_stage', 'return_note']);
            });
        }
    }
};
