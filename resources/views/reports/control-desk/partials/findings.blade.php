{{-- «Hallazgos y plan de acción» ($findings); blank rows to complete by hand. --}}
<table class="cd findings">
    <thead>
        <tr>
            <th style="width: 32%">Hallazgo</th>
            <th style="width: 32%">Acción / plan</th>
            <th style="width: 14%">Responsable</th>
            <th style="width: 10%" class="c">Fecha compromiso</th>
            <th style="width: 12%">Registró</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($findings as $finding)
            <tr>
                <td>{{ $finding['finding'] }}</td>
                <td>{{ $finding['action'] ?? '—' }}</td>
                <td>{{ $finding['responsible'] ?? '—' }}</td>
                <td class="c">{{ $fmt::shortDate($finding['due_date']) }}</td>
                <td>{{ $finding['author'] }}</td>
            </tr>
        @endforeach
        @for ($i = count($findings); $i < max(3, count($findings) + 1); $i++)
            <tr><td class="blank"></td><td></td><td></td><td></td><td></td></tr>
        @endfor
    </tbody>
</table>
@if ($findings === [])
    <p class="small-note">Sin hallazgos registrados en el periodo: usa las filas en blanco para anotarlos a mano.</p>
@endif
