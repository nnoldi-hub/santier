<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use App\Models\Scopes\TenantScope;
use App\Support\DocumentBranding;
use App\Support\QuoteBreakdownResolver;
use App\Support\QuotePdfPresenter;
use Inertia\Inertia;
use Inertia\Response;

class PublicQuoteController extends Controller
{
    /**
     * Signed, unauthenticated view of a quote - reached via the "Vezi oferta
     * online" link sent to the client's email. Shows exactly the same data
     * already sent in the PDF attachment, just rendered as a web page.
     */
    public function show(string $quote): Response
    {
        // Signed link opened by the end client. The viewer may be signed in to
        // a different Modulia account (or none), so the tenant scope must not
        // apply here: the signature is what authorises access.
        $quote = Quote::withoutGlobalScope(TenantScope::class)
            ->with([
                'project' => fn ($query) => $query->withoutGlobalScope(TenantScope::class)->select(['id', 'name']),
                'creator:id,name',
                'items' => fn ($query) => $query->withoutGlobalScope(TenantScope::class),
            ])
            ->findOrFail($quote);
        $branding = DocumentBranding::resolve((int) $quote->tenant_id);

        [$displayNotes, $breakdown] = QuoteBreakdownResolver::extractBreakdownFromNotes((string) ($quote->notes ?? ''));

        if (!is_array($breakdown) && $quote->items->isNotEmpty()) {
            $breakdown = QuoteBreakdownResolver::buildBreakdownFromItems($quote->items);
        }

        $meta = is_array($quote->meta) ? $quote->meta : [];
        $presented = QuotePdfPresenter::present($quote, $meta, is_array($breakdown) ? $breakdown : [], $displayNotes, $branding);

        return Inertia::render('Public/QuoteShow', array_merge($presented, [
            'quote' => $quote,
            'branding' => $branding,
        ]));
    }
}
