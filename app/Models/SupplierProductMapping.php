<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "This supplier's product is this material of ours", learnt from the
 * lines a user confirmed when importing an invoice.
 */
class SupplierProductMapping extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'supplier_cui',
        'supplier_code',
        'description_key',
        'material_id',
        'times_confirmed',
        'last_confirmed_at',
    ];

    protected $casts = [
        'times_confirmed' => 'integer',
        'last_confirmed_at' => 'datetime',
    ];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
