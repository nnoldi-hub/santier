<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProjectPhase extends Model
{
    /** The phase of papers, approvals and fees before work starts. */
    public const KIND_DOCUMENTATION = 'documentation';

    public const DOCUMENTATION_NAME = 'Documentatie si autorizare';

    protected $fillable = [
        'project_id', 'name', 'type', 'kind', 'order', 'start_date', 'end_date',
        'duration_days', 'buffer_days', 'status', 'progress_pct', 'contractor_id', 'parent_id', 'notes',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date'   => 'date',
        'buffer_days' => 'integer',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @param  array<int, int>  $projectIds
     * @return array<int, int> project id => id of its documentation phase
     */
    public static function documentationPhaseIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return self::query()
            ->whereIn('project_id', $projectIds)
            ->where('kind', self::KIND_DOCUMENTATION)
            ->orderBy('id')
            ->get(['id', 'project_id'])
            ->reverse()
            ->mapWithKeys(fn (self $phase) => [(int) $phase->project_id => (int) $phase->id])
            ->all();
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'phase_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PhaseTeamAssignment::class, 'phase_id')->latest();
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ProjectPhase::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(ProjectPhase::class, 'parent_id')->orderBy('order');
    }

    public function equipmentReservations(): HasMany
    {
        return $this->hasMany(StageEquipment::class, 'stage_id')->latest();
    }

    public function defects(): HasMany
    {
        return $this->hasMany(Defect::class, 'phase_id')->latest();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'stage_id')->latest();
    }

    public function resourceOrders(): HasMany
    {
        return $this->hasMany(ResourceOrder::class, 'phase_id')->latest();
    }

    public function stageReports(): HasMany
    {
        return $this->hasMany(StageReport::class, 'stage_id')->latest('report_date');
    }

    public function stageTasks(): HasMany
    {
        return $this->hasMany(StageTask::class, 'stage_id')->latest();
    }

    public static array $typeLabels = [
        'demolare'         => 'Demolare',
        'structura'        => 'Structura',
        'instalatii_brute' => 'Instalatii brute',
        'tencuieli'        => 'Tencuieli',
        'sape'             => 'Sape',
        'glet'             => 'Glet',
        'finisaje_umede'   => 'Finisaje umede',
        'montaj_tamplarie' => 'Montaj tamplarie',
        'zugraveli'        => 'Zugraveli',
        'pardoseli'        => 'Pardoseli',
        'finisaje_fine'    => 'Finisaje fine',
        'curatenie'        => 'Curatenie',
        'custom'           => 'Alta etapa',
    ];
}
