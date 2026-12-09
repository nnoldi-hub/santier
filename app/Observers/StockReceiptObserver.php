<?php

namespace App\Observers;

use App\Models\MaterialInvoice;
use App\Models\MaterialInvoiceLine;
use App\Support\SiteStock;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the site stock receipts in step with the material invoices and
 * their lines (project, cancellation, deletion, material mapping).
 */
class StockReceiptObserver
{
    public function saved(Model $model): void
    {
        $this->sync($model);
    }

    public function deleted(Model $model): void
    {
        $model instanceof MaterialInvoiceLine ? SiteStock::removeLine($model) : $this->sync($model);
    }

    public function restored(Model $model): void
    {
        $this->sync($model);
    }

    /** Before the database cascade removes the lines. */
    public function forceDeleting(Model $model): void
    {
        if ($model instanceof MaterialInvoice) {
            SiteStock::removeInvoice($model);
        }
    }

    private function sync(Model $model): void
    {
        match (true) {
            $model instanceof MaterialInvoice => SiteStock::syncInvoice($model),
            $model instanceof MaterialInvoiceLine => SiteStock::syncLine($model),
            default => null,
        };
    }
}
