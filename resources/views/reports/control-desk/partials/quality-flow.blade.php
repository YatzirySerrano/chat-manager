{{-- «Calidad y flujo de solicitudes» ($quality, $flow). --}}
<div class="cd-cols-2" style="grid-template-columns: 1fr 1.6fr">
    <div class="cd-grid" style="grid-template-columns: 1fr 1fr">
        <div class="kpi neutral">
            <div class="kpi-label">FPY (calidad a la primera)</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($quality['fpy'])])>{{ $fmt::metric($quality['fpy'], 'percent') }}</div>
            <div class="kpi-sub">Sin retro ÷ procesadas</div>
        </div>
        <div class="kpi neutral">
            <div class="kpi-label">Con retroalimentación</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($quality['feedback_pct'])])>{{ $fmt::metric($quality['feedback_pct'], 'percent') }}</div>
            <ul class="causes">
                @foreach ($quality['feedback_distribution'] as $bucket)
                    <li><span>{{ $bucket['label'] }}</span><strong>{{ $fmt::count($bucket['count']) }}</strong></li>
                @endforeach
            </ul>
        </div>
    </div>
    <div>
        <div class="flow-steps">
            <div class="flow-step"><div class="kpi-label">Iniciales</div><div class="kpi-value">{{ $fmt::count($flow['initial']) }}</div><div class="kpi-sub">Abiertas al inicio</div></div>
            <div class="flow-step"><div class="kpi-label">+ Recibidas</div><div class="kpi-value">{{ $fmt::count($flow['received']) }}</div><div class="kpi-sub">Entradas nuevas</div></div>
            <div class="flow-step"><div class="kpi-label">− Resueltas</div><div class="kpi-value">{{ $fmt::count($flow['processed']) }}</div><div class="kpi-sub">Procesadas con resultado</div></div>
            <div class="flow-step"><div class="kpi-label">= Pendientes finales</div><div class="kpi-value">{{ $fmt::count($flow['final_pending']) }}</div><div class="kpi-sub">{{ $fmt::count($flow['out_of_sla_pending']) }} fuera de SLA</div></div>
        </div>
        <div class="note-row">
            <span class="note">− Sin resultado: <strong>{{ $fmt::count($flow['without_outcome']) }}</strong></span>
            <span class="note">− Administrativas: <strong>{{ $fmt::count($flow['administrative']) }}</strong></span>
            <span @class(['note', 'pill-warning' => $flow['unreconciled'] != 0])>Diferencia por conciliar: <strong>{{ $fmt::count($flow['unreconciled']) }}</strong></span>
        </div>
    </div>
</div>
