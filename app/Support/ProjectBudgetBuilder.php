<?php

namespace App\Support;

use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use App\Models\Quote;
use Illuminate\Support\Facades\DB;

/**
 * Builds a project's cost budget (per phase and category) from the cost
 * lines of an accepted quote.
 */
class ProjectBudgetBuilder
{
    /**
     * Quote item types that map to a specific cost category. Everything else
     * (labour, custom lines) counts as labour, the same rule the quote PDF
     * breakdown already uses.
     */
    private const ITEM_TYPE_CATEGORIES = [
        'material' => ProjectBudgetLine::CATEGORY_MATERIALS,
        'equipment' => ProjectBudgetLine::CATEGORY_EQUIPMENT,
        'subcontractor' => ProjectBudgetLine::CATEGORY_SUBCONTRACTORS,
    ];

    /**
     * Called when a quote becomes accepted. Creates the first budget of the
     * project; never replaces an existing one, so manual edits are kept.
     * Regenerating is an explicit action on the budget page.
     */
    public static function ensureFromAcceptedQuote(Quote $quote, ?int $userId = null): ?ProjectBudget
    {
        if ($quote->status !== 'accepted' || ! $quote->project_id) {
            return null;
        }

        $hasActive = ProjectBudget::query()
            ->where('tenant_id', $quote->tenant_id)
            ->where('project_id', $quote->project_id)
            ->where('is_active', true)
            ->exists();

        if ($hasActive) {
            return null;
        }

        return self::fromQuote($quote, $userId);
    }

    /**
     * Creates a new active budget version from the quote's cost lines and
     * archives the previous active version. Returns null when the quote has
     * no cost prices (a budget of zeros would only mislead).
     */
    public static function fromQuote(Quote $quote, ?int $userId = null): ?ProjectBudget
    {
        $quote->loadMissing('items');
        $project = Project::query()
            ->where('tenant_id', $quote->tenant_id)
            ->findOrFail($quote->project_id);

        $grouped = self::groupQuoteCosts($quote, $project);

        if (array_sum(array_column($grouped, 'amount')) <= 0) {
            return null;
        }

        return DB::transaction(function () use ($quote, $project, $grouped, $userId): ProjectBudget {
            $nextVersion = (int) ProjectBudget::query()->where('project_id', $project->id)->max('version') + 1;

            ProjectBudget::query()
                ->where('project_id', $project->id)
                ->where('is_active', true)
                ->get()
                ->each(fn (ProjectBudget $budget) => $budget->update(['is_active' => false]));

            $budget = ProjectBudget::create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'version' => $nextVersion,
                'source' => ProjectBudget::SOURCE_ACCEPTED_QUOTE,
                'quote_id' => $quote->id,
                'is_active' => true,
                'created_by' => $userId,
            ]);

            foreach ($grouped as $line) {
                $budget->lines()->create([
                    'tenant_id' => $project->tenant_id,
                    'phase_id' => $line['phase_id'],
                    'stage_name' => $line['stage_name'],
                    'category' => $line['category'],
                    'amount' => round($line['amount'], 2),
                ]);
            }

            return $budget;
        });
    }

    /**
     * @return array<int, array{phase_id: ?int, stage_name: ?string, category: string, amount: float}>
     */
    private static function groupQuoteCosts(Quote $quote, Project $project): array
    {
        $phasesByName = $project->phases()
            ->get(['id', 'name'])
            ->mapWithKeys(fn (ProjectPhase $phase) => [self::normalizeName($phase->name) => $phase->id]);

        $groups = [];

        foreach ($quote->items as $item) {
            $amount = (float) ($item->line_cost_total ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $stageName = trim((string) ($item->stage_name ?? '')) ?: null;
            $phaseId = $stageName !== null ? ($phasesByName[self::normalizeName($stageName)] ?? null) : null;
            $category = self::ITEM_TYPE_CATEGORIES[$item->item_type] ?? ProjectBudgetLine::CATEGORY_LABOR;

            $key = ($phaseId ?? 'stage:' . ($stageName ?? '')) . '|' . $category;

            $groups[$key] ??= [
                'phase_id' => $phaseId,
                'stage_name' => $stageName,
                'category' => $category,
                'amount' => 0.0,
            ];
            $groups[$key]['amount'] += $amount;
        }

        return array_values($groups);
    }

    public static function normalizeName(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }
}
