{{-- «Capacidad y control de la operación» ($capacity). --}}
<div class="cd-grid" style="grid-template-columns: repeat(4, 1fr)">
    <div class="kpi neutral">
        <div class="kpi-label">Analistas en meta</div>
        <div class="kpi-value">{{ $fmt::count($capacity['analysts_in_goal']) }} <span class="muted" style="font-size: 9pt">de {{ $fmt::count($capacity['analysts_evaluable']) }}</span></div>
        <div class="kpi-sub">Cumplimiento ≥ 100 % sobre las analistas con meta válida</div>
    </div>
    <div class="kpi neutral">
        <div class="kpi-label">Demanda</div>
        <div class="kpi-value">{{ $fmt::count($capacity['demand']) }}</div>
        <div class="kpi-sub">Solicitudes nuevas del periodo (no son las procesadas)</div>
    </div>
    <div class="kpi neutral">
        <div class="kpi-label">Horas disponibles</div>
        <div @class(['kpi-value', 'is-text' => ! $fmt::has($capacity['available_hours'])])>{{ $fmt::metric($capacity['available_hours'], 'hours') }}</div>
        <div class="kpi-sub">Horas-persona netas disponibles del equipo</div>
    </div>
    <div class="kpi neutral">
        <div class="kpi-label">Takt Time</div>
        <div @class(['kpi-value', 'is-text' => ! $fmt::has($capacity['takt_minutes'])])>{{ $fmt::metric($capacity['takt_minutes'], 'minutes') }}</div>
        <div class="kpi-sub">Minutos de apertura ÷ recibidas: ritmo del equipo, no de cada analista</div>
    </div>
</div>
