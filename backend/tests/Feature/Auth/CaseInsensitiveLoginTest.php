<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Upper / lower case never mattered for a username on MySQL (unicode_ci); it still does not on PostgreSQL. */
class CaseInsensitiveLoginTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    public function test_a_username_or_email_logs_in_in_any_case_and_stays_unique_in_any_case(): void
    {
        User::factory()->create(['username' => 'fauzan', 'email' => 'fauzan@example.test', 'password' => Hash::make('secret123'), 'is_active' => true]);
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.20.50']);
        $this->postJson('/api/login', ['username' => 'Fauzan', 'password' => 'secret123'])->assertOk();
        $this->postJson('/api/login', ['username' => 'FAUZAN@EXAMPLE.TEST', 'password' => 'secret123'])->assertOk();
        $this->postJson('/api/login', ['username' => 'Fauzan', 'password' => 'salah'])->assertStatus(422);

        $this->actingAsRole('super_admin');
        $new = ['name' => 'Fauzan Dua', 'password' => 'Rahasia123', 'password_confirmation' => 'Rahasia123', 'roles' => ['karyawan']];
        $this->postJson('/api/users', $new + ['username' => 'FAUZAN', 'email' => 'lain@example.test'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/users', $new + ['username' => 'fauzan2', 'email' => 'Fauzan@Example.Test'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/users', $new + ['username' => 'fauzan2', 'email' => 'lain@example.test'])->assertCreated();
    }
}
