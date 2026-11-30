{{-- PDF of the team panel of Mesa de Control (ControlDeskTeamReport). --}}
@extends('reports.control-desk.layout')

@section('eyebrow', 'Mesa de Control · Gerencia')
@section('heading', 'Gerencia de Mesa de Control')
@section('subheading', 'Resultados consolidados del equipo y de cada analista')

@section('ident')
    <div><dt>Equipo</dt><dd>{{ $fmt::count(count($board['analysts'])) }} {{ count($board['analysts']) === 1 ? 'analista' : 'analistas' }}</dd></div>
    <div><dt>Folio</dt><dd class="folio">{{ $folio }}</dd></div>
@endsection

@section('content')
    <section class="cd-section">
        <div class="cd-head"><h2>Resultados generales consolidados</h2><p>Los porcentajes salen de los totales, nunca del promedio de tasas.</p></div>
        @include('reports.control-desk.partials.results', ['results' => $board['results']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Avance del equipo contra la meta</h2><p>Suma de procesadas contra la suma de metas individuales.</p></div>
        @include('reports.control-desk.partials.goal', ['goal' => $board['goal'], 'results' => $board['results']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Capacidad y control de la operación</h2></div>
        @include('reports.control-desk.partials.capacity', ['capacity' => $board['capacity']])
    </section>

    <section class="cd-section flow">
        <div class="cd-head"><h2>Comparativa entre analistas</h2><p>Cada analista se compara con su propia meta.</p></div>
        @include('reports.control-desk.partials.comparison', ['analysts' => $board['analysts'], 'team' => $board['team_row']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Concentración del trabajo</h2><p>Qué proporción de las analistas concentra el 80 % de las solicitudes procesadas.</p></div>
        @include('reports.control-desk.partials.pareto', ['pareto' => $board['pareto']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Tiempos y estadística</h2></div>
        @include('reports.control-desk.partials.times', ['times' => $board['times']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Calidad y flujo de solicitudes</h2></div>
        @include('reports.control-desk.partials.quality-flow', ['quality' => $board['quality'], 'flow' => $board['flow']])
    </section>

    <section class="cd-section flow">
        <div class="cd-head"><h2>Detalle diario del equipo</h2></div>
        @include('reports.control-desk.partials.days', ['days' => $board['days'], 'goal' => $board['goal']])
    </section>

    <section class="cd-section flow">
        <div class="cd-head"><h2>Hallazgos y plan de acción de Gerencia</h2><p>Hallazgos del periodo, acciones correctivas o de mejora, responsable y fecha compromiso.</p></div>
        @include('reports.control-desk.partials.findings', ['findings' => $board['findings']])
    </section>
@endsection
