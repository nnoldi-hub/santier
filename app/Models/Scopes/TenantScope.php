<?php

namespace App\Models\Scopes;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits every query on a tenant-owned model to the current tenant.
 *
 * The tenant comes from TenantContext::resolvedId(): an explicit
 * TenantContext::runAs() block (jobs, commands) or the signed-in user. When
 * neither exists (public pages, webhooks, console code that filters by
 * tenant itself) the scope adds nothing, so behaviour there is unchanged.
 *
 * Code that must read across tenants on purpose (platform admin screens)
 * opts out explicitly with withoutGlobalScope(TenantScope::class).
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = TenantContext::resolvedId();

        if ($tenantId === null) {
            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
