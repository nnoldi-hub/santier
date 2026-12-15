<?php

namespace App\Http\Controllers;

use App\Models\ProjectBudgetLine;
use App\Models\Project;
use App\Support\BudgetSpreadsheetImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Buget din Excel: template download, upload, preview, import as a new
 * active budget version.
 */
class BudgetImportController extends Controller
{
    private const SESSION_KEY = 'budget_imports';

    public function show(Request $request, Project $project): Response
    {
        $this->authorize('update', $project);

        $token = (string) $request->query('fisier', '');
        $stored = $token !== '' ? $request->session()->get(self::SESSION_KEY . '.' . $token) : null;
        $preview = null;

        if (is_array($stored) && (int) $stored['project_id'] === (int) $project->id) {
            $rows = BudgetSpreadsheetImporter::match($project, $stored['rows']);
            $valid = array_filter($rows, fn (array $row) => $row['error'] === null);

            $preview = [
                'token' => $token,
                'file_name' => $stored['file_name'],
                'rows' => array_values($rows),
                'has_category_column' => $stored['has_category_column'],
                'total' => round(array_sum(array_column($valid, 'amount')), 2),
                'valid_count' => count($valid),
                'error_count' => count($rows) - count($valid),
                'new_phases' => array_values(array_unique(array_map(fn ($row) => $row['phase'], array_filter($valid, fn ($row) => ! $row['phase_exists'])))),
            ];
        }

        return Inertia::render('Projects/BudgetImport', [
            'project' => ['id' => $project->id, 'name' => $project->name],
            'preview' => $preview,
            'categories' => ProjectBudgetLine::$categoryLabels,
            'hasBudget' => (bool) \App\Support\ProjectCostCalculator::activeBudget($project),
        ]);
    }

    public function template(Request $request, Project $project): StreamedResponse
    {
        $this->authorize('view', $project);

        $spreadsheet = BudgetSpreadsheetImporter::template($project);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'buget-' . Str::slug($project->name) . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function upload(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:xlsx,xls,csv,txt'],
        ], [
            'file.required' => 'Alege fisierul Excel cu bugetul.',
            'file.mimes' => 'Fisierul trebuie sa fie Excel (.xlsx, .xls) sau CSV.',
        ]);

        $file = $request->file('file');

        try {
            $read = BudgetSpreadsheetImporter::read($file->getRealPath());
        } catch (RuntimeException $exception) {
            return back()->withErrors(['file' => $exception->getMessage()]);
        }

        $token = Str::random(24);
        $request->session()->put(self::SESSION_KEY . '.' . $token, [
            'project_id' => $project->id,
            'file_name' => $file->getClientOriginalName(),
            'rows' => $read['rows'],
            'has_category_column' => $read['has_category_column'],
        ]);

        return redirect()->route('projects.budget.import.show', [$project, 'fisier' => $token]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'token' => ['required', 'string'],
            'default_category' => ['required', Rule::in(array_keys(ProjectBudgetLine::$categoryLabels))],
            'create_phases' => ['boolean'],
        ]);

        $stored = $request->session()->get(self::SESSION_KEY . '.' . $data['token']);
        if (! is_array($stored) || (int) $stored['project_id'] !== (int) $project->id) {
            return redirect()->route('projects.budget.import.show', $project)->with('error', 'Fisierul a expirat. Incarca-l din nou.');
        }

        try {
            $budget = BudgetSpreadsheetImporter::import($project, $stored['rows'], $data['default_category'], (bool) ($data['create_phases'] ?? true), $request->user()->id);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $request->session()->forget(self::SESSION_KEY . '.' . $data['token']);

        return redirect()->route('projects.budget.show', $project)
            ->with('success', 'Bugetul v' . $budget->version . ' a fost importat din ' . $stored['file_name'] . ' si este acum activ.');
    }
}
