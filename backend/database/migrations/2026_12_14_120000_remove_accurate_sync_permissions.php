<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Accurate sync is gone (agent 2026-11-28, sync history page 2026-12-14): its permissions are removed so they
 * no longer show on Roles & Permissions. Only permission rows go (their role links cascade); the archived data —
 * accurate_* tables, sync_batches, sync_logs — is not touched.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'sync.accurate.view' => ['Lihat status & riwayat sync Accurate', 'accurate_sync'],
        'sync.accurate.trigger' => ['Jalankan sync Accurate', 'accurate_sync'],
        'accurate.session.view' => ['Lihat PC yang sedang terhubung ke Accurate', 'accurate_session'],
        'accurate.session.terminate' => ['Putuskan koneksi PC ke Accurate secara manual', 'accurate_session'],
    ];

    public function up(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    /** Brings the rows back (super_admin only — other roles' old grants are not restored). */
    public function down(): void
    {
        $now = now();
        $superAdmin = DB::table('roles')->where('slug', 'super_admin')->value('id');
        foreach (self::PERMISSIONS as $slug => [$name, $group]) {
            $id = DB::table('permissions')->where('slug', $slug)->value('id')
                ?? DB::table('permissions')->insertGetId(['slug' => $slug, 'name' => $name, 'group' => $group, 'created_at' => $now, 'updated_at' => $now]);
            if ($superAdmin && ! DB::table('permission_role')->where(['permission_id' => $id, 'role_id' => $superAdmin])->exists()) {
                DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $superAdmin]);
            }
        }
    }
};
