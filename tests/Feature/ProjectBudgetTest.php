<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Document;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepting_a_quote_generates_the_budget_per_phase_and_category(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $structura, $finisaje] = $this->seedProject($user);

        $quote = $this->quoteWithItems($project, $user, 'draft');

        $this->assertSame(0, ProjectBudget::count());

        $this->actingAs($user)->patch(route('quotes.accept', $quote))->assertRedirect();

        $budget = ProjectBudget::query()->where('project_id', $project->id)->firstOrFail();
        $this->assertTrue($budget->is_active);
        $this->assertSame(1, $budget->version);
        $this->assertSame($quote->id, (int) $budget->quote_id);

        // Cost prices, not sell prices: 8000 + 2000 + 3000 + 1500 = 14500.
        $this->assertSame(14500.0, $budget->total());

        $line = fn (?int $phaseId, string $category) => (float) $budget->lines()
            ->where('phase_id', $phaseId)
            ->where('category', $category)
            ->sum('amount');

        // Two material lines on the same phase are added together.
        $this->assertSame(10000.0, $line($structura->id, ProjectBudgetLine::CATEGORY_MATERIALS));
        $this->assertSame(3000.0, $line($finisaje->id, ProjectBudgetLine::CATEGORY_LABOR));

        // A stage name that matches no phase is kept, without a phase.
        $unassigned = $budget->lines()->whereNull('phase_id')->firstOrFail();
        $this->assertSame('Instalatii', $unassigned->stage_name);
        $this->assertSame(1500.0, (float) $unassigned->amount);
    }

    public function test_a_later_accepted_quote_does_not_overwrite_the_existing_budget(): void
    {
        $user = $this->createOnboardedUser();
        [$project] = $this->seedProject($user);

        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft')));
        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft', 2)));

        $this->assertSame(1, ProjectBudget::query()->where('project_id', $project->id)->count());
    }

    public function test_cost_tracking_and_phase_budget_use_the_active_budget(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $structura, $finisaje] = $this->seedProject($user);
        $project->update(['total_budget' => 850000]);

        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft')));

        $phaseBudget = ProjectCostCalculator::phaseBudget($project->fresh(), $structura);
        $this->assertSame(10000.0, $phaseBudget['amount']);
        $this->assertSame(ProjectCostCalculator::BUDGET_SOURCE_PROJECT_BUDGET, $phaseBudget['source']);

        $response = $this->actingAs($user)->get('/cost-tracking');
        $response->assertInertia(function (Assert $page): void {
            $page->where('projects.0.budget', 14500)
                ->where('projects.0.budget_source', ProjectCostCalculator::BUDGET_SOURCE_PROJECT_BUDGET);
        });
    }

    public function test_budget_page_shows_budget_and_actual_per_phase(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $structura] = $this->seedProject($user);
        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft')));

        Document::create([
            'tenant_id' => 1,
            'title' => 'Factura subcontractor',
            'type' => 'invoice',
            'project_id' => $project->id,
            'stage_id' => $structura->id,
            'amount' => 1210,
            'issued_at' => now()->toDateString(),
            'payment_status' => 'unpaid',
            'type_data' => ['tva_pct' => 21],
        ]);

        $response = $this->actingAs($user)->get(route('projects.budget.show', $project));

        $response->assertOk();
        $response->assertInertia(function (Assert $page) use ($structura): void {
            $page->component('Projects/Budget')
                ->where('budget.version', 1)
                ->where('budget.total', 14500)
                ->where('phases.0.id', $structura->id)
                ->where('phases.0.budget', 10000)
                ->where('phases.0.actual', 1000)
                ->where('unassigned.0.stage_name', 'Instalatii')
                ->where('canEdit', true);
        });
    }

    public function test_regenerating_creates_a_new_version_and_old_one_can_be_reactivated(): void
    {
        $user = $this->createOnboardedUser();
        [$project] = $this->seedProject($user);
        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft')));

        $this->actingAs($user)->post(route('projects.budget.generate', $project))->assertRedirect();

        $versions = ProjectBudget::query()->where('project_id', $project->id)->orderBy('version')->get();
        $this->assertCount(2, $versions);
        $this->assertFalse($versions[0]->is_active);
        $this->assertTrue($versions[1]->is_active);

        $this->actingAs($user)->post(route('projects.budget.versions.activate', [$project, $versions[0]]))->assertRedirect();

        $this->assertTrue($versions[0]->fresh()->is_active);
        $this->assertFalse($versions[1]->fresh()->is_active);
    }

    public function test_lines_can_be_edited_assigned_and_added_manually(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $structura, $finisaje] = $this->seedProject($user);
        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft')));

        $budget = ProjectBudget::query()->where('project_id', $project->id)->firstOrFail();
        $unassigned = $budget->lines()->whereNull('phase_id')->firstOrFail();

        $this->actingAs($user)->patch(route('projects.budget.lines.update', [$project, $unassigned]), [
            'phase_id' => $finisaje->id,
            'category' => ProjectBudgetLine::CATEGORY_SUBCONTRACTORS,
            'amount' => 1800,
        ])->assertRedirect();

        $this->assertSame($finisaje->id, (int) $unassigned->fresh()->phase_id);
        $this->assertSame(1800.0, (float) $unassigned->fresh()->amount);

        $this->actingAs($user)->post(route('projects.budget.lines.store', $project), [
            'phase_id' => $structura->id,
            'category' => ProjectBudgetLine::CATEGORY_OTHER,
            'description' => 'Rezerva',
            'amount' => 500,
        ])->assertRedirect();

        // 14500 - 1500 (old line) + 1800 (edited line) + 500 (new line).
        $this->assertSame(15300.0, $budget->fresh()->total());
    }

    public function test_archived_versions_and_other_tenants_cannot_be_edited(): void
    {
        $user = $this->createOnboardedUser();
        [$project] = $this->seedProject($user);
        $this->actingAs($user)->patch(route('quotes.accept', $this->quoteWithItems($project, $user, 'draft')));
        $oldLine = ProjectBudget::query()->where('project_id', $project->id)->firstOrFail()->lines()->firstOrFail();

        $this->actingAs($user)->post(route('projects.budget.generate', $project));

        $this->actingAs($user)->patch(route('projects.budget.lines.update', [$project, $oldLine]), [
            'category' => ProjectBudgetLine::CATEGORY_OTHER,
            'amount' => 1,
        ])->assertNotFound();

        \App\Models\Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt client', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $intruder = User::factory()->create(['tenant_id' => 2, 'current_tenant_id' => 2]);

        $this->actingAs($intruder)->get(route('projects.budget.show', $project))->assertNotFound();
    }

    public function test_command_generates_missing_budgets_for_already_accepted_quotes(): void
    {
        $user = $this->createOnboardedUser();
        [$project] = $this->seedProject($user);

        // Accepted before its lines existed (as older data and the demo seeder do).
        $quote = $this->quoteWithItems($project, $user, 'accepted');
        $this->assertSame(0, ProjectBudget::count());

        $this->artisan('budgets:generate-missing', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ProjectBudget::count());

        $this->artisan('budgets:generate-missing')->assertSuccessful();
        $this->assertSame(14500.0, ProjectBudget::query()->where('project_id', $project->id)->firstOrFail()->total());

        // Running it again changes nothing.
        $this->artisan('budgets:generate-missing')->assertSuccessful();
        $this->assertSame(1, ProjectBudget::count());
    }

    public function test_command_skips_quotes_of_deleted_projects(): void
    {
        $user = $this->createOnboardedUser();
        [$deletedProject] = $this->seedProject($user);
        $this->quoteWithItems($deletedProject, $user, 'accepted');
        $deletedProject->delete();

        [$project] = $this->seedProject($user);
        $this->quoteWithItems($project, $user, 'accepted');

        $this->artisan('budgets:generate-missing')->assertSuccessful();

        $this->assertSame(0, ProjectBudget::query()->where('project_id', $deletedProject->id)->count());
        $this->assertSame(1, ProjectBudget::query()->where('project_id', $project->id)->count());
    }

    private function quoteWithItems(Project $project, User $user, string $status, int $version = 1): Quote
    {
        $quote = Quote::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'version' => $version,
            'title' => 'Oferta ' . $version,
            'status' => $status,
            'total_net' => 20000,
            'total_tva' => 4200,
            'total_gross' => 24200,
            'created_by' => $user->id,
        ]);

        $items = [
            ['material', 'BCA', 'Structura', 8000, 10000],
            ['material', 'Mortar', 'structura', 2000, 2600],
            ['labor', 'Zugraveli', 'Finisaje', 3000, 4200],
            ['labor', 'Instalatii sanitare', 'Instalatii', 1500, 2000],
            ['labor', 'Linie fara cost', 'Finisaje', 0, 500],
        ];

        foreach ($items as $index => [$type, $name, $stage, $cost, $sell]) {
            QuoteItem::create([
                'tenant_id' => 1,
                'quote_id' => $quote->id,
                'item_type' => $type,
                'name' => $name,
                'stage_name' => $stage,
                'unit' => 'buc',
                'quantity' => 1,
                'cost_unit_price' => $cost,
                'sell_unit_price' => $sell,
                'line_cost_total' => $cost,
                'line_sell_total' => $sell,
                'sort_order' => $index,
            ]);
        }

        return $quote;
    }

    private function seedProject(User $user): array
    {
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client buget', 'type' => 'company', 'active' => true]);

        $project = Project::create([
            'tenant_id' => 1,
            'client_id' => $client->id,
            'created_by' => $user->id,
            'name' => 'Proiect buget',
            'status' => 'active',
        ]);

        $structura = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 40, 'order' => 1]);
        $finisaje = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Finisaje', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0, 'order' => 2]);

        return [$project, $structura, $finisaje];
    }

    private function createOnboardedUser(): User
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
