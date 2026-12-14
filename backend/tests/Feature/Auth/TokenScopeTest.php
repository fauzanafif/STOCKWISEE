<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Uses REAL tokens (POST /api/login, and a manually created token) instead of
 * Sanctum::actingAs(), because actingAs() without abilities hides the actual
 * risk: a token created without explicit abilities gets ['*'].
 */
class TokenScopeTest extends TestCase
{
    use RefreshDatabase;

    protected $seeder = RbacSeeder::class;

    private function loginToken(string $role = 'karyawan'): string
    {
        $user = User::factory()->create(['username' => 'u_'.$role, 'is_active' => true]);
        $user->roles()->attach(Role::where('slug', $role)->firstOrFail());

        return $this->postJson('/api/login', ['username' => 'u_'.$role, 'password' => 'password'])
            ->assertOk()->json('token');
    }

    public function test_the_removed_sync_agent_endpoints_are_gone_for_every_token(): void
    {
        // the Accurate Sync Agent (server 192.168.2.41) was removed: nothing answers there any more
        $user = User::factory()->create();
        $agent = $user->createToken('sync-agent', ['agent:sync'])->plainTextToken;
        $this->withToken($agent)->postJson('/api/agent/sync/sessions')->assertNotFound();
        $this->withToken($this->loginToken('karyawan'))->postJson('/api/sync/accurate')->assertNotFound();
        // and the sync history page went too (2026-12-14)
        $this->withToken($this->loginToken('super_admin'))->getJson('/api/sync/history')->assertNotFound();
    }

    public function test_human_login_token_still_works_for_the_app(): void
    {
        $token = $this->loginToken('admin_gudang');

        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->withToken($token)->getJson('/api/items')->assertOk();
    }

    public function test_human_login_token_expires(): void
    {
        $token = $this->loginToken('karyawan');
        $expiresAt = PersonalAccessToken::findToken($token)->expires_at;

        $this->assertNotNull($expiresAt);
        $this->travelTo($expiresAt->copy()->addMinute());
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }
}
