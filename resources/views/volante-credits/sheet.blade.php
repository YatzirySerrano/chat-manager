{{--
    Branded «Créditos autorizados de asesores volante» sheet (Mr. Lana).
    Self-contained: inline CSS, the logo as a data: URI, no scripts, nothing
    remote. The same document is shown on screen (iframe), printed to PDF
    (letter landscape, the table flowing across pages) and captured as a
    full-page PNG. App\Reports\VolanteCredits\VolanteCreditsSheet.
--}}
@php
    $money = static fn (float $amount): string => '$'.number_format($amount, 2, '.', ',');
    $tipoTone = static function (string $tipo): string {
        return match (mb_strtolower(trim($tipo))) {
            'nuevo' => 'green',
            'reactivación', 'reactivacion' => 'cyan',
            'renovación', 'renovacion' => 'amber',
            default => 'grey',
        };
    };
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $gestores ? 'Créditos autorizados' : 'Créditos de volantes' }} · {{ $weekLabel }}</title>
    <style>
        @page { size: letter landscape; margin: 10mm 10mm 14mm; }
        :root {
            --lime: #9BDD4F; --lime-edge: #86C93F; --lime-soft: #EAF6DC;
            --cyan: #80D8E8; --cyan-soft: #E2F5F9; --teal: #1E6672;
            --green-text: #3D7A1F; --green-dark: #2F6A2F;
            --amber: #A2660E; --amber-soft: #FCE9C8;
            --red: #B03A3A; --grey: #4A5056; --grey-soft: #E8EAEC;
            --ink: #111518; --muted: #5D646B; --line: #E3E6E8; --page: #EEF1EF;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { background: var(--page); }
        body {
            font-family: 'DejaVu Sans', Verdana, 'Segoe UI', Arial, sans-serif;
            color: var(--ink); font-size: 13px; line-height: 1.4;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
        .wrap { max-width: 1180px; margin: 0 auto; padding: 22px 26px 40px; }
        body.mode-screen { min-height: 100vh; }
        body.mode-screen .wrap { background: #fff; box-shadow: 0 6px 30px rgba(20,30,25,.12); margin: 22px auto; border-radius: 16px; }

        /* Header: the same band as the page */
        .head { border-radius: 16px; overflow: hidden; background: #0F2F38; color: #fff; margin-bottom: 18px; }
        .head .band { display: flex; align-items: center; gap: 22px; padding: 18px 26px; background: linear-gradient(90deg, #0F2F38, #164a54 55%, var(--teal)); }
        .head .logo { flex: none; background: #fff; border-radius: 12px; padding: 9px 16px; }
        .head .logo img { height: 54px; width: auto; display: block; }
        .head .titles { flex: 1; min-width: 0; }
        .head .kicker { font-size: 12px; font-weight: 700; color: var(--cyan); }
        .head h1 { margin-top: 2px; font-size: 27px; font-weight: 900; line-height: 1.1; color: #fff; }
        .head h1 span { color: var(--lime); }
        .head .period { flex: none; text-align: center; }
        .badge { display: inline-block; background: linear-gradient(90deg, var(--lime), var(--cyan)); border-radius: 999px; padding: 7px 22px; color: #0F2F38; font-size: 16px; font-weight: 900; letter-spacing: .6px; }
        .period .span { margin-top: 6px; font-size: 12px; font-weight: 600; color: rgba(255,255,255,.82); }
        .period .open { margin-left: 4px; font-size: 10.5px; font-weight: 700; color: #FDE68A; background: rgba(252,211,77,.2); border-radius: 10px; padding: 1px 8px; }
        .head .rule { height: 6px; background: linear-gradient(90deg, var(--lime), var(--cyan)); }

        .filters { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: -6px 0 16px; }
        .filters .k { font-size: 11px; font-weight: 700; color: var(--muted); }
        .filters .f { font-size: 11.5px; font-weight: 800; color: var(--teal); background: var(--cyan-soft); border: 1px solid var(--cyan); border-radius: 999px; padding: 3px 11px; }

        /* Summary chips */
        .chips { display: flex; gap: 14px; margin-bottom: 20px; }
        .chip { flex: 1; background: #fff; border: 1px solid var(--line); border-left: 6px solid var(--lime); border-radius: 12px; padding: 12px 16px; box-shadow: 0 1px 3px rgba(20,30,25,.06); }
        .chip.cyan { border-left-color: var(--cyan); }
        .chip.teal { border-left-color: var(--teal); }
        .chip .k { font-size: 11px; font-weight: 700; letter-spacing: .4px; color: var(--muted); text-transform: uppercase; }
        .chip .v { margin-top: 4px; font-size: 24px; font-weight: 900; letter-spacing: .3px; color: var(--ink); }
        .chip.cyan .v { color: var(--teal); }

        /* Volante block */
        .vol { margin-bottom: 18px; break-inside: avoid; }
        .vol-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; background: var(--lime-soft); border-radius: 10px 10px 0 0; padding: 9px 14px; border-bottom: 2px solid var(--lime); }
        .vol-head .name { font-size: 15px; font-weight: 800; letter-spacing: .3px; color: var(--green-dark); }
        .vol-head .name .lbl { font-size: 10.5px; font-weight: 700; letter-spacing: .6px; color: var(--muted); text-transform: uppercase; margin-right: 6px; }
        .vol-head .meta { font-size: 12px; color: var(--muted); font-weight: 600; white-space: nowrap; }
        .vol-head .meta b { color: var(--green-text); font-size: 13.5px; }

        table.grid { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 12.5px; background: #fff; }
        table.grid thead th {
            background: linear-gradient(90deg, #1A5C67, var(--teal)); color: #fff; text-align: left; font-weight: 700;
            font-size: 11px; letter-spacing: .5px; padding: 7px 12px; text-transform: uppercase;
        }
        table.grid th.num, table.grid td.num { text-align: right; }
        table.grid td { padding: 7px 12px; border-bottom: 1px solid var(--line); color: #23292E; vertical-align: top; }
        table.grid { border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(20,30,25,.08); margin-bottom: 16px; }
        table.grid td.suc-cell { background: var(--cyan-soft) !important; border-right: 1px solid var(--line); vertical-align: middle; }
        table.grid td.gestor { background: #FAFBFA !important; border-right: 1px solid var(--line); vertical-align: middle; }
        table.grid td.gestor .who { display: block; font-weight: 800; color: var(--ink); font-size: 12.5px; }
        table.grid td.gestor .role { display: block; font-size: 10px; color: var(--muted); font-weight: 600; letter-spacing: .3px; }
        table.grid td.cliente .lbl { font-size: 9.5px; font-weight: 700; color: var(--muted); letter-spacing: .5px; text-transform: uppercase; }
        .suc.none { background: var(--grey-soft); color: var(--grey); }
        .prod { display: inline-block; font-size: 11px; font-weight: 800; letter-spacing: .3px; background: var(--grey-soft); color: var(--grey); border-radius: 8px; padding: 2px 9px; }
        table.grid td.money { font-weight: 800; color: var(--green-text); white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.grid td.date { white-space: nowrap; color: var(--muted); font-weight: 600; }
        table.grid td.cliente { font-weight: 600; color: var(--ink); }
        .suc { display: inline-block; font-size: 11px; font-weight: 800; letter-spacing: .4px; background: #fff; border: 1px solid var(--cyan); color: var(--teal); border-radius: 8px; padding: 2px 9px; text-transform: uppercase; }
        .pill { display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: .3px; border-radius: 10px; padding: 2px 10px; }
        .pill.green { background: var(--lime-soft); color: var(--green-text); }
        .pill.cyan { background: var(--cyan-soft); color: var(--teal); }
        .pill.amber { background: var(--amber-soft); color: var(--amber); }
        .pill.grey { background: var(--grey-soft); color: var(--grey); }
        tr.subtotal td { background: var(--lime-soft) !important; font-weight: 800; color: var(--green-dark); border-bottom: 2px solid var(--lime); font-size: 11.5px; letter-spacing: .3px; text-transform: uppercase; }
        tr.subtotal td.money { color: var(--green-dark); }
        .nomoney { font-size: 10.5px; font-weight: 700; color: var(--amber); background: var(--amber-soft); border-radius: 10px; padding: 2px 8px; }
        tr.section td { background: #0F2F38 !important; color: #fff; font-weight: 900; font-size: 13px; letter-spacing: .4px; padding: 9px 14px; border-bottom: 3px solid var(--lime); }
        tr.section td small { margin-left: 10px; font-size: 11.5px; font-weight: 700; color: var(--cyan); letter-spacing: .2px; }
        table.grid td.analyst { font-weight: 700; color: var(--teal); font-size: 12px; }

        /* Grand total */
        .grand { margin-top: 6px; display: flex; justify-content: flex-end; }
        .grand .box { background: linear-gradient(90deg, var(--teal), #114b55); color: #fff; border-radius: 12px; padding: 12px 24px; display: flex; align-items: baseline; gap: 16px; box-shadow: 0 3px 10px rgba(20,60,70,.25); }
        .grand .box .k { font-size: 12px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; opacity: .9; }
        .grand .box .v { font-size: 26px; font-weight: 900; letter-spacing: .3px; }

        /* Empty */
        .empty { text-align: center; padding: 60px 30px; color: var(--muted); }
        .empty .big { font-size: 46px; }
        .empty h2 { margin-top: 14px; font-size: 18px; color: var(--ink); font-weight: 800; }
        .empty p { margin-top: 8px; font-size: 13.5px; }
        .empty .hint { margin-top: 14px; display: inline-block; background: var(--amber-soft); color: var(--amber); border-radius: 10px; padding: 8px 16px; font-weight: 700; font-size: 12.5px; }

        /* Footer */
        .foot { margin-top: 26px; border-top: 1px solid var(--line); padding-top: 10px; display: flex; justify-content: space-between; font-size: 10.5px; color: var(--muted); }
        .foot b { color: var(--ink); font-family: Consolas, 'DejaVu Sans Mono', monospace; }
    </style>
</head>
<body class="mode-{{ $mode }}">
<div class="wrap">
    <header class="head">
        <div class="band">
            @if ($logo)
                <div class="logo"><img src="{{ $logo }}" alt="Mr. Lana"></div>
            @endif
            <div class="titles">
                <div class="kicker">Mesa de Control</div>
                <h1>Créditos autorizados <span>{{ $gestores ? 'gestores' : 'asesores volante' }}</span></h1>
            </div>
            <div class="period">
                <span class="badge">{{ $weekLabel }}</span>
                <div class="span">{{ $spanLabel }}@if ($periodOpen)<span class="open">En curso</span>@endif</div>
            </div>
        </div>
        <div class="rule"></div>
    </header>
    @if (! empty($activeFilters))
        <div class="filters">
            <span class="k">Filtrado por</span>
            @foreach ($activeFilters as $label)
                <span class="f">{{ $label }}</span>
            @endforeach
        </div>
    @endif

    @if (! empty($branches))
        <section class="chips">
            <div class="chip teal">
                <div class="k">Monto autorizado</div>
                <div class="v">{{ $money((float) $totals['amount']) }}</div>
            </div>
            <div class="chip cyan">
                <div class="k">Créditos autorizados</div>
                <div class="v">{{ number_format((int) $totals['count'], 0, '.', ',') }}</div>
            </div>
            <div class="chip">
                <div class="k">Sucursales · {{ $gestores ? 'Personas' : 'Gestores' }}</div>
                <div class="v">{{ (int) ($totals['sucursales'] ?? 0) }} · {{ (int) $totals['volantes'] }}</div>
            </div>
        </section>

        <table class="grid">
            <thead>
                <tr>
                    <th style="width: 13%">Sucursal</th>
                    <th style="width: {{ $gestores ? 17 : 20 }}%">{{ $gestores ? 'Quién la pidió' : 'Gestor' }}</th>
                    <th style="width: 9%">Fecha</th>
                    <th>Cliente</th>
                    <th style="width: 11%">Tipo</th>
                    <th style="width: 9%">Producto</th>
                    @if ($gestores)
                        <th style="width: 14%">Autorizó (MC)</th>
                    @endif
                    <th class="num" style="width: 11%">Monto</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($sections as $section)
                @if ($gestores)
                    <tr class="section">
                        <td colspan="8">{{ $section['label'] }} <small>{{ $section['count'] }} {{ $section['count'] === 1 ? 'crédito' : 'créditos' }} · {{ $money((float) $section['amount']) }}</small></td>
                    </tr>
                @endif
                @foreach ($section['branches'] as $branch)
                    @php($branchSpan = array_sum(array_map(fn (array $vol): int => count($vol['rows']) + 1, $branch['volantes'])))
                    @foreach ($branch['volantes'] as $volIndex => $vol)
                        @foreach ($vol['rows'] as $rowIndex => $row)
                            <tr>
                                @if ($volIndex === 0 && $rowIndex === 0)
                                    <td class="suc-cell" rowspan="{{ $branchSpan }}">
                                        <span class="suc {{ $branch['sucursal'] === '—' ? 'none' : '' }}">{{ $branch['sucursal'] === '—' ? 'SIN SUCURSAL' : $branch['sucursal'] }}</span>
                                    </td>
                                @endif
                                @if ($rowIndex === 0)
                                    <td class="gestor" rowspan="{{ count($vol['rows']) + 1 }}">
                                        <span class="who">{{ $vol['volante'] }}</span>
                                        <span class="role">{{ $row['role'] ?? 'Gestor volante' }}</span>
                                    </td>
                                @endif
                                <td class="date">{{ $row['date'] }}</td>
                                <td class="cliente"><span class="lbl">Cliente:</span> {{ $row['cliente'] }}</td>
                                <td><span class="pill {{ $tipoTone($row['tipo']) }}">{{ $row['tipo'] }}</span></td>
                                <td><span class="prod">{{ $row['producto'] }}</span></td>
                                @if ($gestores)
                                    <td class="analyst">{{ $row['analyst'] ?? '—' }}</td>
                                @endif
                                <td class="num money">@if ((float) $row['monto'] <= 0)<span class="nomoney">Sin monto</span>@else{{ $money((float) $row['monto']) }}@endif</td>
                            </tr>
                        @endforeach
                        <tr class="subtotal">
                            <td colspan="{{ $gestores ? 5 : 4 }}">Subtotal · {{ $vol['count'] }} {{ $vol['count'] === 1 ? 'crédito' : 'créditos' }}</td>
                            <td class="num money">{{ $money((float) $vol['amount']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
                @endforeach
            </tbody>
        </table>

        <div class="grand">
            <div class="box">
                <span class="k">Total autorizado · {{ $weekLabel }}</span>
                <span class="v">{{ $money((float) $totals['amount']) }}</span>
            </div>
        </div>
    @else
        <section class="empty">
            <div class="big">🧾</div>
            <h2>Sin créditos autorizados esta semana</h2>
            @if (! $tagExists)
                <p>Aún no existe la etiqueta <b>VOLANTE</b>, así que no hay asesores volante marcados.</p>
                <div class="hint">Crea la etiqueta «VOLANTE» y asígnala a los contactos de los asesores volante.</div>
            @else
                <p>No hay créditos autorizados {{ $gestores ? 'a gestores' : 'a asesores volante' }} en {{ $weekLabel }} ({{ $spanLabel }}).</p>
            @endif
        </section>
    @endif

    <footer class="foot">
        <span>
            @if ($folio)
                Folio <b>{{ $folio }}</b> · Emitido {{ $issuedAt }}
            @else
                Folio asignado al descargar · Consultado {{ $issuedAt }}
            @endif
            · Mr. Lana · Mesa de Control
        </span>
        <span>Créditos autorizados {{ $gestores ? 'de gestores' : 'de asesores volante' }}</span>
    </footer>
</div>
</body>
</html>
