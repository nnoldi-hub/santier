<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Document;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\SiteBudgetPlan;
use App\Models\SiteMaterialPlan;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectCostCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_invoices_count_as_cost_and_vat_is_removed(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);

        // A contract and an offer carry amounts, but they are not money spent.
        $this->document($project, $phase, 'contract', 100000);
        $this->document($project, $phase, 'offer', 50000);

        // Invoice entered with VAT: 1210 total at 21% = 1000 net.
        $this->document($project, $phase, 'invoice', 1210, ['tva_pct' => 21]);

        // Cancelled invoices never count.
        $this->document($project, $phase, 'invoice', 9999, ['tva_pct' => 21], 'cancelled');

        // Resource invoices are generated from the order price, already net.
        $this->document($project, $phase, 'resource_invoice', 300);

        $costs = ProjectCostCalculator::actualCosts($project);

        $this->assertSame(1300.0, $costs['subcontractors']);
        $this->assertSame(1300.0, $costs['total']);
    }

    public function test_actual_costs_add_net_materials_and_timesheet_labor_per_phase(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);

        $otherPhase = ProjectPhase::create([
            'project_id' => $project->id,
            'name' => 'Finisaje',
            'type' => 'custom',
            'status' => 'planned',
            'progress_pct' => 0,
        ]);

        $material = $this->material();

        MaterialInvoice::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'material_id' => $material->id,
            'invoice_no' => 'MAT-1',
            'issue_date' => now()->toDateString(),
            'amount_net' => 2000,
            'amount_vat' => 420,
            'amount_total' => 2420,
            'payment_status' => 'unpaid',
        ]);

        MaterialInvoice::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $otherPhase->id,
            'material_id' => $material->id,
            'invoice_no' => 'MAT-2',
            'issue_date' => now()->toDateString(),
            'amount_net' => 500,
            'amount_vat' => 105,
            'amount_total' => 605,
            'payment_status' => 'paid',
        ]);

        $staffPlan = SiteStaffPlan::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'specialty' => 'Zidar',
            'planned_headcount' => 2,
            'hourly_rate' => 40,
            'risk_level' => 'low',
        ]);

        SiteStaffTimeEntry::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'staff_plan_id' => $staffPlan->id,
            'entry_date' => now()->toDateString(),
            'hours_worked' => 10,
        ]);

        $projectCosts = ProjectCostCalculator::actualCosts($project);
        $this->assertSame(2500.0, $projectCosts['materials']);
        $this->assertSame(400.0, $projectCosts['labor']);
        $this->assertSame(2900.0, $projectCosts['total']);

        $phaseCosts = ProjectCostCalculator::actualCosts($project, $phase->id);
        $this->assertSame(2000.0, $phaseCosts['materials']);
        $this->assertSame(400.0, $phaseCosts['labor']);
        $this->assertSame(2400.0, $phaseCosts['total']);
    }

    public function test_phase_budget_prefers_site_plan_then_accepted_quote_then_equal_split(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);
        $project->update(['total_budget' => 30000]);

        ProjectPhase::create([
            'project_id' => $project->id,
            'name' => 'Finisaje',
            'type' => 'custom',
            'status' => 'planned',
            'progress_pct' => 0,
        ]);

        // 1) Nothing planned or quoted: project budget split over 2 phases.
        $budget = ProjectCostCalculator::phaseBudget($project->fresh(), $phase);
        $this->assertSame(15000.0, $budget['amount']);
        $this->assertSame(ProjectCostCalculator::BUDGET_SOURCE_EQUAL_SPLIT, $budget['source']);

        // 2) Accepted quote with cost lines on a stage with the same name.
        $quote = Quote::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'version' => 1,
            'title' => 'Oferta',
            'status' => 'accepted',
            'accepted_at' => now(),
            'total_net' => 12000,
            'total_tva' => 2520,
            'total_gross' => 14520,
            'created_by' => $user->id,
        ]);

        QuoteItem::create([
            'tenant_id' => 1,
            'quote_id' => $quote->id,
            'item_type' => 'material',
            'name' => 'BCA',
            'stage_name' => ' structura ',
            'unit' => 'buc',
            'quantity' => 100,
            'cost_unit_price' => 80,
            'sell_unit_price' => 100,
            'line_cost_total' => 8000,
            'line_sell_total' => 10000,
            'sort_order' => 1,
        ]);

        $budget = ProjectCostCalculator::phaseBudget($project->fresh(), $phase);
        $this->assertSame(8000.0, $budget['amount']);
        $this->assertSame(ProjectCostCalculator::BUDGET_SOURCE_QUOTE, $budget['source']);

        // 3) A site plan for the phase wins over the quote.
        SiteMaterialPlan::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'material_id' => $this->material()->id,
            'planned_quantity' => 100,
            'unit_price' => 60,
        ]);

        SiteBudgetPlan::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'category' => 'other',
            'description' => 'Transport',
            'estimated_cost' => 1000,
        ]);

        $budget = ProjectCostCalculator::phaseBudget($project->fresh(), $phase);
        $this->assertSame(7000.0, $budget['amount']);
        $this->assertSame(ProjectCostCalculator::BUDGET_SOURCE_SITE_PLAN, $budget['source']);
    }

    public function test_budget_alert_ignores_contracts_and_uses_planned_phase_budget(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);
        $project->update(['total_budget' => 50000]);

        $this->document($project, $phase, 'contract', 40000);
        $this->document($project, $phase, 'invoice', 2420, ['tva_pct' => 21]);

        SiteBudgetPlan::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'category' => 'other',
            'description' => 'Buget etapa',
            'estimated_cost' => 5000,
        ]);

        $response = $this->actingAs($user)->post(route('projects.ai.budget-alert', $project), [
            'stage_id' => $phase->id,
            'purchase_amount' => 4000,
            'purchase_source' => 'other',
        ]);

        $response->assertOk();
        $response->assertJsonPath('alert.current_stage_cost', 2000);
        $response->assertJsonPath('alert.stage_budget', 5000);
        $response->assertJsonPath('alert.stage_budget_source', ProjectCostCalculator::BUDGET_SOURCE_SITE_PLAN);
        $response->assertJsonPath('alert.stage_overrun_amount', 1000);
        $response->assertJsonPath('alert.stage_overrun_pct', 20);
        $response->assertJsonPath('alert.project_overrun_amount', 0);
    }

    public function test_cost_tracking_compares_budget_accepted_quote_and_actual_cost_net(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);
        $project->update(['total_budget' => 10000]);

        Quote::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'version' => 1,
            'title' => 'Oferta',
            'status' => 'accepted',
            'total_net' => 15000,
            'total_tva' => 3150,
            'total_gross' => 18150,
            'created_by' => $user->id,
        ]);

        $this->document($project, $phase, 'contract', 90000);
        $this->document($project, $phase, 'invoice', 14520, ['tva_pct' => 21]);

        $response = $this->actingAs($user)->get('/cost-tracking');

        $response->assertOk();
        $response->assertInertia(function (Assert $page): void {
            $page->component('CostTracking/Index')
                ->where('summary.accepted_total', 15000)
                ->where('summary.actual_total', 12000)
                ->where('summary.over_budget_count', 1)
                ->where('projects.0.actual_subcontractors', 12000)
                ->where('projects.0.diff_vs_budget', 2000)
                ->where('projects.0.margin_net', 3000);
        });
    }

    public function test_budget_health_compares_spending_with_progress(): void
    {
        // Early in the project, little spent: on track, not "under budget".
        $health = ProjectCostCalculator::budgetHealth(100000, 10000, 5);
        $this->assertSame(10.0, $health['consumed_pct']);
        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $health['status']);
        $this->assertSame(90000.0, $health['remaining']);

        // Spending 20 points ahead of progress: needs a look.
        $health = ProjectCostCalculator::budgetHealth(100000, 50000, 30);
        $this->assertSame(20.0, $health['gap_pts']);
        $this->assertSame(ProjectCostCalculator::HEALTH_AT_RISK, $health['status']);

        // Spent more than the budget.
        $health = ProjectCostCalculator::budgetHealth(100000, 101000, 95);
        $this->assertSame(ProjectCostCalculator::HEALTH_OVER_BUDGET, $health['status']);
        $this->assertSame(-1000.0, $health['remaining']);

        // Work far ahead of recorded costs: invoices or timesheets probably missing.
        $health = ProjectCostCalculator::budgetHealth(850000, 225200, 73);
        $this->assertSame(ProjectCostCalculator::HEALTH_MISSING_COSTS, $health['status']);

        // Same gap, but too early in the project to tell.
        $health = ProjectCostCalculator::budgetHealth(100000, 0, 20);
        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $health['status']);

        // Under the 30-point gap: normal.
        $health = ProjectCostCalculator::budgetHealth(350000, 38800, 40);
        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $health['status']);

        // A phase not started yet: materials bought in advance are not a risk.
        $health = ProjectCostCalculator::budgetHealth(100000, 15300, 0);
        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $health['status']);

        // No budget set.
        $health = ProjectCostCalculator::budgetHealth(null, 5000, 50);
        $this->assertNull($health['consumed_pct']);
        $this->assertSame(ProjectCostCalculator::HEALTH_NO_BUDGET, $health['status']);
    }

    public function test_forecast_follows_the_pace_after_twenty_percent_progress(): void
    {
        // 60000 spent at 40%: 150000 at the same pace, 50000 over budget.
        $health = ProjectCostCalculator::budgetHealth(100000, 60000, 40);
        $this->assertSame(150000.0, $health['forecast']);
        $this->assertSame(ProjectCostCalculator::FORECAST_PACE, $health['forecast_method']);
        $this->assertSame(50000.0, $health['forecast_vs_budget']);
        $this->assertSame(ProjectCostCalculator::HEALTH_AT_RISK, $health['status']);

        // Under 20%: cost so far plus the budget of the remaining work.
        $health = ProjectCostCalculator::budgetHealth(100000, 12000, 10);
        $this->assertSame(102000.0, $health['forecast']);
        $this->assertSame(ProjectCostCalculator::FORECAST_REMAINING_AT_BUDGET, $health['forecast_method']);
        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $health['status']);

        // Under the 15% tolerance: still on track.
        $health = ProjectCostCalculator::budgetHealth(100000, 55000, 50);
        $this->assertSame(110000.0, $health['forecast']);
        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $health['status']);

        // Finished: the forecast is what was spent.
        $health = ProjectCostCalculator::budgetHealth(100000, 98000, 100);
        $this->assertSame(98000.0, $health['forecast']);

        // Over budget: never below what was spent.
        $health = ProjectCostCalculator::budgetHealth(100000, 120000, 100);
        $this->assertSame(120000.0, $health['forecast']);

        // Costs look missing: no forecast from incomplete figures.
        $health = ProjectCostCalculator::budgetHealth(850000, 225200, 73);
        $this->assertNull($health['forecast']);

        // Without a budget the pace still gives a figure.
        $health = ProjectCostCalculator::budgetHealth(null, 30000, 50);
        $this->assertSame(60000.0, $health['forecast']);
        $this->assertNull($health['forecast_vs_budget']);
    }

    public function test_cost_tracking_flags_spending_ahead_of_progress(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);
        $project->update(['total_budget' => 100000]);

        // Phase is 30% done (set in seedProject), but 60% of the budget is spent.
        $this->document($project, $phase, 'invoice', 60000);

        $response = $this->actingAs($user)->get('/cost-tracking');

        $response->assertOk();
        $response->assertInertia(function (Assert $page): void {
            $page->component('CostTracking/Index')
                ->where('summary.over_budget_count', 0)
                ->where('summary.at_risk_count', 1)
                ->where('projects.0.progress_pct', 30)
                ->where('projects.0.budget_consumed_pct', 60)
                ->where('projects.0.budget_status', ProjectCostCalculator::HEALTH_AT_RISK)
                ->where('projects.0.budget_remaining', 40000);
        });
    }

    private function document(Project $project, ProjectPhase $phase, string $type, float $amount, ?array $typeData = null, string $paymentStatus = 'unpaid'): Document
    {
        return Document::create([
            'tenant_id' => 1,
            'title' => ucfirst($type) . ' test',
            'type' => $type,
            'project_id' => $project->id,
            'stage_id' => $phase->id,
            'amount' => $amount,
            'issued_at' => now()->toDateString(),
            'payment_status' => $paymentStatus,
            'type_data' => $typeData,
        ]);
    }

    private function material(): Material
    {
        return Material::create([
            'tenant_id' => 1,
            'code' => 'MAT-' . uniqid(),
            'name' => 'Material test',
            'category' => 'Structura',
            'unit' => 'buc',
            'unit_price' => 10,
            'active' => true,
        ]);
    }

    private function seedProject(User $user): array
    {
        $client = Client::create([
            'tenant_id' => 1,
            'name' => 'Client Cost',
            'type' => 'company',
            'active' => true,
        ]);

        $project = Project::create([
            'tenant_id' => 1,
            'client_id' => $client->id,
            'created_by' => $user->id,
            'name' => 'Proiect Cost',
            'status' => 'active',
        ]);

        $phase = ProjectPhase::create([
            'project_id' => $project->id,
            'name' => 'Structura',
            'type' => 'custom',
            'status' => 'in_progress',
            'progress_pct' => 30,
        ]);

        return [$project, $phase];
    }

    private function createOnboardedUser(): User
    {
        $user = User::factory()->create([
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);

        $this->seed(IamSeeder::class);

        return $user->fresh();
    }
}
