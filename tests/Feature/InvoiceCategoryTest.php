<?php

namespace Tests\Feature;

use App\Models\AllocationKey;
use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Expense;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\MaterialInvoiceLine;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\SiteStockMovement;
use App\Models\Tenant;
use App\Models\TenantCompany;
use App\Models\User;
use App\Support\AccountantExport;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceCategoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The real case: topography by CAD ATELIER, 2000 + 420 VAT, split 9.25% on
     * ten halls and 7.5% on the small one, as booked by the accountant.
     */
    public function test_services_invoice_split_matches_the_accounting_note(): void
    {
        [$user, $halls, $key] = $this->site();

        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Lucrari topo', 'payee' => 'CAD ATELIER SRL', 'payee_cui' => 'RO35695784', 'document_no' => 'CADFF 0068',
            'incurred_on' => '2026-12-10', 'category' => 'other', 'amount_net' => 2000, 'amount_vat' => 420, 'allocation_key_id' => $key->id,
        ])->assertSessionHas('success');

        $this->assertSame('35695784', Expense::query()->value('payee_cui'));

        $rows = AccountantExport::rows(1, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))->keyBy('project_code');
        $this->assertCount(11, $rows);
        foreach (range(1, 10) as $number) {
            $row = $rows['H' . str_pad((string) $number, 2, '0', STR_PAD_LEFT)];
            $this->assertSame(185.0, $row['net']);
            $this->assertSame(38.85, $row['vat']);
        }
        $this->assertSame(150.0, $rows['H11']['net']);
        $this->assertSame(31.5, $rows['H11']['vat']);
        $this->assertSame('35695784', $rows['H11']['supplier_cui']);
        $this->assertSame('Alte costuri', $rows['H11']['category']);
    }

    public function test_e_factura_import_as_services_is_not_materials_nor_stock(): void
    {
        Storage::fake('local');
        [$user, $halls, $key] = $this->site();
        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma', 'cui' => '87654321']);
        $cement = Material::create(['tenant_id' => 1, 'code' => 'C', 'name' => 'Ciment', 'category' => 'x', 'unit' => 'sac', 'unit_price' => 10, 'active' => true]);

        $token = '11111111-2222-3333-4444-555555555555.xml';
        Storage::disk('local')->put('efactura/1/' . $token, file_get_contents(base_path('tests/Fixtures/efactura/factura-materiale.xml')));

        $this->actingAs($user)->post(route('material-invoices.import.store'), [
            'token' => $token, 'project_id' => $halls[0]->id, 'cost_category' => 'other', 'payment_status' => 'unpaid',
            'line_materials' => [1 => $cement->id],
        ])->assertRedirect();

        $invoice = MaterialInvoice::query()->firstOrFail();
        $this->assertSame('other', $invoice->cost_category);
        $this->assertSame(0, SiteStockMovement::query()->count());

        $costs = ProjectCostCalculator::actualCosts($halls[0]);
        $this->assertSame(0.0, $costs['materials']);
        $this->assertSame(round((float) $invoice->amount_net, 2), $costs['other']);
        $this->assertSame(ProjectCostCalculator::actualCostsFromSources($halls[0]), $costs);

        $row = AccountantExport::rows(1, Carbon::parse($invoice->issue_date)->startOfMonth(), Carbon::parse($invoice->issue_date)->endOfMonth())->first();
        $this->assertSame('Factura servicii', $row['type']);
        $this->assertSame('Alte costuri', $row['category']);
    }

    public function test_changing_the_category_moves_the_cost_and_the_stock(): void
    {
        [$user, $halls] = $this->site();
        $cement = Material::create(['tenant_id' => 1, 'code' => 'C', 'name' => 'Ciment', 'category' => 'x', 'unit' => 'sac', 'unit_price' => 10, 'active' => true]);
        $invoice = MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $halls[0]->id, 'invoice_no' => 'F1', 'supplier_name' => 'F', 'issue_date' => '2026-12-01',
            'amount_net' => 1000, 'amount_vat' => 210, 'amount_total' => 1210, 'payment_status' => 'unpaid',
        ]);
        MaterialInvoiceLine::create(['tenant_id' => 1, 'material_invoice_id' => $invoice->id, 'material_id' => $cement->id, 'line_no' => 1, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'unit_price' => 100, 'amount_net' => 1000, 'vat_pct' => 21]);
        $this->assertSame(1000.0, ProjectCostCalculator::actualCosts($halls[0])['materials']);
        $this->assertSame(1, SiteStockMovement::query()->count());

        $this->actingAs($user)->put(route('material-invoices.update', $invoice), [
            'project_id' => $halls[0]->id, 'invoice_no' => 'F1', 'supplier_name' => 'F', 'issue_date' => '2026-12-01',
            'amount_net' => 1000, 'amount_vat' => 210, 'amount_total' => 1210, 'payment_status' => 'unpaid', 'cost_category' => 'equipment',
        ])->assertRedirect();

        $costs = ProjectCostCalculator::actualCosts($halls[0]);
        $this->assertSame(0.0, $costs['materials']);
        $this->assertSame(1000.0, $costs['equipment']);
        $this->assertSame(0, SiteStockMovement::query()->count());
        $this->assertSame('Factura utilaje F1', CostEntry::query()->value('description'));
    }

    public function test_an_invalid_cui_is_refused(): void
    {
        [$user, $halls] = $this->site();

        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Aviz', 'payee_cui' => 'CUI-ul lor', 'incurred_on' => '2026-12-10', 'category' => 'other', 'amount_net' => 100, 'project_id' => $halls[0]->id,
        ])->assertSessionHasErrors('payee_cui');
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

        return [$user, $halls, $key->fresh('lines')];
    }
}
