<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use App\Observers\StaffPlanCostObserver;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[ObservedBy(StaffPlanCostObserver::class)]
class SiteStaffPlan extends Model
{
    use BelongsToTenant, RecordsChangeHistory;

    public static array $riskLabels = [
        'low' => 'Scazut',
        'medium' => 'Mediu',
        'high' => 'Ridicat',
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase_id',
        'team_id',
        'contractor_id',
        'specialty',
        'planned_headcount',
        'hourly_rate',
        'planned_start',
        'planned_end',
        'risk_level',
        'notes',
    ];

    protected $casts = [
        'hourly_rate' => 'decimal:2',
        'planned_start' => 'date',
        'planned_end' => 'date',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(ProjectPhase::class, 'phase_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(SiteStaffTimeEntry::class, 'staff_plan_id')->latest('entry_date');
    }

    public function historyLabel(): string
    {
        return 'Plan personal: ' . ($this->getAttribute('specialty') ?: '#' . $this->getKey());
    }
}
