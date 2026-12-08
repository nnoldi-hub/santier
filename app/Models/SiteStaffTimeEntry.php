<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use App\Observers\CostSourceObserver;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy(CostSourceObserver::class)]
class SiteStaffTimeEntry extends Model
{
    use BelongsToTenant, RecordsChangeHistory;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'staff_plan_id',
        'entry_date',
        'hours_worked',
        'notes',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'hours_worked' => 'decimal:2',
    ];

    public function staffPlan(): BelongsTo
    {
        return $this->belongsTo(SiteStaffPlan::class, 'staff_plan_id');
    }

    public function historyLabel(): string
    {
        $date = $this->getAttribute('entry_date');
        $date = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (string) $date;

        return 'Pontaj ' . $date . ', ' . (float) $this->getAttribute('hours_worked') . ' ore';
    }
}
