<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A received invoice listed by ANAF (SPV, "FACTURA PRIMITA").
 */
class EFacturaInboxMessage extends Model
{
    use BelongsToTenant;

    protected $table = 'efactura_inbox_messages';

    /** Listed by ANAF, the ZIP is not downloaded yet. */
    public const STATUS_PENDING = 'pending';

    /** Downloaded and read; waiting to be imported or ignored. */
    public const STATUS_NEW = 'new';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_IGNORED = 'ignored';

    /** Download or reading failed; see error. */
    public const STATUS_ERROR = 'error';

    public static array $statusLabels = [
        self::STATUS_PENDING => 'In curs de descarcare',
        self::STATUS_NEW => 'De importat',
        self::STATUS_IMPORTED => 'Importata',
        self::STATUS_IGNORED => 'Ignorata',
        self::STATUS_ERROR => 'Eroare',
    ];

    protected $fillable = [
        'tenant_id',
        'anaf_id',
        'upload_index',
        'cui',
        'anaf_created_at',
        'status',
        'file_path',
        'supplier_cui',
        'supplier_name',
        'invoice_no',
        'issue_date',
        'total',
        'currency',
        'document_type',
        'material_invoice_id',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'anaf_created_at' => 'datetime',
            'issue_date' => 'date:Y-m-d',
            'total' => 'decimal:2',
        ];
    }

    public function materialInvoice(): BelongsTo
    {
        return $this->belongsTo(MaterialInvoice::class);
    }

    /** The import token: the file name under efactura/{tenant}/. */
    public function importToken(): ?string
    {
        return $this->file_path ? basename($this->file_path) : null;
    }
}
