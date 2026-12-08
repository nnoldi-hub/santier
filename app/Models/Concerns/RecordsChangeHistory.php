<?php

namespace App\Models\Concerns;

use App\Support\ChangeHistory;
use App\Support\TenantContext;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Keeps a history of who created, changed or deleted a record, with the old
 * and new values of the changed fields. Shown on Cont > Istoric modificari.
 *
 * Models can override historyIgnoredAttributes() to leave out noisy fields.
 */
trait RecordsChangeHistory
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ChangeHistory::LOG_NAME)
            ->logFillable()
            ->logExcept(array_merge(['tenant_id', 'created_at', 'updated_at'], $this->historyIgnoredAttributes()))
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->setAttribute('tenant_id', $this->getAttribute('tenant_id') ?: TenantContext::resolvedId());

        // Keep a readable name for the record, so the history still makes
        // sense after the record itself is deleted.
        $activity->properties = $activity->properties->put('subject_label', $this->historyLabel());
    }

    /**
     * @return array<int, string>
     */
    protected function historyIgnoredAttributes(): array
    {
        return [];
    }

    public function historyLabel(): string
    {
        foreach (['name', 'title', 'invoice_no', 'invoice_number', 'description'] as $attribute) {
            $value = $this->getAttribute($attribute);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '#' . $this->getKey();
    }
}
