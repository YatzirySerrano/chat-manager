{{-- Blocks of the Mesa de Control boards, printed (fixed light colors of resources/css/app.css). --}}
<style>
    @page { size: letter landscape; }

    .control-desk {
        --success: oklch(0.5 0.13 155);
        --warning: oklch(0.49 0.12 65);
        --info: oklch(0.52 0.13 245);
        --destructive: oklch(0.54 0.2 27);
        --foreground: #121921;
        --success-soft: oklch(0.96 0.03 155);
        --success-soft-foreground: oklch(0.4 0.11 155);
        --warning-soft: oklch(0.96 0.04 80);
        --warning-soft-foreground: oklch(0.42 0.11 60);
        --info-soft: oklch(0.96 0.03 245);
        --info-soft-foreground: oklch(0.43 0.13 245);
        --destructive-soft: oklch(0.96 0.03 27);
        --pareto-group: color-mix(in oklch, var(--success) 62%, oklch(0.88 0.2 128));
        --pareto-group-edge: color-mix(in oklch, var(--pareto-group) 70%, var(--foreground));
        --pareto-band: color-mix(in oklch, var(--success) 9%, white);
        --pareto-rest: color-mix(in oklch, var(--info) 45%, oklch(0.86 0.09 215));
        --pareto-rest-edge: color-mix(in oklch, var(--pareto-rest) 75%, var(--foreground));
        --pareto-line: color-mix(in oklch, var(--info) 55%, oklch(0.42 0.08 215));
        --pareto-cut: var(--destructive);
        font-size: 8.5pt;
    }

    .folio { font-family: 'Consolas', 'DejaVu Sans Mono', 'Courier New', monospace; letter-spacing: 0.04em; }

    .cd-title { display: flex; align-items: flex-end; justify-content: space-between; gap: 16pt; margin: 12pt 0 8pt; }
    .cd-title h1 { font-size: 18pt; }
    .cd-ident { display: grid; grid-template-columns: repeat(2, auto); gap: 4pt 14pt; margin: 0; font-size: 8pt; text-align: left; }
    .cd-ident div { padding-left: 7pt; border-left: 2pt solid #008251; }
    .cd-ident dt { font-size: 6.5pt; font-weight: 700; color: #616A75; text-transform: uppercase; letter-spacing: 0.08em; }
    .cd-ident dd { margin: 0; font-weight: 600; white-space: nowrap; }
    .chip-warn { background: var(--warning-soft); border-color: color-mix(in oklch, var(--warning) 35%, white); color: var(--warning-soft-foreground); }

    /* Sections */
    .cd-section { margin: 0 0 11pt; break-inside: avoid; }
    .cd-section.flow { break-inside: auto; }
    .cd-section.page { break-before: page; }
    .cd-head { display: flex; align-items: baseline; gap: 8pt; margin: 0 0 5pt; padding-bottom: 3pt; border-bottom: 1px solid #E3E7EA; break-after: avoid; }
    .cd-head h2 { margin: 0; font-size: 10.5pt; font-weight: 700; }
    .cd-head p { margin: 0; font-size: 7.5pt; color: #616A75; }
    .cd-grid { display: grid; gap: 6pt; }
    .cd-cols-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10pt; }
    .cd-cols-goal { display: grid; grid-template-columns: 1.1fr 1fr; gap: 10pt; }

    /* KPI cards */
    .kpi { padding: 6pt 8pt 7pt; border: 1px solid #E3E7EA; border-top: 2.5pt solid #008251; border-radius: 5pt; background: #fff; break-inside: avoid; }
    .kpi.approved { border-top-color: var(--success); }
    .kpi.rejected { border-top-color: var(--destructive); }
    .kpi.cancelled { border-top-color: var(--warning); }
    .kpi.neutral { border-top-color: #C3CAD1; }
    .kpi-label { font-size: 6.5pt; font-weight: 700; color: #616A75; text-transform: uppercase; letter-spacing: 0.07em; line-height: 1.25; }
    .kpi-value { margin-top: 2pt; font-size: 14pt; font-weight: 700; letter-spacing: -0.02em; line-height: 1.1; }
    .kpi-value.is-text { font-size: 10.5pt; color: #616A75; }
    .kpi-sub { margin-top: 2pt; font-size: 7pt; color: #616A75; line-height: 1.3; }
    .kpi-sub strong { color: #121921; }

    .note-row { display: flex; flex-wrap: wrap; gap: 6pt; margin-top: 6pt; font-size: 7.5pt; }
    .note { padding: 2pt 8pt; border-radius: 999pt; border: 1px solid #E3E7EA; background: #F6F8F9; color: #616A75; }
    .note strong { color: #121921; }

    /* Goal */
    .goal-card { padding: 8pt 10pt; border: 1px solid #E3E7EA; border-radius: 5pt; break-inside: avoid; }
    .goal-figures { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6pt; }
    .goal-figures .kpi { border-top-width: 1px; }
    .bar-track { position: relative; height: 9pt; margin: 8pt 0 3pt; border-radius: 999pt; background: #EEF1F3; overflow: hidden; }
    .bar-fill { position: absolute; inset: 0 auto 0 0; border-radius: 999pt; }
    .bar-legend { display: flex; justify-content: space-between; font-size: 7pt; color: #616A75; }

    .tone-success { color: var(--success); }
    .tone-warning { color: var(--warning); }
    .tone-destructive { color: var(--destructive); }
    .tone-muted { color: #616A75; }
    .fill-success { background: var(--success); }
    .fill-warning { background: var(--warning); }
    .fill-destructive { background: var(--destructive); }
    .fill-muted { background: #C3CAD1; }
    .pill { display: inline-block; padding: 0.5pt 6pt; border-radius: 999pt; font-size: 7pt; font-weight: 700; }
    .pill-success { background: var(--success-soft); color: var(--success-soft-foreground); }
    .pill-warning { background: var(--warning-soft); color: var(--warning-soft-foreground); }
    .pill-destructive { background: var(--destructive-soft); color: var(--destructive); }
    .pill-muted { background: #F0F2F4; color: #616A75; }

    /* Tables */
    table.cd { width: 100%; border-collapse: collapse; font-size: 7.8pt; }
    table.cd thead { display: table-header-group; }
    table.cd tr { break-inside: avoid; }
    table.cd th { padding: 4pt 6pt; background: #008251; color: #fff; font-size: 7pt; font-weight: 700; text-align: left; border-right: 1px solid #0A8F5C; }
    table.cd th:last-child { border-right: 0; }
    table.cd td { padding: 3pt 6pt; border-bottom: 1px solid #E3E7EA; vertical-align: top; }
    table.cd tbody tr:nth-child(even) td { background: #F6F8F9; }
    table.cd tr.not-worked td { color: #8A929C; }
    table.cd tr.total td { background: #E6F5EE !important; font-weight: 700; border-top: 1.5pt solid #008251; border-bottom: 0; }
    table.cd .r { text-align: right; white-space: nowrap; }
    table.cd .c { text-align: center; }
    table.cd .day::first-letter { text-transform: uppercase; }

    /* Flow */
    .flow-steps { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6pt; }
    .flow-step { padding: 5pt 7pt; border: 1px solid #E3E7EA; border-radius: 5pt; background: #F6F8F9; }
    .flow-step .kpi-value { font-size: 12pt; }
    .causes { margin: 4pt 0 0; padding: 0; list-style: none; font-size: 7.5pt; }
    .causes li { display: flex; justify-content: space-between; padding: 2pt 0; border-bottom: 1px dotted #DDE2E6; }

    /* Pareto */
    .pareto-card { padding: 8pt 10pt; border: 1px solid #E3E7EA; border-radius: 5pt; }
    .pareto-legend { display: flex; flex-wrap: wrap; gap: 4pt 14pt; margin: 0 0 4pt; font-size: 7.5pt; }
    .pareto-legend span { display: inline-flex; align-items: center; gap: 4pt; }
    .sw { display: inline-block; width: 12pt; height: 7pt; border-radius: 2pt; border: 1px solid; }
    .sw-line { display: inline-block; width: 14pt; height: 0; border-top: 2pt solid var(--pareto-line); }
    .sw-cut { display: inline-block; width: 14pt; height: 0; border-top: 1.5pt dashed var(--pareto-cut); }
    .pareto-svg { display: block; width: 100%; height: auto; }
    .pareto-svg text { font-family: inherit; }
    .pareto-boxes { display: grid; grid-template-columns: 1fr 1fr; gap: 6pt; margin-top: 6pt; }
    .pareto-box { padding: 6pt 10pt; border-radius: 5pt; }
    .pareto-box.group { background: var(--success-soft); }
    .pareto-box.rest { background: var(--info-soft); }
    .pareto-box .who { font-size: 8.5pt; font-weight: 700; }
    .pareto-box.group .who { color: var(--success-soft-foreground); }
    .pareto-box.rest .who { color: var(--info-soft-foreground); }
    .pareto-box .how { font-size: 10.5pt; font-weight: 700; }
    .pareto-box .what { font-size: 7pt; color: #616A75; }
    .pareto-reading { margin: 6pt 0 0; padding: 5pt 10pt; border-left: 3pt solid color-mix(in oklch, var(--success) 60%, #E3E7EA); background: #F6F8F9; border-radius: 3pt; font-size: 8.5pt; }
    .small-note { margin: 4pt 0 0; font-size: 7pt; color: #616A75; }

    /* Findings */
    table.findings td { height: 16pt; }
    table.findings td.blank { height: 20pt; }

    /* Signatures */
    .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 48pt; margin: 18pt 30pt 6pt; break-inside: avoid; page-break-inside: avoid; }
    .signature { text-align: center; padding-top: 54pt; }
    .signature .line { border-top: 1pt solid #121921; padding-top: 4pt; }
    .signature .role { font-size: 8.5pt; font-weight: 700; }
    .signature .name { font-size: 8pt; color: #616A75; min-height: 10pt; }
    .signature .date { margin-top: 2pt; font-size: 7pt; color: #8A929C; }
</style>
