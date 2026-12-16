<?php

namespace App\Support;

use App\Models\ExchangeRate;
use DOMDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reference rates published by the National Bank of Romania (BNR): today's
 * file and the yearly archive. Only the currencies in CURRENCIES are kept.
 */
class BnrRates
{
    /** Since 6 August 2026 the XML files are only on curs.bnr.ro. */
    public const DAILY_URL = 'https://curs.bnr.ro/nbrfxrates.xml';

    public const YEAR_URL = 'https://curs.bnr.ro/files/xml/years/nbrfxrates%d.xml';

    public const CURRENCIES = ['EUR', 'USD'];

    /**
     * @return int rates saved
     */
    public static function syncLatest(): int
    {
        return self::save(self::parse(self::download(self::DAILY_URL)));
    }

    public static function syncYear(int $year): int
    {
        return self::save(self::parse(self::download(sprintf(self::YEAR_URL, $year))));
    }

    /**
     * @return array<int, array{currency: string, date: string, rate: float}>
     */
    public static function parse(string $xml): array
    {
        $xml = preg_replace('/^\xEF\xBB\xBF/', '', $xml);
        $document = new DOMDocument();
        if (trim($xml) === '' || ! @$document->loadXML($xml, LIBXML_NONET)) {
            $start = trim(mb_substr(preg_replace('/\s+/', ' ', strip_tags($xml)), 0, 80));
            throw new RuntimeException('Fisierul BNR nu este un XML valid' . ($start !== '' ? ' (incepe cu: ' . $start . ')' : '') . '.');
        }

        $rates = [];
        foreach ($document->getElementsByTagName('Cube') as $cube) {
            $date = $cube->getAttribute('date');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }

            foreach ($cube->getElementsByTagName('Rate') as $rate) {
                $currency = strtoupper($rate->getAttribute('currency'));
                if (! in_array($currency, self::CURRENCIES, true)) {
                    continue;
                }

                $multiplier = (int) ($rate->getAttribute('multiplier') ?: 1);
                $value = (float) str_replace(',', '.', trim($rate->textContent));
                if ($value <= 0) {
                    continue;
                }

                $rates[] = ['currency' => $currency, 'date' => $date, 'rate' => round($value / max(1, $multiplier), 4)];
            }
        }

        return $rates;
    }

    /**
     * Years from the first cost to today that have no rates yet.
     *
     * @return array<int, int>
     */
    public static function missingYears(?Carbon $firstCost, ?Carbon $today = null): array
    {
        $today ??= now();
        $from = (int) ($firstCost ?? $today)->format('Y');
        $years = [];

        for ($year = $from; $year <= (int) $today->format('Y'); $year++) {
            $exists = ExchangeRate::query()
                ->where('currency', 'EUR')
                ->whereBetween('rate_date', [$year . '-01-01', $year . '-12-31'])
                ->exists();
            if (! $exists) {
                $years[] = $year;
            }
        }

        return $years;
    }

    private static function download(string $url): string
    {
        $response = Http::timeout(30)
            ->withHeaders(['Accept' => 'application/xml,text/xml;q=0.9,*/*;q=0.8', 'User-Agent' => 'Modulia/1.0 (+https://modulia.ro)'])
            ->retry(2, 2000, throw: false)
            ->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('BNR nu a raspuns (' . $response->status() . ') la ' . $url);
        }

        return $response->body();
    }

    private static function save(array $rates): int
    {
        foreach ($rates as $rate) {
            ExchangeRate::query()->updateOrCreate(
                ['currency' => $rate['currency'], 'rate_date' => $rate['date']],
                ['rate' => $rate['rate']]
            );
        }

        return count($rates);
    }
}
