<?php

namespace App\Observers;

use App\Support\CostLedger;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the cost ledger in step with material invoices, documents and
 * timesheet entries. Runs inside the same database transaction as the
 * change itself, so a rolled-back change leaves no ledger row behind.
 */
class CostSourceObserver
{
    public function saved(Model $model): void
    {
        CostLedger::sync($model);
    }

    /** Soft delete or hard delete: the record no longer counts as a cost. */
    public function deleted(Model $model): void
    {
        CostLedger::remove($model);
    }

    public function restored(Model $model): void
    {
        CostLedger::sync($model);
    }

    public function forceDeleted(Model $model): void
    {
        CostLedger::remove($model);
    }
}
