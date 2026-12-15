<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CostAllocationLine extends Model
{
    protected $fillable = ['cost_allocation_id', 'project_id', 'share'];

    protected function casts(): array
    {
        return ['share' => 'decimal:10'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
