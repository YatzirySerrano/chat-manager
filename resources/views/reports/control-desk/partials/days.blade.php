{{-- «Detalle diario» ($days: DayRow[], $goal for the totals row). --}}
@php
    $totals = ['processed' => 0, 'goal' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];

    foreach ($days as $day) {
        foreach (array_keys($totals) as $key) {
            $totals[$key] += (int) $day[$key];
        }
    }
@endphp
<table class="cd">
    <thead>
        <tr>
            <th style="width: 30%">Día</th>
            <th class="r">Procesadas</th>
            <th class="r">Meta</th>
            <th class="r">Cumplimiento</th>
            <th class="r">Autorizadas</th>
            <th class="r">Rechazadas</th>
            <th class="r">Canceladas</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($days as $day)
            <tr @class(['not-worked' => ! $day['worked']])>
                <td class="day">{{ $day['label'] }}@unless ($day['worked']) <span class="muted">· sin jornada</span>@endunless</td>
                <td class="r">{{ $fmt::count($day['processed']) }}</td>
                <td class="r">{{ $fmt::count($day['goal']) }}</td>
                <td class="r"><span class="pill pill-{{ $fmt::tone($day['compliance']) }}">{{ $fmt::metric($day['compliance'], 'percent') }}</span></td>
                <td class="r">{{ $fmt::count($day['approved']) }}</td>
                <td class="r">{{ $fmt::count($day['rejected']) }}</td>
                <td class="r">{{ $fmt::count($day['cancelled']) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="c muted">Sin días transcurridos en el periodo.</td></tr>
        @endforelse
        @if ($days !== [])
            <tr class="total">
                <td>Total del periodo</td>
                <td class="r">{{ $fmt::count($totals['processed']) }}</td>
                <td class="r">{{ $fmt::count($totals['goal']) }}</td>
                <td class="r">{{ $fmt::metric($goal['compliance'], 'percent') }}</td>
                <td class="r">{{ $fmt::count($totals['approved']) }}</td>
                <td class="r">{{ $fmt::count($totals['rejected']) }}</td>
                <td class="r">{{ $fmt::count($totals['cancelled']) }}</td>
            </tr>
        @endif
    </tbody>
</table>
