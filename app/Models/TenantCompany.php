<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\RecordsChangeHistory;
use App\Support\EFactura\UblInvoiceParser;
use Illuminate\Database\Eloquent\Model;

/**
 * A legal entity (CUI) of the account.
 */
class TenantCompany extends Model
{
    use BelongsToTenant, RecordsChangeHistory;

    protected $fillable = [
        'tenant_id',
        'name',
        'cui',
    ];

    /** Stored as digits only: "RO 38486600" -> "38486600". */
    public function setCuiAttribute(?string $value): void
    {
        $this->attributes['cui'] = UblInvoiceParser::normalizeCui($value);
    }

    /**
     * @return array<int, string>
     */
    public static function cuisForTenant(int $tenantId): array
    {
        return static::query()
            ->where('tenant_id', $tenantId)
            ->pluck('cui')
            ->all();
    }
}
