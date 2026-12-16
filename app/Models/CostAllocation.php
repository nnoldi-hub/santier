<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * How one cost was split between projects. The shares are frozen when the
 * cost is split: changing the key later does not rewrite past costs.
 */
class CostAllocation extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'source_type', 'source_id', 'allocation_key_id', 'key_name', 'phase_kind', 'created_by'];

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CostAllocationLine::class)->orderBy('id');
    }
}
