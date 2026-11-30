{{-- «Resultados generales» ($results: Results of the board). --}}
@php($r = $results)
<div class="cd-grid" style="grid-template-columns: repeat(7, 1fr)">
    <div class="kpi">
        <div class="kpi-label">Solicitudes procesadas</div>
        <div class="kpi-value">{{ $fmt::count($r['processed']) }}</div>
        <div class="kpi-sub">Autorizadas + rechazadas + canceladas</div>
    </div>
    <div class="kpi approved">
        <div class="kpi-label">Autorizadas</div>
        <div class="kpi-value">{{ $fmt::count($r['approved']) }}</div>
        <div class="kpi-sub"><strong>{{ $fmt::metric($r['approved_pct'], 'percent') }}</strong> de las procesadas</div>
    </div>
    <div class="kpi rejected">
        <div class="kpi-label">Rechazadas</div>
        <div class="kpi-value">{{ $fmt::count($r['rejected']) }}</div>
        <div class="kpi-sub"><strong>{{ $fmt::metric($r['rejected_pct'], 'percent') }}</strong> de las procesadas</div>
    </div>
    <div class="kpi cancelled">
        <div class="kpi-label">Canceladas</div>
        <div class="kpi-value">{{ $fmt::count($r['cancelled']) }}</div>
        <div class="kpi-sub"><strong>{{ $fmt::metric($r['cancelled_pct'], 'percent') }}</strong> de las procesadas</div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Monto autorizado</div>
        <div class="kpi-value">{{ $fmt::currency($r['authorized_amount']) }}</div>
        <div class="kpi-sub">Capital aprobado en las autorizadas</div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Ticket promedio</div>
        <div @class(['kpi-value', 'is-text' => ! $fmt::has($r['average_ticket'])])>{{ $fmt::metric($r['average_ticket'], 'currencyCents') }}</div>
        <div class="kpi-sub">Monto ÷ autorizadas</div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Productividad</div>
        <div @class(['kpi-value', 'is-text' => ! $fmt::has($r['productivity'])])>{{ $fmt::metric($r['productivity'], 'decimal') }}</div>
        <div class="kpi-sub">Solicitudes por hora neta</div>
    </div>
</div>
<div class="note-row">
    <span class="note">Sin resultado (por clasificar): <strong>{{ $fmt::count($r['without_outcome']) }}</strong> · no cuentan como producción</span>
    <span class="note">Administrativas sin trabajo: <strong>{{ $fmt::count($r['administrative']) }}</strong> · se informan aparte</span>
</div>
