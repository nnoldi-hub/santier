<?php

namespace App\Console\Commands;

use App\Models\AnafConnection;
use App\Models\Scopes\TenantScope;
use App\Support\Anaf\EFacturaInboxSync;
use Illuminate\Console\Command;

/**
 * Downloads the received invoices from SPV for every account connected to
 * ANAF. Scheduled hourly; one failing account does not stop the others.
 */
class SyncEFacturaInboxCommand extends Command
{
    protected $signature = 'efactura:sync-inbox {--tenant= : Only this account (tenant id)}';

    protected $description = 'Descarca facturile primite din SPV (RO e-Factura) pentru conturile conectate la ANAF';

    public function handle(): int
    {
        $connections = AnafConnection::withoutGlobalScope(TenantScope::class)
            ->when($this->option('tenant'), fn ($query, $tenant) => $query->where('tenant_id', (int) $tenant))
            ->orderBy('id')
            ->get();

        foreach ($connections as $connection) {
            try {
                $result = EFacturaInboxSync::run($connection);
                $this->line(sprintf(
                    'Cont %d: %d listate, %d noi, %d descarcate%s',
                    $connection->tenant_id,
                    $result['listed'],
                    $result['new'],
                    $result['downloaded'],
                    $result['errors'] === [] ? '' : ' | ' . implode(' | ', $result['errors'])
                ));
            } catch (\Throwable $exception) {
                report($exception);
                $this->error('Cont ' . $connection->tenant_id . ': ' . $exception->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
