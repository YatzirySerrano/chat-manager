{{-- «Cumplimiento de la meta» and «Ritmo de trabajo» ($goal, $results). --}}
@php
    $tone = $fmt::tone($goal['compliance']);
    $width = $fmt::has($goal['compliance']) ? max(0, min(100, (float) $goal['compliance']['value'])) : 0;
@endphp
<div class="cd-cols-goal">
    <div class="goal-card">
        <div class="goal-figures">
            <div class="kpi neutral"><div class="kpi-label">Procesadas</div><div class="kpi-value">{{ $fmt::count($goal['processed']) }}</div></div>
            <div class="kpi neutral"><div class="kpi-label">Meta del periodo</div><div class="kpi-value">{{ $fmt::count($goal['goal']) }}</div></div>
            <div class="kpi neutral"><div class="kpi-label">Cumplimiento</div><div @class(['kpi-value', 'tone-'.$tone, 'is-text' => ! $fmt::has($goal['compliance'])])>{{ $fmt::metric($goal['compliance'], 'percent') }}</div></div>
            <div class="kpi neutral"><div class="kpi-label">Brecha</div><div @class(['kpi-value', 'is-text' => $goal['gap'] === null, 'tone-destructive' => ($goal['gap'] ?? 0) < 0, 'tone-success' => ($goal['gap'] ?? 0) > 0])>{{ $fmt::signed($goal['gap']) }}</div></div>
        </div>
        <div class="bar-track"><div class="bar-fill fill-{{ $tone }}" style="width: {{ $width }}%"></div></div>
        <div class="bar-legend"><span>0</span><span>Las metas diarias se suman; el cumplimiento nunca promedia porcentajes</span><span>Meta {{ $fmt::count($goal['goal']) }}</span></div>
    </div>
    <div class="cd-grid" style="grid-template-columns: repeat(3, 1fr)">
        <div class="kpi neutral">
            <div class="kpi-label">Horas netas</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($results['net_hours'])])>{{ $fmt::metric($results['net_hours'], 'hours') }}</div>
            <div class="kpi-sub">Según jornada e incidencias</div>
        </div>
        <div class="kpi neutral">
            <div class="kpi-label">Tiempo promedio por solicitud</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($results['minutes_per_request'])])>{{ $fmt::metric($results['minutes_per_request'], 'minutes') }}</div>
            <div class="kpi-sub">Minutos netos ÷ procesadas</div>
        </div>
        <div class="kpi neutral">
            <div class="kpi-label">Productividad</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($results['productivity'])])>{{ $fmt::metric($results['productivity'], 'decimal') }}</div>
            <div class="kpi-sub">Procesadas por hora neta</div>
        </div>
    </div>
</div>
