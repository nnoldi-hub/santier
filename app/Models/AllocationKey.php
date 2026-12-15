<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A key for splitting shared costs between the projects of a site: by area
 * (m2 per hall), by percentages, or in equal shares. Shares are the weights
 * divided by their sum.
 */
class AllocationKey extends Model
{
    use BelongsToTenant;

    public const METHOD_AREA = 'area';
    public const METHOD_PERCENT = 'percent';
    public const METHOD_EQUAL = 'equal';

    public static array $methodLabels = [
        self::METHOD_AREA => 'Dupa suprafata (m2)',
        self::METHOD_PERCENT => 'Procente',
        self::METHOD_EQUAL => 'Parti egale',
    ];

    protected $fillable = ['tenant_id', 'project_group_id', 'name', 'method'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ProjectGroup::class, 'project_group_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AllocationKeyLine::class);
    }

    /**
     * @return array<int, float> project id => share (0..1), summing to 1
     */
    public function shares(): array
    {
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get();
        $weights = $lines->mapWithKeys(fn (AllocationKeyLine $line) => [
            (int) $line->project_id => $this->method === self::METHOD_EQUAL ? 1.0 : max(0.0, (float) $line->weight),
        ])->filter(fn ($weight) => $weight > 0);

        $sum = $weights->sum();
        if ($sum <= 0) {
            return [];
        }

        return $weights->map(fn ($weight) => $weight / $sum)->all();
    }
}
