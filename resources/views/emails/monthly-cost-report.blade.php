@php
    $money = fn ($value) => \App\Support\BudgetAlerts::money($value === null ? null : (float) $value);
    $colors = ['over_budget' => '#b91c1c', 'at_risk' => '#92400e', 'missing_costs' => '#1e40af', 'on_track' => '#047857'];
@endphp
<div style="font-family: Arial, sans-serif; color: #111827; max-width: 680px;">
    <h2 style="margin-bottom: 4px;">Costurile santierelor in {{ $report['month_label'] }}</h2>
    <p style="margin: 0 0 16px; color: #4b5563;">
        Buna ziua{{ $recipientName ? ' ' . $recipientName : '' }}. In {{ $report['month_label'] }} s-au inregistrat
        <strong>{{ $money($report['totals']['month_cost']) }}</strong> costuri pe {{ count($report['projects']) }} santiere. Sumele sunt fara TVA.
    </p>

    @foreach($report['projects'] as $row)
        <div style="margin: 0 0 12px; padding: 12px 16px; border: 1px solid #e5e7eb; border-radius: 6px;">
            <div style="display: flex; justify-content: space-between;">
                <strong>{{ $row['name'] }}</strong>
                <span style="color: {{ $colors[$row['status']] ?? '#374151' }}; font-weight: bold;">{{ $row['status_label'] }}</span>
            </div>
            <table style="width: 100%; margin-top: 8px; font-size: 14px; border-collapse: collapse;">
                <tr><td style="color: #6b7280; padding: 2px 0;">Cheltuit in {{ $report['month_label'] }}</td><td style="text-align: right;">{{ $money($row['month_cost']) }}</td></tr>
                <tr><td style="color: #6b7280; padding: 2px 0;">Cost real pana acum</td><td style="text-align: right;">{{ $money($row['actual']) }}@if($row['budget'] !== null) din buget {{ $money($row['budget']) }}@endif</td></tr>
                @if(! empty($row['actual_eur']))
                <tr><td style="color: #6b7280; padding: 2px 0;">In euro (curs BNR al fiecarui cost)</td><td style="text-align: right;">{{ number_format($row['actual_eur'], 0, ',', '.') }} EUR
                    @if(! empty($row['per_sqm_eur'])) · {{ number_format($row['per_sqm_eur'], 2, ',', '.') }} EUR/m² @endif
                </td></tr>
                @endif
                @if($row['progress_pct'] !== null)
                    <tr><td style="color: #6b7280; padding: 2px 0;">Progres lucrari</td><td style="text-align: right;">{{ $row['progress_pct'] }}%@if($row['consumed_pct'] !== null) · {{ rtrim(rtrim(number_format($row['consumed_pct'], 1, ',', '.'), '0'), ',') }}% din buget consumat @endif</td></tr>
                @endif
                @if($row['forecast'] !== null)
                    @php $alarm = in_array($row['status'], ['over_budget', 'at_risk'], true); @endphp
                    <tr><td style="color: #6b7280; padding: 2px 0;">Estimat la final</td><td style="text-align: right; {{ $alarm && ($row['forecast_vs_budget'] ?? 0) > 0 ? 'color: #b91c1c; font-weight: bold;' : '' }}">{{ $money($row['forecast']) }}@if(($row['forecast_vs_budget'] ?? 0) > 0) ({{ $alarm ? '+' . $money($row['forecast_vs_budget']) . ' peste buget' : 'usor peste buget, +' . $money($row['forecast_vs_budget']) }})@endif</td></tr>
                @endif
                @if($row['margin'] !== null)
                    <tr><td style="color: #6b7280; padding: 2px 0;">Marja {{ $row['margin_is_forecast'] ? 'estimata la final' : 'pana acum' }}</td><td style="text-align: right; color: {{ $row['margin'] < 0 ? '#b91c1c' : '#047857' }}; font-weight: bold;">{{ $money($row['margin']) }}</td></tr>
                @endif
            </table>
            @if($row['unassigned_count'] > 0)
                <div style="margin-top: 6px; font-size: 13px; color: #92400e;">{{ $row['unassigned_count'] }} costuri ({{ $money($row['unassigned_sum']) }}) nu sunt puse pe nicio etapa.</div>
            @endif
            <div style="margin-top: 8px;"><a href="{{ $row['url'] }}" style="color: #0369a1;">Deschide in Cost Control Center</a></div>
        </div>
    @endforeach

    @if($report['unassigned_invoices'] > 0)
        <p style="margin: 16px 0; padding: 10px 14px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 6px;">
            {{ $report['unassigned_invoices'] }} facturi primite in SPV asteapta sa fie puse pe santiere.
            <a href="{{ route('start.index') }}" style="color: #0369a1;">Pune-le pe santiere</a>
        </p>
    @endif

    @if($report['has_documents'] ?? true)
        <p style="margin: 16px 0 0; font-size: 13px; color: #4b5563;">Atasat: documentele de cost ale lunii, pe santiere, pentru contabil.</p>
    @else
        <p style="margin: 16px 0 0; font-size: 13px; color: #4b5563;">In {{ $report['month_label'] }} nu s-a inregistrat niciun document de cost (facturi de materiale sau de subcontractori), asa ca nu e nimic de trimis contabilului.</p>
    @endif
    <p style="margin: 8px 0 0; font-size: 12px; color: #6b7280;">Primesti acest raport pe 1 ale fiecarei luni pentru ca esti administrator al contului.</p>
</div>
