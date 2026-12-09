<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a material invoice, as the supplier wrote it, linked to the
 * app's material when known. Amounts are net (fara TVA).
 */
#[\Illuminate\Database\Eloquent\Attributes\ObservedBy(\App\Observers\StockReceiptObserver::class)]
class MaterialInvoiceLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'material_invoice_id',
        'material_id',
        'line_no',
        'supplier_code',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'amount_net',
        'vat_pct',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:4',
        'amount_net' => 'decimal:2',
        'vat_pct' => 'decimal:2',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(MaterialInvoice::class, 'material_invoice_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
