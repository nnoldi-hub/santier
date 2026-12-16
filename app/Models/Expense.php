<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Observers\CostSourceObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cost without a supplier invoice in the app: permit tax, fees, notary,
 * design paid otherwise. It goes on one project, or is split with a key.
 */
#[ObservedBy(CostSourceObserver::class)]
class Expense extends Model
{
    use BelongsToTenant;

    public static array $categoryLabels = [
        CostEntry::CATEGORY_OTHER => 'Alte costuri (taxe, avize, proiectare)',
        CostEntry::CATEGORY_EQUIPMENT => 'Utilaje',
        CostEntry::CATEGORY_MATERIALS => 'Materiale',
        CostEntry::CATEGORY_LABOR => 'Manopera',
        CostEntry::CATEGORY_SUBCONTRACTORS => 'Subcontractori',
    ];

    protected $fillable = [
        'tenant_id', 'contractor_offer_id', 'project_id', 'phase_id', 'category', 'description', 'payee', 'payee_cui', 'document_no',
        'incurred_on', 'amount_net', 'amount_vat', 'file_path', 'file_name', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'incurred_on' => 'date:Y-m-d',
            'amount_net' => 'decimal:2',
            'amount_vat' => 'decimal:2',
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
}
