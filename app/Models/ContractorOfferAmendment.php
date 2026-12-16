<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An addendum to a contract: more (or, negative, less) in the offer's
 * currency.
 */
class ContractorOfferAmendment extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'contractor_offer_id', 'description', 'amount', 'signed_on'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'signed_on' => 'date:Y-m-d',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(ContractorOffer::class, 'contractor_offer_id');
    }
}
