<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use App\Observers\CostSourceObserver;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy([CostSourceObserver::class, \App\Observers\StockReceiptObserver::class])]
class MaterialInvoice extends Model
{
    use BelongsToTenant, RecordsChangeHistory, SoftDeletes;

    public static array $paymentStatusLabels = [
        'unpaid' => 'Neplatita',
        'partial' => 'Partial platita',
        'paid' => 'Platita',
        'cancelled' => 'Anulata',
    ];

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase_id',
        'material_id',
        'supplier_id',
        'supplier_name',
        'supplier_cui',
        'invoice_no',
        'issue_date',
        'due_date',
        'amount_net',
        'amount_vat',
        'amount_total',
        'currency',
        'payment_status',
        'source',
        'notes',
        'original_file_path',
    ];

    protected $casts = [
        // Y-m-d in JSON: what <input type="date"> and the invoice list expect.
        'issue_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'amount_net' => 'decimal:2',
        'amount_vat' => 'decimal:2',
        'amount_total' => 'decimal:2',
    ];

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

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_EFACTURA_XML = 'efactura_xml';

    public function lines(): HasMany
    {
        return $this->hasMany(MaterialInvoiceLine::class)->orderBy('line_no');
    }
}
