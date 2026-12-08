<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'name',
        'cui',
        'contact_name',
        'phone',
        'email',
        'notes',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    /**
     * CUI is stored as digits only ("RO 12345678" -> "12345678"), the form
     * e-Factura import uses to find the supplier.
     */
    public function setCuiAttribute(?string $value): void
    {
        $this->attributes['cui'] = \App\Support\EFactura\UblInvoiceParser::normalizeCui($value);
    }
}
