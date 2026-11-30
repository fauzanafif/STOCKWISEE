<?php

namespace Tests\Feature\Purchasing;

use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Bukti Keluar Barang is not activated yet (user decision 2026-09-29). */
class PurchasingFeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    public function test_the_old_goods_issue_module_is_gone(): void
    {
        // goods leave through Item Request → Delivery Order (NPBG); the separate Goods Issue module was removed
        $this->actingAsRole('super_admin');
        $this->getJson('/api/goods-issues')->assertNotFound();
        $this->postJson('/api/goods-issues', [])->assertNotFound();
    }

    public function test_accurate_purchasing_mirrors_stay_available(): void
    {
        $this->actingAsRole('super_admin');

        // PPB / PO / RI mirror data from Accurate has no feature flag.
        $this->getJson('/api/ppb')->assertOk();
        $this->getJson('/api/ri')->assertOk();
    }
}
