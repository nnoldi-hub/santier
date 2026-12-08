<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Support\ChangeHistory;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ChangeHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_changes_to_financial_records_are_recorded_with_tenant_and_user(): void
    {
        $admin = $this->createTenantAdmin();
        $this->actingAs($admin);

        $invoice = $this->materialInvoice($admin);
        $invoice->update(['amount_net' => 1500, 'payment_status' => 'paid']);

        $activity = Activity::query()
            ->where('log_name', ChangeHistory::LOG_NAME)
            ->where('subject_type', MaterialInvoice::class)
            ->where('event', 'updated')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(1, (int) $activity->tenant_id);
        $this->assertSame($admin->id, (int) $activity->causer_id);
        $this->assertEquals(1000, $activity->properties['old']['amount_net']);
        $this->assertEquals(1500, $activity->properties['attributes']['amount_net']);
        $this->assertSame('paid', $activity->properties['attributes']['payment_status']);
        $this->assertSame('FM-100', $activity->properties['subject_label']);

        // Fields that did not change are not repeated.
        $this->assertArrayNotHasKey('invoice_no', $activity->properties['attributes']);
    }

    public function test_history_page_shows_only_the_current_tenants_changes(): void
    {
        $admin = $this->createTenantAdmin();
        $this->actingAs($admin);

        $invoice = $this->materialInvoice($admin);
        $invoice->update(['amount_net' => 1500]);

        // A change recorded for another tenant must never be listed.
        Activity::query()->create([
            'log_name' => ChangeHistory::LOG_NAME,
            'tenant_id' => 2,
            'description' => 'updated',
            'event' => 'updated',
            'subject_type' => MaterialInvoice::class,
            'subject_id' => 999,
            'properties' => ['subject_label' => 'Factura alt client', 'attributes' => ['amount_net' => 1], 'old' => ['amount_net' => 2]],
        ]);

        $response = $this->get(route('account.history.index', ['subject' => 'MaterialInvoice', 'event' => 'updated']));

        $response->assertOk();
        $response->assertInertia(function (Assert $page): void {
            $page->component('Account/History')
                ->where('activities.total', 1)
                ->where('activities.data.0.subject_label', 'FM-100')
                ->where('activities.data.0.subject_type', 'Factura materiale')
                ->where('activities.data.0.event_label', 'Modificat')
                ->where('activities.data.0.changes.0.label', 'Suma fara TVA')
                ->where('activities.data.0.changes.0.old', '1000.00')
                ->where('activities.data.0.changes.0.new', '1500.00');
        });
    }

    public function test_history_page_is_limited_to_tenant_admins(): void
    {
        $this->createTenantAdmin();

        // Created after IamSeeder ran, so this user has no tenant_admin role.
        $member = User::factory()->create([
            'tenant_id' => 1,
            'current_tenant_id' => 1,
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);

        $this->actingAs($member)->get(route('account.history.index'))->assertForbidden();
    }

    private function materialInvoice(User $user): MaterialInvoice
    {
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create([
            'tenant_id' => 1,
            'client_id' => $client->id,
            'created_by' => $user->id,
            'name' => 'Proiect istoric',
            'status' => 'active',
        ]);
        $material = Material::create([
            'tenant_id' => 1,
            'code' => 'MAT-H',
            'name' => 'Ciment',
            'category' => 'Structura',
            'unit' => 'sac',
            'unit_price' => 30,
            'active' => true,
        ]);

        return MaterialInvoice::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'material_id' => $material->id,
            'invoice_no' => 'FM-100',
            'issue_date' => now()->toDateString(),
            'amount_net' => 1000,
            'amount_vat' => 210,
            'amount_total' => 1210,
            'payment_status' => 'unpaid',
        ]);
    }

    private function createTenantAdmin(): User
    {
        Tenant::query()->firstOrCreate(['id' => 2], [
            'name' => 'Alt client',
            'slug' => 'alt-client',
            'billing_plan' => 'pro',
            'status' => 'active',
            'module_flags' => [],
        ]);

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
