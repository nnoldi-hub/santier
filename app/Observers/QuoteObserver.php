<?php

namespace App\Observers;

use App\Models\Quote;
use App\Support\ProjectBudgetBuilder;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Auth;

/**
 * When a quote becomes accepted, the project gets its first cost budget
 * generated from the quote's cost lines.
 *
 * Runs after the database transaction commits: the controllers save the
 * quote and its lines in one transaction, so the lines exist by then. This
 * covers every way a quote is accepted (create, edit, Accept button,
 * convert to project) without touching each of them.
 */
class QuoteObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(Quote $quote): void
    {
        if ($quote->status !== 'accepted') {
            return;
        }

        if (! $quote->wasRecentlyCreated && ! $quote->wasChanged('status')) {
            return;
        }

        ProjectBudgetBuilder::ensureFromAcceptedQuote($quote, Auth::id());
    }
}
