<?php

namespace App\Http\Controllers;

use App\Models\AnafConnection;
use App\Models\User;
use App\Support\Anaf\AnafApiException;
use App\Support\Anaf\AnafOAuth;
use App\Support\Anaf\EFacturaInboxSync;
use App\Support\DemoScope;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Connects an account to ANAF (OAuth with the qualified certificate), so the
 * received invoices can be downloaded from SPV automatically.
 */
class AnafConnectionController extends Controller
{
    private const STATE_KEY = 'anaf_oauth_state';

    public function connect(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request->user());

        if (! AnafOAuth::isConfigured()) {
            return $this->toInbox()->with('error', 'Integrarea ANAF nu este configurata pe server (ANAF_CLIENT_ID / ANAF_CLIENT_SECRET in .env).');
        }

        // Back to the page the user started from (Start rapid or Facturi din SPV).
        $request->session()->put('anaf_return_to', $request->query('inapoi') === 'start' ? 'start.index' : 'material-invoices.inbox');

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, [
            'state' => $state,
            'tenant_id' => TenantContext::id($request->user()),
        ]);

        return redirect()->away(AnafOAuth::authorizationUrl($state));
    }

    /**
     * ANAF sends the user back here after the certificate sign-in.
     */
    public function callback(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request->user());

        $expected = $request->session()->pull(self::STATE_KEY);
        $tenantId = TenantContext::id($request->user());

        if (! is_array($expected)
            || ! hash_equals((string) $expected['state'], (string) $request->query('state'))
            || (int) $expected['tenant_id'] !== $tenantId) {
            return $this->toInbox()->with('error', 'Conectarea ANAF nu a putut fi verificata (sesiune expirata). Incearca din nou.');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return $this->toInbox()->with('error', 'ANAF nu a autorizat accesul: ' . ($request->query('error_description') ?: $request->query('error') ?: 'raspuns fara cod'));
        }

        try {
            $tokens = AnafOAuth::exchangeCode((string) $request->query('code'));
        } catch (AnafApiException $exception) {
            return $this->toInbox()->with('error', $exception->getMessage());
        }

        $connection = AnafConnection::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'connected_by' => $request->user()->id,
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_at' => $tokens['expires_at'],
                'last_synced_at' => null,
                'last_error' => null,
            ]
        );

        // First download right away, kept short; the hourly job does the rest.
        $result = EFacturaInboxSync::run($connection, 10);

        $message = 'Contul ANAF este conectat. ' . $result['listed'] . ' facturi primite gasite in SPV';
        if ($result['listed'] > $result['downloaded']) {
            $message .= ', restul se descarca automat in urmatoarele ore';
        }

        return $this->toInbox()->with($result['errors'] === [] ? 'success' : 'error', $result['errors'] === [] ? $message . '.' : implode(' ', $result['errors']));
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request->user());

        AnafConnection::query()->where('tenant_id', TenantContext::id($request->user()))->delete();

        return $this->toInbox()->with('success', 'Contul ANAF a fost deconectat. Facturile deja descarcate raman in lista.');
    }

    private function toInbox(): RedirectResponse
    {
        $route = session('anaf_return_to') === 'start.index' ? 'start.index' : 'material-invoices.inbox';

        return redirect()->route($route);
    }

    private function authorizeManagement(User $user): void
    {
        abort_if(DemoScope::isDemoUser($user), 403, 'Contul demo nu se poate conecta la ANAF.');

        if (TenantContext::isSuperadmin($user) || $user->hasRole('tenant_admin')) {
            return;
        }

        abort(403);
    }
}
