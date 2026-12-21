<?php

namespace App\Console\Commands;

use App\Jobs\CacheMediaLocally;
use App\Models\Storage\MediaReplica;
use App\Services\Storage\LocalMedia;
use App\Services\Storage\MountHealth;
use App\Services\Storage\NasGate;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Sleep;

/**
 * Brings the recent files that are only on the NAS back to this server,
 * newest first and one at a time (the "fetch" turn of NasGate and its speed
 * limit), so viewing them no longer depends on the speed of the NAS. Runs every
 * hour inside the transfer hours; ends by itself when nothing is missing, the time is over, the local
 * cache is nearly full or the NAS stops answering.
 */
class WarmLocalMedia extends Command
{
    /** Failures in a row after which the NAS is left alone until the next run. */
    private const MAX_FAILURES = 10;

    protected $signature = 'media:warm-local
        {--days= : Archivos de los últimos días (por defecto, los que se conservan en el servidor)}
        {--minutes=55 : Duración máxima}
        {--dry-run : Solo informa cuántos archivos faltan}';

    protected $description = 'Trae del NAS al servidor los archivos recientes que ya no tienen copia local';

    public function handle(LocalMedia $local, MountHealth $mounts, NasGate $gate): int
    {
        $missing = $this->missing(max(1, (int) ($this->option('days') ?: config('attachments.storage.local_first.retention_days'))));

        if ($this->option('dry-run')) {
            $this->info('Faltan '.(clone $missing)->count().' archivos ('.round(((int) $missing->sum('size_bytes')) / 1048576, 1).' MB).');

            return self::SUCCESS;
        }

        // Copies made by root could not be read by PHP-FPM (private folders).
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->error('Ejecuta este comando con el usuario del sistema: sudo -u www-data php artisan media:warm-local');

            return self::FAILURE;
        }

        $deadline = now()->addMinutes(max(1, (int) $this->option('minutes')));
        // Below the limit of media:prune-local, which would remove them again.
        $room = (int) (0.9 * (int) config('attachments.storage.local_first.cache_max_bytes')) - (int) MediaReplica::query()
            ->where('state', MediaReplica::SYNCED)->where('local_present', true)->sum('size_bytes');
        $copied = 0;
        $bytes = 0;
        $failures = 0;

        foreach ($missing->orderByDesc('created_at')->orderByDesc('id')->get(['id', 'disk', 'path', 'size_bytes']) as $replica) {
            if (now()->greaterThanOrEqualTo($deadline) || ! $local->transfersAllowed() || $failures >= self::MAX_FAILURES || $bytes + $replica->size_bytes > $room
                || $local->localProblem($replica->size_bytes) === 'local_full') {
                break;
            }

            if ($local->hasLocal($replica->disk, $replica->path)) {
                continue;
            }

            if (! $mounts->remoteAllowed($replica->disk) || ! $this->waitForTurn($gate, $replica->disk, $deadline->getTimestamp())) {
                $failures++;
                Sleep::for(30)->seconds();

                continue;
            }

            app()->call([new CacheMediaLocally($replica->disk, $replica->path), 'handle']);

            if ($local->hasLocal($replica->disk, $replica->path)) {
                $copied++;
                $bytes += $replica->size_bytes;
                $failures = 0;
            } else {
                $failures++;
            }
        }

        $this->info("Archivos traídos al servidor: {$copied} (".round($bytes / 1048576, 1).' MB).');

        return self::SUCCESS;
    }

    /**
     * @return Builder<MediaReplica>
     */
    private function missing(int $days): Builder
    {
        return MediaReplica::query()
            ->where('state', MediaReplica::SYNCED)
            ->where('local_present', false)
            ->where('created_at', '>=', now()->subDays($days))
            ->where('size_bytes', '<=', (int) config('attachments.storage.local_first.cache_on_read_max_bytes'));
    }

    /** A file somebody is opening right now goes first. */
    private function waitForTurn(NasGate $gate, string $disk, int $deadline): bool
    {
        while (now()->getTimestamp() < $deadline) {
            $slot = $gate->acquire($disk, 'fetch', 10);

            if ($slot !== null) {
                $gate->release($slot);

                return true;
            }

            Sleep::for(5)->seconds();
        }

        return false;
    }
}
