<?php

namespace App\Support\EFactura;

use App\Models\EFacturaInboxMessage;
use App\Models\MaterialInvoice;
use App\Support\Anaf\EFacturaInboxSync;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The quick start: invoices from SPV (or a batch of uploaded XML/ZIP
 * files) are put on sites with one choice per invoice, without the line by
 * line review. Lines get only the materials already confirmed for that
 * supplier (same code or same description); the rest stay as text and can
 * be completed later from the invoice.
 */
class EFacturaQuickAllocator
{
    private const DISK = 'local';

    public static function allocate(int $tenantId, EFacturaInboxMessage $message, int $projectId, ?int $phaseId = null, string $paymentStatus = 'unpaid'): MaterialInvoice
    {
        if ($message->status === EFacturaInboxMessage::STATUS_IMPORTED) {
            throw new EFacturaParseException('Factura este deja importata.');
        }

        if (! $message->file_path || ! Storage::disk(self::DISK)->exists($message->file_path)) {
            throw new EFacturaParseException('Fisierul facturii nu mai exista. Descarca sau incarca factura din nou.');
        }

        $parsed = UblInvoiceParser::parseFile(Storage::disk(self::DISK)->path($message->file_path), basename($message->file_path));

        $suggestions = SupplierProductMatcher::suggestForLines($tenantId, $parsed['supplier']['cui'] ?? null, $parsed['lines']);
        $lineMaterials = [];
        foreach ($suggestions as $lineNo => $suggestion) {
            if (in_array($suggestion['match'], [SupplierProductMatcher::MATCH_CODE, SupplierProductMatcher::MATCH_NAME], true)) {
                $lineMaterials[$lineNo] = $suggestion['material_id'];
            }
        }

        $invoice = EFacturaImporter::import($tenantId, $parsed, [
            'project_id' => $projectId,
            'phase_id' => $phaseId,
            'payment_status' => $paymentStatus,
            'line_materials' => $lineMaterials,
        ], $message->file_path);

        $message->forceFill([
            'status' => EFacturaInboxMessage::STATUS_IMPORTED,
            'material_invoice_id' => $invoice->id,
        ])->save();

        return $invoice;
    }

    /**
     * Puts an uploaded XML or SPV ZIP in the same list as the invoices
     * downloaded from SPV.
     */
    public static function upload(int $tenantId, UploadedFile $file): EFacturaInboxMessage
    {
        $extension = strtolower($file->getClientOriginalExtension()) === 'zip' ? 'zip' : 'xml';
        $uuid = (string) Str::uuid();
        $path = $file->storeAs('efactura/' . $tenantId, $uuid . '.' . $extension, self::DISK);

        $message = EFacturaInboxMessage::query()->create([
            'tenant_id' => $tenantId,
            'anaf_id' => 'upload-' . str_replace('-', '', $uuid),
            'cui' => '',
            'anaf_created_at' => now(),
            'status' => EFacturaInboxMessage::STATUS_PENDING,
            'file_path' => $path,
        ]);

        EFacturaInboxSync::readInto($message, $path, $tenantId);

        return $message->refresh();
    }
}
