<?php

use App\Jobs\SyncMediaReplica;
use App\Models\Storage\MediaReplica;
use App\Services\Storage\LocalMedia;
use App\Services\Storage\MountHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

function warmLocalReplica(string $root, string $path, int $daysAgo, string $contents = 'video'): MediaReplica
{
    File::ensureDirectoryExists(dirname("{$root}/{$path}"));
    file_put_contents("{$root}/{$path}", $contents);

    $replica = new MediaReplica;
    $replica->forceFill([
        'disk' => 'nas', 'path' => $path, 'path_hash' => MediaReplica::hashFor('nas', $path), 'origin' => MediaReplica::ORIGIN_UPLOAD,
        'state' => MediaReplica::SYNCED, 'size_bytes' => strlen($contents), 'synced_at' => now(), 'local_present' => false,
        'created_at' => now()->subDays($daysAgo),
    ])->save();

    return $replica;
}

beforeEach(function () {
    Sleep::fake();
    // 20:00 in Mexico City.
    $this->travelTo(CarbonImmutable::parse('2026-12-22 02:00:00', 'UTC'));
    // Without the drive letter the path is a valid absolute root on Windows too.
    $base = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/cm-warm-'.Str::random(10);
    $this->base = $base;
    $this->root = $base.'/nas';
    File::ensureDirectoryExists($this->root);

    config([
        'filesystems.disks.nas' => ['driver' => 'local', 'root' => $this->root, 'throw' => false, 'mount' => ['marker' => '.m', 'id' => 'warm-test-0001', 'filesystem_types' => 'cifs']],
        'filesystems.disks.media_local.root' => $base.'/local',
        'attachments.storage.local_first.min_free_bytes' => 0,
        'attachments.storage.local_first.cache_max_bytes' => 1000,
        'attachments.storage.local_first.retention_days' => 30,
    ]);

    $this->allowed = true;
    $this->mock(MountHealth::class)->shouldReceive('remoteAllowed')->andReturnUsing(fn (): bool => $this->allowed);
});

afterEach(fn () => File::deleteDirectory($this->base));

test('recent files only on the NAS come back to this server and old ones stay there', function () {
    $recent = warmLocalReplica($this->root, 'a/recent.mp4', 3);
    $old = warmLocalReplica($this->root, 'a/old.mp4', 60);

    $this->artisan('media:warm-local')->assertSuccessful();

    expect(app(LocalMedia::class)->hasLocal('nas', 'a/recent.mp4'))->toBeTrue()
        ->and($recent->refresh()->local_present)->toBeTrue()
        ->and($old->refresh()->local_present)->toBeFalse();
});

test('the newest files win when the local cache has no room for all', function () {
    $older = warmLocalReplica($this->root, 'a/older.mp4', 5, str_repeat('x', 600));
    $newer = warmLocalReplica($this->root, 'a/newer.mp4', 1, str_repeat('y', 600));

    $this->artisan('media:warm-local')->assertSuccessful();

    expect($newer->refresh()->local_present)->toBeTrue()->and($older->refresh()->local_present)->toBeFalse();
});

test('nothing is copied while the NAS does not answer or in a dry run', function () {
    $replica = warmLocalReplica($this->root, 'a/recent.mp4', 3);

    $this->artisan('media:warm-local --dry-run')->expectsOutputToContain('Faltan 1 archivos')->assertSuccessful();
    $this->allowed = false;
    $this->artisan('media:warm-local')->assertSuccessful();

    expect($replica->refresh()->local_present)->toBeFalse();
});

test('transfers with the NAS only run from 18:00 to 07:00 in Mexico City', function (string $utc, bool $allowed) {
    $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    Queue::fake();
    $missing = warmLocalReplica($this->root, 'a/recent.mp4', 3);
    $pending = warmLocalReplica($this->root, 'a/new.mp4', 0);
    $pending->forceFill(['state' => MediaReplica::PENDING, 'local_present' => true])->save();

    expect(app(LocalMedia::class)->transfersAllowed())->toBe($allowed);

    $this->artisan('media:sync')->assertSuccessful();
    $this->artisan('media:warm-local')->assertSuccessful();

    Queue::assertPushed(SyncMediaReplica::class, $allowed ? 1 : 0);
    expect($missing->refresh()->local_present)->toBe($allowed);
})->with([
    '17:59' => ['2026-12-21 23:59:00', false],
    '18:00' => ['2026-12-22 00:00:00', true],
    '06:59' => ['2026-12-22 12:59:00', true],
    '07:00' => ['2026-12-22 13:00:00', false],
]);

test('files waiting for the NAS are copied by day too before their space runs out', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 18:00:00', 'UTC'));
    config(['attachments.storage.local_first.pending_max_bytes' => 1000]);
    warmLocalReplica($this->root, 'a/new.mp4', 0, str_repeat('x', 600))->forceFill(['state' => MediaReplica::PENDING])->save();

    expect(app(LocalMedia::class)->transfersAllowed())->toBeTrue();
});

test('the daily cleanup keeps today and the three days before, and never a file still waiting for the NAS', function () {
    // 07:15 in Mexico City.
    $this->travelTo(CarbonImmutable::parse('2026-12-24 13:15:00', 'UTC'));
    config(['attachments.storage.local_first.retention_days' => 3]);
    $local = app(LocalMedia::class);

    $make = function (string $name, string $at, string $state = MediaReplica::SYNCED) use ($local): MediaReplica {
        $replica = warmLocalReplica($this->root, $name, 0);
        $replica->forceFill(['state' => $state, 'local_present' => true, 'synced_at' => $state === MediaReplica::SYNCED ? $at : null, 'created_at' => $at])->save();
        File::ensureDirectoryExists(dirname($local->absolute('nas', $name)));
        file_put_contents($local->absolute('nas', $name), 'video');

        return $replica;
    };

    $make('a/day-3.mp4', '2026-12-21 16:00:00');
    $make('a/day-4.mp4', '2026-12-20 16:00:00');
    $make('a/pending.mp4', '2026-12-10 16:00:00', MediaReplica::PENDING);

    $this->artisan('media:prune-local')->assertSuccessful();

    expect($local->hasLocal('nas', 'a/day-3.mp4'))->toBeTrue()
        ->and($local->hasLocal('nas', 'a/day-4.mp4'))->toBeFalse()
        ->and($local->hasLocal('nas', 'a/pending.mp4'))->toBeTrue()
        ->and(file_exists($this->root.'/a/day-4.mp4'))->toBeTrue();
});
