<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * For models whose table has a required tenant_id.
 *
 * - Every query is limited to the current tenant (see TenantScope), so a
 *   forgotten where('tenant_id', ...) can no longer expose another client's data.
 * - tenant_id is filled in on create when the code did not set it.
 *
 * The existing explicit tenant filters stay in place; they now act as a
 * second check rather than the only one.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function (Model $model): void {
            if (! empty($model->getAttribute('tenant_id'))) {
                return;
            }

            $tenantId = TenantContext::resolvedId();

            if ($tenantId !== null) {
                $model->setAttribute('tenant_id', $tenantId);
            }
        });
    }
}
