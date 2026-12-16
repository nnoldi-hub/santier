<?php

namespace Tests\Feature;

use App\Models\AllocationKey;
use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Expense;
use App\Models\PermitItem;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectGroup;
use App\Models\ProjectPhase;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PermitChecklist;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PermitChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_starting_the_site_adds_the_phase_the_list_and_moves_the_shared_topo_cost(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $structure = ProjectPhase::create(['project_id' => $halls[0]->id, 'name' => 'Structura', 'type' => 'structura', 'order' => 1, 'status' => 'pending', 'progress_pct' => 0]);

        // The topography split before the phase existed: on no phase.
        $this->splitTopo($user, $key);
        $this->assertSame(185.0, (float) CostEntry::query()->where('project_id', $halls[0]->id)->whereNull('phase_id')->sum('amount_net'));

        $this->actingAs($user)->post(route('permits.group.start', $group))->assertRedirect(route('permits.group', $group));

        $this->assertSame(11, ProjectPhase::query()->where('kind', ProjectPhase::KIND_DOCUMENTATION)->count());
        $this->assertSame(count(PermitChecklist::TEMPLATE), PermitItem::query()->where('project_group_id', $group->id)->count());

        // First in the list, before Structura.
        $phases = $halls[0]->phases()->get();
        $this->assertSame(ProjectPhase::KIND_DOCUMENTATION, $phases->first()->kind);
        $this->assertGreaterThan($phases->first()->order, $structure->fresh()->order);

        $documentation = PermitChecklist::phaseId($halls[0]);
        $this->assertSame(0, CostEntry::query()->whereNull('phase_id')->count());
        $this->assertSame(185.0, ProjectCostCalculator::actualCosts($halls[0], $documentation)['total']);
        $this->assertSame(150.0, ProjectCostCalculator::actualCosts($halls[10], PermitChecklist::phaseId($halls[10]))['total']);

        // Ledger and sources agree, per phase and per project.
        foreach ([$halls[0], $halls[10]] as $hall) {
            $this->assertSame(ProjectCostCalculator::actualCostsFromSources($hall), ProjectCostCalculator::actualCosts($hall));
            $phaseId = PermitChecklist::phaseId($hall);
            $this->assertSame(ProjectCostCalculator::actualCostsFromSources($hall, $phaseId), ProjectCostCalculator::actualCosts($hall, $phaseId));
        }

        // Starting again changes nothing.
        $this->actingAs($user)->post(route('permits.group.start', $group))->assertSessionHas('success', 'Etapa Documentatie si autorizare era deja pregatita.');
        $this->assertSame(11, ProjectPhase::query()->where('kind', ProjectPhase::KIND_DOCUMENTATION)->count());
    }

    public function test_new_shared_services_go_on_the_phase_and_materials_do_not(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $this->actingAs($user)->post(route('permits.group.start', $group));

        $this->splitTopo($user, $key);
        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Ciment comun', 'incurred_on' => '2026-12-10', 'category' => 'materials', 'amount_net' => 1000, 'allocation_key_id' => $key->id,
        ]);

        $topo = Expense::query()->where('description', 'Lucrari topo')->first();
        $cement = Expense::query()->where('description', 'Ciment comun')->first();
        $this->assertSame(11, CostEntry::query()->where('source_id', $topo->id)->whereNotNull('phase_id')->count());
        $this->assertSame(11, CostEntry::query()->where('source_id', $cement->id)->whereNull('phase_id')->count());

        // A one-project fee goes on the phase too.
        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Taxa aviz apa', 'incurred_on' => '2026-12-11', 'category' => 'other', 'amount_net' => 300, 'project_id' => $halls[2]->id,
        ]);
        $this->assertSame(PermitChecklist::phaseId($halls[2]), (int) Expense::query()->where('description', 'Taxa aviz apa')->value('phase_id'));
    }

    public function test_a_split_cost_moves_only_between_documentation_and_no_phase(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $this->actingAs($user)->post(route('permits.group.start', $group));
        $other = ProjectPhase::create(['project_id' => $halls[0]->id, 'name' => 'Structura', 'type' => 'structura', 'order' => 5, 'status' => 'pending', 'progress_pct' => 0]);
        $this->splitTopo($user, $key);
        $entry = CostEntry::query()->where('project_id', $halls[0]->id)->firstOrFail();

        $this->actingAs($user)->post(route('cost-tracking.entries.phase', [$halls[0], $entry]), ['phase_id' => $other->id])->assertSessionHas('error');

        $this->actingAs($user)->post(route('cost-tracking.entries.phase', [$halls[0], $entry]), ['phase_id' => null])->assertSessionHas('success');
        $this->assertSame(11, CostEntry::query()->whereNull('phase_id')->count());

        $entry = CostEntry::query()->where('project_id', $halls[0]->id)->firstOrFail();
        $this->actingAs($user)->post(route('cost-tracking.entries.phase', [$halls[0], $entry]), ['phase_id' => PermitChecklist::phaseId($halls[0])])->assertSessionHas('success');
        $this->assertSame(0, CostEntry::query()->whereNull('phase_id')->count());
    }

    public function test_statuses_expiry_and_the_signal_on_the_hall(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $this->actingAs($user)->post(route('permits.group.start', $group));
        $items = PermitItem::query()->where('project_group_id', $group->id)->orderBy('sort_order')->get();

        $certificate = $items->firstWhere('name', 'Certificat de urbanism');
        $this->actingAs($user)->patch(route('permits.items.update', $certificate), ['status' => 'obtained', 'expires_on' => now()->addDays(20)->toDateString()])->assertSessionHas('success');
        $this->assertNotNull($certificate->fresh()->obtained_on);

        $this->actingAs($user)->patch(route('permits.items.update', $items->firstWhere('name', 'Aviz gaze naturale')), ['status' => 'not_needed']);

        $summary = PermitChecklist::summary($group->permitItems()->get());
        $before = collect(PermitChecklist::TEMPLATE)->filter(fn ($row) => $row[2])->count();
        $this->assertSame($before - 2, $summary['missing_before_start']);
        $this->assertSame('Certificat de urbanism', $summary['expiring'][0]['name']);
        $this->assertSame(20, $summary['expiring'][0]['days']);
        $this->assertFalse($summary['ready_to_start']);

        // The phase advances with the list: 2 of 20.
        $this->assertSame(10, (int) ProjectPhase::query()->find(PermitChecklist::phaseId($halls[0]))->progress_pct);

        // The hall's Cost Control Center shows the site's list.
        $this->actingAs($user)->get(route('cost-tracking.show', $halls[0]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permits.summary.missing_before_start', $before - 2)
                ->where('permits.url', route('permits.group', $group))
                ->where('permits.scope', 'santierul 11 Hale Cernica'));

        // The hall's own link opens the site's list.
        $this->actingAs($user)->get(route('permits.project', $halls[0]))->assertRedirect(route('permits.group', $group));

        // Everything done: ready, phase completed.
        PermitItem::query()->update(['status' => 'obtained', 'expires_on' => null]);
        $this->actingAs($user)->patch(route('permits.items.update', $certificate), ['status' => 'obtained']);
        $this->assertTrue(PermitChecklist::summary($group->permitItems()->get())['ready_to_start']);
        $this->assertSame('completed', ProjectPhase::query()->find(PermitChecklist::phaseId($halls[0]))->status);
    }

    public function test_expired_paper_blocks_the_start(): void
    {
        [$user, $halls] = $this->site();
        $project = $halls[0];
        $this->actingAs($user)->post(route('permits.project.start', $project))->assertRedirect(route('permits.project', $project));

        PermitItem::query()->update(['status' => 'obtained']);
        PermitItem::query()->where('name', 'Certificat de urbanism')->update(['expires_on' => now()->subDay()->toDateString()]);

        $summary = PermitChecklist::summary(PermitItem::query()->where('project_id', $project->id)->get());
        $this->assertSame(0, $summary['missing_before_start']);
        $this->assertFalse($summary['ready_to_start']);
        $this->assertCount(1, $summary['expired']);

        $this->actingAs($user)->get(route('permits.project', $project))
            ->assertInertia(fn (Assert $page) => $page->component('Permits/Show')->has('items', count(PermitChecklist::TEMPLATE))->where('scope.type', 'project'));
    }

    public function test_linked_invoice_shows_the_real_cost_and_the_estimate_goes_in_the_budget(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $this->actingAs($user)->post(route('permits.group.start', $group));
        $this->splitTopo($user, $key);
        $topo = Expense::query()->firstOrFail();

        $item = PermitItem::query()->where('name', 'Ridicare topografica vizata OCPI')->firstOrFail();
        $this->actingAs($user)->patch(route('permits.items.update', $item), [
            'estimated_cost' => 1800, 'cost_source' => $topo->getMorphClass() . ':' . $topo->id,
        ])->assertSessionHas('success');
        PermitItem::query()->where('name', 'Certificat de urbanism')->update(['estimated_cost' => 200]);

        $this->actingAs($user)->get(route('permits.group', $group))
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.2.actual_cost', 2000)
                ->where('summary.estimated', 2000)
                ->where('phase.actual', 2000));

        // An existing budget line stays; the estimate is split with the key.
        $budget = ProjectBudget::create(['tenant_id' => 1, 'project_id' => $halls[0]->id, 'version' => 1, 'source' => 'manual', 'is_active' => true]);
        ProjectBudgetLine::create(['tenant_id' => 1, 'project_budget_id' => $budget->id, 'stage_name' => 'Structura', 'category' => 'materials', 'description' => 'Beton', 'amount' => 50000]);

        $this->actingAs($user)->post(route('permits.budget'), ['project_group_id' => $group->id])->assertSessionHasErrors('allocation_key_id');
        $this->actingAs($user)->post(route('permits.budget'), ['project_group_id' => $group->id, 'allocation_key_id' => $key->id])->assertSessionHas('success');
        $this->actingAs($user)->post(route('permits.budget'), ['project_group_id' => $group->id, 'allocation_key_id' => $key->id]);

        $active = ProjectBudget::query()->where('project_id', $halls[0]->id)->where('is_active', true)->firstOrFail();
        $this->assertSame(3, $active->version);
        $this->assertSame(['Beton' => 50000.0, PermitChecklist::BUDGET_LINE_DESCRIPTION => 185.0], $active->lines()->pluck('amount', 'description')->map(fn ($amount) => (float) $amount)->all());
        $this->assertSame(PermitChecklist::phaseId($halls[0]), (int) $active->lines()->where('description', PermitChecklist::BUDGET_LINE_DESCRIPTION)->value('phase_id'));

        $small = ProjectBudget::query()->where('project_id', $halls[10]->id)->where('is_active', true)->firstOrFail();
        $this->assertSame(150.0, (float) $small->lines()->sum('amount'));
    }

    public function test_a_cost_of_another_site_cannot_be_linked_and_other_accounts_see_nothing(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $this->actingAs($user)->post(route('permits.group.start', $group));
        $item = PermitItem::query()->firstOrFail();

        $outside = Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'status' => 'active', 'name' => 'Alt santier']);
        $expense = Expense::create(['tenant_id' => 1, 'project_id' => $outside->id, 'category' => 'other', 'description' => 'Taxa', 'incurred_on' => '2026-12-01', 'amount_net' => 100]);

        $this->actingAs($user)->patch(route('permits.items.update', $item), ['cost_source' => $expense->getMorphClass() . ':' . $expense->id])->assertStatus(422);

        Tenant::create(['id' => 2, 'name' => 'Alt cont', 'slug' => 'alt-cont', 'billing_plan' => 'free', 'status' => 'active', 'module_flags' => []]);
        $stranger = User::factory()->create(['tenant_id' => 2, 'current_tenant_id' => 2, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);
        $this->actingAs($stranger)->patch(route('permits.items.update', $item), ['status' => 'obtained'])->assertNotFound();
        $this->assertSame('todo', $item->fresh()->status);
    }

    private function splitTopo(User $user, AllocationKey $key): void
    {
        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Lucrari topo', 'payee' => 'CAD ATELIER SRL', 'payee_cui' => 'RO35695784', 'document_no' => 'CADFF 0068',
            'incurred_on' => '2026-07-09', 'category' => 'other', 'amount_net' => 2000, 'amount_vat' => 420, 'allocation_key_id' => $key->id,
        ])->assertSessionHas('success');
    }

    private function site(): array
    {
        $user = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now(), 'billing_plan' => 'pro']);
        $this->seed(IamSeeder::class);
        Tenant::query()->whereKey(1)->update(['billing_plan' => 'enterprise']);
        Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $user = $user->fresh();

        $group = ProjectGroup::create(['tenant_id' => 1, 'name' => '11 Hale Cernica']);
        $halls = [];
        foreach (range(1, 11) as $number) {
            $halls[] = Project::create([
                'tenant_id' => 1, 'project_group_id' => $group->id, 'created_by' => $user->id, 'status' => 'active',
                'name' => 'Hala_Investitie_C' . $number, 'cost_center_code' => 'H' . str_pad((string) $number, 2, '0', STR_PAD_LEFT),
            ]);
        }

        $key = AllocationKey::create(['tenant_id' => 1, 'project_group_id' => $group->id, 'name' => 'Cheltuieli comune 9,25 / 7,5', 'method' => AllocationKey::METHOD_PERCENT]);
        foreach ($halls as $index => $hall) {
            $key->lines()->create(['project_id' => $hall->id, 'weight' => $index === 10 ? 7.5 : 9.25]);
        }

        return [$user, $halls, $key->fresh('lines'), $group];
    }
}
