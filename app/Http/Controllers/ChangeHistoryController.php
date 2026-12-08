<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\Quote;
use App\Models\ResourceDelivery;
use App\Models\ResourceOrder;
use App\Models\SiteBudgetPlan;
use App\Models\SiteContractorPlan;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;
use App\Models\User;
use App\Support\ChangeHistory;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

/**
 * Cont > Istoric modificari: who created, changed or deleted offers, orders,
 * deliveries, invoices, budgets and timesheets, with old and new values.
 */
class ChangeHistoryController extends Controller
{
    /** @var array<class-string, string> */
    public const SUBJECT_LABELS = [
        Project::class => 'Proiect',
        ProjectBudget::class => 'Buget proiect',
        ProjectBudgetLine::class => 'Linie buget proiect',
        Quote::class => 'Oferta',
        ResourceOrder::class => 'Comanda resursa',
        ResourceDelivery::class => 'Livrare',
        MaterialInvoice::class => 'Factura materiale',
        Document::class => 'Document',
        SiteBudgetPlan::class => 'Linie buget',
        SiteContractorPlan::class => 'Plan subcontractor',
        SiteStaffPlan::class => 'Plan personal',
        SiteStaffTimeEntry::class => 'Pontaj',
    ];

    public const EVENT_LABELS = [
        'created' => 'Creat',
        'updated' => 'Modificat',
        'deleted' => 'Sters',
        'restored' => 'Restaurat',
    ];

    /** Readable names for the fields that change most often. */
    public const ATTRIBUTE_LABELS = [
        'name' => 'Nume',
        'title' => 'Titlu',
        'status' => 'Status',
        'total_budget' => 'Buget total',
        'start_date' => 'Data start',
        'end_date' => 'Data final',
        'total_net' => 'Total fara TVA',
        'total_tva' => 'TVA',
        'total_gross' => 'Total cu TVA',
        'discount_pct' => 'Discount %',
        'tva_pct' => 'TVA %',
        'valid_until' => 'Valabila pana la',
        'amount' => 'Suma',
        'amount_net' => 'Suma fara TVA',
        'amount_vat' => 'TVA',
        'amount_total' => 'Total',
        'payment_status' => 'Status plata',
        'invoice_no' => 'Nr. factura',
        'invoice_number' => 'Nr. factura',
        'issue_date' => 'Data emiterii',
        'issued_at' => 'Data emiterii',
        'due_date' => 'Scadenta',
        'ordered_quantity' => 'Cantitate comandata',
        'unit_price' => 'Pret unitar',
        'delivery_date' => 'Data livrarii',
        'received_quantity' => 'Cantitate receptionata',
        'consumed_quantity' => 'Cantitate consumata',
        'returned_quantity' => 'Cantitate returnata',
        'declared_quantity' => 'Cantitate declarata',
        'estimated_cost' => 'Cost estimat',
        'contract_value' => 'Valoare contractata',
        'contract_status' => 'Status contract',
        'is_active' => 'Activ',
        'version' => 'Versiune',
        'category' => 'Categorie',
        'hourly_rate' => 'Tarif orar',
        'hours_worked' => 'Ore lucrate',
        'entry_date' => 'Data',
        'planned_headcount' => 'Persoane planificate',
        'notes' => 'Observatii',
        'description' => 'Descriere',
        'type' => 'Tip',
        'project_id' => 'Proiect',
        'phase_id' => 'Etapa',
        'stage_id' => 'Etapa',
        'supplier_id' => 'Furnizor',
        'supplier_name' => 'Furnizor',
        'contractor_id' => 'Contractor',
    ];

    public function index(Request $request): Response
    {
        $actor = $request->user();
        $this->authorizeRead($actor);

        $filters = $request->validate([
            'subject' => ['nullable', 'string', 'in:' . implode(',', array_map(fn ($class) => class_basename($class), array_keys(self::SUBJECT_LABELS)))],
            'event' => ['nullable', 'string', 'in:' . implode(',', array_keys(self::EVENT_LABELS))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $subjectClass = null;
        if (! empty($filters['subject'])) {
            $subjectClass = collect(array_keys(self::SUBJECT_LABELS))
                ->first(fn ($class) => class_basename($class) === $filters['subject']);
        }

        $activities = Activity::query()
            ->where('log_name', ChangeHistory::LOG_NAME)
            ->where('tenant_id', TenantContext::id($actor))
            ->when($subjectClass, fn ($query, $class) => $query->where('subject_type', $class))
            ->when($filters['event'] ?? null, fn ($query, $event) => $query->where('event', $event))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->with('causer')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Activity $activity) => $this->present($activity));

        return Inertia::render('Account/History', [
            'activities' => $activities,
            'filters' => [
                'subject' => $filters['subject'] ?? '',
                'event' => $filters['event'] ?? '',
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'] ?? '',
            ],
            'subjectOptions' => collect(self::SUBJECT_LABELS)
                ->map(fn ($label, $class) => ['value' => class_basename($class), 'label' => $label])
                ->values(),
            'eventOptions' => collect(self::EVENT_LABELS)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                ->values(),
        ]);
    }

    private function present(Activity $activity): array
    {
        $properties = $activity->properties;
        $new = (array) ($properties->get('attributes') ?? []);
        $old = (array) ($properties->get('old') ?? []);

        $fields = array_unique(array_merge(array_keys($new), array_keys($old)));
        $changes = [];

        foreach ($fields as $field) {
            $changes[] = [
                'field' => $field,
                'label' => self::ATTRIBUTE_LABELS[$field] ?? $field,
                'old' => $this->formatValue($old[$field] ?? null),
                'new' => $this->formatValue($new[$field] ?? null),
            ];
        }

        $causer = $activity->causer;

        return [
            'id' => $activity->id,
            'created_at' => optional($activity->created_at)->format('Y-m-d H:i'),
            'event' => $activity->event,
            'event_label' => self::EVENT_LABELS[$activity->event] ?? (string) $activity->event,
            'subject_type' => self::SUBJECT_LABELS[$activity->subject_type] ?? class_basename((string) $activity->subject_type),
            'subject_label' => (string) ($properties->get('subject_label') ?? ('#' . $activity->subject_id)),
            'causer' => $causer instanceof User ? $causer->name : 'Sistem',
            'changes' => $changes,
        ];
    }

    private function formatValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'Da' : 'Nu';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        $string = (string) $value;

        // Dates are stored as full timestamps; the day is what matters here.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T00:00:00/', $string, $match)) {
            return $match[1];
        }

        return mb_strlen($string) > 200 ? mb_substr($string, 0, 200) . '...' : $string;
    }

    private function authorizeRead(User $user): void
    {
        // Same rule as Cont > Audit acces.
        if (TenantContext::isSuperadmin($user) || $user->hasRole('tenant_admin')) {
            return;
        }

        abort(403);
    }
}
