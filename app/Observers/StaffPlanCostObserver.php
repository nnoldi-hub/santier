<?php

namespace App\Observers;

use App\Models\SiteStaffPlan;
use App\Support\CostLedger;

/**
 * A staff plan sets the hourly rate and the phase of its timesheet entries,
 * so changing it changes their ledger rows.
 */
class StaffPlanCostObserver
{
    public function updated(SiteStaffPlan $plan): void
    {
        if ($plan->wasChanged(['hourly_rate', 'phase_id', 'contractor_id', 'project_id'])) {
            CostLedger::syncStaffPlan($plan);
        }
    }

    /**
     * Runs before the delete: the database removes the plan's timesheet
     * entries by cascade, without model events.
     */
    public function deleting(SiteStaffPlan $plan): void
    {
        CostLedger::removeStaffPlanEntries($plan);
    }
}
