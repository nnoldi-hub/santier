<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectPhase;
use App\Models\User;
use App\Support\BudgetSpreadsheetImporter;
use App\Support\ProjectCostCalculator;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class BudgetImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_amounts_in_romanian_and_english_writing_are_read(): void
    {
        $this->assertSame(12345.67, BudgetSpreadsheetImporter::parseAmount('12.345,67'));
        $this->assertSame(12345.67, BudgetSpreadsheetImporter::parseAmount('12,345.67'));
        $this->assertSame(12345.0, BudgetSpreadsheetImporter::parseAmount('12.345'));
        $this->assertSame(12.5, BudgetSpreadsheetImporter::parseAmount('12,5'));
        $this->assertSame(1500.0, BudgetSpreadsheetImporter::parseAmount('1 500 lei'));
        $this->assertSame(250.75, BudgetSpreadsheetImporter::parseAmount(250.75));
        $this->assertNull(BudgetSpreadsheetImporter::parseAmount('de stabilit'));

        $this->assertSame('labor', BudgetSpreadsheetImporter::category('Manoperă'));
        $this->assertSame('subcontractors', BudgetSpreadsheetImporter::category('subcontractori'));
        $this->assertNull(BudgetSpreadsheetImporter::category('xyz'));
    }

    public function test_excel_file_is_previewed_and_imported_as_new_active_version(): void
    {
        [$user, $project, $structura] = $this->scenario();
        $old = ProjectBudget::create(['tenant_id' => 1, 'project_id' => $project->id, 'version' => 1, 'source' => ProjectBudget::SOURCE_MANUAL, 'is_active' => true, 'created_by' => $user->id]);

        $file = $this->xlsx([
            ['Deviz lucrari - Hala'],
            [],
            ['Etapa', 'Categorie', 'Suma fara TVA (lei)', 'Descriere'],
            ['Structura', 'Materiale', 80000, 'Beton si armatura'],
            ['structura ', 'Manopera', 35000, null],
            ['Finisaje', 'Subcontractori', '42.500,50', 'Echipa finisaje'],
            ['Instalatii', null, 15000, null],
            ['Acoperis', 'Materiale', 'de stabilit', null],
            ['Total general', null, 172500.5, null],
        ]);

        $redirect = $this->actingAs($user)->post(route('projects.budget.import.upload', $project), ['file' => $file]);
        $redirect->assertRedirect();
        $location = $redirect->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $this->actingAs($user)->get($location)
            ->assertInertia(fn (Assert $page) => $page->component('Projects/BudgetImport')
                ->where('preview.valid_count', 4)
                ->where('preview.error_count', 1)
                ->where('preview.total', 172500.5)
                ->where('preview.rows.0.phase_id', $structura->id)
                ->where('preview.rows.1.phase_exists', true)
                ->where('preview.new_phases', ['Finisaje', 'Instalatii']));

        $this->actingAs($user)->post(route('projects.budget.import.store', $project), [
            'token' => $query['fisier'],
            'default_category' => 'equipment',
            'create_phases' => true,
        ])->assertRedirect(route('projects.budget.show', $project))->assertSessionHas('success');

        $budget = ProjectCostCalculator::activeBudget($project);
        $this->assertSame(ProjectBudget::SOURCE_SPREADSHEET, $budget->source);
        $this->assertSame(2, $budget->version);
        $this->assertFalse($old->fresh()->is_active);
        $this->assertSame(172500.5, round((float) $budget->lines()->sum('amount'), 2));
        $this->assertSame('equipment', $budget->lines()->where('stage_name', 'Instalatii')->value('category'));
        $this->assertSame(['Structura', 'Finisaje', 'Instalatii'], $project->phases()->pluck('name')->all());
        $this->assertSame(115000.0, ProjectCostCalculator::phaseBudget($project, $structura)['amount']);
    }

    public function test_without_creating_phases_new_phase_amounts_have_no_phase(): void
    {
        [$user, $project] = $this->scenario();
        $file = $this->xlsx([['Capitol', 'Valoare'], ['Structura', 1000], ['Necunoscuta', 500]]);

        $redirect = $this->actingAs($user)->post(route('projects.budget.import.upload', $project), ['file' => $file]);
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->actingAs($user)->post(route('projects.budget.import.store', $project), [
            'token' => $query['fisier'], 'default_category' => 'other', 'create_phases' => false,
        ])->assertRedirect();

        $this->assertSame(1, $project->phases()->count());
        $this->assertNull(ProjectCostCalculator::activeBudget($project)->lines()->where('stage_name', 'Necunoscuta')->value('phase_id'));
    }

    public function test_csv_with_semicolons_is_read(): void
    {
        [$user, $project] = $this->scenario();
        $csv = UploadedFile::fake()->createWithContent('buget.csv', "Etapa;Categorie;Suma\nStructura;Materiale;\"12.500,00\"\nStructura;Manopera;35.000\nStructura;Utilaje;1250.5\n");

        $redirect = $this->actingAs($user)->post(route('projects.budget.import.upload', $project), ['file' => $csv]);
        $redirect->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($user)->get($redirect->headers->get('Location'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('preview.rows.0.amount', 12500)
                ->where('preview.rows.1.amount', 35000)
                ->where('preview.rows.2.amount', 1250.5)
                ->where('preview.rows.2.category', 'equipment'));
    }

    public function test_file_without_recognisable_columns_is_refused(): void
    {
        [$user, $project] = $this->scenario();

        $this->actingAs($user)->post(route('projects.budget.import.upload', $project), ['file' => $this->xlsx([['Nume', 'Pret'], ['A', 1]])])
            ->assertSessionHasErrors('file');
    }

    public function test_template_lists_the_project_phases(): void
    {
        [$user, $project] = $this->scenario();

        $response = $this->actingAs($user)->get(route('projects.budget.import.template', $project));
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'tpl') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $rows = BudgetSpreadsheetImporter::read($path)['rows'];
        $this->assertSame('Structura', $rows[0]['phase']);
        $this->assertSame('materials', $rows[0]['category']);
    }

    public function test_an_expired_or_foreign_token_is_refused(): void
    {
        [$user, $project] = $this->scenario();

        $this->actingAs($user)->post(route('projects.budget.import.store', $project), ['token' => 'nu-exista', 'default_category' => 'other'])
            ->assertRedirect(route('projects.budget.import.show', $project))
            ->assertSessionHas('error');
        $this->assertNull(ProjectCostCalculator::activeBudget($project));
    }

    private function xlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'bud') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'buget.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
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
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $user->id, 'name' => 'Hala', 'status' => 'active']);
        $structura = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 20, 'order' => 1]);

        return [$user, $project, $structura];
    }
}
