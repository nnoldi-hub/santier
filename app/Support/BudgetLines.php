<?php

namespace App\Support;

use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use Illuminate\Support\Facades\DB;

/**
 * Sets one named line of a project's cost budget (a contract, the papers
 * before start...) as a new budget version: the other lines are copied as
 * they are, the old version stays in the history.
 */
class BudgetLines
{
    /**
     * Amount 0 (or less) removes the line.
     */
    public static function put(Project $project, string $description, ?int $phaseId, string $stageName, string $category, float $amount, ?int $userId, string $note): ?ProjectBudget
    {
        return DB::transaction(function () use ($project, $description, $phaseId, $stageName, $category, $amount, $userId, $note) {
            $active = ProjectBudget::query()->where('project_id', $project->id)->where('is_active', true)->latest('version')->first();
            $lines = $active
                ? $active->lines()->get()->reject(fn (ProjectBudgetLine $line) => $line->description === $description)
                : collect();

            ProjectBudget::query()->where('project_id', $project->id)->where('is_active', true)->update(['is_active' => false]);

            // Nothing left: no budget (not an empty one that reads as 0).
            if ($lines->isEmpty() && $amount <= 0) {
                return null;
            }

            $budget = ProjectBudget::create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'version' => (int) ProjectBudget::query()->where('project_id', $project->id)->max('version') + 1,
                'source' => $active?->source ?? ProjectBudget::SOURCE_MANUAL,
                'quote_id' => $active?->quote_id,
                'is_active' => true,
                'notes' => $note,
                'created_by' => $userId,
            ]);

            foreach ($lines as $line) {
                ProjectBudgetLine::create([
                    'tenant_id' => $project->tenant_id,
                    'project_budget_id' => $budget->id,
                    'phase_id' => $line->phase_id,
                    'stage_name' => $line->stage_name,
                    'category' => $line->category,
                    'description' => $line->description,
                    'amount' => $line->amount,
                ]);
            }

            if ($amount > 0) {
                ProjectBudgetLine::create([
                    'tenant_id' => $project->tenant_id,
                    'project_budget_id' => $budget->id,
                    'phase_id' => $phaseId,
                    'stage_name' => $stageName,
                    'category' => $category,
                    'description' => $description,
                    'amount' => round($amount, 2),
                ]);
            }

            return $budget;
        });
    }
}
