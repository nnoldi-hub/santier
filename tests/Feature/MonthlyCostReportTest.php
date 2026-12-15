<?php

namespace Tests\Feature;

use App\Mail\MonthlyCostReportMail;
use App\Models\Client;
use App\Models\EFacturaInboxMessage;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use App\Models\User;
use App\Support\MonthlyCostReport;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MonthlyCostReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_has_month_cost_budget_forecast_and_open_points_per_site(): void
    {
        [, $hala, $bloc] = $this->scenario();

        $report = MonthlyCostReport::build(1, Carbon::parse('2026-11-01'));

        $this->assertSame('noiembrie 2026', $report['month_label']);
        // Over budget first.
        $this->assertSame(['Hala', 'Bloc'], array_column($report['projects'], 'name'));

        $hall = $report['projects'][0];
        $this->assertSame('over_budget', $hall['status']);
        $this->assertSame(12000.0, $hall['month_cost']);
        $this->assertSame(12500.0, $hall['actual']);
        $this->assertSame(10000.0, $hall['budget']);
        $this->assertSame(1, $hall['unassigned_count']);
        $this->assertSame(500.0, $hall['unassigned_sum']);

        $this->assertSame(12000.0, $report['totals']['month_cost']);
        $this->assertSame(1, $report['unassigned_invoices']);
    }

    public function test_report_is_mailed_to_admins_with_the_accountant_export(): void
    {
        Mail::fake();
        [$admin] = $this->scenario();

        Artisan::call('reports:monthly-costs', ['--luna' => '2026-11']);

        Mail::assertSent(MonthlyCostReportMail::class, function (MonthlyCostReportMail $mail) use ($admin) {
            $mail->assertSeeInHtml('Hala');
            $mail->assertSeeInHtml('nu sunt puse pe nicio etapa');
            $mail->assertSeeInHtml('asteapta sa fie puse pe santiere');

            return $mail->hasTo($admin->email)
                && count($mail->attachments()) === 1
                && str_contains($mail->envelope()->subject, 'noiembrie 2026');
        });
        $this->assertSame('monthly_cost_report', $admin->fresh()->notifications->first()->data['event']);
    }

    public function test_a_month_without_documents_has_no_attachment(): void
    {
        Mail::fake();
        [$admin] = $this->scenario();

        Artisan::call('reports:monthly-costs', ['--luna' => '2026-09']);

        Mail::assertSent(MonthlyCostReportMail::class, function (MonthlyCostReportMail $mail) {
            $mail->assertSeeInHtml('nu s-a inregistrat niciun document de cost');

            return $mail->attachments() === [];
        });
    }

    public function test_a_small_forecast_overrun_on_track_is_not_shown_as_an_alarm(): void
    {
        $mail = new MonthlyCostReportMail([
            'month' => '2026-11', 'month_label' => 'noiembrie 2026', 'totals' => ['month_cost' => 0.0, 'actual' => 38800.0],
            'unassigned_invoices' => 0, 'has_documents' => false,
            'projects' => [[
                'project_id' => 1, 'name' => 'Office Park', 'month_cost' => 0.0, 'actual' => 38800.0, 'budget' => 350000.0,
                'consumed_pct' => 11.1, 'progress_pct' => 40, 'forecast' => 356100.0, 'forecast_vs_budget' => 6100.0,
                'sold' => null, 'margin' => null, 'margin_is_forecast' => true, 'status' => 'on_track', 'status_label' => 'In grafic',
                'unassigned_sum' => 0.0, 'unassigned_count' => 0, 'url' => 'https://modulia.test/cost-tracking/1',
            ]],
        ]);

        $mail->assertSeeInHtml('usor peste buget');
        $mail->assertDontSeeInHtml('color: #b91c1c; font-weight: bold;">356');
    }

    public function test_nothing_is_sent_without_costs_or_budgets(): void
    {
        Mail::fake();
        $user = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);
        $this->seed(IamSeeder::class);
        Project::create(['tenant_id' => 1, 'created_by' => $user->id, 'name' => 'Gol', 'status' => 'active']);

        $this->assertNull(MonthlyCostReport::send(1, Carbon::parse('2026-11-01')));
        Mail::assertNothingSent();
    }

    private function scenario(): array
    {
        $admin = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now(), 'billing_plan' => 'pro']);
        $this->seed(IamSeeder::class);
        $admin = $admin->fresh();
        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);

        $hala = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $admin->id, 'name' => 'Hala', 'status' => 'active']);
        $structura = ProjectPhase::create(['project_id' => $hala->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 60, 'order' => 1]);
        $budget = ProjectBudget::create(['tenant_id' => 1, 'project_id' => $hala->id, 'version' => 1, 'source' => ProjectBudget::SOURCE_MANUAL, 'is_active' => true]);
        ProjectBudgetLine::create(['tenant_id' => 1, 'project_budget_id' => $budget->id, 'phase_id' => $structura->id, 'category' => 'materials', 'amount' => 10000]);

        $bloc = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $admin->id, 'name' => 'Bloc', 'status' => 'active', 'total_budget' => 50000]);
        Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $admin->id, 'name' => 'Terminat', 'status' => 'completed', 'total_budget' => 1000]);

        $invoice = fn (array $attributes) => MaterialInvoice::create($attributes + [
            'tenant_id' => 1, 'project_id' => $hala->id, 'supplier_name' => 'F', 'payment_status' => 'unpaid',
        ]);
        $invoice(['phase_id' => $structura->id, 'invoice_no' => 'N1', 'issue_date' => '2026-11-10', 'amount_net' => 12000, 'amount_vat' => 2520, 'amount_total' => 14520]);
        $invoice(['invoice_no' => 'O1', 'issue_date' => '2026-10-10', 'amount_net' => 500, 'amount_vat' => 105, 'amount_total' => 605]);

        EFacturaInboxMessage::create(['tenant_id' => 1, 'anaf_id' => '777', 'cui' => '87654321', 'status' => EFacturaInboxMessage::STATUS_NEW]);

        return [$admin, $hala, $bloc];
    }
}
