<?php

/*
|--------------------------------------------------------------------------
| «ATENCION A SOLICITUDES» in Synology Spreadsheet
|--------------------------------------------------------------------------
|
| Every request completed in Mesa de Control is written as a row of the
| monthly tab («DICIEMBRE 2026», «ENERO 2027»…) of a Synology Office sheet,
| through the official Synology Spreadsheet API (a container on this server,
| docs/conexion/synology-spreadsheet-api.md). The database stays the source
| of truth: the sheet is filled from it on the «sheets» queue, retried while
| the NAS does not answer.
|
*/

return [

    // Off unless configured: nothing is queued nor sent.
    'enabled' => (bool) env('SYNOLOGY_SHEETS_ENABLED', false),

    // The Spreadsheet API container (only on 127.0.0.1 of this server).
    'api_url' => rtrim((string) env('SYNOLOGY_SHEETS_API_URL', 'http://127.0.0.1:3105'), '/'),

    // DSM account the API logs in with (read/write on the document only).
    'username' => env('SYNOLOGY_SHEETS_USERNAME'),
    'password' => env('SYNOLOGY_SHEETS_PASSWORD'),

    // The NAS as the container reaches it («100.103.25.7:5000» over Tailscale).
    'dsm_host' => env('SYNOLOGY_SHEETS_DSM_HOST'),
    'dsm_protocol' => env('SYNOLOGY_SHEETS_DSM_PROTOCOL', 'https'),

    // The document: the id after /oo/r/ in its Synology Office URL.
    'spreadsheet_id' => env('SYNOLOGY_SHEETS_SPREADSHEET_ID'),

    // Requests completed before this day (Y-m-d, team time zone) are never written.
    'since' => env('SYNOLOGY_SHEETS_SINCE'),

    // Tab whose headers and cell formats a new month copies.
    'template_sheet' => env('SYNOLOGY_SHEETS_TEMPLATE_SHEET', 'NOVIEMBRE 2026'),

    // Dates, months and weeks of the sheet.
    'timezone' => env('SYNOLOGY_SHEETS_TIMEZONE', 'America/Mexico_City'),

    // Seconds per API call (opening a large sheet takes a while the first time).
    'timeout' => (int) env('SYNOLOGY_SHEETS_TIMEOUT', 120),

    // Who is who: the analyst's name in ChatManager => as the sheet spells it
    // (each analyst filters the ANALISTA column by it). Names not listed are
    // matched by their words («Maribel Solano» → «MARIBEL SOLANO MARTINEZ»).
    'analysts' => [
        'Wendy' => 'WENDY J FLORES TELLEZ',
        'Maribel Solano' => 'MARIBEL SOLANO MARTINEZ',
        'Angeles Sotelo' => 'ANGELES LIZBETH SOTELO SOTO',
        'Leticia C' => 'LETICIA CABALLERO GONZALEZ',
        'Denise' => 'DENISSE SARAHI DE LA SANCHA ARELLANO',
        'Alejandra' => 'ALEJANDRA ROSAS',
        'Jennifer' => 'JENNIFER ZULEIMA ZAVALETA GASPAR',
        'Eva' => 'EVA CRISTINA SANCHEZ VELASCO',
        'Daniela' => 'DANIELA DOMINGUEZ',
    ],

    // Rows added at the end of a tab that runs out of them.
    'grow_rows' => (int) env('SYNOLOGY_SHEETS_GROW_ROWS', 500),

];
