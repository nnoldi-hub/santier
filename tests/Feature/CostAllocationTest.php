<?php

namespace Tests\Feature;

use App\Models\AllocationKey;
use App\Models\Client;
use App\Models\CostAllocation;
use App\Models\CostEntry;
use App\Models\Document;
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
use App\Support\CostAllocator;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CostAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_split_amounts_add_up_to_the_ban(): void
    {
        $shares = array_fill(0, 10, 2000 / 21200) + [10 => 1200 / 21200];
        $amounts = CostAllocator::amounts(10000.01, $shares);

        $this->assertSame(943.4, $amounts[0]);
        $this->assertSame(10000.01, round(array_sum($amounts), 2));
        $this->assertSame(566.01, $amounts[10]);
    }

    public function test_site_with_eleven_halls_and_area_key_is_created_from_the_pages(): void
    {
        $user = $this->admin();

        $this->actingAs($user)->post(route('project-groups.store'), [
            'name' => 'Parc logistic',
            'hall_names' => implode("\n", array_map(fn ($i) => 'Hala ' . $i, range(1, 11))),
        ])->assertRedirect();

        $group = ProjectGroup::query()->firstOrFail();
        $halls = $group->projects()->get()->sortBy('id')->values();
        $this->assertCount(11, $halls);

        $weights = $halls->mapWithKeys(fn ($hall, $index) => [$hall->id => $index === 10 ? 1200 : 2000])->all();
        $this->actingAs($user)->post(route('project-groups.keys.store', $group), ['name' => 'Dupa suprafata', 'method' => 'area', 'weights' => $weights])
            ->assertSessionHas('success');

        $this->actingAs($user)->get(route('project-groups.show', $group))
            ->assertInertia(fn (Assert $page) => $page->component('ProjectGroups/Show')
                ->has('projects', 11)
                ->where('keys.0.method', 'area')
                ->where('keys.0.shares.' . $halls[0]->id, fn ($share) => abs($share - 9.4340) < 0.001)
                ->where('keys.0.shares.' . $halls[10]->id, fn ($share) => abs($share - 5.6604) < 0.001));
    }

    public function test_percent_key_must_add_up_to_one_hundred(): void
    {
        [$user, $group, $halls] = $this->site();

        $this->actingAs($user)->post(route('project-groups.keys.store', $group), [
            'name' => 'Procente', 'method' => 'percent', 'weights' => [$halls[0]->id => 60, $halls[1]->id => 30],
        ])->assertSessionHasErrors('weights');
    }

    public function test_splitting_an_invoice_puts_a_share_on_each_hall_and_the_ledger_reconciles(): void
    {
        [$user, $group, $halls, $key] = $this->site();
        $cement = Material::create(['tenant_id' => 1, 'code' => 'C', 'name' => 'Ciment', 'category' => 'x', 'unit' => 'sac', 'unit_price' => 10, 'active' => true]);
        $invoice = $this->invoice($halls[0], 10000.01);
        MaterialInvoiceLine::create(['tenant_id' => 1, 'material_invoice_id' => $invoice->id, 'material_id' => $cement->id, 'line_no' => 1, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'unit_price' => 1000, 'amount_net' => 10000.01, 'vat_pct' => 21]);
        $this->assertSame(1, SiteStockMovement::query()->count());

        $this->actingAs($user)->post(route('cost-allocations.store'), ['type' => 'material_invoice', 'id' => $invoice->id, 'allocation_key_id' => $key->id])
            ->assertSessionHas('success');

        $entries = CostEntry::query()->where('source_id', $invoice->id)->orderBy('split_no')->get();
        $this->assertCount(11, $entries);
        $this->assertSame(10000.01, round((float) $entries->sum('amount_net'), 2));
        $this->assertSame(943.4, ProjectCostCalculator::actualCosts($halls[0])['total']);
        $this->assertSame(566.01, ProjectCostCalculator::actualCosts($halls[10])['total']);
        $this->assertStringContainsString('cota 9,43% (Dupa suprafata)', $entries->first()->description);

        foreach ($halls as $hall) {
            $this->assertSame(ProjectCostCalculator::actualCostsFromSources($hall), ProjectCostCalculator::actualCosts($hall), $hall->name);
        }

        // A shared invoice is not stock of one hall.
        $this->assertSame(0, SiteStockMovement::query()->count());

        // The nightly rebuild keeps the split.
        Artisan::call('costs:rebuild-ledger');
        $this->assertSame(11, CostEntry::query()->where('source_id', $invoice->id)->count());

        // Undo: the whole cost goes back to the invoice's hall.
        $this->actingAs($user)->delete(route('cost-allocations.destroy'), ['type' => 'material_invoice', 'id' => $invoice->id])
            ->assertSessionHas('success');
        $this->assertSame(10000.01, ProjectCostCalculator::actualCosts($halls[0])['total']);
        $this->assertSame(0.0, ProjectCostCalculator::actualCosts($halls[10])['total']);
        $this->assertSame(1, SiteStockMovement::query()->count());
    }

    public function test_changing_the_key_later_does_not_rewrite_past_splits(): void
    {
        [$user, $group, $halls, $key] = $this->site();
        $document = Document::create([
            'tenant_id' => 1, 'project_id' => $halls[0]->id, 'type' => 'invoice', 'title' => 'Proiect tehnic',
            'amount' => 121000, 'issued_at' => '2026-11-10', 'payment_status' => 'unpaid', 'type_data' => ['tva_pct' => 21],
        ]);
        CostAllocator::apply($document, $key, $user->id);
        $before = ProjectCostCalculator::actualCosts($halls[10])['total'];

        $weights = collect($halls)->mapWithKeys(fn ($hall) => [$hall->id => 1000])->all();
        $this->actingAs($user)->patch(route('project-groups.keys.update', [$group, $key]), ['name' => 'Dupa suprafata', 'method' => 'area', 'weights' => $weights]);

        $document->update(['title' => 'Proiect tehnic faza PT']);
        $this->assertSame($before, ProjectCostCalculator::actualCosts($halls[10])['total']);
        // 100000 - 10 x 9433,96: the last hall takes the rounding difference.
        $this->assertSame(5660.4, $before);
        $this->assertSame(100000.0, round(array_sum(array_map(fn ($hall) => ProjectCostCalculator::actualCosts($hall)['total'], $halls)), 2));
    }

    public function test_expense_without_invoice_is_split_or_put_on_one_hall(): void
    {
        Storage::fake('local');
        [$user, , $halls, $key] = $this->site();

        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Taxa autorizatie de construire', 'payee' => 'Primaria', 'incurred_on' => '2026-11-15',
            'category' => 'other', 'amount_net' => 21200, 'allocation_key_id' => $key->id,
            'file' => UploadedFile::fake()->create('chitanta.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHas('success');

        $expense = Expense::query()->firstOrFail();
        $this->assertNull($expense->project_id);
        $this->assertSame(2000.0, ProjectCostCalculator::actualCosts($halls[0])['other']);
        $this->assertSame(1200.0, ProjectCostCalculator::actualCosts($halls[10])['other']);
        $this->assertSame(ProjectCostCalculator::actualCostsFromSources($halls[3]), ProjectCostCalculator::actualCosts($halls[3]));

        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Aviz ISU', 'incurred_on' => '2026-11-20', 'category' => 'other', 'amount_net' => 500, 'project_id' => $halls[2]->id,
        ])->assertSessionHas('success');
        $this->assertSame(2500.0, ProjectCostCalculator::actualCosts($halls[2])['other']);

        $this->actingAs($user)->delete(route('expenses.destroy', $expense))->assertRedirect();
        $this->assertSame(0, CostAllocation::query()->count());
        $this->assertSame(500.0, ProjectCostCalculator::actualCosts($halls[2])['total']);
        $this->assertSame(0.0, ProjectCostCalculator::actualCosts($halls[0])['total']);
    }

    public function test_e_factura_import_can_split_the_invoice_with_a_key(): void
    {
        Storage::fake('local');
        [$user, , $halls, $key] = $this->site();
        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma', 'cui' => '87654321']);

        $token = '11111111-2222-3333-4444-555555555555.xml';
        Storage::disk('local')->put('efactura/1/' . $token, file_get_contents(base_path('tests/Fixtures/efactura/factura-materiale.xml')));

        $this->actingAs($user)->post(route('material-invoices.import.store'), [
            'token' => $token, 'allocation_key_id' => $key->id, 'payment_status' => 'unpaid', 'line_materials' => [],
        ])->assertRedirect();

        $invoice = MaterialInvoice::query()->firstOrFail();
        $this->assertNotNull(CostAllocator::for($invoice));
        $this->assertSame(11, CostEntry::query()->where('source_id', $invoice->id)->count());
        $this->assertSame(round((float) $invoice->amount_net, 2), round((float) CostEntry::query()->sum('amount_net'), 2));
    }

    public function test_accountant_export_has_one_row_per_cost_centre(): void
    {
        [$user, , $halls, $key] = $this->site();
        $invoice = $this->invoice($halls[0], 21200, '2026-11-05');
        CostAllocator::apply($invoice, $key, $user->id);

        $rows = AccountantExport::rows(1, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertCount(11, $rows);
        $this->assertSame(21200.0, round($rows->sum('net'), 2));
        $this->assertSame(round(21200 * 1.21, 2), round($rows->sum('total'), 2));
        $first = $rows->firstWhere('project', 'Hala 1');
        $this->assertSame(2000.0, $first['net']);
        $this->assertSame('Dupa suprafata 9,434%', $first['allocation']);
    }

    public function test_cost_centre_codes_are_saved_in_natural_order_and_exported(): void
    {
        [$user, $group, $halls, $key] = $this->site();

        $this->actingAs($user)->get(route('project-groups.show', $group))
            ->assertInertia(fn (Assert $page) => $page
                ->where('projects.1.name', 'Hala 2')
                ->where('projects.10.name', 'Hala 11'));

        $codes = collect($halls)->mapWithKeys(fn ($hall, $index) => [$hall->id => 'H' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)])->all();
        $this->actingAs($user)->patch(route('project-groups.codes.update', $group), ['codes' => $codes])->assertSessionHas('success');
        $this->assertSame('H11', $halls[10]->fresh()->cost_center_code);

        // The same code twice is refused.
        $codes[$halls[1]->id] = 'H01';
        $this->actingAs($user)->patch(route('project-groups.codes.update', $group), ['codes' => $codes])->assertSessionHasErrors('codes');
        $this->assertSame('H02', $halls[1]->fresh()->cost_center_code);

        $invoice = $this->invoice($halls[0], 21200, '2026-11-05');
        CostAllocator::apply($invoice, $key, $user->id);
        $rows = AccountantExport::rows(1, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame('H11', $rows->firstWhere('project', 'Hala 11')['project_code']);

        $book = AccountantExport::spreadsheet(1, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame('Cod centru cost', $book->getSheet(0)->getCell('K4')->getValue());
        $this->assertSame('Cod centru cost', $book->getSheetByName('Total pe santiere')->getCell('B1')->getValue());
    }

    public function test_cost_control_center_offers_the_site_keys(): void
    {
        [$user, $group, $halls, $key] = $this->site();
        $invoice = $this->invoice($halls[0], 1000);

        $this->actingAs($user)->get(route('cost-tracking.show', $halls[0]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('allocationKeys.0.id', $key->id)
                ->where('group.id', $group->id)
                ->where('entries.0.source_key', 'material_invoice')
                ->where('entries.0.split', false));
    }

    public function test_keys_and_sites_of_another_account_are_out_of_reach(): void
    {
        [$user, , $halls] = $this->site();
        Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $foreignGroup = ProjectGroup::withoutGlobalScopes()->create(['tenant_id' => 2, 'name' => 'Strain']);
        $foreignKey = AllocationKey::withoutGlobalScopes()->create(['tenant_id' => 2, 'project_group_id' => $foreignGroup->id, 'name' => 'K', 'method' => 'equal']);
        $invoice = $this->invoice($halls[0], 1000);

        $this->actingAs($user)->get(route('project-groups.show', $foreignGroup->id))->assertNotFound();
        $this->actingAs($user)->post(route('cost-allocations.store'), ['type' => 'material_invoice', 'id' => $invoice->id, 'allocation_key_id' => $foreignKey->id])
            ->assertNotFound();
        $this->assertNull(CostAllocator::for($invoice));
    }

    private function invoice(Project $project, float $net, string $date = '2026-11-05'): MaterialInvoice
    {
        return MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $project->id, 'invoice_no' => 'F-' . uniqid(), 'supplier_name' => 'Proiectant SRL',
            'issue_date' => $date, 'amount_net' => $net, 'amount_vat' => round($net * 0.21, 2), 'amount_total' => round($net * 1.21, 2), 'payment_status' => 'unpaid',
        ]);
    }

    /**
     * Ten halls of 2000 m2 and one of 1200 m2, with an area key.
     */
    private function site(): array
    {
        $user = $this->admin();
        Tenant::query()->whereKey(1)->update(['billing_plan' => 'enterprise']);
        $group = ProjectGroup::create(['tenant_id' => 1, 'name' => 'Parc logistic']);
        $halls = [];
        foreach (range(1, 11) as $number) {
            $halls[] = Project::create(['tenant_id' => 1, 'project_group_id' => $group->id, 'created_by' => $user->id, 'name' => 'Hala ' . $number, 'status' => 'active']);
        }

        $key = AllocationKey::create(['tenant_id' => 1, 'project_group_id' => $group->id, 'name' => 'Dupa suprafata', 'method' => AllocationKey::METHOD_AREA]);
        foreach ($halls as $index => $hall) {
            $key->lines()->create(['project_id' => $hall->id, 'weight' => $index === 10 ? 1200 : 2000]);
        }

        return [$user, $group, $halls, $key->fresh('lines')];
    }

    private function admin(): User
    {
        $user = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now(), 'billing_plan' => 'pro']);
        $this->seed(IamSeeder::class);
        Tenant::query()->whereKey(1)->update(['billing_plan' => 'enterprise']);
        Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);

        return $user->fresh();
    }
}
