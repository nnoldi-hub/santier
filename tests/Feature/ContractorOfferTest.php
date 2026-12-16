<?php

namespace Tests\Feature;

use App\Models\AllocationKey;
use App\Models\Client;
use App\Models\ContractorOffer;
use App\Models\CostEntry;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectGroup;
use App\Models\ProjectPhase;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ContractorOffers;
use App\Support\EuroCost;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ContractorOfferTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        EuroCost::flush();
        ExchangeRate::create(['currency' => 'EUR', 'rate_date' => '2026-12-01', 'rate' => 5.0]);
    }

    public function test_offers_are_compared_and_the_accepted_one_is_the_budget_of_each_hall(): void
    {
        Storage::fake('local');
        [$user, $halls, $key, $group] = $this->site();

        $this->actingAs($user)->post(route('contractor-offers.store'), [
            'project_group_id' => $group->id, 'work' => 'Structura metalica', 'contractor_name' => 'Metal Construct SRL', 'contractor_cui' => 'RO111',
            'currency' => 'RON', 'amount' => 1000000, 'offer_date' => '2026-12-02', 'file' => UploadedFile::fake()->create('oferta.pdf', 100, 'application/pdf'),
        ])->assertSessionHas('success');
        $this->actingAs($user)->post(route('contractor-offers.store'), [
            'project_group_id' => $group->id, 'work' => 'structura  metalica', 'contractor_name' => 'Hale Rapid SRL', 'contractor_cui' => '222',
            'currency' => 'EUR', 'amount' => 210000, 'offer_date' => '2026-12-03',
        ])->assertSessionHas('success');

        $eurOffer = ContractorOffer::query()->where('contractor_name', 'Hale Rapid SRL')->firstOrFail();
        $this->assertSame(1050000.0, $eurOffer->amountRon());

        // Side by side, cheapest first, with EUR per m2 (6,390 m2).
        $this->actingAs($user)->get(route('contractor-offers.group', $group))
            ->assertInertia(fn (Assert $page) => $page->component('ContractorOffers/Index')
                ->has('works', 1)
                ->where('works.0.offers.0.contractor_name', 'Metal Construct SRL')
                ->where('works.0.offers.0.amount_eur', 200000)
                ->where('works.0.offers.0.per_sqm_eur', 31.3)
                ->where('works.0.offers.1.per_sqm_eur', 32.86));

        $offer = ContractorOffer::query()->where('contractor_name', 'Metal Construct SRL')->firstOrFail();
        $this->actingAs($user)->get(route('contractor-offers.file', $offer))->assertOk();

        // A site needs the key.
        $this->actingAs($user)->post(route('contractor-offers.accept', $offer))->assertSessionHas('error');
        $this->actingAs($user)->post(route('contractor-offers.update', $offer), ['allocation_key_id' => $key->id])->assertSessionHas('success');
        $this->actingAs($user)->post(route('contractor-offers.accept', $offer))->assertSessionHas('success');

        $this->assertSame(ContractorOffer::STATUS_REJECTED, $eurOffer->fresh()->status);

        $budget = ProjectBudget::query()->where('project_id', $halls[0]->id)->where('is_active', true)->firstOrFail();
        $line = $budget->lines()->firstOrFail();
        $this->assertSame(92500.0, (float) $line->amount);
        $this->assertSame('Structura metalica', ProjectPhase::query()->find($line->phase_id)->name);
        $this->assertSame(75000.0, (float) ProjectBudget::query()->where('project_id', $halls[10]->id)->where('is_active', true)->first()->lines()->sum('amount'));

        // The hall now has a budget.
        $this->assertSame(92500.0, ProjectCostCalculator::projectBudget($halls[0]->fresh())['amount']);
    }

    public function test_builder_invoices_are_linked_by_cui_counted_and_put_on_the_contract_phase(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $offer = $this->contract($user, $group, $key, '111', 1000000);

        // A split invoice of the builder (e.g. an advance for all halls).
        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Avans structura', 'payee' => 'Metal Construct SRL', 'payee_cui' => 'RO111', 'document_no' => 'MC 1',
            'incurred_on' => '2026-12-05', 'category' => 'subcontractors', 'amount_net' => 100000, 'allocation_key_id' => $key->id,
        ])->assertSessionHas('success');

        $expense = Expense::query()->firstOrFail();
        $this->assertSame($offer->id, (int) $expense->contractor_offer_id);
        $this->assertSame(100000.0, ContractorOffers::invoiced($offer));

        $phaseId = ContractorOffers::phaseIds($offer, [$halls[0]->id])[$halls[0]->id];
        $this->assertSame(9250.0, (float) CostEntry::query()->where('project_id', $halls[0]->id)->where('phase_id', $phaseId)->sum('amount_net'));
        $this->assertSame(ProjectCostCalculator::actualCostsFromSources($halls[0], $phaseId), ProjectCostCalculator::actualCosts($halls[0], $phaseId));

        // The hall's share on its Cost Control Center.
        $this->actingAs($user)->get(route('cost-tracking.show', $halls[0]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contracts.0.contracted', 92500)
                ->where('contracts.0.invoiced', 9250)
                ->where('contracts.0.remaining', 83250)
                ->where('contracts.0.over', false));

        // An addendum raises the budget.
        $this->actingAs($user)->post(route('contractor-offers.amendments.store', $offer), ['description' => 'Act aditional 1', 'amount' => 100000, 'signed_on' => '2026-12-10'])
            ->assertSessionHas('success');
        $this->assertSame(101750.0, ProjectCostCalculator::projectBudget($halls[0]->fresh())['amount']);

        // Invoices over the contract: flagged.
        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Situatie 2', 'payee_cui' => '111', 'incurred_on' => '2026-12-12', 'category' => 'subcontractors', 'amount_net' => 1100000, 'allocation_key_id' => $key->id,
        ]);
        $this->actingAs($user)->get(route('contractor-offers.group', $group))
            ->assertInertia(fn (Assert $page) => $page
                ->where('works.0.offers.0.invoiced', 1200000)
                ->where('works.0.offers.0.contract_value', 1100000)
                ->where('works.0.offers.0.over', true)
                ->has('works.0.offers.0.linked', 2));

        // Not a contract any more: budget line out, invoices back to no phase.
        $this->actingAs($user)->post(route('contractor-offers.withdraw', $offer))->assertSessionHas('success');
        $this->assertNull(ProjectCostCalculator::projectBudget($halls[0]->fresh())['amount']);
        $this->assertSame(0, Expense::query()->whereNotNull('contractor_offer_id')->count());
        $this->assertSame(0, CostEntry::query()->whereNotNull('phase_id')->count());
    }

    public function test_an_invoice_recorded_before_the_contract_is_linked_on_acceptance(): void
    {
        [$user, $halls] = $this->site();
        $project = $halls[2];

        $invoice = MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $project->id, 'invoice_no' => 'F7', 'supplier_name' => 'Acoperisuri SRL', 'supplier_cui' => '333',
            'issue_date' => '2026-12-04', 'amount_net' => 20000, 'amount_vat' => 4200, 'amount_total' => 24200, 'payment_status' => 'unpaid', 'cost_category' => 'subcontractors',
        ]);

        $this->actingAs($user)->post(route('contractor-offers.store'), [
            'project_id' => $project->id, 'work' => 'Acoperis', 'contractor_name' => 'Acoperisuri SRL', 'contractor_cui' => '333', 'currency' => 'RON', 'amount' => 80000,
        ]);
        $offer = ContractorOffer::query()->firstOrFail();
        $this->actingAs($user)->post(route('contractor-offers.accept', $offer))->assertSessionHas('success', 'Contract: Acoperisuri SRL – Acoperis. Valoarea a intrat in bugetul etapei „Acoperis”; 1 factura legata dupa CUI.');

        $invoice->refresh();
        $this->assertSame($offer->id, (int) $invoice->contractor_offer_id);
        $this->assertSame(ContractorOffers::phaseIds($offer, [$project->id])[$project->id], (int) $invoice->phase_id);
        $this->assertSame(20000.0, ContractorOffers::invoiced($offer));
    }

    public function test_two_contracts_of_the_same_builder_need_a_manual_link(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $first = $this->contract($user, $group, $key, '111', 500000, 'Structura');
        $second = $this->contract($user, $group, $key, '111', 300000, 'Inchideri');

        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Factura MC 9', 'payee_cui' => '111', 'incurred_on' => '2026-12-05', 'category' => 'subcontractors', 'amount_net' => 50000, 'allocation_key_id' => $key->id,
        ]);
        $expense = Expense::query()->firstOrFail();
        $this->assertNull($expense->contractor_offer_id);

        $this->actingAs($user)->get(route('contractor-offers.group', $group))
            ->assertInertia(fn (Assert $page) => $page->has('works.0.offers.0.unlinked', 1));

        $this->actingAs($user)->post(route('contractor-offers.link', $second), ['source' => $expense->getMorphClass() . ':' . $expense->id])->assertSessionHas('success');
        $this->assertSame($second->id, (int) $expense->fresh()->contractor_offer_id);
        $this->assertSame(0.0, ContractorOffers::invoiced($first));
        $this->assertSame(50000.0, ContractorOffers::invoiced($second));
    }

    public function test_benchmark_per_square_metre_replaces_no_budget(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        Expense::create(['tenant_id' => 1, 'project_id' => $halls[0]->id, 'category' => 'other', 'description' => 'Taxa', 'incurred_on' => '2026-12-02', 'amount_net' => 295000]);

        $this->actingAs($user)->get(route('project-groups.show', $group))
            ->assertInertia(fn (Assert $page) => $page->where('projects.1.status_label', 'Doar urmarire costuri'));

        $this->actingAs($user)->patch(route('contractor-offers.benchmark.group', $group), ['benchmark_eur_sqm' => 200])->assertSessionHas('success');

        // 295,000 lei / 5.0 / 590 m2 = 100 EUR/m2 = 50% of 200.
        $this->actingAs($user)->get(route('project-groups.show', $group))
            ->assertInertia(fn (Assert $page) => $page
                ->where('projects.0.status_label', '50% din reper')
                ->where('projects.0.status', 'benchmark'));
    }

    public function test_other_accounts_cannot_touch_offers(): void
    {
        [$user, $halls, $key, $group] = $this->site();
        $offer = $this->contract($user, $group, $key, '111', 1000);

        Tenant::create(['id' => 2, 'name' => 'Alt cont', 'slug' => 'alt-cont', 'billing_plan' => 'free', 'status' => 'active', 'module_flags' => []]);
        $stranger = User::factory()->create(['tenant_id' => 2, 'current_tenant_id' => 2, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);

        $this->actingAs($stranger)->post(route('contractor-offers.withdraw', $offer))->assertNotFound();
        $this->actingAs($stranger)->get(route('contractor-offers.group', $group))->assertNotFound();
        $this->assertTrue($offer->fresh()->isAccepted());
    }

    private function contract(User $user, ProjectGroup $group, AllocationKey $key, string $cui, float $amount, string $work = 'Structura metalica'): ContractorOffer
    {
        $this->actingAs($user)->post(route('contractor-offers.store'), [
            'project_group_id' => $group->id, 'work' => $work, 'contractor_name' => 'Metal Construct SRL', 'contractor_cui' => $cui,
            'currency' => 'RON', 'amount' => $amount, 'allocation_key_id' => $key->id,
        ])->assertSessionHas('success');
        $offer = ContractorOffer::query()->latest('id')->firstOrFail();
        $this->actingAs($user)->post(route('contractor-offers.accept', $offer))->assertSessionHas('success');

        return $offer->fresh();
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
                'area_sqm' => $number === 11 ? 490 : 590,
            ]);
        }

        $key = AllocationKey::create(['tenant_id' => 1, 'project_group_id' => $group->id, 'name' => 'Cheltuieli comune 9,25 / 7,5', 'method' => AllocationKey::METHOD_PERCENT]);
        foreach ($halls as $index => $hall) {
            $key->lines()->create(['project_id' => $hall->id, 'weight' => $index === 10 ? 7.5 : 9.25]);
        }

        return [$user, $halls, $key->fresh('lines'), $group];
    }
}
