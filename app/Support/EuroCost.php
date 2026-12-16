<?php

namespace App\Support;

use App\Models\CostEntry;
use App\Models\ExchangeRate;
use App\Models\Project;
use App\Models\Scopes\TenantScope;
use Illuminate\Support\Carbon;

/**
 * What costs in lei were worth in euro: each cost at the BNR rate of its own
 * day (the last rate published on or before it: weekends and holidays take
 * the previous working day). The euro total is a sum of those conversions,
 * not today's rate applied to the lei total.
 */
class EuroCost
{
    /** @var array<string, array<string, float>> currency => date => rate */
    private static array $cache = [];

    /**
     * @return array{eur: ?float, lei: float, avg_rate: ?float, missing: int, area: ?float, per_sqm: ?float, per_sqm_eur: ?float}
     */
    public static function forProject(Project $project): array
    {
        return self::forProjects([$project])[(int) $project->id];
    }

    /**
     * @param  iterable<int, Project>  $projects
     * @return array<int, array{eur: ?float, lei: float, avg_rate: ?float, missing: int, area: ?float, per_sqm: ?float, per_sqm_eur: ?float}>
     */
    public static function forProjects(iterable $projects): array
    {
        $projects = collect($projects)->keyBy(fn (Project $project) => (int) $project->id);
        if ($projects->isEmpty()) {
            return [];
        }

        $entries = CostEntry::withoutGlobalScope(TenantScope::class)
            ->whereIn('project_id', $projects->keys())
            ->get(['project_id', 'amount_net', 'incurred_on'])
            ->groupBy('project_id');

        return $projects->map(function (Project $project, int $id) use ($entries) {
            $rows = ($entries[$id] ?? collect())->map(fn (CostEntry $entry) => [(float) $entry->amount_net, $entry->incurred_on]);

            return self::summary(self::convert($rows), $project->area_sqm !== null ? (float) $project->area_sqm : null);
        })->all();
    }

    /**
     * @param  iterable<int, array{0: float, 1: mixed}>  $amounts  [lei, date]
     * @return array{eur: float, lei: float, converted_lei: float, missing: int}
     */
    public static function convert(iterable $amounts, string $currency = 'EUR'): array
    {
        $eur = 0.0;
        $lei = 0.0;
        $convertedLei = 0.0;
        $missing = 0;

        foreach ($amounts as [$amount, $date]) {
            $lei += $amount;
            $rate = $date ? self::rate($date, $currency) : null;
            if ($rate === null) {
                $missing++;

                continue;
            }

            $eur += $amount / $rate;
            $convertedLei += $amount;
        }

        return ['eur' => round($eur, 2), 'lei' => round($lei, 2), 'converted_lei' => round($convertedLei, 2), 'missing' => $missing];
    }

    /**
     * Lei for one unit on that day, or null when no rate is known yet.
     */
    public static function rate(mixed $date, string $currency = 'EUR'): ?float
    {
        $day = ($date instanceof Carbon ? $date : Carbon::parse((string) $date))->format('Y-m-d');

        if (! isset(self::$cache[$currency]) || ! array_key_exists($day, self::$cache[$currency])) {
            $rate = ExchangeRate::query()
                ->where('currency', $currency)
                ->where('rate_date', '<=', $day)
                ->where('rate_date', '>=', Carbon::parse($day)->subDays(10)->format('Y-m-d'))
                ->orderByDesc('rate_date')
                ->value('rate');
            self::$cache[$currency][$day] = $rate !== null ? (float) $rate : null;
        }

        return self::$cache[$currency][$day];
    }

    public static function latestRate(string $currency = 'EUR'): ?array
    {
        $rate = ExchangeRate::query()->where('currency', $currency)->orderByDesc('rate_date')->first(['rate', 'rate_date']);

        return $rate ? ['rate' => (float) $rate->rate, 'date' => $rate->rate_date->format('Y-m-d')] : null;
    }

    /**
     * Totals of several summaries (a site with several halls).
     *
     * @param  array<int, array<string, mixed>>  $summaries
     */
    public static function total(array $summaries): array
    {
        $lei = round(array_sum(array_column($summaries, 'lei')), 2);
        $eur = array_sum(array_map(fn ($summary) => (float) ($summary['eur_partial'] ?? 0), $summaries));
        $convertedLei = array_sum(array_column($summaries, 'converted_lei'));
        $areas = array_filter(array_column($summaries, 'area'), fn ($area) => $area !== null);

        return self::summary([
            'eur' => round($eur, 2),
            'lei' => $lei,
            'converted_lei' => round($convertedLei, 2),
            'missing' => (int) array_sum(array_column($summaries, 'missing')),
        ], count($areas) === count($summaries) && $areas !== [] ? array_sum($areas) : null);
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    private static function summary(array $converted, ?float $area): array
    {
        $hasEuro = $converted['converted_lei'] > 0 && $converted['eur'] > 0;
        $complete = $hasEuro && $converted['missing'] === 0;
        $area = $area !== null && $area > 0 ? $area : null;

        return [
            'lei' => $converted['lei'],
            'converted_lei' => $converted['converted_lei'],
            // Shown only when every cost has a rate: a partial euro total misleads.
            'eur' => $complete ? $converted['eur'] : null,
            'eur_partial' => $converted['eur'],
            'avg_rate' => $hasEuro ? round($converted['converted_lei'] / $converted['eur'], 4) : null,
            'missing' => $converted['missing'],
            'area' => $area,
            'per_sqm' => $area ? round($converted['lei'] / $area, 2) : null,
            'per_sqm_eur' => $area && $complete ? round($converted['eur'] / $area, 2) : null,
        ];
    }
}
