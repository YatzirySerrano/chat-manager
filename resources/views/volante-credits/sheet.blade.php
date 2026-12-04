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
    <title>Créditos de volantes · {{ $weekLabel }}</title>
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

        /* Header */
        .head { display: flex; align-items: flex-start; gap: 20px; }
        .head .logo { width: 220px; flex: none; }
        .head .logo img { max-width: 210px; max-height: 84px; display: block; }
        .head .titles { flex: 1; padding-top: 4px; }
        .head h1 { font-size: 25px; font-weight: 900; letter-spacing: .3px; line-height: 1.05; color: var(--ink); }
        .head .sub { margin-top: 7px; font-size: 13px; font-weight: 700; letter-spacing: .5px; color: var(--teal); }
        .head .tag { margin-top: 5px; font-size: 11.5px; color: var(--muted); letter-spacing: .5px; }
        .head .period { width: 250px; flex: none; text-align: right; padding-top: 2px; }
        .badge {
            display: inline-block; min-width: 170px; text-align: center;
            background: linear-gradient(90deg, var(--lime), var(--cyan));
            border-radius: 16px; padding: 8px 18px; color: #0F2F38;
            font-size: 17px; font-weight: 900; letter-spacing: .6px;
        }
        .period .span { margin-top: 9px; font-size: 12.5px; font-weight: 700; color: var(--ink); letter-spacing: .3px; }
        .period .open { margin-top: 5px; display: inline-block; font-size: 10.5px; font-weight: 700; color: var(--amber); background: var(--amber-soft); border-radius: 10px; padding: 2px 9px; }
        .rule { height: 6px; margin: 16px 0 18px; background: linear-gradient(90deg, var(--lime), var(--cyan)); border-radius: 3px; }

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
            background: var(--teal); color: #fff; text-align: left; font-weight: 700;
            font-size: 11px; letter-spacing: .5px; padding: 7px 12px; text-transform: uppercase;
        }
        table.grid th.num, table.grid td.num { text-align: right; }
        table.grid td { padding: 7px 12px; border-bottom: 1px solid var(--line); color: #23292E; vertical-align: top; }
        table.grid td.gestor { font-weight: 700; color: var(--teal); background: #FAFBFA; border-right: 1px solid var(--line); vertical-align: middle; }
        table.grid td.money { font-weight: 800; color: var(--green-text); white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.grid td.date { white-space: nowrap; color: var(--muted); font-weight: 600; }
        table.grid td.cliente { font-weight: 600; color: var(--ink); }
        .suc { display: inline-block; font-size: 11px; font-weight: 800; letter-spacing: .4px; background: var(--cyan-soft); color: var(--teal); border-radius: 8px; padding: 2px 9px; text-transform: uppercase; }
        table.grid td.prod { font-weight: 700; color: var(--grey); font-variant-numeric: tabular-nums; }
        .pill { display: inline-block; font-size: 11px; font-weight: 700; letter-spacing: .3px; border-radius: 10px; padding: 2px 10px; }
        .pill.green { background: var(--lime-soft); color: var(--green-text); }
        .pill.cyan { background: var(--cyan-soft); color: var(--teal); }
        .pill.amber { background: var(--amber-soft); color: var(--amber); }
        .pill.grey { background: var(--grey-soft); color: var(--grey); }
        tr.subtotal td { background: var(--lime-soft) !important; font-weight: 800; color: var(--green-dark); border-bottom: none; }
        tr.subtotal td.money { color: var(--green-dark); }
        table.grid { border-radius: 0 0 10px 10px; overflow: hidden; }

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
        <div class="logo">
            @if ($logo)
                <img src="{{ $logo }}" alt="Mr. Lana">
            @endif
        </div>
        <div class="titles">
            <h1>CRÉDITOS AUTORIZADOS<br>ASESORES VOLANTE</h1>
            <div class="sub">MESA DE CONTROL · MR. LANA</div>
            <div class="tag">Créditos nuevos y reactivaciones autorizados en la semana</div>
        </div>
        <div class="period">
            <span class="badge">{{ $weekLabel }}</span>
            <div class="span">{{ $spanLabel }}</div>
            @if ($periodOpen)
                <div class="open">SEMANA EN CURSO · CIFRAS AL MOMENTO</div>
            @endif
        </div>
    </header>
    <div class="rule"></div>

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
                <div class="k">Sucursales · Gestores</div>
                <div class="v">{{ (int) ($totals['sucursales'] ?? 0) }} · {{ (int) $totals['volantes'] }}</div>
            </div>
        </section>

        @foreach ($branches as $branch)
            <section class="vol">
                <div class="vol-head">
                    <div class="name"><span class="lbl">Sucursal</span> {{ $branch['sucursal'] }}</div>
                    <div class="meta">{{ $branch['count'] }} {{ $branch['count'] === 1 ? 'crédito' : 'créditos' }} · <b>{{ $money((float) $branch['amount']) }}</b></div>
                </div>
                <table class="grid">
                    <colgroup>
                        <col style="width: 22%"><col style="width: 11%"><col><col style="width: 13%"><col style="width: 10%"><col style="width: 13%">
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Gestor</th>
                            <th>Fecha</th>
                            <th>Cliente</th>
                            <th>Tipo</th>
                            <th>Producto</th>
                            <th class="num">Monto</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($branch['volantes'] as $vol)
                            @foreach ($vol['rows'] as $row)
                                <tr>
                                    @if ($loop->first)
                                        <td class="gestor" rowspan="{{ count($vol['rows']) }}">{{ $vol['volante'] }}</td>
                                    @endif
                                    <td class="date">{{ $row['date'] }}</td>
                                    <td class="cliente">{{ $row['cliente'] }}</td>
                                    <td><span class="pill {{ $tipoTone($row['tipo']) }}">{{ $row['tipo'] }}</span></td>
                                    <td class="prod">{{ $row['producto'] }}</td>
                                    <td class="num money">{{ $money((float) $row['monto']) }}</td>
                                </tr>
                            @endforeach
                            @if (count($branch['volantes']) > 1)
                                <tr class="subtotal">
                                    <td colspan="5">Subtotal {{ $vol['volante'] }}</td>
                                    <td class="num money">{{ $money((float) $vol['amount']) }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach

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
                <p>No hay créditos autorizados a asesores volante en {{ $weekLabel }} ({{ $spanLabel }}).</p>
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
        <span>Créditos autorizados de asesores volante</span>
    </footer>
</div>
</body>
</html>
