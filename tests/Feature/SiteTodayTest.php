<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\MaterialInvoiceLine;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SiteTodayTest extends TestCase
{
    use RefreshDatabase;

    public function test_timesheet_for_the_day_is_saved_as_people_times_hours(): void
    {
        [$user, $project, $plan] = $this->scenario();

        $this->actingAs($user)->post(route('site-today.timesheet', $project), [
            'date' => '2026-12-10',
            'rows' => [['staff_plan_id' => $plan->id, 'people' => 3, 'hours' => 8]],
        ])->assertRedirect()->assertSessionHas('success', 'Pontaj salvat: 24 ore.');

        $entry = SiteStaffTimeEntry::query()->firstOrFail();
        $this->assertSame(24.0, (float) $entry->hours_worked);
        $this->assertSame('3 oameni x 8 h', $entry->notes);
        // 24 h x 50 lei on the project's cost.
        $this->assertSame(1200.0, ProjectCostCalculator::actualCosts($project)['total']);

        $this->actingAs($user)->get(route('site-today.show', [$project, 'data' => '2026-12-10']))
            ->assertInertia(fn (Assert $page) => $page->component('SiteToday/Show')
                ->where('plans.0.headcount', 3)
                ->where('plans.0.entries.0.hours', 24)
                ->where('isToday', false));
    }

    public function test_empty_timesheet_and_foreign_plans_are_refused(): void
    {
        [$user, $project, $plan] = $this->scenario();
        $other = Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'name' => 'Alt', 'status' => 'active']);
        $foreignPlan = SiteStaffPlan::create(['tenant_id' => 1, 'project_id' => $other->id, 'specialty' => 'Zidari', 'planned_headcount' => 2, 'hourly_rate' => 40]);

        $this->actingAs($user)->post(route('site-today.timesheet', $project), [
            'date' => '2026-12-10', 'rows' => [['staff_plan_id' => $plan->id, 'people' => 0, 'hours' => 8]],
        ])->assertSessionHas('error');

        $this->actingAs($user)->post(route('site-today.timesheet', $project), [
            'date' => '2026-12-10', 'rows' => [['staff_plan_id' => $foreignPlan->id, 'people' => 2, 'hours' => 8]],
        ])->assertSessionHasErrors('rows.0.staff_plan_id');

        $this->assertSame(0, SiteStaffTimeEntry::query()->count());
    }

    public function test_page_shows_stock_and_todays_consumption(): void
    {
        [$user, $project, , $phase] = $this->scenario();
        $cement = Material::create(['tenant_id' => 1, 'code' => 'CIM', 'name' => 'Ciment', 'category' => 'Structura', 'unit' => 'sac', 'unit_price' => 30, 'active' => true]);
        $invoice = MaterialInvoice::create(['tenant_id' => 1, 'project_id' => $project->id, 'invoice_no' => 'F1', 'supplier_name' => 'F', 'issue_date' => '2026-12-01', 'amount_net' => 3000, 'amount_vat' => 630, 'amount_total' => 3630, 'payment_status' => 'unpaid']);
        MaterialInvoiceLine::create(['tenant_id' => 1, 'material_invoice_id' => $invoice->id, 'material_id' => $cement->id, 'line_no' => 1, 'description' => 'Ciment', 'quantity' => 100, 'unit' => 'sac', 'unit_price' => 30, 'amount_net' => 3000, 'vat_pct' => 21]);

        $this->actingAs($user)->post(route('projects.stock.consume', $project), [
            'phase_id' => $phase->id, 'date' => now('Europe/Bucharest')->toDateString(),
            'rows' => [['material_id' => $cement->id, 'unit' => 'sac', 'quantity' => 12]],
        ])->assertRedirect();

        $this->actingAs($user)->get(route('site-today.show', $project))
            ->assertInertia(fn (Assert $page) => $page
                ->where('isToday', true)
                ->where('stock.0.on_site', 88)
                ->where('consumption.0.quantity', 12)
                ->where('consumption.0.phase', 'Structura'));
    }

    public function test_project_list_shows_open_projects_only(): void
    {
        [$user, $project] = $this->scenario();
        Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'name' => 'Terminat', 'status' => 'completed']);

        $this->actingAs($user)->get(route('site-today.index'))
            ->assertInertia(fn (Assert $page) => $page->component('SiteToday/Index')
                ->has('projects', 1)
                ->where('projects.0.name', $project->name));
    }

    private function scenario(): array
    {
        $user = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now(), 'billing_plan' => 'pro']);
        $this->seed(IamSeeder::class);
        $user = $user->fresh();
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Hala', 'status' => 'active']);
        $phase = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 20, 'order' => 1]);
        $plan = SiteStaffPlan::create(['tenant_id' => 1, 'project_id' => $project->id, 'phase_id' => $phase->id, 'specialty' => 'Fierari', 'planned_headcount' => 3, 'hourly_rate' => 50]);

        return [$user, $project, $plan, $phase];
    }
}
