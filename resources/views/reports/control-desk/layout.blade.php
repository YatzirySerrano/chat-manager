{{--
    PDF of Mesa de Control (letter landscape): the institutional masthead and
    stylesheet of every report plus the blocks of the boards. Inline styles
    and SVG only, nothing loads from the network.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:">
    <title>{{ $title }} · {{ $context->platformName }}</title>
    @include('reports.partials.styles', ['orientation' => \App\Reports\Orientation::Landscape])
    @include('reports.control-desk.styles')
</head>
<body class="landscape control-desk">
    <header class="masthead">
        <div class="brand">
            @include('reports.partials.logo')
            <div>
                <div class="brand-name">{{ $context->platformName }}</div>
                <div class="brand-tagline">Mesa de Control · Reporte institucional</div>
            </div>
        </div>
        <div class="masthead-meta">
            <div>Folio <strong class="folio">{{ $folio }}</strong></div>
            <div>Fecha de emisión <strong>{{ $issuedAt }}</strong> · {{ $context->timezone }}</div>
            <div>Emitido por <strong>{{ $context->actor->name }}</strong></div>
        </div>
    </header>

    <section class="title-block cd-title">
        <div>
            <div class="eyebrow">@yield('eyebrow')</div>
            <h1>@yield('heading')</h1>
            <p class="subtitle">@yield('subheading')</p>
        </div>
        <dl class="cd-ident">
            @yield('ident')
            <div><dt>Periodo</dt><dd>{{ $board['period']['label'] }}</dd></div>
            <div><dt>Del – al</dt><dd>{{ $fmt::shortDate($board['period']['from']) }} – {{ $fmt::shortDate($board['period']['to']) }}</dd></div>
        </dl>
    </section>

    <div class="filters">
        <span class="filters-label">Filtros</span>
        @forelse ($filters as $filter)
            <span class="chip">{{ $filter }}</span>
        @empty
            <span class="chip">Sin filtros adicionales · todo lo que tu alcance permite consultar</span>
        @endforelse
        @if ($board['period']['open'])
            <span class="chip chip-warn">Periodo en curso: avance al momento de la emisión</span>
        @endif
    </div>

    @yield('content')

    @include('reports.control-desk.signatures')

    <p class="document-end">Folio {{ $folio }} · Cifras calculadas sobre totales (nunca promedios de tasas). «No aplica»: denominador cero; «No disponible»: faltan datos. Información limitada a lo que tu rol permite consultar.</p>
</body>
</html>
