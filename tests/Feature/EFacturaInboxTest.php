<?php

namespace Tests\Feature;

use App\Models\AnafConnection;
use App\Models\Client;
use App\Models\EFacturaInboxMessage;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\TenantCompany;
use App\Models\User;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class EFacturaInboxTest extends TestCase
{
    use RefreshDatabase;

    private const LIST_URL = 'https://api.anaf.ro/prod/FCTEL/rest/listaMesajeFactura*';

    private const DOWNLOAD_URL = 'https://api.anaf.ro/prod/FCTEL/rest/descarcare*';

    private const TOKEN_URL = 'https://logincert.anaf.ro/anaf-oauth2/v1/token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anaf.client_id' => 'client-test',
            'services.anaf.client_secret' => 'secret-test',
            'services.anaf.redirect' => 'https://modulia.test/anaf/callback',
            'services.anaf.environment' => 'prod',
        ]);
        Storage::fake('local');
    }

    public function test_connect_redirects_to_anaf_with_state_and_callback_stores_encrypted_tokens(): void
    {
        [$admin] = $this->seedContext();
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jwt-access', 'refresh_token' => 'jwt-refresh', 'expires_in' => 7776000]),
            self::LIST_URL => Http::response(['eroare' => 'Nu exista mesaje in ultimele 60 zile', 'titlu' => 'Lista Mesaje']),
        ]);

        $redirect = $this->actingAs($admin)->get(route('anaf.connect'));
        $location = $redirect->headers->get('Location');
        $this->assertStringStartsWith('https://logincert.anaf.ro/anaf-oauth2/v1/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('client-test', $query['client_id']);
        $this->assertSame('https://modulia.test/anaf/callback', $query['redirect_uri']);

        $this->actingAs($admin)->get(route('anaf.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertRedirect(route('material-invoices.inbox'))
            ->assertSessionHas('success');

        $connection = AnafConnection::query()->firstOrFail();
        $this->assertSame('jwt-access', $connection->access_token);
        $this->assertSame('jwt-refresh', $connection->refresh_token);
        $this->assertTrue($connection->expires_at->isAfter(now()->addDays(80)));
        // Stored encrypted, never in clear text.
        $this->assertStringNotContainsString('jwt-access', (string) DB::table('anaf_connections')->value('access_token'));

        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::TOKEN_URL
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'abc'
            && $request['redirect_uri'] === 'https://modulia.test/anaf/callback');
    }

    public function test_callback_with_a_wrong_state_is_refused(): void
    {
        [$admin] = $this->seedContext();
        Http::fake();

        $this->actingAs($admin)->get(route('anaf.connect'));
        $this->actingAs($admin)->get(route('anaf.callback', ['code' => 'abc', 'state' => 'altceva']))
            ->assertRedirect(route('material-invoices.inbox'))
            ->assertSessionHas('error');

        $this->assertSame(0, AnafConnection::query()->count());
        Http::assertNothingSent();
    }

    public function test_only_admins_connect(): void
    {
        $this->seedContext();
        $member = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);

        $this->actingAs($member)->get(route('anaf.connect'))->assertForbidden();
    }

    public function test_sync_lists_downloads_and_reads_received_invoices(): void
    {
        [$admin] = $this->seedContext();
        $this->connect();
        Http::fake([
            self::LIST_URL => Http::response($this->listResponse(['3001', '3002'])),
            self::DOWNLOAD_URL => Http::response($this->spvZip(), 200, ['Content-Type' => 'application/zip']),
        ]);

        Artisan::call('efactura:sync-inbox');

        $messages = EFacturaInboxMessage::query()->orderBy('anaf_id')->get();
        $this->assertCount(2, $messages);
        $first = $messages->first();
        $this->assertSame(EFacturaInboxMessage::STATUS_NEW, $first->status);
        $this->assertSame('12345678', $first->supplier_cui);
        $this->assertSame('Materiale Constructii Test SRL', $first->supplier_name);
        $this->assertSame('MAT-2026-0457', $first->invoice_no);
        $this->assertSame('87654321', $first->cui);
        $this->assertSame('2026-12-08 14:15', $first->anaf_created_at->timezone('Europe/Bucharest')->format('Y-m-d H:i'));
        Storage::disk('local')->assertExists($first->file_path);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'listaMesajeFactura')
            && $request['cif'] === '87654321' && $request['filtru'] === 'P' && (int) $request['zile'] === 60
            && $request->hasHeader('Authorization', 'Bearer jwt-access'));

        $this->assertNotNull(AnafConnection::query()->first()->last_synced_at);

        // A second run does not duplicate the messages.
        Artisan::call('efactura:sync-inbox');
        $this->assertSame(2, EFacturaInboxMessage::query()->count());

        $this->actingAs($admin)->get(route('material-invoices.inbox'))
            ->assertInertia(fn (Assert $page) => $page->component('MaterialInvoices/Inbox')
                ->where('counts.de-importat', 2)
                ->where('messages.data.0.invoice_no', 'MAT-2026-0457')
                ->missing('connection.access_token'));
    }

    public function test_import_from_inbox_opens_the_preview_and_marks_the_message_imported(): void
    {
        [$admin, $project] = $this->seedContext();
        $this->connect();
        Http::fake([
            self::LIST_URL => Http::response($this->listResponse(['3001'])),
            self::DOWNLOAD_URL => Http::response($this->spvZip()),
        ]);
        Artisan::call('efactura:sync-inbox');
        $message = EFacturaInboxMessage::query()->firstOrFail();

        $redirect = $this->actingAs($admin)->post(route('material-invoices.inbox.import', $message));
        $redirect->assertRedirect(route('material-invoices.import.show', $message->importToken()));

        $this->actingAs($admin)->get($redirect->headers->get('Location'))
            ->assertInertia(fn (Assert $page) => $page->component('MaterialInvoices/Import')
                ->where('preview.invoice.invoice_no', 'MAT-2026-0457')
                ->where('preview.problems', []));

        $this->actingAs($admin)->post(route('material-invoices.import.store'), [
            'token' => $message->importToken(),
            'project_id' => $project->id,
            'payment_status' => 'unpaid',
            'line_materials' => [],
        ])->assertRedirect();

        $invoice = MaterialInvoice::query()->latest('id')->firstOrFail();
        $message->refresh();
        $this->assertSame(EFacturaInboxMessage::STATUS_IMPORTED, $message->status);
        $this->assertSame($invoice->id, $message->material_invoice_id);
    }

    public function test_an_invoice_already_entered_is_marked_imported_at_download(): void
    {
        [, $project] = $this->seedContext();
        MaterialInvoice::create([
            'tenant_id' => 1,
            'project_id' => $project->id,
            'invoice_no' => 'MAT-2026-0457',
            'supplier_cui' => '12345678',
            'supplier_name' => 'Materiale Constructii Test SRL',
            'issue_date' => '2026-12-01',
            'amount_net' => 100,
            'amount_vat' => 21,
            'amount_total' => 121,
            'payment_status' => 'unpaid',
        ]);
        $this->connect();
        Http::fake([
            self::LIST_URL => Http::response($this->listResponse(['3001'])),
            self::DOWNLOAD_URL => Http::response($this->spvZip()),
        ]);

        Artisan::call('efactura:sync-inbox');

        $this->assertSame(EFacturaInboxMessage::STATUS_IMPORTED, EFacturaInboxMessage::query()->first()->status);
    }

    public function test_expiring_token_is_refreshed_before_the_call(): void
    {
        $this->seedContext();
        $this->connect(['expires_at' => now()->addHour()]);
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jwt-new', 'refresh_token' => 'jwt-refresh-2', 'expires_in' => 7776000]),
            self::LIST_URL => Http::response(['eroare' => 'Nu exista mesaje in ultimele 60 zile']),
        ]);

        Artisan::call('efactura:sync-inbox');

        $connection = AnafConnection::query()->first();
        $this->assertSame('jwt-new', $connection->access_token);
        $this->assertSame('jwt-refresh-2', $connection->refresh_token);
        $this->assertNull($connection->last_error);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::TOKEN_URL && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'jwt-refresh');
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'listaMesajeFactura') && $request->hasHeader('Authorization', 'Bearer jwt-new'));
    }

    public function test_refused_token_and_anaf_errors_are_shown_on_the_connection(): void
    {
        $this->seedContext();
        $this->connect();
        Http::fake([self::LIST_URL => Http::response('', 401)]);

        Artisan::call('efactura:sync-inbox');

        $this->assertStringContainsString('Conecteaza din nou', AnafConnection::query()->first()->last_error);
    }

    public function test_expired_download_becomes_an_error_and_can_be_retried(): void
    {
        [$admin] = $this->seedContext();
        $this->connect();
        Http::fake([
            self::LIST_URL => Http::response($this->listResponse(['3001'])),
            self::DOWNLOAD_URL => Http::response(['eroare' => 'Fisierul nu mai poate fi descarcat pentru ca a trecut perioada de 60 de zile', 'titlu' => 'Descarcare mesaj']),
        ]);

        Artisan::call('efactura:sync-inbox');
        $message = EFacturaInboxMessage::query()->first();
        $this->assertSame(EFacturaInboxMessage::STATUS_ERROR, $message->status);
        $this->assertStringContainsString('60 de zile', $message->error);

        $this->actingAs($admin)->post(route('material-invoices.inbox.restore', $message))->assertRedirect();
        $this->assertSame(EFacturaInboxMessage::STATUS_PENDING, $message->fresh()->status);
    }

    public function test_messages_of_another_account_are_out_of_reach(): void
    {
        [$admin] = $this->seedContext();
        Tenant::query()->firstOrCreate(['id' => 2], ['name' => 'Alt client', 'slug' => 'alt', 'billing_plan' => 'pro', 'status' => 'active', 'module_flags' => []]);
        $foreign = EFacturaInboxMessage::withoutGlobalScopes()->create([
            'tenant_id' => 2, 'anaf_id' => '9999', 'cui' => '11111111', 'status' => 'new', 'file_path' => 'efactura/2/x.zip',
        ]);

        $this->actingAs($admin)->post(route('material-invoices.inbox.import', $foreign))->assertNotFound();
        $this->actingAs($admin)->post(route('material-invoices.inbox.ignore', $foreign))->assertNotFound();
        $this->actingAs($admin)->get(route('material-invoices.inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('counts.toate', 0));
    }

    public function test_without_company_cui_nothing_is_listed(): void
    {
        $this->seedContext(withCompany: false);
        $this->connect();
        Http::fake();

        Artisan::call('efactura:sync-inbox');

        Http::assertNothingSent();
        $this->assertStringContainsString('Firme si CUI', AnafConnection::query()->first()->last_error);
    }

    private function connect(array $attributes = []): AnafConnection
    {
        return AnafConnection::withoutGlobalScopes()->create($attributes + [
            'tenant_id' => 1,
            'access_token' => 'jwt-access',
            'refresh_token' => 'jwt-refresh',
            'expires_at' => now()->addDays(80),
        ]);
    }

    private function listResponse(array $ids): array
    {
        return [
            'mesaje' => array_map(fn ($id) => [
                'data_creare' => '202612081415',
                'cif' => '87654321',
                'id_solicitare' => '50' . $id,
                'detalii' => 'Factura cu id_incarcare=50' . $id . ' emisa de cif_emitent=12345678 pentru cif_beneficiar=87654321',
                'tip' => 'FACTURA PRIMITA',
                'id' => $id,
            ], $ids),
            'serial' => 'abc',
            'cui' => '87654321',
            'titlu' => 'Lista Mesaje disponibile din ultimele 60 zile',
        ];
    }

    private function spvZip(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'spv');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('5001.xml', file_get_contents(base_path('tests/Fixtures/efactura/factura-materiale.xml')));
        $zip->addFromString('semnatura_5001.xml', '<Signature/>');
        $zip->close();

        $content = file_get_contents($path);
        unlink($path);

        return $content;
    }

    private function seedContext(bool $withCompany = true): array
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

        if ($withCompany) {
            TenantCompany::create(['tenant_id' => 1, 'name' => 'Constructii Client Test SRL', 'cui' => '87654321']);
        }

        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Proiect SPV', 'status' => 'active']);

        return [$user, $project];
    }
}
