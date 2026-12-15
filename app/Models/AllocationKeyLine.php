<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AllocationKeyLine extends Model
{
    protected $fillable = ['allocation_key_id', 'project_id', 'weight'];

    protected function casts(): array
    {
        return ['weight' => 'decimal:4'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
