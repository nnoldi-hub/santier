<?php

namespace Tests\Feature;

use App\Models\ProjectBudget;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use Database\Seeders\PublicDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public demo must show one project of each budget state in Cost
 * tracking, with budgets per phase generated from accepted quotes.
 */
class DemoCostControlScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_shows_each_budget_state(): void
    {
        $this->seed(PublicDemoSeeder::class);

        $demoUser = User::query()->where('email', config('demo.email', 'demo@modulia.ro'))->firstOrFail();

        $response = $this->actingAs($demoUser)->get('/cost-tracking');
        $response->assertOk();

        $rows = collect($response->viewData('page')['props']['projects'])->keyBy('project_name');

        $statusOf = fn (string $name) => $rows[$name]['budget_status'] ?? null;

        $this->assertSame(ProjectCostCalculator::HEALTH_ON_TRACK, $statusOf('Renovare Office Park - Corp A'));
        $this->assertSame(ProjectCostCalculator::HEALTH_AT_RISK, $statusOf('Constructie Hala Industriala - Faza 1'));
        $this->assertSame(ProjectCostCalculator::HEALTH_OVER_BUDGET, $statusOf('Finisaje Apartamente Bloc Nou - Etapa 2'));
        $this->assertSame(ProjectCostCalculator::HEALTH_MISSING_COSTS, $statusOf('Amenajare Showroom - Corp B'));

        // The three projects with accepted quotes get a budget per phase.
        foreach (['Renovare Office Park - Corp A', 'Constructie Hala Industriala - Faza 1', 'Finisaje Apartamente Bloc Nou - Etapa 2'] as $name) {
            $this->assertSame(ProjectCostCalculator::BUDGET_SOURCE_PROJECT_BUDGET, $rows[$name]['budget_source'], $name);
        }

        // Cost lines sit under the quote sell total: margins stay positive except the over-budget project.
        $this->assertGreaterThan(0, $rows['Renovare Office Park - Corp A']['margin_net']);
        $this->assertGreaterThan(0, $rows['Constructie Hala Industriala - Faza 1']['margin_net']);
        $this->assertLessThan(0, $rows['Finisaje Apartamente Bloc Nou - Etapa 2']['margin_net']);
    }

    public function test_demo_shows_each_subcontractor_contract_state(): void
    {
        $this->seed(PublicDemoSeeder::class);

        $status = function (string $projectName, string $contractorName): ?string {
            $project = \App\Models\Project::query()->where('name', $projectName)->firstOrFail();

            return collect(ProjectCostCalculator::subcontractorContracts($project))
                ->firstWhere('contractor_name', $contractorName)['status'] ?? null;
        };

        $this->assertSame(ProjectCostCalculator::CONTRACT_OK, $status('Renovare Office Park - Corp A', 'Electro Demo Systems'));
        $this->assertSame(ProjectCostCalculator::CONTRACT_NEAR_LIMIT, $status('Constructie Hala Industriala - Faza 1', 'Structuri & Fundatii Demo'));
        $this->assertSame(ProjectCostCalculator::CONTRACT_OVER, $status('Finisaje Apartamente Bloc Nou - Etapa 2', 'Finisaje Premium Demo'));
    }

    public function test_refreshing_the_demo_does_not_pile_up_budgets(): void
    {
        $this->seed(PublicDemoSeeder::class);
        $this->seed(PublicDemoSeeder::class);

        $this->assertSame(3, ProjectBudget::query()->count());
    }
}
