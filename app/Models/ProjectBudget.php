<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of a project's cost budget. Exactly one version per project is
 * active; older versions are kept for reference.
 */
class ProjectBudget extends Model
{
    use BelongsToTenant, RecordsChangeHistory;

    public const SOURCE_ACCEPTED_QUOTE = 'accepted_quote';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_SPREADSHEET = 'spreadsheet';

    public static array $sourceLabels = [
        self::SOURCE_ACCEPTED_QUOTE => 'Oferta acceptata',
        self::SOURCE_MANUAL => 'Introdus manual',
        self::SOURCE_SPREADSHEET => 'Importat din Excel',
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'version',
        'source',
        'quote_id',
        'is_active',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'version' => 'integer',
        'is_active' => 'boolean',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ProjectBudgetLine::class);
    }

    public function total(): float
    {
        return round((float) $this->lines()->sum('amount'), 2);
    }

    public function historyLabel(): string
    {
        return 'Buget v' . $this->version;
    }
}
