<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteContractorPlan extends Model
{
    use BelongsToTenant, RecordsChangeHistory;

    public static array $contractStatusLabels = [
        'draft' => 'Draft',
        'signed' => 'Semnat',
        'missing' => 'Lipsa',
    ];

    public static array $availabilityLabels = [
        'ok' => 'Disponibil',
        'risk' => 'Risc',
        'conflict' => 'Conflict',
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase_id',
        'contractor_id',
        'contract_status',
        'contract_value',
        'availability_status',
        'planned_start',
        'planned_end',
        'notes',
    ];

    protected $casts = [
        'contract_value' => 'decimal:2',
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

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function historyLabel(): string
    {
        return 'Subcontractor: ' . ($this->contractor?->name ?? '#' . $this->getAttribute('contractor_id'));
    }
}
