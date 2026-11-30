{{-- «Calidad y flujo de solicitudes» ($quality, $flow). --}}
<div class="cd-cols-2" style="grid-template-columns: 1fr 1.6fr">
    <div class="cd-grid" style="grid-template-columns: 1fr 1fr">
        <div class="kpi neutral">
            <div class="kpi-label">FPY (correctas a la primera)</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($quality['fpy'])])>{{ $fmt::metric($quality['fpy'], 'percent') }}</div>
            <div class="kpi-sub">Sin reproceso ÷ evaluables</div>
        </div>
        <div class="kpi neutral">
            <div class="kpi-label">Reprocesos</div>
            <div @class(['kpi-value', 'is-text' => ! $fmt::has($quality['reprocess_pct'])])>{{ $fmt::metric($quality['reprocess_pct'], 'percent') }}</div>
            <ul class="causes">
                @forelse ($quality['reprocess_by_cause'] as $cause)
                    <li><span>{{ $cause['label'] }}</span><strong>{{ $fmt::count($cause['count']) }}</strong></li>
                @empty
                    <li><span class="muted">Sin reprocesos registrados</span></li>
                @endforelse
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
