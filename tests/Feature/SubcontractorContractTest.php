<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contractor;
use App\Models\Document;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\SiteContractorPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubcontractorContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_contracted_vs_invoiced_per_subcontractor(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);

        $electro = $this->contractor('Electro SRL');
        $finisaje = $this->contractor('Finisaje SRL');
        $instalatii = $this->contractor('Instalatii SRL');
        $faraContract = $this->contractor('Fara Plan SRL');

        $this->plan($project, $electro, 100000);
        $this->plan($project, $finisaje, 50000);
        $this->plan($project, $instalatii, null);

        // 85.000 net of 100.000: in contract.
        $this->invoice($project, $phase, $electro, 102850, 21);
        // A contract on the same contractor never counts as invoiced.
        $this->document($project, $phase, $electro, 'contract', 100000);
        // 47.000 of 50.000 = 94%: near the limit.
        $this->invoice($project, $phase, $finisaje, 47000, null);
        // A plan without a contract value.
        $this->invoice($project, $phase, $instalatii, 10000, null);
        $this->invoice($project, $phase, $faraContract, 5000, null);

        $rows = collect(ProjectCostCalculator::subcontractorContracts($project))->keyBy('contractor_name');

        $this->assertSame(100000.0, $rows['Electro SRL']['contracted']);
        $this->assertSame(85000.0, $rows['Electro SRL']['invoiced']);
        $this->assertSame(ProjectCostCalculator::CONTRACT_OK, $rows['Electro SRL']['status']);

        $this->assertSame(94.0, $rows['Finisaje SRL']['invoiced_pct']);
        $this->assertSame(ProjectCostCalculator::CONTRACT_NEAR_LIMIT, $rows['Finisaje SRL']['status']);

        $this->assertNull($rows['Instalatii SRL']['contracted']);
        $this->assertSame(ProjectCostCalculator::CONTRACT_NO_VALUE, $rows['Instalatii SRL']['status']);

        // Invoices from a contractor with no plan are still listed.
        $this->assertSame(5000.0, $rows['Fara Plan SRL']['invoiced']);

        // Going over the contract.
        $this->invoice($project, $phase, $finisaje, 8000, null);
        $finisajeRow = collect(ProjectCostCalculator::subcontractorContracts($project))->firstWhere('contractor_name', 'Finisaje SRL');
        $this->assertSame(ProjectCostCalculator::CONTRACT_OVER, $finisajeRow['status']);
        $this->assertSame(-5000.0, $finisajeRow['remaining']);
    }

    public function test_contract_value_can_be_set_from_the_budget_page_even_without_a_plan(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);
        $contractor = $this->contractor('Nou SRL');
        $this->invoice($project, $phase, $contractor, 30000, null);

        $this->actingAs($user)
            ->patch(route('projects.budget.contractors.update', [$project, $contractor->id]), ['contract_value' => 40000])
            ->assertRedirect();

        $this->assertSame(40000.0, (float) SiteContractorPlan::query()->where('contractor_id', $contractor->id)->value('contract_value'));

        $response = $this->actingAs($user)->get(route('projects.budget.show', $project));
        $response->assertInertia(function (Assert $page): void {
            $page->where('subcontractors.0.contractor_name', 'Nou SRL')
                ->where('subcontractors.0.contracted', 40000)
                ->where('subcontractors.0.invoiced_pct', 75);
        });
    }

    public function test_value_is_not_counted_twice_when_a_contractor_has_several_plans(): void
    {
        $user = $this->createOnboardedUser();
        [$project] = $this->seedProject($user);
        $contractor = $this->contractor('Doua Planuri SRL');
        $this->plan($project, $contractor, 20000);
        $this->plan($project, $contractor, 20000);

        $this->actingAs($user)
            ->patch(route('projects.budget.contractors.update', [$project, $contractor->id]), ['contract_value' => 60000])
            ->assertRedirect();

        $row = collect(ProjectCostCalculator::subcontractorContracts($project))->first();
        $this->assertSame(60000.0, $row['contracted']);
    }

    public function test_cost_tracking_flags_subcontractors_over_contract(): void
    {
        $user = $this->createOnboardedUser();
        [$project, $phase] = $this->seedProject($user);
        $project->update(['total_budget' => 500000]);
        $contractor = $this->contractor('Peste SRL');
        $this->plan($project, $contractor, 10000);
        $this->invoice($project, $phase, $contractor, 12000, null);

        $this->actingAs($user)->get('/cost-tracking')->assertInertia(function (Assert $page): void {
            $page->where('projects.0.subcontractors_over_count', 1);
        });
    }

    public function test_contractor_of_another_tenant_is_rejected(): void
    {
        $user = $this->createOnboardedUser();
        [$project] = $this->seedProject($user);

        Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt client', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $foreign = Contractor::create(['tenant_id' => 2, 'name' => 'Strain SRL', 'type' => Contractor::TYPE_SUBCONTRACTOR, 'active' => true]);

        $this->actingAs($user)
            ->patch(route('projects.budget.contractors.update', [$project, $foreign->id]), ['contract_value' => 1])
            ->assertNotFound();

        $this->assertSame(0, SiteContractorPlan::query()->where('contractor_id', $foreign->id)->count());
    }

    private function plan(Project $project, Contractor $contractor, ?float $value): SiteContractorPlan
    {
        return SiteContractorPlan::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'contractor_id' => $contractor->id,
            'contract_status' => 'signed',
            'contract_value' => $value,
            'availability_status' => 'ok',
        ]);
    }

    private function invoice(Project $project, ProjectPhase $phase, Contractor $contractor, float $amount, ?float $vatPct): Document
    {
        return $this->document($project, $phase, $contractor, 'invoice', $amount, $vatPct !== null ? ['tva_pct' => $vatPct] : null);
    }

    private function document(Project $project, ProjectPhase $phase, Contractor $contractor, string $type, float $amount, ?array $typeData = null): Document
    {
        return Document::create([
            'tenant_id' => 1,
            'contractor_id' => $contractor->id,
            'project_id' => $project->id,
            'stage_id' => $phase->id,
            'title' => ucfirst($type) . ' ' . $contractor->name,
            'type' => $type,
            'amount' => $amount,
            'issued_at' => now()->toDateString(),
            'payment_status' => 'unpaid',
            'type_data' => $typeData,
        ]);
    }

    private function contractor(string $name): Contractor
    {
        return Contractor::create([
            'tenant_id' => 1,
            'name' => $name,
            'type' => Contractor::TYPE_SUBCONTRACTOR,
            'active' => true,
        ]);
    }

    private function seedProject(User $user): array
    {
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create([
            'tenant_id' => 1,
            'client_id' => $client->id,
            'created_by' => $user->id,
            'name' => 'Proiect subcontractori',
            'status' => 'active',
        ]);
        $phase = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Etapa', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 50]);

        return [$project, $phase];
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
