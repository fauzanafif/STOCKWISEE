<?php

namespace Tests\Feature\Accurate;

use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Accurate sync agent was removed (2026-11-28): its history stays readable, nothing can start a sync. */
class SyncHistoryArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    public function test_past_syncs_stay_readable_and_none_can_be_started(): void
    {
        $id = DB::table('sync_batches')->insertGetId(['sync_code' => 'SYNC-20261101-001', 'source' => 'accurate', 'started_at' => '2026-11-01 12:10:00',
            'finished_at' => '2026-11-01 12:30:00', 'status' => 'SUCCESS', 'total_records' => 30, 'inserted_records' => 2, 'updated_records' => 3,
            'skipped_records' => 25, 'error_records' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAsRole('super_admin');

        $this->getJson('/api/sync/status')->assertOk()->assertJsonPath('data.sync_code', 'SYNC-20261101-001');
        $this->getJson('/api/sync/history')->assertOk()->assertJsonPath('data.0.inserted_records', 2);
        $this->getJson("/api/sync/history/{$id}")->assertOk();
        $this->postJson('/api/sync/accurate')->assertNotFound();
        $this->postJson('/api/agent-runs', ['mode' => 'full'])->assertNotFound();
        $this->getJson('/api/accurate/sessions')->assertNotFound();
    }
}
