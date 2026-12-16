<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A site made of several projects, each one a cost centre (e.g. a logistics
 * park with 11 halls).
 */
class ProjectGroup extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'notes', 'benchmark_eur_sqm'];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class)->orderBy('name');
    }

    public function permitItems(): HasMany
    {
        return $this->hasMany(PermitItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function allocationKeys(): HasMany
    {
        return $this->hasMany(AllocationKey::class)->orderBy('name');
    }
}
