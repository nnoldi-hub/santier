<?php

namespace Tests\Feature;

use App\Mail\BudgetAlertMail;
use App\Models\Client;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use App\Models\User;
use App\Support\BudgetAlerts;
use Database\Seeders\IamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BudgetAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_going_over_budget_alerts_the_admin_once(): void
    {
        [$admin, $project, $structura] = $this->scenario();
        $this->invoice($project, $structura, 12000);

        Artisan::call('budgets:check-alerts');

        // The project (budget 15000, 12000 spent at 20% progress) is at risk
        // and the phase (budget 10000) is over budget.
        $notifications = $admin->fresh()->notifications;
        $this->assertCount(2, $notifications);
        $titles = $notifications->pluck('data.title')->sort()->values()->all();
        $this->assertSame(['Peste buget', 'Risc de depasire a bugetului'], $titles);
        $phaseAlert = $notifications->firstWhere('data.title', 'Peste buget');
        $this->assertStringContainsString('Proiect alerte / Structura', $phaseAlert->data['message']);
        $this->assertSame(route('cost-tracking.show', $project), $phaseAlert->data['url']);

        Mail::assertSent(BudgetAlertMail::class, fn (BudgetAlertMail $mail) => $mail->hasTo($admin->email)
            && $mail->type === 'alert'
            && count($mail->rows) === 2);

        // Nothing changed: no new alert.
        Artisan::call('budgets:check-alerts');
        $this->assertCount(2, $admin->fresh()->notifications);
        Mail::assertSentCount(1);
    }

    public function test_worsening_from_at_risk_to_over_budget_alerts_again(): void
    {
        [$admin, $project, $structura] = $this->scenario();
        $this->invoice($project, $structura, 12000);
        BudgetAlerts::check(1);
        $this->assertCount(2, $admin->fresh()->notifications);

        // The project goes over its 15000 budget.
        $this->invoice($project, $structura, 4000);
        $alerts = BudgetAlerts::check(1);

        $this->assertCount(1, $alerts);
        $this->assertNull($alerts[0]['phase_name']);
        $this->assertSame('over_budget', $alerts[0]['status']);
        $this->assertCount(3, $admin->fresh()->notifications);
    }

    public function test_after_recovering_a_new_overrun_alerts_again(): void
    {
        [$admin, $project, $structura] = $this->scenario();
        $invoice = $this->invoice($project, $structura, 12000);
        BudgetAlerts::check(1);

        $invoice->delete();
        $this->assertSame([], BudgetAlerts::check(1));

        $this->invoice($project, $structura, 12000);
        $this->assertCount(2, BudgetAlerts::check(1));
    }

    public function test_missing_costs_is_not_an_alert_but_is_in_the_weekly_digest(): void
    {
        [$admin, $project, $structura] = $this->scenario();
        $structura->update(['progress_pct' => 90]);
        $project->phases()->where('name', 'Finisaje')->update(['progress_pct' => 90]);

        $this->assertSame([], BudgetAlerts::check(1));

        $digest = BudgetAlerts::weeklyDigest(1);
        $this->assertCount(1, $digest);
        $this->assertSame('missing_costs', $digest[0]['status']);
        $this->assertStringContainsString('Lipsesc facturi?', BudgetAlerts::sentence($digest[0]));
        Mail::assertSent(BudgetAlertMail::class, fn (BudgetAlertMail $mail) => $mail->type === 'digest');
        $this->assertSame('budget_weekly_digest', $admin->fresh()->notifications->first()->data['event']);
    }

    public function test_digest_lists_the_phases_over_budget_and_is_silent_when_all_is_well(): void
    {
        [, $project, $structura] = $this->scenario();
        $this->assertSame([], BudgetAlerts::weeklyDigest(1));
        Mail::assertNothingSent();

        $this->invoice($project, $structura, 16000);
        $digest = BudgetAlerts::weeklyDigest(1);

        $this->assertSame('over_budget', $digest[0]['status']);
        $this->assertSame(['Structura (6.000 RON peste)'], $digest[0]['phases_over']);
    }

    public function test_only_admins_of_the_account_are_alerted(): void
    {
        [$admin, $project, $structura] = $this->scenario();
        $member = User::factory()->create(['tenant_id' => 1, 'current_tenant_id' => 1, 'onboarding_step' => 3, 'onboarding_completed_at' => now()]);

        $this->assertTrue(BudgetAlerts::recipients(1)->contains('id', $admin->id));
        $this->assertFalse(BudgetAlerts::recipients(1)->contains('id', $member->id));

        $this->invoice($project, $structura, 12000);
        BudgetAlerts::check(1);
        $this->assertCount(0, $member->fresh()->notifications);
    }

    public function test_completed_projects_are_ignored(): void
    {
        [, $project, $structura] = $this->scenario();
        $this->invoice($project, $structura, 30000);
        $project->update(['status' => 'completed']);

        $this->assertSame([], BudgetAlerts::check(1));
    }

    public function test_alert_email_renders(): void
    {
        $mail = new BudgetAlertMail('digest', [[
            'project_id' => 1, 'project_name' => 'Bloc A', 'phase_name' => null, 'status' => 'over_budget',
            'status_label' => 'Peste buget', 'budget' => 1000.0, 'actual' => 1500.0, 'consumed_pct' => 150.0,
            'progress_pct' => 60, 'url' => 'https://modulia.test/cost-tracking/1', 'phases_over' => ['Structura (500 RON peste)'],
        ]], 'Ion');

        $mail->assertSeeInHtml('Bloc A');
        $mail->assertSeeInHtml('Structura (500 RON peste)');
        $mail->assertSeeInHtml('cost real 1.500 RON peste bugetul de 1.000 RON', false);
        $this->assertStringContainsString('1 proiect cere atentie', $mail->envelope()->subject);
    }

    private function invoice(Project $project, ProjectPhase $phase, float $net): MaterialInvoice
    {
        return MaterialInvoice::create([
            'tenant_id' => 1, 'project_id' => $project->id, 'phase_id' => $phase->id,
            'invoice_no' => 'F-' . uniqid(), 'supplier_name' => 'Furnizor', 'issue_date' => now()->toDateString(),
            'amount_net' => $net, 'amount_vat' => round($net * 0.21, 2), 'amount_total' => round($net * 1.21, 2), 'payment_status' => 'unpaid',
        ]);
    }

    private function scenario(): array
    {
        $admin = User::factory()->create([
            'tenant_id' => 1,
            'current_tenant_id' => 1,
            'onboarding_step' => 3,
            'onboarding_completed_at' => now(),
            'billing_plan' => 'pro',
        ]);
        $this->seed(IamSeeder::class);
        $admin = $admin->fresh();

        $client = Client::create(['tenant_id' => 1, 'name' => 'Client', 'type' => 'company', 'active' => true]);
        $project = Project::create(['tenant_id' => 1, 'client_id' => $client->id, 'created_by' => $admin->id, 'name' => 'Proiect alerte', 'status' => 'active']);
        $structura = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Structura', 'type' => 'custom', 'status' => 'in_progress', 'progress_pct' => 40, 'order' => 1]);
        $finisaje = ProjectPhase::create(['project_id' => $project->id, 'name' => 'Finisaje', 'type' => 'custom', 'status' => 'pending', 'progress_pct' => 0, 'order' => 2]);

        $budget = ProjectBudget::create(['tenant_id' => 1, 'project_id' => $project->id, 'version' => 1, 'source' => ProjectBudget::SOURCE_MANUAL, 'is_active' => true, 'created_by' => $admin->id]);
        ProjectBudgetLine::create(['tenant_id' => 1, 'project_budget_id' => $budget->id, 'phase_id' => $structura->id, 'category' => 'materials', 'amount' => 10000]);
        ProjectBudgetLine::create(['tenant_id' => 1, 'project_budget_id' => $budget->id, 'phase_id' => $finisaje->id, 'category' => 'labor', 'amount' => 5000]);

        return [$admin, $project, $structura, $finisaje];
    }
}
