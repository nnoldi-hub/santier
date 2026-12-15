<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contractor;
use App\Models\Document;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\User;
use App\Support\AccountantExport;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AccountantExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_month_rows_carry_site_phase_and_amounts(): void
    {
        [, $hala, $structura, $bloc] = $this->scenario();

        $rows = AccountantExport::rows(1, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertSame(['F-1', 'NC-1', 'S-7'], $rows->pluck('number')->all());
        $first = $rows->first();
        $this->assertSame('Hala', $first['project']);
        $this->assertSame('Structura', $first['phase']);
        $this->assertSame(1000.0, $first['net']);
        $this->assertSame(1210.0, $first['total']);
        $this->assertSame('e-Factura', $first['source']);

        $credit = $rows->firstWhere('number', 'NC-1');
        $this->assertSame('Storno materiale', $credit['type']);
        $this->assertSame(-200.0, $credit['net']);

        // Subcontractor invoice entered with VAT: net and VAT split.
        $document = $rows->firstWhere('number', 'S-7');
        $this->assertSame('Factura subcontractor', $document['type']);
        $this->assertSame('Bloc', $document['project']);
        $this->assertSame(5000.0, $document['net']);
        $this->assertSame(1050.0, $document['vat']);
        $this->assertSame('Subcontractori', $document['category']);
    }

    public function test_download_is_an_excel_with_totals_per_site(): void
    {
        [$user] = $this->scenario();

        $response = $this->actingAs($user)->get(route('material-invoices.accountant-export', ['luna' => '2026-11']));
        $response->assertOk();
        $this->assertStringContainsString('costuri-santiere-2026-11.xlsx', (string) $response->headers->get('content-disposition'));

        $path = tempnam(sys_get_temp_dir(), 'acc') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);

        $this->assertSame('Data', $book->getSheet(0)->getCell('A4')->getValue());
        $this->assertSame('F-1', $book->getSheet(0)->getCell('C5')->getValue());

        $summary = $book->getSheetByName('Total pe santiere')->toArray(null, true, false, false);
        $this->assertSame(['Santier (centru de cost)', 'Cod centru cost', 'Materiale', 'Manopera', 'Subcontractori', 'Utilaje', 'Alte costuri', 'Total fara TVA', 'Randuri'], $summary[0]);
        $this->assertSame(['Bloc', 0, 0, 5000, 0, 0, 5000, 1], [$summary[1][0], (int) $summary[1][2], (int) $summary[1][3], (int) $summary[1][4], (int) $summary[1][5], (int) $summary[1][6], (int) $summary[1][7], (int) $summary[1][8]]);
        $this->assertSame(['Hala', 800], [$summary[2][0], (int) $summary[2][7]]);
    }

    public function test_invalid_month_is_refused(): void
    {
        [$user] = $this->scenario();

        $this->actingAs($user)->get(route('material-invoices.accountant-export', ['luna' => 'noiembrie']))->assertSessionHasErrors('luna');
    }

    private function scenario(): array
    {
        $user = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now(), 'billing_plan' => 'pro']);
        $this->seed(IamSeeder::class);
        $user = $user->fresh();
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $hala = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Hala', 'status' => 'active']);
        $bloc = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Bloc', 'status' => 'active']);
        $structura = ProjectPhase::create(['project_id' => $hala->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 20, 'order' => 1]);
        $contractor = Contractor::create(['tenant_id' => 1, 'name' => 'Finisaje SRL', 'type' => Contractor::TYPE_SUBCONTRACTOR, 'active' => true]);

        $invoice = fn (array $attributes) => MaterialInvoice::create($attributes + [
            'tenant_id' => 1, 'project_id' => $hala->id, 'supplier_name' => 'Furnizor', 'supplier_cui' => '12345678', 'payment_status' => 'unpaid',
        ]);
        $invoice(['phase_id' => $structura->id, 'invoice_no' => 'F-1', 'issue_date' => '2026-11-05', 'amount_net' => 1000, 'amount_vat' => 210, 'amount_total' => 1210, 'source' => MaterialInvoice::SOURCE_EFACTURA_XML]);
        $invoice(['invoice_no' => 'NC-1', 'issue_date' => '2026-11-20', 'amount_net' => -200, 'amount_vat' => -42, 'amount_total' => -242]);
        $invoice(['invoice_no' => 'F-ANULATA', 'issue_date' => '2026-11-10', 'amount_net' => 999, 'amount_vat' => 0, 'amount_total' => 999, 'payment_status' => 'cancelled']);
        $invoice(['invoice_no' => 'F-DECEMBRIE', 'issue_date' => '2026-12-02', 'amount_net' => 500, 'amount_vat' => 105, 'amount_total' => 605]);

        Document::create([
            'tenant_id' => 1, 'project_id' => $bloc->id, 'contractor_id' => $contractor->id, 'type' => 'invoice', 'title' => 'Factura finisaje',
            'invoice_number' => 'S-7', 'amount' => 6050, 'issued_at' => '2026-11-25', 'payment_status' => 'unpaid', 'type_data' => ['tva_pct' => 21],
        ]);

        return [$user, $hala, $structura, $bloc];
    }
}
