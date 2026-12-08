<?php

namespace App\Support\EFactura;

use App\Models\Material;
use App\Models\SupplierProductMapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Suggests which material of ours an invoice line is, and learns from the
 * choices users confirm.
 *
 * Order of confidence:
 * 1. this supplier's product code, confirmed before;
 * 2. this supplier's product name, confirmed before;
 * 3. a material whose name shares most words with the line (a guess the
 *    user must confirm).
 */
class SupplierProductMatcher
{
    public const MATCH_CODE = 'code';
    public const MATCH_NAME = 'name';
    public const MATCH_SIMILAR = 'similar';

    public static array $matchLabels = [
        self::MATCH_CODE => 'Confirmat anterior (cod furnizor)',
        self::MATCH_NAME => 'Confirmat anterior (denumire)',
        self::MATCH_SIMILAR => 'Sugestie dupa denumire',
    ];

    /** Share of a material's name words that must appear in the line. */
    private const SIMILARITY_THRESHOLD = 0.6;

    /**
     * @param  array<int, array{line_no: int, supplier_code: ?string, description: string}>  $lines
     * @return array<int, array{material_id: ?int, match: ?string, match_label: ?string}> keyed by line_no
     */
    public static function suggestForLines(int $tenantId, ?string $supplierCui, array $lines): array
    {
        $materials = Material::query()
            ->where('tenant_id', $tenantId)
            ->where('active', true)
            ->get(['id', 'name']);

        $mappings = $supplierCui
            ? SupplierProductMapping::query()
                ->where('tenant_id', $tenantId)
                ->where('supplier_cui', $supplierCui)
                ->orderByDesc('times_confirmed')
                ->get()
            : collect();

        $suggestions = [];
        foreach ($lines as $line) {
            $suggestions[$line['line_no']] = self::suggest($line, $mappings, $materials);
        }

        return $suggestions;
    }

    /**
     * Remembers the material a user chose for a supplier's product.
     */
    public static function confirm(int $tenantId, string $supplierCui, ?string $supplierCode, string $description, int $materialId): void
    {
        $mapping = SupplierProductMapping::query()->firstOrNew([
            'tenant_id' => $tenantId,
            'supplier_cui' => $supplierCui,
            'description_key' => self::descriptionKey($description),
        ]);

        $sameMaterial = $mapping->exists && (int) $mapping->material_id === $materialId;

        $mapping->fill([
            'supplier_code' => $supplierCode,
            'material_id' => $materialId,
            'times_confirmed' => $sameMaterial ? $mapping->times_confirmed + 1 : 1,
            'last_confirmed_at' => now(),
        ])->save();
    }

    public static function descriptionKey(string $description): string
    {
        return mb_substr(implode(' ', self::words($description)), 0, 191);
    }

    private static function suggest(array $line, Collection $mappings, Collection $materials): array
    {
        $code = $line['supplier_code'] ?? null;

        if ($code !== null) {
            $byCode = $mappings->first(fn (SupplierProductMapping $mapping) => $mapping->supplier_code === $code);
            if ($byCode) {
                return self::result((int) $byCode->material_id, self::MATCH_CODE);
            }
        }

        $key = self::descriptionKey($line['description']);
        $byName = $mappings->first(fn (SupplierProductMapping $mapping) => $mapping->description_key === $key);
        if ($byName) {
            return self::result((int) $byName->material_id, self::MATCH_NAME);
        }

        $lineWords = array_flip(self::words($line['description']));
        $best = null;
        $bestScore = 0.0;

        foreach ($materials as $material) {
            $materialWords = array_values(array_filter(self::words($material->name), fn ($word) => mb_strlen($word) >= 2));
            if ($materialWords === []) {
                continue;
            }

            $shared = count(array_filter($materialWords, fn ($word) => isset($lineWords[$word])));
            $score = $shared / count($materialWords);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $material;
            }
        }

        if ($best && $bestScore >= self::SIMILARITY_THRESHOLD) {
            return self::result((int) $best->id, self::MATCH_SIMILAR);
        }

        return ['material_id' => null, 'match' => null, 'match_label' => null];
    }

    private static function result(int $materialId, string $match): array
    {
        return ['material_id' => $materialId, 'match' => $match, 'match_label' => self::$matchLabels[$match]];
    }

    /**
     * Lowercase words without diacritics or punctuation: "Oțel beton PC52 Ø12" -> [otel, beton, pc52, 12].
     *
     * @return array<int, string>
     */
    private static function words(string $value): array
    {
        $ascii = Str::lower(Str::ascii($value));
        $clean = preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '';

        return array_values(array_filter(explode(' ', $clean), fn ($word) => $word !== ''));
    }
}
