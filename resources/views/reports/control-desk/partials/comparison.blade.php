{{-- «Comparativa entre analistas» ($analysts: AnalystRow[], $team: the team row). --}}
<table class="cd">
    <thead>
        <tr>
            <th style="width: 22%">Analista</th>
            <th class="r">Procesadas</th>
            <th class="r">Meta</th>
            <th class="r">Cumplimiento</th>
            <th class="r">Brecha</th>
            <th class="r">Productividad</th>
            <th class="r">SLA de cierres</th>
            <th class="r">FPY</th>
            <th class="r">Horas netas</th>
            <th class="c">En meta</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($analysts as $row)
            <tr>
                <td>{{ $row['name'] }}</td>
                <td class="r">{{ $fmt::count($row['processed']) }}</td>
                <td class="r">{{ $fmt::count($row['goal']) }}</td>
                <td class="r"><span class="pill pill-{{ $fmt::tone($row['compliance']) }}">{{ $fmt::metric($row['compliance'], 'percent') }}</span></td>
                <td class="r">{{ $fmt::signed($row['gap']) }}</td>
                <td class="r">{{ $fmt::metric($row['productivity'], 'decimal') }}</td>
                <td class="r">{{ $fmt::metric($row['sla_closures'], 'percent') }}</td>
                <td class="r">{{ $fmt::metric($row['fpy'], 'percent') }}</td>
                <td class="r">{{ $fmt::metric($row['net_hours'], 'hours') }}</td>
                <td class="c">{{ $row['meets_goal'] === null ? 'Sin meta' : ($row['meets_goal'] ? 'Sí' : 'No') }}</td>
            </tr>
        @empty
            <tr><td colspan="10" class="c muted">Sin analistas con solicitudes o meta en el periodo.</td></tr>
        @endforelse
        <tr class="total">
            <td>Equipo</td>
            <td class="r">{{ $fmt::count($team['processed']) }}</td>
            <td class="r">{{ $fmt::count($team['goal']) }}</td>
            <td class="r">{{ $fmt::metric($team['compliance'], 'percent') }}</td>
            <td class="r">{{ $fmt::signed($team['gap']) }}</td>
            <td class="r">{{ $fmt::metric($team['productivity'], 'decimal') }}</td>
            <td class="r">{{ $fmt::metric($team['sla_closures'], 'percent') }}</td>
            <td class="r">{{ $fmt::metric($team['fpy'], 'percent') }}</td>
            <td class="r">{{ $fmt::metric($team['net_hours'], 'hours') }}</td>
            <td class="c">—</td>
        </tr>
    </tbody>
</table>
