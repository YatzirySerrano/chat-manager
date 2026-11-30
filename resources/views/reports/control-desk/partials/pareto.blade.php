{{-- «Diagrama de Pareto de solicitudes procesadas» ($pareto), as the board draws it. --}}
@php
    $figure = \App\Reports\ControlDesk\ParetoFigure::build($pareto);
    $totalAnalysts = $pareto['group']['count'] + $pareto['rest']['count'];
    $noun = fn (int $amount): string => $amount === 1 ? 'analista' : 'analistas';
    $pct = fn (float|int $value): string => \App\Reports\ControlDesk\ParetoFigure::pct((float) $value);
@endphp
<div class="pareto-card">
    @if ($figure === null)
        <div class="empty">Sin base para calcular la concentración: no hay solicitudes procesadas en este periodo.</div>
    @else
        <div class="pareto-legend">
            <span><i class="sw" style="background: var(--pareto-group); border-color: var(--pareto-group-edge)"></i> Grupo hasta el corte</span>
            <span><i class="sw" style="background: var(--pareto-rest); border-color: var(--pareto-rest-edge)"></i> Resto</span>
            <span><i class="sw-line"></i> % acumulado</span>
            <span><i class="sw-cut"></i> Corte del 80%</span>
            <span class="muted" style="margin-left: auto">Total: {{ $fmt::count($pareto['total']) }} solicitudes procesadas</span>
        </div>
        <svg class="pareto-svg" viewBox="0 0 {{ $figure['width'] }} {{ $figure['height'] }}" role="img" aria-label="{{ $pareto['reading'] }}">
            @if ($figure['group_band'])
                <rect x="{{ $figure['group_band']['x'] }}" y="{{ $figure['pad']['top'] - 8 }}" width="{{ $figure['group_band']['width'] }}" height="{{ $figure['plot_height'] + 8 }}" fill="var(--pareto-band)" rx="4"/>
            @endif
            @foreach ($figure['left_ticks'] as $tick)
                <line x1="{{ $figure['pad']['left'] }}" x2="{{ $figure['width'] - $figure['pad']['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" stroke="{{ $tick['zero'] ? '#8A929C' : '#E3E7EA' }}"/>
                <text x="{{ $figure['pad']['left'] - 8 }}" y="{{ $tick['y'] }}" text-anchor="end" dominant-baseline="middle" font-size="11" fill="#616A75">{{ $tick['label'] }}</text>
            @endforeach
            <text transform="translate(14 {{ $figure['pad']['top'] + $figure['plot_height'] / 2 }}) rotate(-90)" text-anchor="middle" font-size="11" font-weight="600" fill="#121921">Solicitudes procesadas</text>
            @foreach ($figure['right_ticks'] as $tick)
                <text x="{{ $figure['width'] - $figure['pad']['right'] + 8 }}" y="{{ $tick['y'] }}" dominant-baseline="middle" font-size="11" @if ($tick['threshold']) font-weight="600" fill="var(--pareto-cut)" @else fill="#616A75" @endif>{{ $tick['label'] }}</text>
            @endforeach
            <text transform="translate({{ $figure['width'] - 12 }} {{ $figure['pad']['top'] + $figure['plot_height'] / 2 }}) rotate(-90)" text-anchor="middle" font-size="11" font-weight="600" fill="var(--pareto-line)">% acumulado</text>
            @foreach ($figure['bars'] as $bar)
                <rect x="{{ $bar['x'] }}" y="{{ $bar['y'] }}" width="{{ $bar['width'] }}" height="{{ $bar['height'] }}" rx="3" fill="{{ $bar['in_group'] ? 'var(--pareto-group)' : 'var(--pareto-rest)' }}" stroke="{{ $bar['in_group'] ? 'var(--pareto-group-edge)' : 'var(--pareto-rest-edge)' }}" stroke-width="1"/>
                @if ($figure['rotate'])
                    <text transform="translate({{ $bar['cx'] + 4 }} {{ $figure['baseline'] + 12 }}) rotate(-40)" text-anchor="end" font-size="11" font-weight="500" fill="#121921">{{ $bar['label'] }}</text>
                @else
                    <text x="{{ $bar['cx'] }}" y="{{ $figure['baseline'] + 18 }}" text-anchor="middle" font-size="11" font-weight="500" fill="#121921">{{ $bar['label'] }}</text>
                @endif
            @endforeach
            <line x1="{{ $figure['pad']['left'] }}" x2="{{ $figure['width'] - $figure['pad']['right'] }}" y1="{{ $figure['threshold_y'] }}" y2="{{ $figure['threshold_y'] }}" stroke="var(--pareto-cut)" stroke-width="1.5" stroke-dasharray="6 4"/>
            @if ($figure['cut'])
                <line x1="{{ $figure['cut']['x'] }}" x2="{{ $figure['cut']['x'] }}" y1="{{ $figure['cut']['y'] }}" y2="{{ $figure['baseline'] }}" stroke="var(--pareto-cut)" stroke-width="1.5" stroke-dasharray="5 4"/>
            @endif
            @if ($figure['line'])
                <path d="{{ $figure['line'] }}" fill="none" stroke="var(--pareto-line)" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>
            @endif
            @foreach ($figure['points'] as $point)
                <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="3.75" fill="#ffffff" stroke="var(--pareto-line)" stroke-width="2"/>
            @endforeach
            @if ($figure['last_label'])
                <text x="{{ $figure['last_label']['x'] }}" y="{{ $figure['last_label']['y'] }}" text-anchor="middle" font-size="11" font-weight="600" fill="var(--pareto-line)">{{ $figure['last_label']['text'] }}</text>
            @endif
            @if ($figure['cut'])
                <circle cx="{{ $figure['cut']['x'] }}" cy="{{ $figure['cut']['y'] }}" r="7" fill="#ffffff" stroke="var(--pareto-cut)" stroke-width="3"/>
                <rect x="{{ $figure['cut']['x'] - $figure['cut']['box_width'] / 2 }}" y="{{ max(2, $figure['cut']['y'] - 38) }}" width="{{ $figure['cut']['box_width'] }}" height="22" rx="5" fill="#ffffff" stroke="color-mix(in oklch, var(--pareto-cut) 40%, white)"/>
                <text x="{{ $figure['cut']['x'] }}" y="{{ max(2, $figure['cut']['y'] - 38) + 15 }}" text-anchor="middle" font-size="12" font-weight="700" fill="var(--pareto-cut)">{{ $figure['cut']['text'] }}</text>
            @endif
        </svg>

        <div class="pareto-boxes">
            <div class="pareto-box group">
                <div class="who">{{ $fmt::count($pareto['group']['count']) }} de {{ $fmt::count($totalAnalysts) }} {{ $noun($totalAnalysts) }} ({{ $pct($pareto['group']['categories_pct']) }})</div>
                <div class="how">{{ $fmt::count($pareto['group']['value']) }} · {{ $pct($pareto['group']['value_pct']) }} del total</div>
                <div class="what">Grupo hasta el corte</div>
            </div>
            <div class="pareto-box rest">
                <div class="who">{{ $fmt::count($pareto['rest']['count']) }} de {{ $fmt::count($totalAnalysts) }} {{ $noun($totalAnalysts) }} ({{ $pct($pareto['rest']['categories_pct']) }})</div>
                <div class="how">{{ $fmt::count($pareto['rest']['value']) }} · {{ $pct($pareto['rest']['value_pct']) }} del total</div>
                <div class="what">Resto</div>
            </div>
        </div>
        <p class="pareto-reading">{{ $pareto['reading'] }}</p>
        @if (count($pareto['items']) === 1)
            <p class="small-note">Solo una analista procesó solicitudes en este periodo: concentra el 100%.</p>
        @endif
        @if (($pareto['reconciliation']['zero_count'] ?? 0) > 0)
            <p class="small-note">{{ $fmt::count($pareto['reconciliation']['zero_count']) }} {{ $noun((int) $pareto['reconciliation']['zero_count']) }} sin solicitudes procesadas no {{ $pareto['reconciliation']['zero_count'] === 1 ? 'aparece' : 'aparecen' }} en la gráfica.</p>
        @endif
        <p class="small-note">Lectura de concentración, no un ranking de productividad: revisa también horas, complejidad, SLA y FPY.</p>
    @endif
</div>
