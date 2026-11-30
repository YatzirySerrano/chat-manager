{{-- PDF of the individual board of Mesa de Control (ControlDeskAnalystReport). --}}
@extends('reports.control-desk.layout')

@section('eyebrow', 'Mesa de Control · Tablero individual')
@section('heading', $board['analyst']['name'])
@section('subheading', 'Resultados, meta, tiempos, calidad y flujo de sus solicitudes')

@section('ident')
    <div><dt>Analista</dt><dd>{{ $board['analyst']['name'] }}</dd></div>
    <div><dt>Folio</dt><dd class="folio">{{ $folio }}</dd></div>
@endsection

@section('content')
    <section class="cd-section">
        <div class="cd-head"><h2>Resultados generales</h2><p>Solicitudes concluidas con autorización, rechazo o cancelación en el periodo.</p></div>
        @include('reports.control-desk.partials.results', ['results' => $board['results']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Cumplimiento de la meta y ritmo de trabajo</h2><p>Procesadas contra la suma de las metas diarias del periodo.</p></div>
        @include('reports.control-desk.partials.goal', ['goal' => $board['goal'], 'results' => $board['results']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Tiempos y estadística</h2><p>La velocidad que percibe la sucursal frente al tiempo dedicado a cada expediente.</p></div>
        @include('reports.control-desk.partials.times', ['times' => $board['times']])
    </section>

    <section class="cd-section flow">
        <div class="cd-head"><h2>Detalle diario</h2><p>El total coincide con las cifras superiores.</p></div>
        @include('reports.control-desk.partials.days', ['days' => $board['days'], 'goal' => $board['goal']])
    </section>

    <section class="cd-section">
        <div class="cd-head"><h2>Calidad y flujo de solicitudes</h2><p>Calidad de la producción y conciliación de entradas y salidas del periodo.</p></div>
        @include('reports.control-desk.partials.quality-flow', ['quality' => $board['quality'], 'flow' => $board['flow']])
    </section>

    <section class="cd-section flow">
        <div class="cd-head"><h2>Hallazgos y plan de acción</h2><p>Lo encontrado en el periodo, la acción a seguir, quién la atiende y la fecha compromiso.</p></div>
        @include('reports.control-desk.partials.findings', ['findings' => $board['findings']])
    </section>
@endsection
