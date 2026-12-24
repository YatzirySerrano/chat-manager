<?php

use App\Exceptions\StorageUnavailable;
use App\Services\Storage\LocalMedia;
use App\Services\Storage\MediaDisk;
use App\Services\Storage\MountHealth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| The NAS share drops between two health checks: its root cannot be opened
| nor created (here, its parent is a file). New files keep being saved on
| this server and old ones answer "not available for now".
*/

beforeEach(function () {
    Queue::fake();
    // Without the drive letter the path is a valid absolute root on Windows too.
    $this->base = preg_replace('/^[A-Za-z]:/', '', str_replace('\\', '/', sys_get_temp_dir())).'/cm-away-'.Str::random(10);
    File::ensureDirectoryExists($this->base);
    file_put_contents($this->base.'/mnt', '');

    config([
        'filesystems.media_disk' => 'nas',
        'filesystems.disks.nas' => ['driver' => 'local', 'root' => $this->base.'/mnt/share', 'throw' => false, 'mount' => ['marker' => '.m', 'id' => 'away-test-0001', 'filesystem_types' => 'cifs']],
        'filesystems.disks.media_local.root' => $this->base.'/local',
        'attachments.storage.local_first.enabled' => true,
        'attachments.storage.local_first.min_free_bytes' => 0,
    ]);
    Storage::forgetDisk(['nas', 'media_local']);
    app(MountHealth::class)->record('nas', null);
});

afterEach(function () {
    Storage::forgetDisk(['nas', 'media_local']);
    File::deleteDirectory($this->base);
});

test('a new file is saved on this server while the share is away', function () {
    $source = $this->base.'/source.jpg';
    file_put_contents($source, 'photo');

    $stored = app(MediaDisk::class)->putNamedFile($source, 'media/2026', 'Foto', 'jpg');

    expect($stored)->toBe(['disk' => 'nas', 'path' => 'media/2026/Foto.jpg'])
        ->and(app(LocalMedia::class)->hasLocal('nas', 'media/2026/Foto.jpg'))->toBeTrue();
});

test('a file only on the NAS is unavailable for now while the share is away', function () {
    app(LocalMedia::class)->open('nas', 'media/2026/old.jpg');
})->throws(StorageUnavailable::class, 'el NAS no responde');
