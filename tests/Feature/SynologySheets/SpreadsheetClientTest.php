<?php

use App\Services\SynologySheets\SpreadsheetClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

test('a 403 from a dead DSM session logs in again once and retries', function (int $status) {
    config([
        'synology_sheets.api_url' => 'http://sheets.test',
        'synology_sheets.username' => 'u', 'synology_sheets.password' => 'p',
        'synology_sheets.dsm_host' => 'nas', 'synology_sheets.spreadsheet_id' => 'doc',
    ]);
    Cache::put('synology-sheets:token', 'old', now()->addDay());

    Http::fake([
        'sheets.test/spreadsheets/authorize' => Http::response(['token' => 'new']),
        'sheets.test/spreadsheets/doc' => fn ($request) => $request->hasHeader('Authorization', 'Bearer old')
            ? Http::response([], $status)
            : Http::response(['sheets' => []]),
    ]);

    expect(app(SpreadsheetClient::class)->spreadsheet())->toBe(['sheets' => []])
        ->and(Cache::get('synology-sheets:token'))->toBe('new');
})->with([401, 403]);
