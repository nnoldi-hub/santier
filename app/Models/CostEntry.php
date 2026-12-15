<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One actual cost in the cost ledger. Written only by App\Support\CostLedger,
 * never edited by hand: change the source record instead.
 */
class CostEntry extends Model
{
    use BelongsToTenant;

    public const CATEGORY_MATERIALS = 'materials';
    public const CATEGORY_SUBCONTRACTORS = 'subcontractors';
    public const CATEGORY_LABOR = 'labor';
    public const CATEGORY_EQUIPMENT = 'equipment';
    public const CATEGORY_OTHER = 'other';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase_id',
        'category',
        'source_type',
        'source_id',
        'split_no',
        'amount_net',
        'vat_amount',
        'incurred_on',
        'contractor_id',
        'description',
    ];

    protected $casts = [
        'amount_net' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'incurred_on' => 'date',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(ProjectPhase::class, 'phase_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
