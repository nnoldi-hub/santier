<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CostEntry;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CostControlCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_page_shows_sold_budget_and_actual_per_phase(): void
    {
        [$user, $project, $structura, $finisaje] = $this->scenario();

        $this->actingAs($user)->get(route('cost-tracking.show', $project))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($structura, $finisaje) {
                $page->component('CostTracking/Show')
                    // Sold: accepted quote net total (with its discount).
                    ->where('summary.sold', 20000)
                    // Budget of costs: generated from the quote's cost lines.
                    ->where('summary.budget', 14500)
                    ->where('summary.actual', 11600)
                    ->where('summary.margin', 8400)
                    ->where('summary.planned_margin', 5500)
                    ->where('summary.unassigned_actual', 600)
                    // Forecast: Structura at its pace (11000 at 40% = 27500),
                    // Finisaje not started at budget (3000), plus 600 without a phase.
                    ->where('phases.0.forecast', 27500)
                    ->where('phases.1.forecast', 3000)
                    ->where('summary.forecast', 31100)
                    ->where('summary.forecast_margin', -11100)
                    ->where('phases.0.key', (string) $structura->id)
                    ->where('phases.0.budget', 10000)
                    ->where('phases.0.actual', 11000)
                    ->where('phases.0.remaining', -1000)
                    ->where('phases.0.status', 'over_budget')
                    // 12600 of 19300 sell lines, scaled to the 20000 net total.
                    ->where('phases.0.sold', 13056.99)
                    ->where('phases.0.margin', 2056.99)
                    ->where('phases.1.key', (string) $finisaje->id)
                    ->where('phases.1.budget', 3000)
                    ->where('phases.1.actual', 0)
                    ->where('unassigned.actual', 600)
                    // The quote's "Instalatii" stage matches no phase.
                    ->where('unassigned.budget', 1500)
                    ->where('entriesTotal', 2)
                    ->has('entries', 2)
                    ->where('entries.0.assignable', true)
                    ->has('months', 12);
            });
    }

    public function test_a_cost_without_phase_can_be_moved_to_a_phase(): void
    {
        [$user, $project, , $finisaje] = $this->scenario();
        $entry = CostEntry::query()->whereNull('phase_id')->firstOrFail();

        $this->actingAs($user)
            ->post(route('cost-tracking.entries.phase', [$project, $entry]), ['phase_id' => $finisaje->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame($finisaje->id, (int) $entry->fresh()->phase_id);
        $this->assertSame($finisaje->id, (int) MaterialInvoice::query()->where('invoice_no', 'F-FARA-ETAPA')->value('phase_id'));

        $this->actingAs($user)->get(route('cost-tracking.show', $project))
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.unassigned_actual', 0)
                ->where('phases.1.actual', 600));
    }

    public function test_a_phase_of_another_project_is_refused(): void
    {
        [$user, $project] = $this->scenario();
        $other = Project::create(['tenant_id' => 1, 'client_id' => $project->client_id, 'created_by' => $user->id, 'name' => 'Alt proiect', 'status' => 'active']);
        $foreignPhase = ProjectPhase::create(['project_id' => $other->id, 'name' => 'Alta', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0, 'order' => 1]);
        $entry = CostEntry::query()->whereNull('phase_id')->firstOrFail();

        $this->actingAs($user)
            ->post(route('cost-tracking.entries.phase', [$project, $entry]), ['phase_id' => $foreignPhase->id])
            ->assertStatus(422);

        // And an entry of another project cannot be reached through this one.
        $this->actingAs($user)
            ->post(route('cost-tracking.entries.phase', [$other, $entry]), ['phase_id' => $foreignPhase->id])
            ->assertNotFound();
    }

    public function test_another_accounts_project_is_out_of_reach(): void
    {
        [$user] = $this->scenario();
        Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt client', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $foreign = Project::withoutGlobalScopes()->create(['tenant_id' => 2, 'created_by' => $user->id, 'name' => 'Proiect strain', 'status' => 'active']);

        $this->actingAs($user)->get(route('cost-tracking.show', $foreign->id))->assertNotFound();
    }

    public function test_cost_tracking_list_links_to_the_project_page(): void
    {
        [$user, $project] = $this->scenario();

        $this->actingAs($user)->get(route('cost-tracking.index'))
            ->assertInertia(fn (Assert $page) => $page->component('CostTracking/Index')->where('projects.0.project_id', $project->id));
    }

    private function scenario(): array
    {
        $user = User::factory()->create([
            'tenant_id' => 1,
            'current_tenant_id' => 1,
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);
        $this->seed(IamSeeder::class);
        $user = $user->fresh();

        $client = Client::create(['tenant_id' => 1, 'name' => 'Client CCC', 'type' => 'company', 'active' => true]);
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Proiect CCC', 'status' => 'active']);
        $structura = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 40, 'order' => 1]);
        $finisaje = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Finisaje', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0, 'order' => 2]);

        $quote = Quote::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'version' => 1,
            'title' => 'Oferta',
            'status' => 'draft',
            'total_net' => 20000,
            'total_tva' => 4200,
            'total_gross' => 24200,
            'created_by' => $user->id,
        ]);

        foreach ([
            ['material', 'BCA', 'Structura', 8000, 10000],
            ['material', 'Mortar', 'structura', 2000, 2600],
            ['labor', 'Zugraveli', 'Finisaje', 3000, 4200],
            ['labor', 'Instalatii sanitare', 'Instalatii', 1500, 2000],
            ['labor', 'Linie fara cost', 'Finisaje', 0, 500],
        ] as $index => [$type, $name, $stage, $cost, $sell]) {
            QuoteItem::create([
                'tenant_id' => 1, 'quote_id' => $quote->id, 'item_type' => $type, 'name' => $name, 'stage_name' => $stage,
                'unit' => 'buc', 'quantity' => 1, 'cost_unit_price' => $cost, 'sell_unit_price' => $sell,
                'line_cost_total' => $cost, 'line_sell_total' => $sell, 'sort_order' => $index,
            ]);
        }

        // Accepting generates the cost budget per phase (14500).
        $this->actingAs($user)->patch(route('quotes.accept', $quote))->assertRedirect();

        MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $project->id, 'phase_id' => $structura->id, 'invoice_no' => 'F-STRUCT',
            'supplier_name' => 'Furnizor', 'issue_date' => now()->toDateString(),
            'amount_net' => 11000, 'amount_vat' => 2310, 'amount_total' => 13310, 'payment_status' => 'unpaid',
        ]);
        MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $project->id, 'invoice_no' => 'F-FARA-ETAPA',
            'supplier_name' => 'Furnizor', 'issue_date' => now()->subMonth()->toDateString(),
            'amount_net' => 600, 'amount_vat' => 126, 'amount_total' => 726, 'payment_status' => 'unpaid',
        ]);

        return [$user, $project, $structura, $finisaje];
    }
}
