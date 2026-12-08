<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class TenantContext
{
    /**
     * Tenant set explicitly by runAs() for code that has no signed-in user
     * (queued jobs, scheduled commands).
     */
    private static ?int $override = null;

    public static function user(): ?User
    {
        $authUser = Auth::user();

        return $authUser instanceof User ? $authUser : null;
    }

    /**
     * Runs $callback with $tenantId as the current tenant and restores the
     * previous context afterwards, even if the callback throws.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runAs(int $tenantId, callable $callback): mixed
    {
        if ($tenantId <= 0) {
            throw new TenantNotResolvedException('runAs() needs a valid tenant id.');
        }

        $previous = self::$override;
        self::$override = $tenantId;

        try {
            return $callback();
        } finally {
            self::$override = $previous;
        }
    }

    /**
     * The tenant of the current context, or null when there is none (public
     * pages, console code that has not called runAs()). Used by TenantScope,
     * which must never guess a tenant.
     */
    public static function resolvedId(): ?int
    {
        if (self::$override !== null) {
            return self::$override;
        }

        $user = self::user();

        return $user ? self::id($user) : null;
    }

    public static function id(?User $user = null): int
    {
        if ($user === null && self::$override !== null) {
            return self::$override;
        }

        $resolvedUser = $user ?? self::user();

        if ($resolvedUser) {
            $current = (int) ($resolvedUser->current_tenant_id ?? 0);
            if ($current > 0) {
                return $current;
            }

            $tenant = (int) ($resolvedUser->tenant_id ?? 0);
            if ($tenant > 0) {
                return $tenant;
            }
        }

        // Background code (queue workers, scheduled commands) has no user. A
        // silent fallback to the default tenant there would read or write
        // another client's data, so it must say which tenant it works for.
        if ($resolvedUser === null && self::isBackgroundProcess()) {
            throw new TenantNotResolvedException(
                'No tenant in context. Wrap background work in TenantContext::runAs($tenantId, ...).'
            );
        }

        return (int) config('platform.defaults.default_tenant_id', 1);
    }

    private static function isBackgroundProcess(): bool
    {
        if (config('platform.allow_default_tenant_in_console', false)) {
            return false;
        }

        return app()->runningInConsole() && ! app()->runningUnitTests();
    }

    public static function isSuperadmin(?User $user = null): bool
    {
        $resolvedUser = $user ?? self::user();

        return (bool) ($resolvedUser?->is_superadmin ?? false);
    }

    public static function isPlatformAdmin(?User $user = null): bool
    {
        $resolvedUser = $user ?? self::user();

        if (! $resolvedUser) {
            return false;
        }

        if (strtolower((string) $resolvedUser->email) === strtolower((string) config('demo.email', 'demo@modulia.ro'))) {
            return false;
        }

        return self::isSuperadmin($resolvedUser)
            || in_array(strtolower($resolvedUser->email), array_map('strtolower', config('platform.admin_emails', [])), true);
    }
}
