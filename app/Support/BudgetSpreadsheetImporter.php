<?php

namespace App\Support;

use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use RuntimeException;

/**
 * Budget per phase from an Excel or CSV file: the template Modulia gives,
 * or a deviz export with at least a phase/chapter column and an amount
 * column. Each row: phase, category (optional), amount without VAT,
 * description (optional).
 *
 * Import creates a new active budget version; phases that do not exist
 * yet can be created.
 */
class BudgetSpreadsheetImporter
{
    public const MAX_ROWS = 1000;

    private const HEADERS = [
        'phase' => ['etapa', 'etape', 'faza', 'capitol', 'stadiu', 'obiect', 'lucrare', 'phase'],
        'category' => ['categorie', 'categoria', 'tip', 'tip cost', 'category'],
        'amount' => ['suma', 'suma fara tva', 'valoare', 'valoare fara tva', 'total', 'total fara tva', 'cost', 'buget', 'amount'],
        'description' => ['descriere', 'denumire', 'detalii', 'observatii', 'description'],
    ];

    private const CATEGORY_WORDS = [
        ProjectBudgetLine::CATEGORY_MATERIALS => ['material', 'materiale', 'mat', 'materials'],
        ProjectBudgetLine::CATEGORY_LABOR => ['manopera', 'man', 'munca', 'labor', 'labour'],
        ProjectBudgetLine::CATEGORY_SUBCONTRACTORS => ['subcontractor', 'subcontractori', 'subcontractare', 'sub', 'subcontractors'],
        ProjectBudgetLine::CATEGORY_EQUIPMENT => ['utilaj', 'utilaje', 'echipamente', 'transport', 'equipment'],
        ProjectBudgetLine::CATEGORY_OTHER => ['alte', 'altele', 'alte costuri', 'diverse', 'other'],
    ];

    /**
     * @return array{rows: array<int, array{row: int, phase: string, category: ?string, amount: ?float, description: ?string, error: ?string}>, has_category_column: bool}
     */
    public static function read(string $path): array
    {
        $binder = Cell::getValueBinder();

        try {
            $reader = IOFactory::createReaderForFile($path);
            if ($reader instanceof Csv) {
                // Keep CSV values as text: "35.000" is thirty-five thousand in
                // Romanian writing, not 35; parseAmount() reads both styles.
                Cell::setValueBinder(new StringValueBinder());
                $reader->setDelimiter(self::csvDelimiter($path));
            }
            $sheet = $reader->load($path)->getActiveSheet();
        } catch (\Throwable) {
            throw new RuntimeException('Fisierul nu poate fi citit. Foloseste un fisier Excel (.xlsx, .xls) sau CSV.');
        } finally {
            Cell::setValueBinder($binder);
        }

        $data = $sheet->toArray(null, true, false, false);
        [$headerIndex, $columns] = self::findHeader($data);

        if ($headerIndex === null) {
            throw new RuntimeException('Nu am gasit capul de tabel. Fisierul trebuie sa aiba o coloana „Etapa” (sau Capitol) si una „Suma” (sau Valoare). Descarca sablonul ca model.');
        }

        $rows = [];
        foreach (array_slice($data, $headerIndex + 1, null, true) as $index => $cells) {
            $phase = trim((string) ($cells[$columns['phase']] ?? ''));
            $rawAmount = $cells[$columns['amount']] ?? null;

            if ($phase === '' && ($rawAmount === null || trim((string) $rawAmount) === '')) {
                continue;
            }

            // Totals rows of a deviz are not budget lines.
            if (preg_match('/^(total|subtotal|tva|total general)\b/i', self::normalize($phase))) {
                continue;
            }

            $amount = self::parseAmount($rawAmount);
            $rawCategory = isset($columns['category']) ? trim((string) ($cells[$columns['category']] ?? '')) : '';
            $category = $rawCategory === '' ? null : self::category($rawCategory);

            $error = null;
            if ($phase === '') {
                $error = 'Lipseste etapa.';
            } elseif ($amount === null) {
                $error = 'Suma nu este un numar.';
            } elseif ($amount < 0) {
                $error = 'Suma nu poate fi negativa.';
            } elseif ($rawCategory !== '' && $category === null) {
                $error = 'Categorie necunoscuta: ' . $rawCategory . '.';
            }

            $rows[] = [
                'row' => $index + 1,
                'phase' => mb_substr($phase, 0, 255),
                'category' => $category,
                'amount' => $amount,
                'description' => isset($columns['description']) ? (mb_substr(trim((string) ($cells[$columns['description']] ?? '')), 0, 255) ?: null) : null,
                'error' => $error,
            ];

            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
        }

        if ($rows === []) {
            throw new RuntimeException('Tabelul nu are randuri cu etape si sume.');
        }

        return ['rows' => $rows, 'has_category_column' => isset($columns['category'])];
    }

