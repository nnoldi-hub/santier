<?php

namespace Tests\Feature;

use App\Models\AllocationKey;
use App\Models\Client;
use App\Models\CostEntry;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AccountantExport;
use App\Support\BnrRates;
use App\Support\EuroCost;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EuroCostTest extends TestCase
{
    use RefreshDatabase;

    private const DAILY = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<DataSet xmlns="http://www.bnr.ro/xsd" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
  <Header><Publisher>National Bank of Romania</Publisher><PublishingDate>2026-12-16</PublishingDate><MessageType>DR</MessageType></Header>
  <Body>
    <Subject>Reference rates</Subject>
    <OrigCurrency>RON</OrigCurrency>
    <Cube date="2026-12-16">
      <Rate currency="EUR">5.0912</Rate>
      <Rate currency="HUF" multiplier="100">1.3012</Rate>
      <Rate currency="USD">4.3210</Rate>
    </Cube>
  </Body>
</DataSet>
XML;

    private const YEAR = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<DataSet xmlns="http://www.bnr.ro/xsd">
  <Body>
    <Cube date="2026-07-09"><Rate currency="EUR">5.0000</Rate></Cube>
    <Cube date="2026-07-10"><Rate currency="EUR">5.1000</Rate></Cube>
    <Cube date="2026-07-13"><Rate currency="EUR">4.9000</Rate></Cube>
  </Body>
</DataSet>
XML;

    protected function setUp(): void
    {
        parent::setUp();
        EuroCost::flush();
    }

    public function test_bnr_files_are_read_and_the_archive_is_filled_in_once(): void
    {
        $rates = BnrRates::parse(self::DAILY);
        $this->assertSame([
            ['currency' => 'EUR', 'date' => '2026-12-16', 'rate' => 5.0912],
            ['currency' => 'USD', 'date' => '2026-12-16', 'rate' => 4.321],
        ], $rates);

        Http::fake([
            'curs.bnr.ro/nbrfxrates.xml' => Http::response(self::DAILY),
            'curs.bnr.ro/files/xml/years/nbrfxrates2026.xml' => Http::response(self::YEAR),
        ]);
        [, $halls] = $this->site();
        CostEntry::query()->update(['incurred_on' => '2026-07-09']);

        $this->artisan('rates:bnr')->assertSuccessful();
        $this->assertSame(5, ExchangeRate::query()->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'nbrfxrates2026.xml'));

        // Second run: the year is there, only today's file.
        Http::fake(['curs.bnr.ro/nbrfxrates.xml' => Http::response(self::DAILY)]);
        $this->artisan('rates:bnr')->assertSuccessful();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'years'));
    }

    public function test_bnr_down_fails_without_breaking_anything(): void
    {
        Http::fake(['curs.bnr.ro/*' => Http::response('', 503)]);

        $this->artisan('rates:bnr')->assertFailed();
        $this->assertSame(0, ExchangeRate::query()->count());
    }

    public function test_each_cost_at_the_rate_of_its_day_weekends_on_friday(): void
    {
        $this->rates();

        // 1000 lei on Thursday at 5.0, 1020 lei on Saturday at Friday's 5.1.
        $converted = EuroCost::convert([[1000.0, '2026-07-09'], [1020.0, '2026-07-11']]);
        $this->assertSame(400.0, $converted['eur']);
        $this->assertSame(0, $converted['missing']);

        // Before any rate: not converted, counted as missing.
        $this->assertSame(1, EuroCost::convert([[500.0, '2020-01-01']])['missing']);
    }

    public function test_site_page_shows_euro_and_cost_per_square_metre(): void
    {
        $this->rates();
        [$user, $halls, $group] = $this->site();

        // Areas from the site page, with the codes.
        $areas = collect($halls)->mapWithKeys(fn (Project $hall, int $index) => [$hall->id => $index === 10 ? 490 : 590])->all();
        $codes = collect($halls)->mapWithKeys(fn (Project $hall) => [$hall->id => $hall->cost_center_code])->all();
        $this->actingAs($user)->patch(route('project-groups.codes.update', $group), ['codes' => $codes, 'areas' => $areas])->assertSessionHas('success');
        $this->assertSame('590.00', $halls[0]->fresh()->area_sqm);

        $this->actingAs($user)->get(route('project-groups.show', $group))
            ->assertInertia(fn (Assert $page) => $page
                // 185 lei at 5.0 = 37 EUR; 37 / 590 m2.
                ->where('projects.0.actual_eur', 37)
                ->where('projects.0.per_sqm', 0.31)
                ->where('projects.0.per_sqm_eur', 0.06)
                ->where('projects.10.actual_eur', 30)
                ->where('euro.eur', 400)
                ->where('euro.area', 6390)
                ->where('euro.avg_rate', 5)
                ->where('latestRate.rate', 5.1));

        $this->actingAs($user)->get(route('cost-tracking.show', $halls[0]))
            ->assertInertia(fn (Assert $page) => $page->where('euro.eur', 37)->where('euro.area', 590));

        // Portfolio: all categories in the breakdown, euro total.
        $this->actingAs($user)->get(route('cost-tracking.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.euro.eur', 400)
                ->where('projects.0.actual_other', 185));
    }

    public function test_missing_rate_shows_no_euro_total(): void
    {
        [$user, $halls, $group] = $this->site();

        $this->actingAs($user)->get(route('project-groups.show', $group))
            ->assertInertia(fn (Assert $page) => $page->where('projects.0.actual_eur', null)->where('euro.eur', null)->where('euro.missing', 11));
    }

    public function test_accountant_export_has_the_rate_and_the_euro_value(): void
    {
        $this->rates();
        $this->site();

        $rows = AccountantExport::rows(1, Carbon::parse('2026-07-01'), Carbon::parse('2026-07-31'));
        $this->assertSame(5.0, $rows[0]['eur_rate']);
        $this->assertSame(37.0, $rows->firstWhere('project_code', 'H01')['net_eur']);
        $this->assertSame(30.0, $rows->firstWhere('project_code', 'H11')['net_eur']);

        $sheet = AccountantExport::spreadsheet(1, Carbon::parse('2026-07-01'), Carbon::parse('2026-07-31'))->getSheet(0);
        $this->assertSame('Curs BNR EUR', $sheet->getCell('R4')->getValue());
        $this->assertSame('Valoare EUR fara TVA', $sheet->getCell('S4')->getValue());
    }

    private function rates(): void
    {
        foreach (['2026-07-09' => 5.0, '2026-07-10' => 5.1] as $date => $rate) {
            ExchangeRate::create(['currency' => 'EUR', 'rate_date' => $date, 'rate' => $rate]);
        }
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

        $this->actingAs($user)->post(route('expenses.store'), [
            'description' => 'Lucrari topo', 'payee' => 'CAD ATELIER SRL', 'payee_cui' => 'RO35695784', 'document_no' => 'CADFF 0068',
            'incurred_on' => '2026-07-09', 'category' => 'other', 'amount_net' => 2000, 'amount_vat' => 420, 'allocation_key_id' => $key->id,
        ])->assertSessionHas('success');

        return [$user, $halls, $group];
    }
}
