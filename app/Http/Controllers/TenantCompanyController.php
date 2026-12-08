<?php

namespace App\Http\Controllers;

use App\Models\TenantCompany;
use App\Models\User;
use App\Support\EFactura\UblInvoiceParser;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cont > Firme si CUI: the legal entities of the account.
 */
class TenantCompanyController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeManagement($request->user());

        return Inertia::render('Account/Companies', [
            'companies' => TenantCompany::query()
                ->where('tenant_id', TenantContext::id($request->user()))
                ->orderBy('name')
                ->get(['id', 'name', 'cui']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request->user());
        $tenantId = TenantContext::id($request->user());

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'cui' => ['required', 'string', 'max:20', 'regex:/^\s*(RO)?\s*\d{2,10}\s*$/i'],
        ], [
            'cui.regex' => 'CUI-ul trebuie sa contina doar cifre, optional cu prefixul RO (ex: RO38486600).',
        ]);

        $cui = UblInvoiceParser::normalizeCui($data['cui']);

        if (TenantCompany::query()->where('tenant_id', $tenantId)->where('cui', $cui)->exists()) {
            return back()->withErrors(['cui' => 'CUI-ul ' . $cui . ' este deja adaugat.']);
        }

        TenantCompany::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'cui' => $cui,
        ]);

        return back()->with('success', 'Firma a fost adaugata.');
    }

    public function destroy(Request $request, TenantCompany $company): RedirectResponse
    {
        $this->authorizeManagement($request->user());
        abort_unless((int) $company->tenant_id === TenantContext::id($request->user()), 404);

        $company->delete();

        return back()->with('success', 'Firma a fost stearsa.');
    }

    private function authorizeManagement(User $user): void
    {
        // Same rule as the other Cont pages (users, roles, audit).
        if (TenantContext::isSuperadmin($user) || $user->hasRole('tenant_admin')) {
            return;
        }

        abort(403);
    }
}
