<div style="font-family: Arial, sans-serif; color: #111827;">
    <h2 style="margin-bottom: 8px;">
        {{ $type === 'digest' ? 'Rezumat saptamanal costuri' : 'Alerta buget' }}{{ $whiteLabel ? '' : ' Modulia' }}
    </h2>

    <p style="margin: 0 0 12px;">Buna ziua{{ $recipientName ? ' ' . $recipientName : '' }},</p>

    <p style="margin: 0 0 16px;">
        @if($type === 'digest')
            Proiectele de mai jos cer atentie saptamana aceasta. Sumele sunt fara TVA.
        @else
            Situatia bugetului s-a schimbat pe {{ count($rows) === 1 ? 'un proiect' : 'mai multe proiecte' }}. Sumele sunt fara TVA.
        @endif
    </p>

    @php
        $colors = [
            'over_budget' => ['#fef2f2', '#fecaca', '#b91c1c'],
            'at_risk' => ['#fffbeb', '#fde68a', '#92400e'],
            'missing_costs' => ['#eff6ff', '#bfdbfe', '#1e40af'],
        ];
    @endphp

    @foreach($rows as $row)
        @php [$bg, $border, $text] = $colors[$row['status']] ?? ['#f9fafb', '#e5e7eb', '#374151']; @endphp
        <div style="margin: 0 0 12px; padding: 12px 16px; background: {{ $bg }}; border: 1px solid {{ $border }}; border-radius: 6px;">
            <div style="color: {{ $text }}; font-weight: bold;">
                {{ $row['status_label'] }}: {{ $row['project_name'] }}@if($row['phase_name']) / {{ $row['phase_name'] }}@endif
            </div>
            <div style="margin-top: 4px; color: #374151;">{{ \App\Support\BudgetAlerts::sentence($row) }}</div>
            <div style="margin-top: 4px; font-size: 13px; color: #6b7280;">
                Buget {{ \App\Support\BudgetAlerts::money($row['budget']) }} · cost real {{ \App\Support\BudgetAlerts::money($row['actual']) }}@if($row['progress_pct'] !== null) · progres {{ $row['progress_pct'] }}%@endif
            </div>
            @if(!empty($row['phases_over']))
                <div style="margin-top: 4px; font-size: 13px; color: #b91c1c;">Etape peste buget: {{ implode(', ', $row['phases_over']) }}</div>
            @endif
            <div style="margin-top: 8px;"><a href="{{ $row['url'] }}" style="color: #0369a1;">Deschide in Cost Control Center</a></div>
        </div>
    @endforeach

    <p style="margin: 16px 0 0; font-size: 12px; color: #6b7280;">
        Primesti acest email pentru ca esti administrator al contului. Alertele pleaca o singura data, cand situatia se inrautateste.
    </p>
</div>
