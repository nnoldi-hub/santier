<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class BudgetAlertState extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase_id',
        'scope_key',
        'status',
        'alerted_at',
    ];

    protected function casts(): array
    {
        return [
            'alerted_at' => 'datetime',
        ];
    }
}
