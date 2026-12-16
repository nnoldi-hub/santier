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

        // A builder's invoice counts against its contract.
        if (in_array($model::class, \App\Support\ContractorOffers::SOURCES, true) && ! $model->contractor_offer_id) {
            \App\Support\ContractorOffers::autoLink($model);
        }
    }

    /** Soft delete or hard delete: the record no longer counts as a cost. */
    public function deleted(Model $model): void
    {
        CostLedger::remove($model);

        // Gone for good (no soft delete): its split goes too.
        if (! method_exists($model, 'trashed')) {
            $this->forgetAllocation($model);
        }
    }

    public function restored(Model $model): void
    {
        CostLedger::sync($model);
    }

    public function forceDeleted(Model $model): void
    {
        CostLedger::remove($model);
        $this->forgetAllocation($model);
    }

    private function forgetAllocation(Model $model): void
    {
        \App\Models\CostAllocation::withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
            ->where('source_type', $model->getMorphClass())
            ->where('source_id', $model->getKey())
            ->delete();
    }
}
