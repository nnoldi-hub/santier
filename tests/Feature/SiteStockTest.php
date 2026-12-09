<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\MaterialInvoiceLine;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\SiteStockMovement;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use App\Support\SiteStock;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SiteStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_lines_with_a_material_enter_the_site_stock(): void
    {
        [, $project, , , $cement] = $this->scenario();
        $invoice = $this->invoice($project, [[$cement, 100, 'sac', 30], [null, 1, 'buc', 250]]);

        // Only the line with a material counts; the transport line does not.
        $this->assertSame(1, SiteStockMovement::query()->count());
        $row = SiteStock::rows($project)[0];
        $this->assertSame(100.0, $row['received']);
        $this->assertSame(100.0, $row['on_site']);
        $this->assertSame(30.0, $row['average_price']);
        $this->assertSame(3000.0, $row['on_site_value']);

        // A second invoice at another price: weighted average.
        $this->invoice($project, [[$cement, 50, 'sac', 36]]);
        $this->assertSame(32.0, SiteStock::rows($project)[0]['average_price']);

        // Cancelled invoice: its receipt goes away.
        $invoice->update(['payment_status' => 'cancelled']);
        $this->assertSame(50.0, SiteStock::rows($project)[0]['on_site']);
    }

    public function test_credit_notes_deleted_and_moved_invoices_follow_the_stock(): void
    {
        [, $project, , , $cement] = $this->scenario();
        $other = $this->project('Alt santier');

        $invoice = $this->invoice($project, [[$cement, 100, 'sac', 30]]);
        $this->invoice($project, [[$cement, -10, 'sac', 30]]);
        $this->assertSame(90.0, SiteStock::rows($project)[0]['on_site']);

        $invoice->update(['project_id' => $other->id]);
        $this->assertSame(-10.0, SiteStock::rows($project)[0]['on_site']);
        $this->assertSame(100.0, SiteStock::rows($other)[0]['on_site']);

        $invoice->delete();
        $this->assertSame([], SiteStock::rows($other));

        $invoice->restore();
        $this->assertSame(100.0, SiteStock::rows($other)[0]['on_site']);

        $invoice->forceDelete();
        $this->assertSame([], SiteStock::rows($other));
    }

    public function test_different_units_stay_on_separate_rows(): void
    {
        [, $project, , , $cement] = $this->scenario();
        $cable = Material::create(['tenant_id' => 1, 'code' => 'CAB', 'name' => 'Cablu', 'category' => 'Electric', 'unit' => 'm', 'unit_price' => 7, 'active' => true]);
        $this->invoice($project, [[$cable, 0.015, 'km', 6990], [$cable, 20, 'M', 7.5]]);

        $rows = collect(SiteStock::rows($project));
        $this->assertCount(2, $rows);
        $this->assertSame(['km', 'm'], $rows->pluck('unit')->sort()->values()->all());
    }

    public function test_bon_de_consum_records_consumption_per_phase_at_the_average_price(): void
    {
        [$user, $project, $structura, , $cement] = $this->scenario();
        $this->invoice($project, [[$cement, 100, 'sac', 30]]);

        $this->actingAs($user)->post(route('projects.stock.consume', $project), [
            'phase_id' => $structura->id,
            'date' => '2026-12-09',
            'rows' => [['material_id' => $cement->id, 'unit' => 'sac', 'quantity' => 40]],
        ])->assertRedirect()->assertSessionHas('success');

        $row = SiteStock::rows($project)[0];
        $this->assertSame(40.0, $row['consumed']);
        $this->assertSame(60.0, $row['on_site']);
        $this->assertSame(1200.0, $row['consumed_value']);
        $this->assertSame([$structura->id => 1200.0], SiteStock::consumedByPhase($project));

        // Consumption does not change the project cost: the invoice counts.
        $this->assertSame(3000.0, ProjectCostCalculator::actualCosts($project)['total']);

        // More than on site: allowed, but flagged.
        $this->actingAs($user)->post(route('projects.stock.consume', $project), [
            'phase_id' => $structura->id,
            'date' => '2026-12-09',
            'rows' => [['material_id' => $cement->id, 'unit' => 'sac', 'quantity' => 80]],
        ])->assertRedirect();
        $this->assertTrue(SiteStock::rows($project)[0]['negative']);
        $this->assertSame(1, SiteStock::summary($project)['negative_count']);
    }

    public function test_a_phase_of_another_project_is_refused(): void
    {
        [$user, $project, , , $cement] = $this->scenario();
        $other = $this->project('Alt santier');
        $foreign = ProjectPhase::create(['project_id' => $other->id, 'name' => 'Alta', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0, 'order' => 1]);

        $this->actingAs($user)->post(route('projects.stock.consume', $project), [
            'phase_id' => $foreign->id,
            'date' => '2026-12-09',
            'rows' => [['material_id' => $cement->id, 'unit' => 'sac', 'quantity' => 1]],
        ])->assertSessionHasErrors('phase_id');
    }

    public function test_transfer_moves_material_and_its_cost_to_the_other_site(): void
    {
        [$user, $project, , , $cement] = $this->scenario();
        $other = $this->project('Alt santier');
        $this->invoice($project, [[$cement, 100, 'sac', 30]]);

        $this->actingAs($user)->post(route('projects.stock.move', $project), [
            'type' => 'transfer',
            'material_id' => $cement->id,
            'unit' => 'sac',
            'quantity' => 20,
            'date' => '2026-12-09',
            'target_project_id' => $other->id,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame(80.0, SiteStock::rows($project)[0]['on_site']);
        $this->assertSame(20.0, SiteStock::rows($other)[0]['on_site']);
        $this->assertSame(30.0, SiteStock::rows($other)[0]['average_price']);

        // 600 of cost moves with the material, in the ledger and from the sources alike.
        $this->assertSame(2400.0, ProjectCostCalculator::actualCosts($project)['total']);
        $this->assertSame(600.0, ProjectCostCalculator::actualCosts($other)['total']);
        $this->assertSame(ProjectCostCalculator::actualCostsFromSources($project), ProjectCostCalculator::actualCosts($project));
        $this->assertSame(ProjectCostCalculator::actualCostsFromSources($other), ProjectCostCalculator::actualCosts($other));

        // The nightly rebuild keeps the transfer.
        Artisan::call('costs:rebuild-ledger');
        $this->assertSame(600.0, ProjectCostCalculator::actualCosts($other)['total']);

        // Deleting one side deletes both, and the cost goes back.
        $out = SiteStockMovement::query()->where('type', SiteStockMovement::TYPE_TRANSFER_OUT)->firstOrFail();
        $this->actingAs($user)->delete(route('projects.stock.destroy', [$project, $out]))->assertRedirect();
        $this->assertSame(0, SiteStockMovement::query()->whereIn('type', SiteStockMovement::TRANSFER_TYPES)->count());
        $this->assertSame(3000.0, ProjectCostCalculator::actualCosts($project)['total']);
        $this->assertSame(0.0, ProjectCostCalculator::actualCosts($other)['total']);
    }

    public function test_return_lowers_the_stock_but_not_the_cost(): void
    {
        [$user, $project, , , $cement] = $this->scenario();
        $this->invoice($project, [[$cement, 100, 'sac', 30]]);

        $this->actingAs($user)->post(route('projects.stock.move', $project), [
            'type' => 'return', 'material_id' => $cement->id, 'unit' => 'sac', 'quantity' => 5, 'date' => '2026-12-09',
        ])->assertRedirect();

        $this->assertSame(95.0, SiteStock::rows($project)[0]['on_site']);
        $this->assertSame(3000.0, ProjectCostCalculator::actualCosts($project)['total']);
        $this->assertSame(150.0, SiteStock::summary($project)['returned_value']);
    }

    public function test_receipts_cannot_be_deleted_by_hand_and_are_rebuilt(): void
    {
        [$user, $project, , , $cement] = $this->scenario();
        $this->invoice($project, [[$cement, 100, 'sac', 30]]);
        $receipt = SiteStockMovement::query()->firstOrFail();

        $this->actingAs($user)->delete(route('projects.stock.destroy', [$project, $receipt]))->assertSessionHas('error');
        $this->assertSame(1, SiteStockMovement::query()->count());

        SiteStockMovement::query()->delete();
        Artisan::call('stock:rebuild-receipts');
        $this->assertSame(100.0, SiteStock::rows($project)[0]['on_site']);
    }

    public function test_stock_page_renders(): void
    {
        [$user, $project, , , $cement] = $this->scenario();
        $this->invoice($project, [[$cement, 100, 'sac', 30]]);

        $this->actingAs($user)->get(route('projects.stock.show', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Projects/Stock')
                ->where('rows.0.material', 'Ciment CEM II')
                ->where('summary.received_value', 3000)
                ->has('phases', 2)
                ->has('movements', 1)
                ->where('movements.0.deletable', false));

        $this->actingAs($user)->get(route('cost-tracking.show', $project))
            ->assertInertia(fn (Assert $page) => $page->where('stock.on_site_value', 3000));
    }

    /**
     * @param  array<int, array{0: ?Material, 1: float, 2: string, 3: float}>  $lines
     */
    private function invoice(Project $project, array $lines): MaterialInvoice
    {
        $net = array_sum(array_map(fn ($line) => $line[1] * $line[3], $lines));
        $invoice = MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $project->id, 'invoice_no' => 'F-' . uniqid(), 'supplier_name' => 'Furnizor',
            'issue_date' => '2026-12-01', 'amount_net' => $net, 'amount_vat' => round($net * 0.21, 2), 'amount_total' => round($net * 1.21, 2),
            'payment_status' => 'unpaid', 'source' => MaterialInvoice::SOURCE_EFACTURA_XML,
        ]);

        foreach ($lines as $index => [$material, $quantity, $unit, $price]) {
            MaterialInvoiceLine::create([
                'tenant_id' => 1, 'material_invoice_id' => $invoice->id, 'material_id' => $material?->id, 'line_no' => $index + 1,
                'description' => $material?->name ?? 'Transport', 'quantity' => $quantity, 'unit' => $unit, 'unit_price' => $price,
                'amount_net' => round($quantity * $price, 2), 'vat_pct' => 21,
            ]);
        }

        return $invoice->fresh();
    }

    private function project(string $name): Project
    {
        $user = User::query()->firstOrFail();
        $client = Client::query()->firstOrFail();

        return Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => $name, 'status' => 'active']);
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

        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Santier stoc', 'status' => 'active']);
        $structura = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 40, 'order' => 1]);
        $finisaje = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Finisaje', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0, 'order' => 2]);
        $cement = Material::create(['tenant_id' => 1, 'code' => 'M-CIM', 'name' => 'Ciment CEM II', 'category' => 'Structura', 'unit' => 'sac', 'unit_price' => 28, 'active' => true]);

        return [$user, $project, $structura, $finisaje, $cement];
    }
}
