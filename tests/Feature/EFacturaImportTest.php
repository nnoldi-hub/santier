<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CostEntry;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\Supplier;
use App\Models\SupplierProductMapping;
use App\Models\Tenant;
use App\Models\TenantCompany;
use App\Models\User;
use App\Support\EFactura\EFacturaParseException;
use App\Support\EFactura\SupplierProductMatcher;
use App\Support\EFactura\UblInvoiceParser;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class EFacturaImportTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/efactura/' . $name);
    }

    public function test_parser_reads_invoice_header_totals_and_lines(): void
    {
        $invoice = UblInvoiceParser::parseFile($this->fixture('factura-materiale.xml'));

        $this->assertSame('invoice', $invoice['document_type']);
        $this->assertSame('MAT-2026-0457', $invoice['invoice_no']);
        $this->assertSame('2026-11-24', $invoice['issue_date']);
        $this->assertSame('2026-12-24', $invoice['due_date']);
        $this->assertSame(['name' => 'Materiale Constructii Test SRL', 'cui' => '12345678'], $invoice['supplier']);
        $this->assertSame(['net' => 10000.0, 'vat' => 2100.0, 'total' => 12100.0], $invoice['totals']);
        $this->assertCount(3, $invoice['lines']);

        $rebar = $invoice['lines'][1];
        $this->assertSame('OB-PC52-12', $rebar['supplier_code']);
        $this->assertSame('kg', $rebar['unit']);
        // Price given per 100 kg (BaseQuantity) becomes a price per kg.
        $this->assertSame(2.5, $rebar['unit_price']);
        $this->assertSame(3750.0, $rebar['amount_net']);
    }

    public function test_packaging_unit_codes_are_translated(): void
    {
        $xml = str_replace('unitCode="H87">1</cbc:InvoicedQuantity>', 'unitCode="XPP">1</cbc:InvoicedQuantity>', file_get_contents($this->fixture('factura-materiale.xml')));

        $this->assertSame('buc', UblInvoiceParser::parseXml($xml)['lines'][2]['unit']);
    }

    public function test_edit_form_receives_dates_in_the_format_date_inputs_accept(): void
    {
        Storage::fake('local');
        [$user, $project] = $this->seedContext();
        $invoice = $this->importFixture($user, $project, 'factura-materiale.xml');

        $this->actingAs($user)->get(route('material-invoices.edit', $invoice))
            ->assertInertia(fn (Assert $page) => $page
                ->where('invoice.issue_date', '2026-11-24')
                ->where('invoice.due_date', '2026-12-24'));
    }

    public function test_parser_reads_credit_notes_as_negative_amounts(): void
    {
        $note = UblInvoiceParser::parseFile($this->fixture('nota-credit.xml'));

        $this->assertSame('credit_note', $note['document_type']);
        $this->assertSame(-600.0, $note['totals']['net']);
        $this->assertSame(-726.0, $note['totals']['total']);
        $this->assertSame(-20.0, $note['lines'][0]['quantity']);
        $this->assertSame('2026-12-28', $note['due_date']);
    }

    public function test_parser_reads_the_spv_zip_and_skips_the_signature_file(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'efactura') . '.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('semnatura_4567890123.xml', '<?xml version="1.0"?><Signature xmlns="http://www.w3.org/2000/09/xmldsig#"/>');
        $zip->addFromString('4567890123.xml', file_get_contents($this->fixture('factura-materiale.xml')));
        $zip->close();

        $invoice = UblInvoiceParser::parseFile($zipPath);

        $this->assertSame('MAT-2026-0457', $invoice['invoice_no']);
        @unlink($zipPath);
    }

    public function test_parser_rejects_files_that_are_not_e_factura(): void
    {
        $this->expectException(EFacturaParseException::class);
        UblInvoiceParser::parseXml('<?xml version="1.0"?><Comanda><Numar>1</Numar></Comanda>');
    }

    public function test_parser_does_not_expand_external_entities(): void
    {
        $secret = tempnam(sys_get_temp_dir(), 'secret');
        file_put_contents($secret, 'PAROLA-SECRETA');

        $xml = str_replace(
            '<cbc:ID>MAT-2026-0457</cbc:ID>',
            '<cbc:ID>&xxe;</cbc:ID>',
            file_get_contents($this->fixture('factura-materiale.xml'))
        );
        $xml = str_replace('<?xml version="1.0" encoding="UTF-8"?>', '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE Invoice [<!ENTITY xxe SYSTEM "file://' . $secret . '">]>', $xml);

        try {
            $invoice = UblInvoiceParser::parseXml($xml);
            $this->assertStringNotContainsString('PAROLA-SECRETA', json_encode($invoice));
        } catch (EFacturaParseException) {
            $this->assertTrue(true, 'Rejected outright is also safe.');
        } finally {
            @unlink($secret);
        }
    }

    public function test_full_import_creates_invoice_lines_supplier_cost_and_learns_mappings(): void
    {
        Storage::fake('local');
        [$user, $project, $phase] = $this->seedContext();

        $cement = Material::create(['tenant_id' => 1, 'code' => 'M-CIM', 'name' => 'Ciment CEM II', 'category' => 'Structura', 'unit' => 'sac', 'unit_price' => 30, 'active' => true]);
        $rebar = Material::create(['tenant_id' => 1, 'code' => 'M-OB', 'name' => 'Otel beton PC52', 'category' => 'Structura', 'unit' => 'kg', 'unit_price' => 2.5, 'active' => true]);

        $preview = $this->previewFixture($user, 'factura-materiale.xml');

        $preview->assertOk();
        $token = null;
        $preview->assertInertia(function (Assert $page) use ($cement, $rebar, &$token): void {
            $page->component('MaterialInvoices/Import')
                ->where('preview.invoice.invoice_no', 'MAT-2026-0457')
                ->where('preview.problems', [])
                ->where('preview.suggestions.1.material_id', $cement->id)
                ->where('preview.suggestions.1.match', SupplierProductMatcher::MATCH_SIMILAR)
                ->where('preview.suggestions.2.material_id', $rebar->id)
                ->where('preview.suggestions.3.material_id', null);
            $token = $page->toArray()['props']['preview']['token'];
        });

        $this->actingAs($user)->post(route('material-invoices.import.store'), [
            'token' => $token,
            'project_id' => $project->id,
            'phase_id' => $phase->id,
            'payment_status' => 'unpaid',
            'line_materials' => [1 => $cement->id, 2 => $rebar->id, 3 => null],
        ])->assertRedirect();

        $invoice = MaterialInvoice::query()->where('invoice_no', 'MAT-2026-0457')->firstOrFail();
        $this->assertSame(MaterialInvoice::SOURCE_EFACTURA_XML, $invoice->source);
        $this->assertSame('12345678', $invoice->supplier_cui);
        $this->assertSame(10000.0, (float) $invoice->amount_net);
        $this->assertSame(3, $invoice->lines()->count());
        $this->assertTrue(Storage::disk('local')->exists($invoice->original_file_path));

        // The supplier was created from the invoice.
        $supplier = Supplier::query()->where('cui', '12345678')->firstOrFail();
        $this->assertSame('Materiale Constructii Test SRL', $supplier->name);
        $this->assertSame($supplier->id, (int) $invoice->supplier_id);

        // The cost reached the ledger and cost tracking.
        $this->assertSame(10000.0, (float) CostEntry::query()->where('source_id', $invoice->id)->value('amount_net'));
        $this->assertSame(10000.0, ProjectCostCalculator::actualCosts($project, $phase->id)['materials']);

        // The confirmed lines are remembered; the next invoice suggests them by code.
        $this->assertSame(2, SupplierProductMapping::query()->count());
        $next = SupplierProductMatcher::suggestForLines(1, '12345678', [
            ['line_no' => 1, 'supplier_code' => 'CIM-425-40', 'description' => 'Ciment saci 40 kg - alt nume'],
        ]);
        $this->assertSame($cement->id, $next[1]['material_id']);
        $this->assertSame(SupplierProductMatcher::MATCH_CODE, $next[1]['match']);
    }

    public function test_invoice_addressed_to_another_company_is_blocked(): void
    {
        Storage::fake('local');
        [$user] = $this->seedContext();

        // The fixture invoice is addressed to CUI 87654321.
        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma mea', 'cui' => 'RO38486600']);

        $this->previewFixture($user, 'factura-materiale.xml')
            ->assertInertia(fn (Assert $page) => $page
                ->where('preview.problems.0', fn ($message) => str_contains($message, 'Constructii Client Test SRL') && str_contains($message, '87654321'))
                ->where('preview.warnings', []));
    }

    public function test_invoice_addressed_to_one_of_the_account_companies_passes(): void
    {
        Storage::fake('local');
        [$user] = $this->seedContext();

        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma mea', 'cui' => '38486600']);
        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma din grup', 'cui' => 'RO 87654321']);

        $this->previewFixture($user, 'factura-materiale.xml')
            ->assertInertia(fn (Assert $page) => $page->where('preview.problems', [])->where('preview.warnings', []));
    }

    public function test_without_company_cui_the_import_warns_but_does_not_block(): void
    {
        Storage::fake('local');
        [$user] = $this->seedContext();

        $this->previewFixture($user, 'factura-materiale.xml')
            ->assertInertia(fn (Assert $page) => $page
                ->where('preview.problems', [])
                ->where('preview.warnings.0', fn ($message) => str_contains($message, 'Firme si CUI')));
    }

    public function test_duplicate_preview_links_to_the_existing_invoice(): void
    {
        Storage::fake('local');
        [$user, $project] = $this->seedContext();
        $existing = $this->importFixture($user, $project, 'factura-materiale.xml');

        $this->previewFixture($user, 'factura-materiale.xml')
            ->assertInertia(fn (Assert $page) => $page->where('preview.duplicate_invoice_id', $existing->id));
    }

    public function test_the_same_invoice_cannot_be_imported_twice(): void
    {
        Storage::fake('local');
        [$user, $project] = $this->seedContext();

        $this->importFixture($user, $project, 'factura-materiale.xml');

        $preview = $this->previewFixture($user, 'factura-materiale.xml');

        $preview->assertInertia(fn (Assert $page) => $page->where('preview.problems.0', fn ($message) => str_contains($message, 'deja inregistrata')));
        $this->assertSame(1, MaterialInvoice::query()->count());
    }

    public function test_a_credit_note_reduces_the_project_cost(): void
    {
        Storage::fake('local');
        [$user, $project] = $this->seedContext();

        $this->importFixture($user, $project, 'factura-materiale.xml');
        $this->importFixture($user, $project, 'nota-credit.xml');

        $this->assertSame(9400.0, ProjectCostCalculator::actualCosts($project)['materials']);
    }

    public function test_invoices_in_another_currency_are_blocked(): void
    {
        Storage::fake('local');
        [$user] = $this->seedContext();

        $xml = str_replace(
            ['<cbc:DocumentCurrencyCode>RON</cbc:DocumentCurrencyCode>', 'currencyID="RON"'],
            ['<cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>', 'currencyID="EUR"'],
            file_get_contents($this->fixture('factura-materiale.xml'))
        );

        $upload = $this->actingAs($user)->post(route('material-invoices.import.upload'), [
            'file' => UploadedFile::fake()->createWithContent('factura-eur.xml', $xml),
        ]);
        $preview = $this->actingAs($user)->get($upload->headers->get('Location'));

        $preview->assertInertia(fn (Assert $page) => $page->where('preview.problems.0', fn ($message) => str_contains($message, 'EUR')));
    }

    public function test_another_tenants_project_and_original_file_are_out_of_reach(): void
    {
        Storage::fake('local');
        [$user, $project] = $this->seedContext();
        $invoice = $this->importFixture($user, $project, 'factura-materiale.xml');

        Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt client', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $intruder = User::factory()->create(['tenant_id' => 2, 'current_tenant_id' => 2, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);

        $this->actingAs($intruder)->get(route('material-invoices.original', $invoice))->assertNotFound();
        $this->actingAs($user)->get(route('material-invoices.original', $invoice))->assertOk();
    }

    private function importFixture(User $user, Project $project, string $fixture): MaterialInvoice
    {
        $token = $this->previewFixture($user, $fixture)->viewData('page')['props']['preview']['token'];

        $this->actingAs($user)->post(route('material-invoices.import.store'), [
            'token' => $token,
            'project_id' => $project->id,
            'payment_status' => 'unpaid',
            'line_materials' => [],
        ])->assertRedirect();

        return MaterialInvoice::query()->latest('id')->firstOrFail();
    }

    /**
     * Upload, then follow the redirect to the preview page, as the browser does.
     */
    private function previewFixture(User $user, string $fixture)
    {
        $upload = $this->actingAs($user)->post(route('material-invoices.import.upload'), [
            'file' => $this->upload($fixture),
        ]);
        $upload->assertRedirect();

        return $this->actingAs($user)->get($upload->headers->get('Location'));
    }

    public function test_a_failed_confirmation_returns_to_the_preview_with_errors(): void
    {
        Storage::fake('local');
        [$user] = $this->seedContext();

        $previewUrl = $this->actingAs($user)->post(route('material-invoices.import.upload'), [
            'file' => $this->upload('factura-materiale.xml'),
        ])->headers->get('Location');
        $token = basename(parse_url($previewUrl, PHP_URL_PATH));

        // No project chosen: validation fails and the user lands back on the
        // preview page (a GET page), not on a 405 error.
        $this->actingAs($user)
            ->from($previewUrl)
            ->post(route('material-invoices.import.store'), ['token' => $token, 'payment_status' => 'unpaid'])
            ->assertRedirect($previewUrl)
            ->assertSessionHasErrors('project_id');

        $this->actingAs($user)->get($previewUrl)->assertOk();
    }

    private function upload(string $fixture): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($fixture, file_get_contents($this->fixture($fixture)));
    }

    private function seedContext(): array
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
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Proiect import', 'status' => 'active']);
        $phase = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 20]);

        return [$user, $project, $phase];
    }
}
