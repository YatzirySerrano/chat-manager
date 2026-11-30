{{-- «Tiempos y estadística» ($times). --}}
@php
    $items = [
        ['Lead Time medio', $times['lead_time'], 'minutes', 'De la recepción a la resolución comunicada (incluye esperas)'],
        ['Atención activa media', $times['active_attention'], 'minutes', 'Revisión del expediente, sin esperas ni pausas'],
        ['Tiempo en cola medio', $times['queue_time'], 'minutes', 'De lista a tomada por la analista'],
        ['P90 Lead Time', $times['lead_time_p90'] ?? null, 'minutes', 'El 90 % se resolvió en este tiempo o menos'],
        ['Desviación estándar del Lead Time', $times['lead_time_stddev'], 'minutes', 'Dispersión respecto de la media'],
        ['SLA de cierres', $times['sla_closures'], 'percent', 'Lead Time ≤ '.$fmt::count($times['sla_minutes']).' min · '.$fmt::count($times['evaluable']).' evaluables'],
    ];
@endphp
<div class="cd-grid" style="grid-template-columns: repeat(6, 1fr)">
    @foreach ($items as [$label, $metric, $format, $hint])
        <div class="kpi neutral">
            <div class="kpi-label">{{ $label }}</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($metric)])>{{ $fmt::metric($metric, $format) }}</div>
            <div class="kpi-sub">{{ $hint }}</div>
        </div>
    @endforeach
</div>
