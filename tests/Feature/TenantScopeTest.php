<?php

namespace Tests\Feature;

use App\Jobs\RunExportSubscriptionJob;
use App\Models\Client;
use App\Models\ExportSubscription;
use App\Models\Project;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use App\Support\TenantNotResolvedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TenantScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Tenant::create([
            'id' => 2,
            'name' => 'Tenant doi',
            'slug' => 'tenant-doi',
            'billing_plan' => 'pro',
            'status' => 'active',
            'module_flags' => [],
        ]);
    }

    public function test_queries_only_see_the_signed_in_users_tenant(): void
    {
        $this->projectForTenant(1, 'Proiect client 1');
        $this->projectForTenant(2, 'Proiect client 2');

        // No user, no runAs: the scope adds nothing (console code filters itself).
        $this->assertSame(2, Project::count());

        $this->actingAs($this->userForTenant(2));

        // A query with no explicit tenant filter now sees only tenant 2.
        $this->assertSame(['Proiect client 2'], Project::pluck('name')->all());

        // Platform code can still read across tenants on purpose.
        $this->assertSame(2, Project::withoutGlobalScope(TenantScope::class)->count());
    }

    public function test_tenant_id_is_filled_in_on_create(): void
    {
        $this->actingAs($this->userForTenant(2));

        $client = Client::create([
            'name' => 'Client fara tenant explicit',
            'type' => 'company',
            'active' => true,
        ]);

        $this->assertSame(2, (int) $client->tenant_id);
    }

    public function test_run_as_sets_and_restores_the_tenant(): void
    {
        $this->projectForTenant(1, 'Proiect client 1');
        $this->projectForTenant(2, 'Proiect client 2');

        $names = TenantContext::runAs(2, fn () => Project::pluck('name')->all());

        $this->assertSame(['Proiect client 2'], $names);
        $this->assertNull(TenantContext::resolvedId());
        $this->assertSame(2, Project::count());
    }

    public function test_run_as_restores_the_tenant_when_the_callback_fails(): void
    {
        try {
            TenantContext::runAs(2, function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull(TenantContext::resolvedId());
    }

    public function test_run_as_rejects_an_invalid_tenant(): void
    {
        $this->expectException(TenantNotResolvedException::class);

        TenantContext::runAs(0, fn () => null);
    }

    public function test_scheduled_export_only_contains_the_subscription_tenants_data(): void
    {
        Storage::fake('local');
        Mail::fake();

        $this->projectForTenant(1, 'Proiect client 1');
        $this->projectForTenant(2, 'Proiect client 2');
        $owner = $this->userForTenant(2);

        $subscription = ExportSubscription::create([
            'tenant_id' => 2,
            'created_by' => $owner->id,
            'name' => 'Raport client 2',
            'export_type' => 'projects',
            'format' => 'csv',
            'frequency' => 'daily',
            'schedule_time' => '08:00',
            'filters' => [],
            'recipients' => ['client2@example.com'],
            'active' => true,
            'next_run_at' => now(),
        ]);

        Auth::logout();
        (new RunExportSubscriptionJob($subscription->id))->handle();

        $files = Storage::disk('local')->allFiles('exports/scheduled');
        $this->assertCount(1, $files);

        $csv = Storage::disk('local')->get($files[0]);
        $this->assertStringContainsString('Proiect client 2', $csv);
        $this->assertStringNotContainsString('Proiect client 1', $csv);
    }

    private function userForTenant(int $tenantId): User
    {
        return User::factory()->create([
            'tenant_id' => $tenantId,
            'current_tenant_id' => $tenantId,
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);
    }

    private function projectForTenant(int $tenantId, string $name): Project
    {
        $client = Client::create([
            'tenant_id' => $tenantId,
            'name' => "Client {$name}",
            'type' => 'company',
            'active' => true,
        ]);

        $owner = User::factory()->create(['tenant_id' => $tenantId, 'current_tenant_id' => $tenantId]);

        return Project::create([
            'tenant_id' => $tenantId,
            'client_id' => $client->id,
            'created_by' => $owner->id,
            'name' => $name,
            'status' => 'active',
        ]);
    }
}
