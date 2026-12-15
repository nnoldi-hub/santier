<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\EFacturaInboxMessage;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\SiteStockMovement;
use App\Models\SupplierProductMapping;
use App\Models\TenantCompany;
use App\Models\User;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CostStartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_uploaded_invoices_are_listed_for_allocation_and_duplicates_recognised(): void
    {
        $user = $this->admin();

        $this->actingAs($user)->post(route('start.upload'), [
            'files' => [$this->xml('a.xml'), $this->xml('b.xml', 'MAT-2026-0999'), UploadedFile::fake()->createWithContent('rau.xml', '<nu-e-factura/>')],
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame(2, EFacturaInboxMessage::query()->where('status', EFacturaInboxMessage::STATUS_NEW)->count());
        $this->assertSame(1, EFacturaInboxMessage::query()->where('status', EFacturaInboxMessage::STATUS_ERROR)->count());
        $message = EFacturaInboxMessage::query()->where('invoice_no', 'MAT-2026-0457')->firstOrFail();
        $this->assertSame('87654321', $message->cui);
        $this->assertStringStartsWith('upload-', $message->anaf_id);

        $this->actingAs($user)->get(route('start.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Start/Index')
                ->where('counts.to_allocate', 2)
                ->where('counts.errors', 1)
                ->where('invoices.0.from_spv', false)
                ->where('invoices.0.other_customer', false));
    }

    public function test_sites_are_created_from_a_list_of_names(): void
    {
        $user = $this->admin();
        \App\Models\Tenant::query()->whereKey(1)->update(['billing_plan' => 'enterprise']);
        Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'name' => 'Bloc A', 'status' => 'active']);

        $this->actingAs($user)->post(route('start.projects'), ['names' => "Bloc A\nHala Chitila\n\n  Hala Chitila  \nVila Otopeni"])
            ->assertRedirect()->assertSessionHas('success', '2 santiere adaugate.');

        $this->assertSame(['Bloc A', 'Hala Chitila', 'Vila Otopeni'], Project::query()->orderBy('name')->pluck('name')->all());
    }

    public function test_allocation_imports_invoices_on_sites_with_confirmed_materials(): void
    {
        $user = $this->admin();
        $project = Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'name' => 'Hala Chitila', 'status' => 'active']);
        $cement = Material::create(['tenant_id' => 1, 'code' => 'CIM', 'name' => 'Ciment', 'category' => 'Structura', 'unit' => 'sac', 'unit_price' => 30, 'active' => true]);
        // Confirmed earlier for this supplier: the cement line gets its material.
        SupplierProductMapping::create(['tenant_id' => 1, 'supplier_cui' => '12345678', 'supplier_code' => 'CIM-425-40', 'description_key' => 'ciment', 'material_id' => $cement->id, 'times_confirmed' => 1, 'last_confirmed_at' => now()]);

        $this->actingAs($user)->post(route('start.upload'), ['files' => [$this->xml('a.xml')]]);
        $message = EFacturaInboxMessage::query()->firstOrFail();

        $this->actingAs($user)->post(route('start.allocate'), ['rows' => [['message_id' => $message->id, 'project_id' => $project->id]]])
            ->assertRedirect()->assertSessionHas('success', '1 factura pusa pe santiere.');

        $invoice = MaterialInvoice::query()->firstOrFail();
        $this->assertSame($project->id, (int) $invoice->project_id);
        $this->assertSame(EFacturaInboxMessage::STATUS_IMPORTED, $message->fresh()->status);
        $this->assertSame($invoice->id, (int) $message->fresh()->material_invoice_id);
        $this->assertSame($cement->id, (int) $invoice->lines()->where('supplier_code', 'CIM-425-40')->value('material_id'));
        // Only the mapped line goes on the site stock.
        $this->assertSame(1, SiteStockMovement::query()->where('type', 'receipt')->count());

        $this->actingAs($user)->get(route('start.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.to_allocate', 0)
                ->where('projects.0.cost', fn ($cost) => (float) $cost === (float) $invoice->amount_net));
    }

    public function test_invoices_for_another_company_are_flagged_and_not_imported(): void
    {
        $user = $this->admin(companyCui: '11111111');
        $project = Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'name' => 'Hala', 'status' => 'active']);
        $this->actingAs($user)->post(route('start.upload'), ['files' => [$this->xml('a.xml')]]);
        $message = EFacturaInboxMessage::query()->firstOrFail();

        $this->actingAs($user)->get(route('start.index'))
            ->assertInertia(fn (Assert $page) => $page->where('invoices.0.other_customer', true));

        $this->actingAs($user)->post(route('start.allocate'), ['rows' => [['message_id' => $message->id, 'project_id' => $project->id]]])
            ->assertSessionHas('error');
        $this->assertSame(0, MaterialInvoice::query()->count());
    }

    public function test_plan_project_limit_applies_to_quick_creation(): void
    {
        $user = $this->admin();
        \App\Models\Tenant::query()->whereKey(1)->update(['billing_plan' => 'free']);
        $limit = \App\Support\PricingPlan::projectLimit($user->fresh());
        $this->assertNotNull($limit);

        $names = implode("\n", array_map(fn ($i) => 'Santier ' . $i, range(1, $limit + 2)));
        $this->actingAs($user)->post(route('start.projects'), ['names' => $names])->assertSessionHas('error');
        $this->assertSame($limit, Project::query()->count());
    }

    public function test_a_project_of_another_account_is_refused(): void
    {
        $user = $this->admin();
        \App\Models\Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $foreign = Project::withoutGlobalScopes()->create(['tenant_id' => 2, 'created_by' => $user->id, 'name' => 'Strain', 'status' => 'active']);
        $this->actingAs($user)->post(route('start.upload'), ['files' => [$this->xml('a.xml')]]);
        $message = EFacturaInboxMessage::query()->firstOrFail();

        $this->actingAs($user)->post(route('start.allocate'), ['rows' => [['message_id' => $message->id, 'project_id' => $foreign->id]]])
            ->assertSessionHasErrors('rows.0.project_id');
    }

    public function test_connecting_anaf_from_the_start_page_returns_there(): void
    {
        config(['services.anaf.client_id' => 'c', 'services.anaf.client_secret' => 's']);
        $user = $this->admin();

        $this->actingAs($user)->get(route('anaf.connect', ['inapoi' => 'start']))->assertRedirect();
        $this->actingAs($user)->get(route('anaf.callback', ['state' => 'gresit', 'code' => 'x']))
            ->assertRedirect(route('start.index'));
    }

    public function test_an_admin_finishing_onboarding_lands_on_the_start_page(): void
    {
        $user = $this->admin();
        $user->forceFill(['onboarding_completed_at' => null, 'onboarding_step' => 3])->save();

        $this->actingAs($user)->post(route('onboarding.step3'), ['team_name' => 'Echipa 1'])
            ->assertRedirect(route('start.index'));
    }

    private function xml(string $name, ?string $invoiceNo = null): UploadedFile
    {
        $content = file_get_contents(base_path('tests/Fixtures/efactura/factura-materiale.xml'));
        if ($invoiceNo) {
            $content = str_replace('<cbc:ID>MAT-2026-0457</cbc:ID>', '<cbc:ID>' . $invoiceNo . '</cbc:ID>', $content);
        }

        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function admin(string $companyCui = '87654321'): User
    {
        $user = User::factory()->create([
            'tenant_id' => 1,
            'current_tenant_id' => 1,
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);
        $this->seed(IamSeeder::class);
        TenantCompany::create(['tenant_id' => 1, 'name' => 'Firma mea', 'cui' => $companyCui]);
        Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);

        return $user->fresh();
    }
}
