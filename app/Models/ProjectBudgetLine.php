<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Budgeted net cost for one phase and one cost category.
 */
class ProjectBudgetLine extends Model
{
    use BelongsToTenant, RecordsChangeHistory;

    public const CATEGORY_MATERIALS = 'materials';
    public const CATEGORY_LABOR = 'labor';
    public const CATEGORY_EQUIPMENT = 'equipment';
    public const CATEGORY_SUBCONTRACTORS = 'subcontractors';
    public const CATEGORY_OTHER = 'other';

    public static array $categoryLabels = [
        self::CATEGORY_MATERIALS => 'Materiale',
        self::CATEGORY_LABOR => 'Manopera',
        self::CATEGORY_SUBCONTRACTORS => 'Subcontractori',
        self::CATEGORY_EQUIPMENT => 'Utilaje',
        self::CATEGORY_OTHER => 'Alte costuri',
    ];

    protected $fillable = [
        'tenant_id',
        'project_budget_id',
        'phase_id',
        'stage_name',
        'category',
        'description',
        'amount',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function budget(): BelongsTo
    {
        return $this->belongsTo(ProjectBudget::class, 'project_budget_id');
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(ProjectPhase::class, 'phase_id');
    }

    public function historyLabel(): string
    {
        $category = self::$categoryLabels[$this->category] ?? $this->category;
        $phase = $this->phase?->name ?? $this->stage_name ?? 'fara etapa';

        return 'Buget ' . $category . ' - ' . $phase;
    }
}
