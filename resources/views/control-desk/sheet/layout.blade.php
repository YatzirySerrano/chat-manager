{{--
    One-page «Tablero» of Mesa de Control (App\Reports\ControlDesk\BoardSheet).
    The same document is the on-screen view (iframe), the PDF (letter
    landscape, printed at 0.66 so the 1600 × 1236 canvas fills one page) and
    the PNG (1600 px, device scale 2): self-contained, no scripts, no remote
    resources.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width={{ $width }}">
    <title>{{ $title }} · {{ $heading }}</title>
    @include('control-desk.sheet.partials.styles')
</head>
<body class="mode-{{ $mode }}">
<main class="sheet">
    <header class="sh-header">
        <div class="sh-logo">
            @if ($logo)
                <img src="{{ $logo }}" alt="Mr. Lana">
            @endif
        </div>
        <div class="sh-titles">
            <h1>{{ $title }}</h1>
            <div class="sh-subtitle">MESA DE CONTROL <span class="dot">·</span> {{ $subject }}</div>
            <div class="sh-tagline">PRODUCTIVIDAD · EFICIENCIA · CALIDAD · RESULTADOS</div>
        </div>
        <div class="sh-period">
            <div class="sh-badge">{{ $badge }}</div>
            <div class="sh-heading">{{ $heading }}</div>
            <div class="sh-types">
                <span @class(['on' => $periodType === 'day'])>DÍA</span> /
                <span @class(['on' => $periodType === 'week'])>SEMANA</span> /
                <span @class(['on' => $periodType === 'month'])>MES</span>@if ($periodType === 'range') / <span class="on">RANGO</span>@endif
            </div>
        </div>
    </header>
    <div class="sh-rule"></div>

    <div class="sh-body" @if ($bodyStyle) style="{{ $bodyStyle }}" @endif>
        @yield('body')
    </div>

    <footer class="sh-footer">
        <span>
            @if ($folio)
                Folio <b>{{ $folio }}</b> · Emitido {{ $issuedAt }}
            @else
                Folio asignado al descargar · Consultado {{ $issuedAt }}
            @endif
            @if ($periodOpen) · Periodo en curso: cifras al momento @endif
            · Reporte de consulta / cierre · Firmas autógrafas
        </span>
        <span>1 / 1</span>
    </footer>
</main>
</body>
</html>
