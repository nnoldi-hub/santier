<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\Quote;
use App\Support\ProjectBudgetBuilder;
use Illuminate\Console\Command;

/**
 * Projects whose quote was accepted before budgets per phase existed have
 * no budget. This generates one from the latest accepted quote, for every
 * project that has none. Existing budgets are never touched.
 */
class GenerateMissingProjectBudgetsCommand extends Command
{
    protected $signature = 'budgets:generate-missing
        {--tenant= : Only this tenant id}
        {--dry-run : Show what would be generated, change nothing}';

    protected $description = 'Genereaza bugetul pe etape din oferta acceptata pentru proiectele care nu au buget';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tenantId = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;

        $projectsWithBudget = ProjectBudget::query()->distinct()->pluck('project_id');

        $quotes = Quote::query()
            ->where('status', 'accepted')
            ->whereNotNull('project_id')
            ->whereNotIn('project_id', $projectsWithBudget)
            // Quotes of deleted projects (soft-deleted or gone) are skipped.
            ->whereHas('project')
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->orderByDesc('accepted_at')
            ->orderByDesc('id')
            ->get()
            ->unique('project_id');

        $generated = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($quotes as $quote) {
            $projectName = Project::query()->whereKey($quote->project_id)->value('name') ?? ('#' . $quote->project_id);

            if ($dryRun) {
                $this->line("[dry-run] {$projectName}: din oferta #{$quote->id} ({$quote->title})");
                continue;
            }

            try {
                $budget = ProjectBudgetBuilder::fromQuote($quote);
            } catch (\Throwable $exception) {
                // One bad record must not stop the rest of the run.
                $failed++;
                $this->error("{$projectName}: oferta #{$quote->id} nu a putut fi procesata ({$exception->getMessage()})");
                continue;
            }

            if ($budget) {
                $generated++;
                $this->line("{$projectName}: buget v{$budget->version} generat, " . number_format($budget->total(), 2, ',', '.') . ' RON');
            } else {
                $skipped++;
                $this->line("{$projectName}: oferta #{$quote->id} nu are preturi de cost, sarit");
            }
        }

        if ($dryRun) {
            $this->info($quotes->count() . ' proiecte ar primi buget.');
        } else {
            $this->info("Generate: {$generated}. Sarite (fara preturi de cost): {$skipped}. Erori: {$failed}.");
        }

        return self::SUCCESS;
    }
}
