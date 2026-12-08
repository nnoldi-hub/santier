<?php

namespace App\Support\Anaf;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The RO e-Factura API (api.anaf.ro/{prod|test}/FCTEL/rest), read side:
 * list the received invoices of a CUI and download one.
 *
 * ANAF answers most errors with HTTP 200 and {"eroare": "..."}.
 */
class AnafEFacturaClient
{
    public function __construct(private readonly string $accessToken)
    {
    }

    /**
     * Received invoices ("FACTURA PRIMITA") of the last $days days (1-60).
     *
     * @return array<int, array{anaf_id: string, upload_index: ?string, cui: string, supplier_cui: ?string, created_at: ?Carbon}>
     */
    public function receivedInvoices(string $cui, int $days): array
    {
        $response = $this->get('listaMesajeFactura', [
            'zile' => max(1, min(60, $days)),
            'cif' => $cui,
            'filtru' => 'P',
        ]);

        $data = $response->json();
        if (! is_array($data)) {
            throw new AnafApiException('Raspuns neasteptat de la ANAF la lista de facturi (CUI ' . $cui . ').');
        }

        if (isset($data['eroare'])) {
            if (str_starts_with((string) $data['eroare'], 'Nu exista mesaje')) {
                return [];
            }

            throw new AnafApiException('ANAF (CUI ' . $cui . '): ' . $data['eroare']);
        }

        $messages = [];
        foreach ($data['mesaje'] ?? [] as $message) {
            if (empty($message['id']) || ! str_contains(strtoupper((string) ($message['tip'] ?? '')), 'PRIMITA')) {
                continue;
            }

            $details = (string) ($message['detalii'] ?? '');
            preg_match('/cif_emitent\s*=\s*(\d+)/i', $details, $supplier);

            $messages[] = [
                'anaf_id' => (string) $message['id'],
                'upload_index' => isset($message['id_solicitare']) ? (string) $message['id_solicitare'] : null,
                'cui' => (string) ($message['cif'] ?? $cui),
                'supplier_cui' => $supplier[1] ?? null,
                'created_at' => self::parseDate($message['data_creare'] ?? null),
            ];
        }

        return $messages;
    }

    /**
     * The ZIP of a message: the invoice XML and the MF signature.
     */
    public function download(string $anafId): string
    {
        $response = $this->get('descarcare', ['id' => $anafId]);
        $body = $response->body();

        if (str_starts_with($body, 'PK')) {
            return $body;
        }

        $data = json_decode($body, true);
        $reason = is_array($data) && isset($data['eroare']) ? $data['eroare'] : 'raspunsul nu este o arhiva ZIP';

        throw new AnafApiException('Descarcarea facturii ' . $anafId . ' a esuat: ' . $reason);
    }

    /**
     * @param  array<string, scalar>  $query
     */
    private function get(string $endpoint, array $query): Response
    {
        $url = rtrim((string) config('services.anaf.api_url'), '/')
            . '/' . (config('services.anaf.environment') === 'test' ? 'test' : 'prod')
            . '/FCTEL/rest/' . $endpoint;

        try {
            $response = Http::withToken($this->accessToken)->timeout(60)->get($url, $query);
        } catch (ConnectionException) {
            throw new AnafApiException('Serverul ANAF nu raspunde. Incearca din nou mai tarziu.');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw AnafApiException::reconnect('ANAF a refuzat accesul (HTTP ' . $response->status() . '). Conecteaza din nou contul ANAF.');
        }

        if (! $response->successful()) {
            throw new AnafApiException('ANAF a raspuns cu eroare (HTTP ' . $response->status() . ') la ' . $endpoint . '.');
        }

        return $response;
    }

    /** data_creare comes as "202612081415" (YmdHi), Romania time. */
    private static function parseDate(mixed $value): ?Carbon
    {
        $value = preg_replace('/\D/', '', (string) $value);

        foreach (['YmdHis' => 14, 'YmdHi' => 12, 'Ymd' => 8] as $format => $length) {
            if (strlen($value) === $length) {
                try {
                    return Carbon::createFromFormat($format, $value, 'Europe/Bucharest')->setTimezone(config('app.timezone'));
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
