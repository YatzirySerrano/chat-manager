<?php

use App\Models\Storage\MediaReplica;
use App\Services\Storage\LocalMedia;
use App\Services\Storage\MountHealth;
use Illuminate\Support\Facades\File;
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
