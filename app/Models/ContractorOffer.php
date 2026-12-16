<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An offer from a builder, for one project or for a whole site. Accepted, it
 * is the contract.
 */
class ContractorOffer extends Model
{
    use BelongsToTenant;

    public const STATUS_RECEIVED = 'received';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';

    public static array $statusLabels = [
        self::STATUS_RECEIVED => 'Primita',
        self::STATUS_ACCEPTED => 'Acceptata (contract)',
        self::STATUS_REJECTED => 'Respinsa',
    ];

    protected $fillable = [
        'tenant_id', 'project_id', 'project_group_id', 'work', 'contractor_name', 'contractor_cui', 'contractor_id',
        'currency', 'amount', 'exchange_rate', 'offer_date', 'valid_until', 'status', 'phase_name', 'category',
        'allocation_key_id', 'contract_no', 'accepted_on', 'notes', 'file_path', 'file_name', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'exchange_rate' => 'decimal:4',
            'offer_date' => 'date:Y-m-d',
            'valid_until' => 'date:Y-m-d',
            'accepted_on' => 'date:Y-m-d',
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

    public function allocationKey(): BelongsTo
    {
        return $this->belongsTo(AllocationKey::class);
    }

    public function amendments(): HasMany
    {
        return $this->hasMany(ContractorOfferAmendment::class)->orderBy('signed_on')->orderBy('id');
    }

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_ACCEPTED;
    }

    /** The phase the contract pays for: its own name, or the work. */
    public function phaseName(): string
    {
        return trim((string) ($this->phase_name ?: $this->work));
    }

    /** Offer value in lei, at the rate stored with it. */
    public function amountRon(): float
    {
        return $this->toRon((float) $this->amount);
    }

    public function toRon(float $amount): float
    {
        return round($this->currency === 'EUR' ? $amount * (float) $this->exchange_rate : $amount, 2);
    }

    /** Offer plus amendments, in lei. */
    public function contractValueRon(): float
    {
        return round($this->amountRon() + $this->amendments->sum(fn (ContractorOfferAmendment $amendment) => $this->toRon((float) $amendment->amount)), 2);
    }
}
