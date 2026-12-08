<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Document;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;
use App\Models\User;
use App\Support\ProjectCostCalculator;
use Database\Seeders\PublicDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CostLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_material_invoice_lifecycle_is_mirrored_in_the_ledger(): void
    {
        [$project, $phase] = $this->seedProject();

        $invoice = MaterialInvoice::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'material_id' => $this->material()->id,
            'invoice_no' => 'L-1',
            'issue_date' => now()->toDateString(),
            'amount_net' => 1000,
            'amount_vat' => 210,
            'amount_total' => 1210,
            'payment_status' => 'unpaid',
        ]);

        $entry = $this->entryFor($invoice);
        $this->assertSame(1000.0, (float) $entry->amount_net);
        $this->assertSame(CostEntry::CATEGORY_MATERIALS, $entry->category);
        $this->assertSame($phase->id, (int) $entry->phase_id);
        $this->assertSame(1, (int) $entry->tenant_id);

        $invoice->update(['amount_net' => 1500]);
        $this->assertSame(1500.0, (float) $this->entryFor($invoice)->amount_net);

        $invoice->update(['payment_status' => 'cancelled']);
        $this->assertNull($this->entryFor($invoice));

        $invoice->update(['payment_status' => 'paid']);
        $this->assertNotNull($this->entryFor($invoice));

        $invoice->delete();
        $this->assertNull($this->entryFor($invoice));

        $invoice->restore();
        $this->assertNotNull($this->entryFor($invoice));
    }

    public function test_only_invoice_documents_enter_the_ledger(): void
    {
        [$project, $phase] = $this->seedProject();

        $document = Document::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'stage_id' => $phase->id,
            'title' => 'Contract',
            'type' => 'contract',
            'amount' => 50000,
            'issued_at' => now()->toDateString(),
            'payment_status' => 'unpaid',
        ]);

        $this->assertNull($this->entryFor($document));

        $document->update(['type' => 'invoice', 'amount' => 1210, 'type_data' => ['tva_pct' => 21]]);
        $entry = $this->entryFor($document);
        $this->assertSame(1000.0, (float) $entry->amount_net);
        $this->assertSame(210.0, (float) $entry->vat_amount);
        $this->assertSame(CostEntry::CATEGORY_SUBCONTRACTORS, $entry->category);

        $document->update(['type' => 'offer']);
        $this->assertNull($this->entryFor($document));
    }

    public function test_timesheet_follows_the_staff_plan_rate_phase_and_deletion(): void
    {
        [$project, $phase] = $this->seedProject();
        $otherPhase = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Alta etapa', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0]);

        $plan = SiteStaffPlan::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'specialty' => 'Zidari',
            'planned_headcount' => 2,
            'hourly_rate' => 40,
            'risk_level' => 'low',
        ]);

        $entry = SiteStaffTimeEntry::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'staff_plan_id' => $plan->id,
            'entry_date' => now()->toDateString(),
            'hours_worked' => 10,
        ]);

        $this->assertSame(400.0, (float) $this->entryFor($entry)->amount_net);

        $plan->update(['hourly_rate' => 50, 'phase_id' => $otherPhase->id]);
        $ledger = $this->entryFor($entry);
        $this->assertSame(500.0, (float) $ledger->amount_net);
        $this->assertSame($otherPhase->id, (int) $ledger->phase_id);

        $plan->delete();
        $this->assertSame(0, CostEntry::query()->where('category', CostEntry::CATEGORY_LABOR)->count());
    }

    public function test_rebuild_restores_missing_rows_and_removes_orphans(): void
    {
        $this->seed(PublicDemoSeeder::class);

        $projects = Project::query()->get();
        $before = $projects->mapWithKeys(fn (Project $project) => [$project->id => ProjectCostCalculator::actualCosts($project)]);

        // Simulate drift: rows lost, plus a row whose source never existed.
        $anyProject = $projects->first();
        DB::table('cost_entries')->where('category', CostEntry::CATEGORY_MATERIALS)->delete();
        DB::table('cost_entries')->insert([
            'tenant_id' => $anyProject->tenant_id,
            'project_id' => $anyProject->id,
            'category' => CostEntry::CATEGORY_MATERIALS,
            'source_type' => MaterialInvoice::class,
            'source_id' => 999999,
            'amount_net' => 123456,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('costs:rebuild-ledger')->assertSuccessful();

        foreach ($projects as $project) {
            $this->assertSame($before[$project->id], ProjectCostCalculator::actualCosts($project), $project->name);
            // The ledger agrees with a calculation straight from the source tables.
            $this->assertSame(ProjectCostCalculator::actualCostsFromSources($project), ProjectCostCalculator::actualCosts($project), $project->name);
        }

        $this->assertSame(0, CostEntry::query()->where('source_id', 999999)->count());
    }

    public function test_rolled_back_change_leaves_no_ledger_row(): void
    {
        [$project, $phase] = $this->seedProject();

        try {
            DB::transaction(function () use ($project, $phase): void {
                Document::create([
                    'tenant_id' => 1,
                    'project_id' => $project->id,
                    'stage_id' => $phase->id,
                    'title' => 'Factura anulata prin rollback',
                    'type' => 'invoice',
                    'amount' => 1000,
                    'issued_at' => now()->toDateString(),
                    'payment_status' => 'unpaid',
                ]);

                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, CostEntry::query()->count());
    }

    private function entryFor($source): ?CostEntry
    {
        return CostEntry::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->first();
    }

    private function material(): Material
    {
        return Material::create(['tenant_id' => 1, 'code' => 'LED-' . uniqid(), 'name' => 'Material', 'category' => 'X', 'unit' => 'buc', 'unit_price' => 1, 'active' => true]);
    }

    private function seedProject(): array
    {
        $user = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1]);
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Proiect registru', 'status' => 'active']);
        $phase = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Etapa', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 10]);

        return [$project, $phase];
    }
}
