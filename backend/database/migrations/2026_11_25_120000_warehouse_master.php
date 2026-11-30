<?php

use App\Support\Rbac\Rbac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master Warehouse: every warehouse has its own levels (Zone / Rack / Row / Bin … as many as it needs, named by the
 * user) and its locations are made from them. Additive: the racks that exist keep their code.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['master.warehouse.manage', 'master.location.manage'];

    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->json('location_levels')->nullable()->after('name'); // ["Rak", "Baris", "Kolom"]
            $table->string('location_separator', 3)->default('.')->after('location_levels');
            $table->string('address', 255)->nullable();
            $table->string('notes', 500)->nullable();
        });
        Schema::table('warehouse_locations', function (Blueprint $table) {
            $table->json('parts')->nullable()->after('code'); // the value of each level, as it was made
            $table->decimal('capacity', 14, 2)->nullable()->after('description');
            $table->string('capacity_unit', 20)->nullable()->after('capacity');
        });
        DB::transaction(function () {
            foreach (self::PERMISSIONS as $slug) {
                DB::table('permissions')->updateOrInsert(['slug' => $slug], ['name' => Rbac::PERMISSIONS['master_data'][$slug], 'group' => 'master_data', 'updated_at' => now()]);
            }
            DB::table('permissions')->whereNull('created_at')->update(['created_at' => now()]);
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
        Schema::table('warehouse_locations', fn (Blueprint $table) => $table->dropColumn(['parts', 'capacity', 'capacity_unit']));
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn(['location_levels', 'location_separator', 'address', 'notes']));
    }
};