    /**
     * Rows matched to the project's phases.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function match(Project $project, array $rows): array
    {
        $phases = $project->phases()->get(['id', 'name'])->keyBy(fn (ProjectPhase $phase) => self::normalize($phase->name));

        return array_map(function (array $row) use ($phases) {
            $phase = $phases->get(self::normalize($row['phase']));

            return $row + ['phase_id' => $phase?->id, 'phase_exists' => (bool) $phase];
        }, $rows);
    }

    /**
     * Creates the new active budget version.
     */
    public static function import(Project $project, array $rows, string $defaultCategory, bool $createPhases, ?int $userId): ProjectBudget
    {
        $rows = array_values(array_filter($rows, fn (array $row) => $row['error'] === null));
        if ($rows === []) {
            throw new RuntimeException('Nu exista randuri valide de importat.');
        }

        return DB::transaction(function () use ($project, $rows, $defaultCategory, $createPhases, $userId) {
            $phases = $project->phases()->get(['id', 'name', 'order'])->keyBy(fn (ProjectPhase $phase) => self::normalize($phase->name));
            $nextOrder = (int) $project->phases()->max('order');

            ProjectBudget::query()
                ->where('project_id', $project->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $budget = ProjectBudget::create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'version' => (int) ProjectBudget::query()->where('project_id', $project->id)->max('version') + 1,
                'source' => ProjectBudget::SOURCE_SPREADSHEET,
                'is_active' => true,
                'created_by' => $userId,
            ]);

            foreach ($rows as $row) {
                $key = self::normalize($row['phase']);
                $phase = $phases->get($key);

                if (! $phase && $createPhases) {
                    $phase = ProjectPhase::create([
                        'project_id' => $project->id,
                        'name' => $row['phase'],
                        'type' => 'custom',
                        'status' => 'pending',
                        'progress_pct' => 0,
                        'order' => ++$nextOrder,
                    ]);
                    $phases->put($key, $phase);
                }

                ProjectBudgetLine::create([
                    'tenant_id' => $project->tenant_id,
                    'project_budget_id' => $budget->id,
                    'phase_id' => $phase?->id,
                    'stage_name' => $row['phase'],
                    'category' => $row['category'] ?? $defaultCategory,
                    'description' => $row['description'],
                    'amount' => round((float) $row['amount'], 2),
                ]);
            }

            return $budget;
        });
    }

    /**
     * The template: the project's phases already listed.
     */
    public static function template(Project $project): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Buget');
        $sheet->fromArray(['Etapa', 'Categorie', 'Suma fara TVA', 'Descriere'], null, 'A1');
        $sheet->getStyle('A1:D1')->getFont()->setBold(true);
        $sheet->getStyle('A1:D1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');

        $row = 2;
        foreach ($project->phases()->get(['name']) as $phase) {
            foreach (['Materiale', 'Manopera'] as $category) {
                $sheet->fromArray([$phase->name, $category, null, null], null, 'A' . $row++);
            }
        }
        if ($row === 2) {
            $sheet->fromArray([['Fundatie', 'Materiale', 25000, 'Beton, armatura'], ['Fundatie', 'Manopera', 12000, null], ['Structura', 'Subcontractori', 80000, 'Echipa structura']], null, 'A2');
        }

        $sheet->getStyle('C2:C' . max(200, $row))->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['A' => 36, 'B' => 18, 'C' => 16, 'D' => 40] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $help = $spreadsheet->createSheet();
        $help->setTitle('Instructiuni');
        $help->fromArray([
            ['Cum completezi'],
            ['Un rand = o suma de buget pentru o etapa si o categorie. Poti avea mai multe randuri pe aceeasi etapa.'],
            ['Etapa: numele etapei. Daca nu exista in proiect, Modulia o poate crea la import.'],
            ['Categorie: Materiale, Manopera, Subcontractori, Utilaje sau Alte costuri. Poate lipsi; atunci alegi la import o categorie pentru toate.'],
            ['Suma fara TVA: costul estimat (nu pretul de vanzare), in lei.'],
            ['Merge si un export de deviz: trebuie doar o coloana Etapa/Capitol si una Suma/Valoare.'],
        ], null, 'A1');
        $help->getStyle('A1')->getFont()->setBold(true);
        $help->getColumnDimension('A')->setWidth(110);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * "12.345,67", "12,345.67", "12345.67", "12 345 lei", 12345.67.
     */
    public static function parseAmount(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $text = preg_replace('/[^\d,.\-]/u', '', (string) $value);
        if ($text === '' || $text === '-' || ! preg_match('/\d/', $text)) {
            return null;
        }

        $lastComma = strrpos($text, ',');
        $lastDot = strrpos($text, '.');

        if ($lastComma !== false && $lastDot !== false) {
            // The separator that comes last is the decimal one.
            $decimal = $lastComma > $lastDot ? ',' : '.';
            $thousands = $decimal === ',' ? '.' : ',';
            $text = str_replace([$thousands, $decimal], ['', '.'], $text);
        } elseif ($lastComma !== false) {
            // "12,345" or "1,234,567": thousands groups; "12,5": a decimal comma.
            $text = preg_match('/^-?[1-9]\d{0,2}(,\d{3})+$/', $text) ? str_replace(',', '', $text) : str_replace(',', '.', $text);
        } elseif ($lastDot !== false && preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $text)) {
            // "12.345" in Romanian writing: twelve thousand.
            $text = str_replace('.', '', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    public static function category(string $value): ?string
    {
        $value = self::normalize($value);

        foreach (self::CATEGORY_WORDS as $category => $words) {
            if (in_array($value, $words, true) || $value === $category) {
                return $category;
            }
        }

        foreach (self::CATEGORY_WORDS as $category => $words) {
            foreach ($words as $word) {
                if (mb_strlen($word) >= 4 && str_starts_with($value, $word)) {
                    return $category;
                }
            }
        }

        return null;
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = strtr($value, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't']);

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /** Romanian Excel saves CSV with ";"; other tools with ",". */
    private static function csvDelimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        $firstLine = $handle ? (string) fgets($handle) : '';
        if ($handle) {
            fclose($handle);
        }

        return substr_count($firstLine, ';') >= substr_count($firstLine, ',') && str_contains($firstLine, ';') ? ';' : (str_contains($firstLine, "\t") ? "\t" : ',');
    }

    /**
     * @return array{0: ?int, 1: array<string, int>}
     */
    private static function findHeader(array $data): array
    {
        foreach (array_slice($data, 0, 20, true) as $index => $cells) {
            $columns = [];
            foreach ($cells as $column => $cell) {
                $text = rtrim(self::normalize((string) $cell), ' :*');
                $text = trim(preg_replace('/\(.*?\)/', '', $text) ?? $text);
                foreach (self::HEADERS as $key => $names) {
                    if (! isset($columns[$key]) && in_array($text, $names, true)) {
                        $columns[$key] = $column;
                    }
                }
            }

            if (isset($columns['phase'], $columns['amount'])) {
                return [$index, $columns];
            }
        }

        return [null, []];
    }
}
