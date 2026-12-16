<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One paper on the way to starting work: certificate, study, approval, fee.
 * It belongs to a project, or to a whole site (all its halls).
 */
class PermitItem extends Model
{
    use BelongsToTenant;

    public const STATUS_TODO = 'todo';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_OBTAINED = 'obtained';
    public const STATUS_NOT_NEEDED = 'not_needed';

    public static array $statusLabels = [
        self::STATUS_TODO => 'De facut',
        self::STATUS_SUBMITTED => 'Depus',
        self::STATUS_OBTAINED => 'Obtinut / platit',
        self::STATUS_NOT_NEEDED => 'Nu e cazul',
    ];

    protected $fillable = [
        'tenant_id', 'project_id', 'project_group_id', 'name', 'authority', 'status', 'required_before_start',
        'submitted_on', 'obtained_on', 'expires_on', 'estimated_cost', 'document_no',
        'cost_source_type', 'cost_source_id', 'notes', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'required_before_start' => 'boolean',
            'submitted_on' => 'date:Y-m-d',
            'obtained_on' => 'date:Y-m-d',
            'expires_on' => 'date:Y-m-d',
            'estimated_cost' => 'decimal:2',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function projectGroup(): BelongsTo
    {
        return $this->belongsTo(ProjectGroup::class);
    }

    public function isDone(): bool
    {
        return in_array($this->status, [self::STATUS_OBTAINED, self::STATUS_NOT_NEEDED], true);
    }
}
