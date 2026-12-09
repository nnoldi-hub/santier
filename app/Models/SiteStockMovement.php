<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Observers\CostSourceObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stock movement of a material on a site. Transfers between sites also
 * move their cost, so they are cost ledger sources (CostSourceObserver).
 */
#[ObservedBy(CostSourceObserver::class)]
class SiteStockMovement extends Model
{
    use BelongsToTenant;

    public const TYPE_RECEIPT = 'receipt';
    public const TYPE_CONSUMPTION = 'consumption';
    public const TYPE_RETURN = 'return';
    public const TYPE_TRANSFER_OUT = 'transfer_out';
    public const TYPE_TRANSFER_IN = 'transfer_in';

    public const TRANSFER_TYPES = [self::TYPE_TRANSFER_OUT, self::TYPE_TRANSFER_IN];

    public static array $typeLabels = [
        self::TYPE_RECEIPT => 'Intrare din factura',
        self::TYPE_CONSUMPTION => 'Consum',
        self::TYPE_RETURN => 'Retur',
        self::TYPE_TRANSFER_OUT => 'Transfer catre alt santier',
        self::TYPE_TRANSFER_IN => 'Transfer de la alt santier',
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase_id',
        'material_id',
        'unit',
        'type',
        'quantity',
        'unit_price',
        'amount_net',
        'moved_on',
        'source_type',
        'source_id',
        'transfer_group',
        'counterpart_project_id',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:4',
            'amount_net' => 'decimal:2',
            'moved_on' => 'date:Y-m-d',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(ProjectPhase::class, 'phase_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function counterpartProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'counterpart_project_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isAutomatic(): bool
    {
        return $this->type === self::TYPE_RECEIPT;
    }
}
