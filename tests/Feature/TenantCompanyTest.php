<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantCompany;
use App\Models\User;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_adds_a_company_and_the_cui_is_stored_as_digits(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)->post(route('account.companies.store'), ['name' => 'Firma Mea SRL', 'cui' => 'RO38486600'])
            ->assertRedirect();

        $this->assertDatabaseHas('tenant_companies', ['tenant_id' => 1, 'name' => 'Firma Mea SRL', 'cui' => '38486600']);

        $this->actingAs($admin)->get(route('account.companies.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Account/Companies')->where('companies.0.cui', '38486600'));
    }

    public function test_same_cui_twice_and_invalid_cui_are_rejected(): void
    {
        $admin = $this->createAdmin();
        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma Mea SRL', 'cui' => '38486600']);

        $this->actingAs($admin)->post(route('account.companies.store'), ['name' => 'Alta', 'cui' => 'RO 38486600'])
            ->assertSessionHasErrors('cui');
        $this->actingAs($admin)->post(route('account.companies.store'), ['name' => 'Alta', 'cui' => 'J40/123/2020'])
            ->assertSessionHasErrors('cui');

        $this->assertSame(1, TenantCompany::query()->count());
    }

    public function test_only_admins_manage_companies_and_only_their_own(): void
    {
        $this->createAdmin();
        $member = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);
        $this->actingAs($member)->get(route('account.companies.index'))->assertForbidden();

        Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt client', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $foreign = TenantCompany::create(['tenant_id' => 2, 'name' => 'Firma straina', 'cui' => '11111111']);

        $admin = User::query()->where('tenant_id', 1)->orderBy('id')->first();
        $this->actingAs($admin)->delete(route('account.companies.destroy', $foreign))->assertNotFound();
        $this->assertDatabaseHas('tenant_companies', ['id' => $foreign->id]);
    }

    private function createAdmin(): User
    {
        $user = User::factory()->create([
            'tenant_id' => 1,
            'current_tenant_id' => 1,
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);
        $this->seed(IamSeeder::class);

        return $user->fresh();
    }
}
