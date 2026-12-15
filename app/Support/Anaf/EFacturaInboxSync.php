<?php

namespace App\Support\Anaf;

use App\Models\AnafConnection;
use App\Models\EFacturaInboxMessage;
use App\Models\TenantCompany;
use App\Support\EFactura\EFacturaImporter;
use App\Support\EFactura\EFacturaParseException;
use App\Support\EFactura\UblInvoiceParser;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Brings the received invoices of an account from SPV into
 * efactura_inbox_messages: lists them per CUI, downloads the ZIPs and reads
 * a short summary. Importing stays a user step (project, phase, materials).
 */
class EFacturaInboxSync
{
    private const DISK = 'local';

    /** ZIPs downloaded per run; the rest follow at the next run. */
    public const DEFAULT_MAX_DOWNLOADS = 25;

    /**
     * @return array{listed: int, new: int, downloaded: int, errors: array<int, string>}
     */
    public static function run(AnafConnection $connection, int $maxDownloads = self::DEFAULT_MAX_DOWNLOADS): array
    {
        return TenantContext::runAs((int) $connection->tenant_id, fn () => self::sync($connection, $maxDownloads));
    }

    /**
     * @return array{listed: int, new: int, downloaded: int, errors: array<int, string>}
     */
    private static function sync(AnafConnection $connection, int $maxDownloads): array
    {
        $tenantId = (int) $connection->tenant_id;
        $result = ['listed' => 0, 'new' => 0, 'downloaded' => 0, 'errors' => []];

        $cuis = TenantCompany::cuisForTenant($tenantId);
        if ($cuis === []) {
            $result['errors'][] = 'Adauga CUI-ul firmei in Cont > Firme si CUI; facturile se descarca pentru firmele de acolo.';
            $connection->forceFill(['last_error' => $result['errors'][0]])->save();

            return $result;
        }

        try {
            $client = new AnafEFacturaClient(AnafOAuth::accessToken($connection));
        } catch (AnafApiException $exception) {
            $connection->forceFill(['last_error' => $exception->getMessage()])->save();
            $result['errors'][] = $exception->getMessage();

            return $result;
        }

        // First run: the whole 60 days ANAF keeps; then since the last run,
        // with two days of overlap.
        $days = $connection->last_synced_at
            ? (int) min(60, max(1, ceil($connection->last_synced_at->diffInHours(now()) / 24) + 2))
            : 60;

        foreach ($cuis as $cui) {
            try {
                foreach ($client->receivedInvoices($cui, $days) as $listed) {
                    $result['listed']++;

                    $message = EFacturaInboxMessage::query()->firstOrCreate(
                        ['tenant_id' => $tenantId, 'anaf_id' => $listed['anaf_id']],
                        [
                            'upload_index' => $listed['upload_index'],
                            'cui' => $listed['cui'],
                            'supplier_cui' => $listed['supplier_cui'],
                            'anaf_created_at' => $listed['created_at'],
                            'status' => EFacturaInboxMessage::STATUS_PENDING,
                        ]
                    );

                    if ($message->wasRecentlyCreated) {
                        $result['new']++;
                    }
                }
            } catch (AnafApiException $exception) {
                $result['errors'][] = $exception->getMessage();

                if ($exception->needsReconnect) {
                    break;
                }
            }
        }

        $pending = EFacturaInboxMessage::query()
            ->where('tenant_id', $tenantId)
            ->where('status', EFacturaInboxMessage::STATUS_PENDING)
            ->orderBy('id')
            ->limit($maxDownloads)
            ->get();

        foreach ($pending as $message) {
            try {
                self::download($client, $message, $tenantId);
                $result['downloaded']++;
            } catch (AnafApiException $exception) {
                $message->forceFill(['status' => EFacturaInboxMessage::STATUS_ERROR, 'error' => $exception->getMessage()])->save();

                if ($exception->needsReconnect) {
                    $result['errors'][] = $exception->getMessage();
                    break;
                }
            }
        }

        $connection->forceFill([
            'last_synced_at' => now(),
            'last_error' => $result['errors'] === [] ? null : implode("\n", array_unique($result['errors'])),
        ])->save();

        return $result;
    }

    /**
     * Downloads the ZIP of one message, stores it where the import page
     * expects uploads, and fills the summary.
     */
    public static function download(AnafEFacturaClient $client, EFacturaInboxMessage $message, int $tenantId): void
    {
        $zip = $client->download($message->anaf_id);

        $token = (string) Str::uuid() . '.zip';
        $path = 'efactura/' . $tenantId . '/' . $token;
        Storage::disk(self::DISK)->put($path, $zip);

        self::readInto($message, $path, $tenantId);
    }

    /**
     * Reads a stored invoice file (XML or SPV ZIP) into the message summary:
     * new, already imported (duplicate) or error.
     */
    public static function readInto(EFacturaInboxMessage $message, string $path, int $tenantId): void
    {
        try {
            $parsed = UblInvoiceParser::parseFile(Storage::disk(self::DISK)->path($path), basename($path));
        } catch (EFacturaParseException $exception) {
            $message->forceFill([
                'status' => EFacturaInboxMessage::STATUS_ERROR,
                'file_path' => $path,
                'error' => $exception->getMessage(),
            ])->save();

            return;
        }

        $duplicate = EFacturaImporter::findDuplicate($tenantId, $parsed);

        $message->forceFill([
            'file_path' => $path,
            'cui' => $message->cui ?: (UblInvoiceParser::normalizeCui($parsed['customer']['cui'] ?? '') ?: '-'),
            'supplier_cui' => $parsed['supplier']['cui'] ?? $message->supplier_cui,
            'supplier_name' => $parsed['supplier']['name'] ?? null,
            'invoice_no' => $parsed['invoice_no'] ?? null,
            'issue_date' => $parsed['issue_date'] ?? null,
            'total' => $parsed['totals']['total'] ?? null,
            'currency' => $parsed['currency'] ?? null,
            'document_type' => $parsed['document_type'] ?? null,
            // Already entered by hand or through a manual upload.
            'status' => $duplicate ? EFacturaInboxMessage::STATUS_IMPORTED : EFacturaInboxMessage::STATUS_NEW,
            'material_invoice_id' => $duplicate?->id,
            'error' => null,
        ])->save();
    }
}
