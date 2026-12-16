<?php

namespace MahmoudMhamed\BackupStation;

use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MahmoudMhamed\BackupStation\Contracts\BackupConnectionProvider;
use MahmoudMhamed\BackupStation\Contracts\FiltersScheduledConnections;
use MahmoudMhamed\BackupStation\Exceptions\BackupAlreadyRunningException;
use MahmoudMhamed\BackupStation\Exceptions\BackupStoppedException;
use MahmoudMhamed\BackupStation\Exceptions\QuotaExceededException;
use MahmoudMhamed\BackupStation\Notifications\BackupNotifier;
use MahmoudMhamed\BackupStation\Progress\BackupRun;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;
use Throwable;

class BackupStationService
{
    /**
     * The disk name backups live on. Defaults to the app's
     * filesystems.default when not explicitly set.
     */
    public function diskName(): string
    {
        $disk = config('backup-station.storage.disk');
        return $disk ?: (string) config('filesystems.default', 'local');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /**
     * Existence check tolerant of S3-compatible backends that reject a HEAD
     * request on an existing object — e.g. Garage behind Cloudflare answers a
     * signed HEAD with 403, which Flysystem turns into UnableToCheckFileExistence.
     * Laravel's exists()/fileExists() call the driver directly and ignore the
     * disk `throw` flag, so that would otherwise abort listing, download and
     * delete. On any failure we fall back to a directory LISTING, which these
     * same backends serve without issue.
     */
    protected function diskFileExists(string $path): bool
    {
        $disk = $this->disk();

        try {
            return $disk->exists($path);
        } catch (Throwable) {
            try {
                return in_array($path, $disk->files(self::dirname($path)), true);
            } catch (Throwable) {
                return false;
            }
        }
    }

    /**
     * File size tolerant of the same HEAD-hostile backends: tries the driver's
     * size() (a HEAD request), then falls back to the size reported by a
     * directory LISTING. Returns null when the size cannot be determined.
     */
    protected function diskFileSize(string $path): ?int
    {
        $disk = $this->disk();

        try {
            return (int) $disk->size($path);
        } catch (Throwable) {
            try {
                foreach ($disk->listContents(self::dirname($path), false) as $item) {
                    if ($item->isFile() && $item->path() === $path) {
                        $size = $item->fileSize();

                        return $size === null ? null : (int) $size;
                    }
                }
            } catch (Throwable) {
                // fall through
            }

            return null;
        }
    }

    /** Directory portion of a disk-relative path ('' for a root-level file). */
    protected static function dirname(string $path): string
    {
        $dir = trim(str_replace('\\', '/', \dirname($path)), '/');

        return $dir === '.' ? '' : $dir;
    }

    /**
     * Whether the current disk is a remote/network filesystem where
     * per-file existence checks are expensive (each one is a HEAD request).
     */
    public function isRemoteDisk(): bool
    {
        $cfg = config("filesystems.disks.{$this->diskName()}", []);
        $driver = $cfg['driver'] ?? null;
        return !in_array($driver, ['local', null], true);
    }

    /**
     * Name of the active disk when it is publicly served — the `public`
     * disk, or any local disk rooted inside a web-served folder
     * (storage/app/public, public/, …). Null when the disk is private.
     *
     * Backups on a public disk can be downloaded by anyone who guesses the
     * URL; the dashboard shows a warning banner when this returns a name.
     */
    public function publicDiskName(): ?string
    {
        $disk = $this->diskName();

        if ($disk === 'public') {
            return $disk;
        }

        $cfg = config("filesystems.disks.{$disk}", []);
        if (($cfg['driver'] ?? null) === 'local') {
            $root = (string) ($cfg['root'] ?? '');
            foreach ([storage_path('app/public'), public_path()] as $publicRoot) {
                if ($publicRoot && str_starts_with($root, rtrim($publicRoot, '/'))) {
                    return $disk;
                }
            }
        }

        return null;
    }

    /**
     * Folder/prefix on the disk where backups live.
     */
    public function storageRoot(): string
    {
        return trim((string) config('backup-station.storage.path', 'backup-station'), '/');
    }

    public function pathFor(string $filename): string
    {
        $root = $this->storageRoot();
        return ($root === '' ? '' : $root . '/') . ltrim($filename, '/');
    }

    public function metadataPath(): string
    {
        return $this->pathFor('backups.json');
    }

    /* -------------------------------------------------------------------- */
    /* Connections                                                           */
    /* -------------------------------------------------------------------- */

    protected ?BackupConnectionProvider $connectionProvider = null;

    protected bool $connectionProviderResolved = false;

    public function connectionProvider(): ?BackupConnectionProvider
    {
        if (!$this->connectionProviderResolved) {
            $this->connectionProviderResolved = true;
            $class = config('backup-station.connections_provider');
            if ($class && class_exists($class)) {
                $instance = app($class);
                if ($instance instanceof BackupConnectionProvider) {
                    $this->connectionProvider = $instance;
                }
            }
        }

        return $this->connectionProvider;
    }

    /**
     * Every configured connection name, before the backup-scope settings
     * are applied. The dynamic provider (when configured) wins over the
     * static `connections` list.
     *
     * @return string[]
     */
    public function allBackupConnections(): array
    {
        if ($provider = $this->connectionProvider()) {
            $names = array_values(array_filter($provider->connections()));
            if ($names) {
                return $names;
            }
        }

        return array_values(array_filter(
            (array) (config('backup-station.connections') ?: [config('database.default')])
        ));
    }

    /**
     * Connections a full run covers, depending on how it was triggered:
     * automatic (scheduled) runs respect the backup-scope settings,
     * manual "run everything" requests cover every configured connection.
     *
     * @return string[]
     */
    public function connectionsForRun(bool $scheduled): array
    {
        return $scheduled ? $this->backupConnections() : $this->allBackupConnections();
    }

    /**
     * Connection names an AUTOMATIC (scheduled) backup run covers — the
     * configured list filtered by the backup-scope settings (exclusions,
     * or an "only these" restriction). Manual runs ignore this scope:
     * explicit single-connection runs may target any configured
     * connection, and a manual "all databases" run covers everything.
     * A provider implementing FiltersScheduledConnections narrows the list
     * first (e.g. active tenants only).
     *
     * @return string[]
     */
    public function backupConnections(): array
    {
        $all = $this->allBackupConnections();

        $provider = $this->connectionProvider();
        if ($provider instanceof FiltersScheduledConnections) {
            $all = array_values(array_intersect($all, $provider->scheduledConnections($all)));
        }
        $settings = $this->loadBackupSettings();

        if ($settings['mode'] === 'only' && $settings['only']) {
            return array_values(array_intersect($all, $settings['only']));
        }

        if ($settings['exclude']) {
            return array_values(array_diff($all, $settings['exclude']));
        }

        return $all;
    }

    /* -------------------------------------------------------------------- */
    /* Backup scope settings (settings.json on the storage disk)             */
    /* -------------------------------------------------------------------- */

    public function settingsPath(): string
    {
        return $this->pathFor('settings.json');
    }

    /**
     * Where the automatic-backup scope is managed:
     * 'ui' (dashboard, stored in settings.json) or 'config' (the
     * `scope.only` / `scope.exclude` arrays in config/backup-station.php).
     */
    public function scopeSource(): string
    {
        return config('backup-station.scope.source') === 'config' ? 'config' : 'ui';
    }

    /**
     * @return array{mode:'all'|'only', exclude:string[], only:string[]}
     */
    public function loadBackupSettings(): array
    {
        if ($this->scopeSource() === 'config') {
            $only = array_values(array_filter((array) config('backup-station.scope.only', []), 'is_string'));
            $exclude = array_values(array_filter((array) config('backup-station.scope.exclude', []), 'is_string'));

            return [
                'mode' => $only ? 'only' : 'all',
                'exclude' => $exclude,
                'only' => $only,
            ];
        }

        $defaults = ['mode' => 'all', 'exclude' => [], 'only' => []];

        try {
            $disk = $this->disk();
            if (!$this->diskFileExists($this->settingsPath())) {
                return $defaults;
            }
            $data = json_decode($disk->get($this->settingsPath()) ?: '[]', true);
            if (!is_array($data)) {
                return $defaults;
            }

            return [
                'mode' => ($data['mode'] ?? 'all') === 'only' ? 'only' : 'all',
                'exclude' => array_values(array_filter((array) ($data['exclude'] ?? []), 'is_string')),
                'only' => array_values(array_filter((array) ($data['only'] ?? []), 'is_string')),
            ];
        } catch (Throwable) {
            return $defaults;
        }
    }

    public function saveBackupSettings(array $settings): void
    {
        $this->disk()->put($this->settingsPath(), json_encode([
            'mode' => ($settings['mode'] ?? 'all') === 'only' ? 'only' : 'all',
            'exclude' => array_values(array_unique(array_filter((array) ($settings['exclude'] ?? []), 'is_string'))),
            'only' => array_values(array_unique(array_filter((array) ($settings['only'] ?? []), 'is_string'))),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Human labels for the backup connections, keyed by connection name.
     * Falls back to the raw name when the provider has no label for it.
     *
     * @return array<string,string>
     */
    public function connectionLabels(): array
    {
        $names = $this->allBackupConnections();
        $labels = array_combine($names, $names);

        if ($provider = $this->connectionProvider()) {
            foreach ($provider->labels() as $name => $label) {
                if (isset($labels[$name]) && is_string($label) && $label !== '') {
                    $labels[$name] = $label;
                }
            }
        }

        return $labels;
    }

    /**
     * Resolve the DB config for a connection name: Laravel-declared
     * connections first, then the dynamic provider. Provider-resolved
     * configs are registered into database.connections so DB::connection()
     * works for them everywhere in the package.
     */
    public function connectionConfig(string $connection): ?array
    {
        $cfg = config("database.connections.{$connection}");
        if ($cfg) {
            return $cfg;
        }

        $cfg = $this->connectionProvider()?->configFor($connection);
        if (!$cfg) {
            return null;
        }

        config(["database.connections.{$connection}" => $cfg]);
        DB::purge($connection);

        return $cfg;
    }

    /* -------------------------------------------------------------------- */
    /* Backup runner                                                         */
    /* -------------------------------------------------------------------- */

    /**
     * Hard cap on total bytes the package may store on the disk.
     * Returns 0 when no quota is configured.
     */
    public function totalQuotaBytes(): int
    {
        return ((int) config('backup-station.import.total_quota_kb', 0)) * 1024;
    }

    public function assertWithinQuota(int $incomingBytes = 0): void
    {
        $cap = $this->totalQuotaBytes();
        if ($cap <= 0) return;

        $current = $this->totalSize();
        if (($current + $incomingBytes) > $cap) {
            throw new QuotaExceededException(sprintf(
                'Storage quota exceeded: would use %s, cap is %s.',
                $this->formatBytes($current + $incomingBytes),
                $this->formatBytes($cap)
            ));
        }
    }

    /**
     * Stored backups against the quota. Backups the retention policy
     * deletes after the next run count as free (`reclaimable`): retention
     * only runs after a successful backup, so counting them as used would
     * block the run that frees them, and no backup would ever run again.
     * `exceeded` is true when the next backup would be refused.
     *
     * @return array{enabled:bool, cap:int, used:int, reclaimable:int, after_retention:int, exceeded:bool}
     */
    public function quotaStatus(): array
    {
        $cap = $this->totalQuotaBytes();
        $used = $this->totalSize();

        $reclaimable = 0;
        if ($cap > 0 && $used > $cap) {
            $reclaimable = array_sum(array_map(
                fn ($e) => (int) ($e['size'] ?? 0),
                $this->forecastRetention(0)['entries']
            ));
        }
        $afterRetention = max(0, $used - $reclaimable);

        return [
            'enabled' => $cap > 0,
            'cap' => $cap,
            'used' => $used,
            'reclaimable' => $reclaimable,
            'after_retention' => $afterRetention,
            'exceeded' => $cap > 0 && $afterRetention > $cap,
        ];
    }

    /**
     * A quota that holds every backup the retention policy keeps, from the
     * latest backup size of each database and the schedules: daily copies
     * for keep_for_days (capped by max_backups per database), monthly copies, pinned
     * backups, and the run being written before retention prunes. Plus 20%
     * for growth, rounded up. Null when there is no backup to measure yet,
     * or when nothing limits how many backups are kept.
     *
     * @return array{kb:int, bytes:int, per_backup:int, count:int, regular:int, monthly:int, in_flight:int, pinned:int, pinned_bytes:int}|null
     */
    public function suggestedQuota(): ?array
    {
        $entries = array_filter($this->loadMetadata(), fn ($e) => ($e['status'] ?? null) === 'success'
            && ($e['type'] ?? null) !== 'restore' && (int) ($e['size'] ?? 0) > 0);

        // Latest backup size per database.
        $latest = [];
        usort($entries, fn ($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
        foreach ($entries as $e) {
            $conn = (string) ($e['connection'] ?? '');
            $latest[$conn] ??= (int) $e['size'];
        }
        if (!$latest) {
            return null;
        }

        $inScope = $this->backupConnections();
        $scoped = array_intersect_key($latest, array_flip($inScope));
        $perBackup = (int) ceil(array_sum($scoped ?: $latest) / count($scoped ?: $latest));
        $connections = max(1, count($inScope));

        $perDay = 0.0;
        $perRun = 1;
        foreach ((array) config('backup-station.schedules', []) as $cfg) {
            if (empty($cfg['enabled'])) continue;
            $runConnections = !empty($cfg['connection']) ? 1 : $connections;
            $perDay += $this->scheduleRunsPerDay($cfg) * $runConnections;
            $perRun = max($perRun, $runConnections);
        }

        $keepDays = (int) (config('backup-station.retention.keep_for_days') ?? 0);
        $maxBackups = (int) (config('backup-station.retention.max_backups') ?? 0);
        $monthlyRule = config('backup-station.retention.monthly_keep', []);
        $monthly = !empty($monthlyRule['enabled']) ? max(0, (int) ($monthlyRule['keep_months'] ?? 0)) * $connections : 0;

        $pinned = array_filter($entries, fn ($e) => !empty($e['pinned']));
        $pinnedBytes = array_sum(array_map(fn ($e) => (int) $e['size'], $pinned));

        if ($keepDays <= 0 && $maxBackups <= 0) {
            return null;
        }
        $regular = $keepDays > 0 ? (int) ceil($perDay * $keepDays) : PHP_INT_MAX;
        if ($maxBackups > 0) {
            $regular = min($regular, $maxBackups * $connections);
        }

        $count = $regular + $monthly + $perRun;
        $bytes = (int) ceil(($count * $perBackup + $pinnedBytes) * 1.2);

        // Round up to a whole GB (or MB below 1 GB) so the value is easy to read.
        $unit = $bytes >= 1024 ** 3 ? 1024 ** 3 : 1024 ** 2;
        $bytes = (int) (ceil($bytes / $unit) * $unit);

        return [
            'kb' => intdiv($bytes, 1024),
            'bytes' => $bytes,
            'per_backup' => $perBackup,
            'count' => $count,
            'regular' => $regular,
            'monthly' => $monthly,
            'in_flight' => $perRun,
            'pinned' => count($pinned),
            'pinned_bytes' => $pinnedBytes,
        ];
    }

    /** Average runs per day of one configured schedule. */
    protected function scheduleRunsPerDay(array $cfg): float
    {
        $days = $cfg['days'] ?? ['*'];
        $dayShare = (!is_array($days) || $days === [] || in_array('*', $days, true))
            ? 1.0
            : min(7, count(array_unique($days))) / 7;

        switch ($cfg['frequency'] ?? 'daily') {
            case 'twiceDaily':
                return 2 * $dayShare;
            case 'monthly':
                return 1 / 30;
            case 'cron':
                // Count the runs in the next week (capped at one per 5 min).
                try {
                    $cron = new \Cron\CronExpression((string) ($cfg['cron'] ?? '0 2 * * *'));
                    $at = now();
                    $until = now()->addDays(7);
                    $runs = 0;
                    while ($runs < 2016) {
                        $at = Carbon::instance($cron->getNextRunDate($at));
                        if ($at->gt($until)) break;
                        $runs++;
                    }
                    return $runs / 7;
                } catch (Throwable) {
                    return 1.0;
                }
            default:
                return $dayShare;
        }
    }

    /* -------------------------------------------------------------------- */
    /* Backup runs (progress panel)                                          */
    /* -------------------------------------------------------------------- */

    /**
     * Runs for the dashboard: active ones, successful ones for a few minutes
     * after they finish, and failed ones until dismissed (24 h at most). A
     * run that stopped updating is reported as "stale" with the likely
     * reason. Long connection lists are trimmed to counts.
     */
    public function dashboardRuns(): array
    {
        if (!BackupRun::enabled()) {
            return [];
        }

        $now = time();
        $showSuccess = 60 * max(1, (int) config('backup-station.progress.show_finished_minutes', 10));
        $showFailed = 3600 * max(1, (int) config('backup-station.progress.show_failed_hours', 24));
        $runs = [];

        foreach (BackupRun::recent($this, (int) ceil($showFailed / 3600)) as $r) {
            if (!empty($r['dismissed'])) continue;

            if (in_array($r['status'] ?? null, BackupRun::ACTIVE, true)) {
                $r = $this->applyStopRequest($r);
            }

            $updated = strtotime((string) ($r['updated_at'] ?? '')) ?: 0;
            if ($this->runIsStale($r)) {
                $minutes = max(1, (int) round(($now - $updated) / 60));
                $r['error'] = $this->runProcessDied($r)
                    ? 'The backup process ended before it finished: it was killed, ran out of memory, or php-fpm was reloaded (a deploy does that).'
                    : (($r['status'] ?? null) === 'queued'
                    ? "No queue worker has picked this backup up for {$minutes} min. Check that a worker runs for the backup queue."
                    : "No progress for {$minutes} min: the backup process probably died (killed for memory or time, or the server restarted). Check the server and queue logs.");
                $r['status'] = 'stale';
            }

            $finished = strtotime((string) ($r['finished_at'] ?? '')) ?: $updated;
            $status = $r['status'] ?? 'failed';
            if (in_array($status, ['success', 'stopped'], true) && $now - $finished > $showSuccess) continue;
            if (in_array($status, ['failed', 'partial', 'stale'], true) && $now - $finished > $showFailed) continue;

            $runs[] = $this->compactRun($r);
        }

        // Runs still going first, then newest first (ids start with the time).
        usort($runs, fn ($a, $b) => [in_array($b['status'], BackupRun::ACTIVE, true), $b['id']]
            <=> [in_array($a['status'], BackupRun::ACTIVE, true), $a['id']]);

        return $runs;
    }

    /**
     * Backup ids created by the runs the dashboard shows (finished in the
     * last few minutes, or failed and not dismissed), as id => true. The
     * list highlights these rows as new.
     *
     * @return array<string,true>
     */
    public function newBackupIds(?array $runs = null): array
    {
        $ids = [];
        foreach ($runs ?? $this->dashboardRuns() as $run) {
            foreach ($run['entry_ids'] ?? [] as $id) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    public function dismissRun(string $id): bool
    {
        $run = BackupRun::find($this, $id);
        if (!$run || ($run->isActive() && !$this->runIsStale($run->data))) {
            return false;
        }
        $run->dismiss();

        return true;
    }

    /** Seconds without progress after which a run being stopped is taken for dead. */
    protected const STOP_GRACE = 60;

    /**
     * Stop a waiting or running backup. Databases already backed up are
     * kept; the one being dumped is dropped and the rest are skipped.
     */
    public function stopRun(string $id): bool
    {
        $run = BackupRun::find($this, $id);
        if (!$run || !$run->isActive()) {
            return false;
        }

        $run->requestStop();

        // No process to answer yet. The request stays on the disk in case a
        // worker picks the run up at this very moment.
        if ($run->data['status'] === 'queued') {
            $run->finish(null, true);
        }

        return true;
    }

    /**
     * Mark an active run as being stopped. When its process has not answered
     * or reported anything for a while it is dead, so end the run here.
     */
    protected function applyStopRequest(array $data): array
    {
        $run = new BackupRun($this, $data);
        $requested = $run->stopRequestedAt();
        if ($requested === null) {
            return $data;
        }

        $updated = strtotime((string) ($data['updated_at'] ?? '')) ?: 0;
        if (time() - max($requested, $updated) > self::STOP_GRACE) {
            $run->finish('The backup process did not answer, so it had probably died already.', true);

            return $run->data;
        }

        return ['stopping' => true] + $data;
    }

    /** Its process ran on this server and no longer holds the run lock. */
    protected function runProcessDied(array $run): bool
    {
        return ($run['status'] ?? null) === 'running'
            && ($run['host'] ?? null) === gethostname()
            && $this->runLockIsFree();
    }

    protected function runIsStale(array $run): bool
    {
        if (!in_array($run['status'] ?? null, BackupRun::ACTIVE, true)) {
            return false;
        }
        if ($this->runProcessDied($run)) {
            return true;
        }

        $updated = strtotime((string) ($run['updated_at'] ?? '')) ?: 0;
        $after = max(60, (int) config('backup-station.progress.stale_after', 600));

        return time() - $updated > $after;
    }

    /**
     * Duration of each connection's latest successful backup, in ms.
     *
     * @return array<string,int>
     */
    protected function lastDurations(): array
    {
        $latest = [];
        foreach ($this->loadMetadata() as $e) {
            $conn = $e['connection'] ?? null;
            if (!$conn || empty($e['duration_ms']) || ($e['status'] ?? null) !== 'success' || ($e['type'] ?? null) === 'restore') {
                continue;
            }
            if (!isset($latest[$conn]) || strcmp((string) $e['created_at'], (string) $latest[$conn]['created_at']) > 0) {
                $latest[$conn] = $e;
            }
        }

        return array_map(fn ($e) => (int) $e['duration_ms'], $latest);
    }

    /**
     * Seconds a running backup still needs, or null when there is nothing to
     * judge by. Each database is expected to take as long as its last backup,
     * scaled by how this run compares with those times so far. Databases never
     * backed up before count as an average one.
     */
    protected function remainingSeconds(array $run): ?int
    {
        $started = strtotime((string) ($run['started_at'] ?? ''));
        $connections = $run['connections'] ?? [];
        if (($run['status'] ?? null) !== 'running' || !$started || !$connections) {
            return null;
        }

        $finished = array_filter($connections, fn ($c) => in_array($c['status'] ?? null, ['success', 'failed'], true));
        // Wall time, so the work between two databases is counted as well.
        $spent = $finished ? max(array_map(fn ($c) => (int) strtotime((string) ($c['finished_at'] ?? '')), $finished)) - $started : 0;

        $known = array_filter(array_column($connections, 'expected_ms'));
        if ($known) {
            $average = array_sum($known) / count($known) / 1000;
        } elseif ($finished) {
            $average = $spent / count($finished);
        } else {
            return null;
        }

        $expected = fn (array $c) => !empty($c['expected_ms']) ? $c['expected_ms'] / 1000 : $average;
        $planned = array_sum(array_map($expected, $finished));
        $pace = $planned > 0 ? min(5, max(0.2, $spent / $planned)) : 1;

        $left = 0;
        foreach ($connections as $c) {
            if (($c['status'] ?? null) === 'pending') {
                $left += $expected($c) * $pace;
            } elseif (($c['status'] ?? null) === 'running') {
                $elapsed = time() - (strtotime((string) ($c['started_at'] ?? '')) ?: time());
                $left += max(0, $expected($c) * $pace - $elapsed);
            }
        }

        // 0 = the last database is taking longer than expected: no honest guess.
        return $left > 0 ? (int) ceil($left) : null;
    }

    /** Replace the per-connection list with counts plus the entries worth showing. */
    protected function compactRun(array $r): array
    {
        $counts = ['pending' => 0, 'running' => 0, 'success' => 0, 'failed' => 0, 'skipped' => 0];
        $failed = $done = [];
        $current = null;

        foreach ($r['connections'] ?? [] as $c) {
            $status = $c['status'] ?? 'pending';
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($status === 'failed') {
                $failed[] = $c;
            } elseif ($status === 'success') {
                $done[] = $c;
            } elseif ($status === 'running') {
                $current = $c;
            }
        }

        $r['entry_ids'] = array_values(array_filter(array_column($r['connections'] ?? [], 'entry_id')));
        $r['remaining_seconds'] = $this->remainingSeconds($r);
        unset($r['connections']);
        $r['counts'] = $counts;
        $r['current_connection'] = $current;
        $r['failed_connections'] = array_slice($failed, 0, 100);
        $r['done_connections'] = array_slice($done, -100);

        return $r;
    }

    /** Quota check for a backup run; see quotaStatus(). */
    public function assertBackupWithinQuota(): void
    {
        $quota = $this->quotaStatus();
        if (!$quota['exceeded']) return;

        throw new QuotaExceededException(sprintf(
            'Storage quota exceeded: would use %s%s, cap is %s. Raise BACKUP_STATION_TOTAL_QUOTA_KB or delete old backups.',
            $this->formatBytes($quota['after_retention']),
            $quota['reclaimable'] > 0 ? ' after the retention policy frees ' . $this->formatBytes($quota['reclaimable']) : '',
            $this->formatBytes($quota['cap'])
        ));
    }

    /**
     * Per-run overrides applied during backupConnection(). Set via
     * runBackup($conn, $note, $overrides) and consumed by the dump methods.
     *
     * Keys:
     *   tables: string[]   — explicit include list (overrides config)
     *   mode:   'full'|'structure'|'data'
     */
    /**
     * Per-run overrides:
     *   tables_structure: string[] — tables to dump CREATE TABLE for
     *   tables_data:      string[] — tables to dump INSERT rows for
     *   tables / mode:    legacy — converted to the two arrays above
     *   exclude:          string[] — global exclude (mysqldump --ignore-table)
     *   without_data:     string[] — tables whose rows are left out but whose structure is kept;
     *                     databases that don't have the table are dumped as usual
     *   archive:          'zip'|'gzip'|'none' — format for this run (see archiveFormatOptions())
     */
    protected const RUN_OVERRIDE_DEFAULTS = [
        'tables_structure' => null,
        'tables_data' => null,
        'tables' => [],
        'exclude' => [],
        'without_data' => [],
        'mode' => 'full',
        'archive' => null,
    ];

    protected array $runOverrides = self::RUN_OVERRIDE_DEFAULTS;

    /** The run whose progress is being recorded, while runBackup() works. */
    protected ?BackupRun $run = null;

    /** Saved as `group_id` on every backup of a run that covers several databases. */
    protected ?string $groupId = null;

    /** Connection being backed up, for the fatal-error handler. */
    protected ?array $runCurrent = null;

    /** Memory freed on a fatal error so the handler can still save progress. */
    protected ?string $fatalReserve = null;

    protected bool $fatalGuardRegistered = false;

    /**
     * Record a queued run for the dashboard before the backup starts in the
     * background. Returns its id for runBackup($runId), or null when
     * progress tracking is off.
     */
    public function createRun(string $trigger, ?string $note = null): ?string
    {
        return BackupRun::enabled() ? BackupRun::create($this, $trigger, $note)->id() : null;
    }

    /* ----- One run at a time ----- */

    /** @var resource|null Held for as long as this process runs a backup. */
    protected $runLock = null;

    /**
     * A file lock, because the system frees it the moment the process dies
     * (killed, out of memory, php-fpm reload): a dead run never blocks the
     * next one. Kept in storage, not the temp dir, which php-fpm and the
     * command line may not share.
     *
     * @return resource|null null when the file can't be opened
     */
    protected function openRunLockFile()
    {
        $dir = storage_path('app');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $path = $dir . '/backup-station-run.lock';
        // "e": the dump process must not inherit the lock and outlive us with it.
        $file = @fopen($path, 'ce');
        if (!is_resource($file)) {
            return null;
        }
        @chmod($path, 0666); // the scheduler and php-fpm may be different users

        return $file;
    }

    /** False as well when it can't be told. */
    protected function runLockIsFree(): bool
    {
        if (!($file = $this->openRunLockFile())) {
            return false;
        }
        $free = flock($file, LOCK_SH | LOCK_NB);
        fclose($file);

        return $free;
    }

    /** The lock covers this server; run records on the shared disk cover the others. */
    protected function runsOnAnotherServer(): bool
    {
        if (!BackupRun::enabled()) {
            return false;
        }
        foreach (BackupRun::recent($this) as $r) {
            if (($r['status'] ?? null) === 'running'
                && !empty($r['host']) && $r['host'] !== gethostname()
                && !$this->runIsStale($r)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a backup is running, or queued and about to. */
    public function isBackupActive(): bool
    {
        foreach (BackupRun::enabled() ? BackupRun::recent($this) : [] as $r) {
            if (in_array($r['status'] ?? null, BackupRun::ACTIVE, true) && !$this->runIsStale($r)) {
                return true;
            }
        }

        // Not `!runLockIsFree()`: that is also false when the file can't be opened.
        if (!($file = $this->openRunLockFile())) {
            return false;
        }
        $busy = !flock($file, LOCK_SH | LOCK_NB);
        fclose($file);

        return $busy;
    }

    /**
     * @param bool $wait Wait for the other run to finish (as long as the
     *                   `timeout` config allows) instead of giving up.
     *
     * @throws BackupAlreadyRunningException
     * @throws BackupStoppedException
     */
    protected function acquireRunLock(bool $wait): void
    {
        $file = $this->openRunLockFile();
        // At least a moment: the dashboard holds the lock briefly to look at it.
        $deadline = microtime(true) + ($wait ? max(1, (int) config('backup-station.timeout', 1800)) : 1);

        while (true) {
            if ((!$file || flock($file, LOCK_EX | LOCK_NB)) && !$this->runsOnAnotherServer()) {
                $this->runLock = $file;
                return;
            }
            if ($file) {
                flock($file, LOCK_UN);
            }
            if (microtime(true) >= $deadline) {
                if ($file) fclose($file);
                throw new BackupAlreadyRunningException('Another backup is already running. Wait for it to finish or stop it first.');
            }

            if ($wait) {
                try {
                    $this->run?->throwIfStopped();
                } catch (BackupStoppedException $e) {
                    if ($file) fclose($file);
                    throw $e;
                }
                $this->run?->runStage('waiting');
                sleep(2);
            } else {
                usleep(100_000);
            }
        }
    }

    protected function releaseRunLock(): void
    {
        if (is_resource($this->runLock)) {
            flock($this->runLock, LOCK_UN);
            fclose($this->runLock);
        }
        $this->runLock = null;
    }

    /**
     * @param string|string[]|null $connection One database, several, or every
     *                                         connection in scope (null).
     * @param bool $scheduled True for automatic (scheduler-triggered) runs —
     *                        only these respect the backup-scope settings
     *                        (exclusions / "only" restriction). Manual runs
     *                        without an explicit connection cover everything.
     * @param string|null $runId A run from createRun(); without one, a new
     *                           run is recorded when progress is on.
     * @param bool $wait Only one backup runs at a time. True waits for the
     *                   running one, as scheduled runs always do; false
     *                   throws BackupAlreadyRunningException.
     */
    public function runBackup(string|array|null $connection = null, ?string $note = null, array $overrides = [], bool $scheduled = false, ?string $runId = null, bool $wait = false): array
    {
        // From the defaults, not the previous run's values: the service is a
        // singleton, so in a long-lived queue worker one run's table
        // selection or format would otherwise carry into the next run.
        $this->runOverrides = array_merge(self::RUN_OVERRIDE_DEFAULTS, $overrides);
        $this->run = $this->openRun($runId, $scheduled, $note);
        if (($this->run->data['status'] ?? null) === 'stopped') {
            // Stopped from the dashboard while it waited for a worker.
            $this->run = null;
            return [];
        }
        if ($this->run) {
            $this->armFatalErrorGuard();
        }

        try {
            $this->acquireRunLock($wait || $scheduled);
        } catch (BackupStoppedException) {
            $this->run->finish(null, true);
            $this->run->clearStopRequest();
            $this->run = null;
            $this->fatalReserve = null;

            return [];
        } catch (BackupAlreadyRunningException $e) {
            $this->run?->finish($e->getMessage());
            $this->run = null;
            $this->fatalReserve = null;
            if ($scheduled) {
                $this->notifier()->send('failure', [
                    'note' => $note,
                    'error' => 'The scheduled backup was skipped. ' . $e->getMessage(),
                    'time' => now()->toDateTimeString(),
                ]);
            }
            throw $e;
        }

        try {
            $explicit = array_values(array_unique(array_filter((array) $connection)));
            $connections = $explicit ?: array_values(array_filter($this->connectionsForRun($scheduled)));

            $this->groupId = count($connections) > 1
                ? ($this->run?->id() ?? now()->utc()->format('Ymd-His') . '-' . bin2hex(random_bytes(4)))
                : null;

            $this->run?->begin($connections, $this->run ? $this->connectionLabels() : [], $this->run ? $this->lastDurations() : []);

            $created = [];
            $stopped = false;

            foreach ($connections as $index => $conn) {
                $started = microtime(true);
                $connCfg = $this->connectionConfig($conn);
                $this->runCurrent = ['index' => $index, 'connection' => $conn, 'config' => $connCfg, 'started' => $started, 'note' => $note];
                try {
                    $this->run?->throwIfStopped();
                    if ($this->run) {
                        $estimate = $this->estimateDump($conn, $connCfg);
                        $this->run->connectionStarted($index, $connCfg['driver'] ?? null, $estimate['bytes'], $estimate['tables']);
                    }

                    // Inside the try so a full quota is saved as a failed backup
                    // and notified, like any other failure, instead of throwing
                    // before anything is recorded.
                    $this->assertBackupWithinQuota();
                    $entry = $this->backupConnection($conn, $note);
                    $created[] = $entry;
                    $this->run?->connectionFinished($index, 'success', [
                        'entry_id' => $entry['id'] ?? null,
                        'size' => $entry['size'] ?? null,
                        'filename' => $entry['filename'] ?? null,
                    ]);
                } catch (BackupStoppedException) {
                    $stopped = true;
                    break;
                } catch (Throwable $e) {
                    $failedId = $this->recordFailedBackup($conn, $connCfg, $started, $note, $e->getMessage());
                    $this->run?->connectionFinished($index, 'failed', ['error' => $e->getMessage(), 'entry_id' => $failedId]);

                    // A single explicitly-requested connection fails hard. On a
                    // multi-connection run, one broken database (e.g. a stale
                    // tenant) must not abort the remaining backups — the failure
                    // is already recorded in metadata and notified above.
                    if (count($explicit) === 1) {
                        throw $e;
                    }

                    $lastError = $e;

                    // The quota is shared by every connection, so the remaining
                    // ones would fail the same way. Stop at one failed entry and
                    // one notification instead of one per connection.
                    if ($e instanceof QuotaExceededException) {
                        break;
                    }
                } finally {
                    $this->runCurrent = null;
                }
            }

            if ($stopped) {
                $this->run->finish(null, true);
                $this->run->clearStopRequest();

                return $created;
            }

            if ($created === [] && isset($lastError)) {
                throw $lastError;
            }

            $this->run?->runStage('retention');
            $this->applyRetentionPolicy();
            $this->run?->finish();

            return $created;
        } catch (Throwable $e) {
            $this->run?->finish($e->getMessage());
            throw $e;
        } finally {
            $this->run = null;
            $this->groupId = null;
            $this->runCurrent = null;
            $this->fatalReserve = null;
            // Last, so a run still marked as running always holds the lock.
            $this->releaseRunLock();
        }
    }

    /**
     * Backups created together by one run over several databases, newest
     * first. `count` and `size` cover the successful ones.
     *
     * @return array<string,array{id:string, created_at:string, count:int, failed:int, size:int, note:?string}>
     */
    public function backupGroups(?array $entries = null): array
    {
        $groups = [];
        foreach ($entries ?? $this->loadMetadata() as $e) {
            $id = $e['group_id'] ?? null;
            if (!$id) {
                continue;
            }

            $created = (string) ($e['created_at'] ?? '');
            $groups[$id] ??= ['id' => $id, 'created_at' => $created, 'count' => 0, 'failed' => 0, 'size' => 0, 'note' => null];
            if (strcmp($created, $groups[$id]['created_at']) < 0) {
                $groups[$id]['created_at'] = $created;
            }
            $groups[$id]['note'] ??= ($e['note'] ?? null) ?: null;
            if (($e['status'] ?? null) === 'success') {
                $groups[$id]['count']++;
                $groups[$id]['size'] += (int) ($e['size'] ?? 0);
            } else {
                $groups[$id]['failed']++;
            }
        }
        uasort($groups, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return $groups;
    }

    protected function openRun(?string $runId, bool $scheduled, ?string $note): ?BackupRun
    {
        if (!BackupRun::enabled()) {
            return null;
        }

        if ($runId !== null && ($run = BackupRun::find($this, $runId))) {
            return $run;
        }

        $trigger = $scheduled ? 'scheduled' : (app()->runningInConsole() ? 'command' : 'api');

        return BackupRun::create($this, $trigger, $note);
    }

    /**
     * A fatal error (out of memory, max_execution_time) skips every catch
     * and finally block. This shutdown handler still marks the run and the
     * database it was on as failed, with PHP's own message as the reason.
     * Registered once per process; it acts only while a run is active.
     */
    protected function armFatalErrorGuard(): void
    {
        $this->fatalReserve = str_repeat(' ', 256 * 1024);
        if ($this->fatalGuardRegistered) {
            return;
        }
        $this->fatalGuardRegistered = true;

        register_shutdown_function(function () {
            $this->fatalReserve = null;
            $run = $this->run;
            if (!$run || !$run->isActive()) {
                return;
            }

            $error = error_get_last();
            $fatal = $error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR, E_PARSE], true);
            $message = $fatal
                ? 'PHP fatal error: ' . $error['message']
                : 'The PHP process exited before the backup finished.';

            try {
                if ($current = $this->runCurrent) {
                    $failedId = $this->recordFailedBackup($current['connection'], $current['config'], $current['started'], $current['note'], $message);
                    $run->connectionFinished($current['index'], 'failed', ['error' => $message, 'entry_id' => $failedId]);
                }
            } catch (Throwable) {
                // Still mark the run below.
            }

            $run->finish($message);
            $this->run = null;
        });
    }

    /**
     * Rough uncompressed dump size and number of tables with data, for the
     * progress bar. Nulls when the database cannot tell.
     *
     * @return array{bytes:?int, tables:?int}
     */
    protected function estimateDump(string $connection, ?array $config): array
    {
        $none = ['bytes' => null, 'tables' => null];
        if (!$config) {
            return $none;
        }

        try {
            switch ($config['driver'] ?? 'mysql') {
                case 'mysql':
                case 'mariadb':
                    $sizes = [];
                    foreach (DB::connection($connection)->select(
                        "SELECT TABLE_NAME AS name, COALESCE(DATA_LENGTH, 0) AS bytes
                           FROM information_schema.TABLES
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
                    ) as $row) {
                        $sizes[(string) $row->name] = (int) $row->bytes;
                    }

                    // Same selection the dump uses: an explicit list dumps data
                    // only for its data tables; otherwise every table but the
                    // excluded ones.
                    [$structureTables, $dataTables, $exclude] = $this->resolveTableSelection($connection);
                    $names = ($structureTables || $dataTables) ? $dataTables : array_keys($sizes);
                    $names = array_diff(
                        array_intersect($names, array_keys($sizes)),
                        $exclude,
                        $this->tablesWithoutData($connection)
                    );

                    return [
                        'bytes' => array_sum(array_map(fn ($n) => $sizes[$n], $names)),
                        'tables' => count($names),
                    ];

                case 'pgsql':
                case 'postgres':
                    $row = DB::connection($connection)->selectOne('SELECT pg_database_size(current_database()) AS bytes');
                    return ['bytes' => (int) ($row->bytes ?? 0) ?: null, 'tables' => null];

                case 'sqlite':
                    $path = (string) ($config['database'] ?? '');
                    return ['bytes' => is_file($path) ? (int) filesize($path) : null, 'tables' => null];
            }
        } catch (Throwable) {
            // No estimate: the dashboard shows bytes written without a percentage.
        }

        return $none;
    }

    /**
     * Wrap a dump writer so the active run counts the bytes and notices the
     * start of each table's data. A marker split across two chunks is found
     * through the tail kept from the previous chunk, and counted only once.
     */
    protected function trackDumpProgress(callable $writer): callable
    {
        $run = $this->run;
        if (!$run) {
            return $writer;
        }

        [$needle, $pattern] = match ($run->currentDriver()) {
            'pgsql', 'postgres' => ['Type: TABLE DATA;', '/-- Data for Name: ([^;]+); Type: TABLE DATA;/'],
            'sqlite' => ['CREATE TABLE ', '/CREATE TABLE (?:IF NOT EXISTS )?["`\[]?([^"`\]\s(]+)/'],
            default => ['-- Dumping data for table `', '/-- Dumping data for table `([^`]+)`/'],
        };
        $tail = '';

        return function (string $data) use ($writer, $run, $needle, $pattern, &$tail) {
            $result = $writer($data);

            $haystack = $tail . $data;
            $tables = [];
            if (str_contains($haystack, $needle)
                && preg_match_all($pattern, $haystack, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($m as $match) {
                    // Ends inside the old tail ⇒ counted with the previous chunk.
                    if ($match[0][1] + strlen($match[0][0]) > strlen($tail)) {
                        $tables[] = $match[1][0];
                    }
                }
            }
            $tail = substr($haystack, -256);

            $run->dumped(strlen($data), $tables);

            return $result;
        };
    }

    /** Save a failed backup entry and send the failure notification; returns the entry id. */
    protected function recordFailedBackup(string $conn, ?array $connCfg, float $started, ?string $note, string $error): string
    {
        $id = (string) Str::uuid();
        $this->appendMetadata([
            'id' => $id,
            'group_id' => $this->groupId,
            'connection' => $conn,
            'database' => $connCfg['database'] ?? null,
            'driver' => $connCfg['driver'] ?? null,
            'disk' => $this->diskName(),
            'filename' => null,
            'path' => null,
            'size' => 0,
            'created_at' => now()->toIso8601String(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'note' => $note,
            'status' => 'failed',
            'error' => $error,
            'pinned' => false,
            'monthly_keep' => false,
        ]);

        $this->notifier()->send('failure', [
            'connection' => $conn,
            'database' => $connCfg['database'] ?? null,
            'driver' => $connCfg['driver'] ?? null,
            'duration' => $this->formatDuration((int) round((microtime(true) - $started) * 1000)),
            'tables' => $this->describeTableSelection(),
            'mode' => $this->describeMode(),
            'note' => $note,
            'error' => $error,
            'time' => now()->toDateTimeString(),
        ]);

        return $id;
    }

    /**
     * List the tables of a configured Laravel database connection.
     * Used by the dashboard's "Run Backup" dialog to show a checklist.
     */
    /**
     * Live size in bytes of the source database.
     * Returns ['size' => int, 'database' => string, 'driver' => string].
     */
    public function databaseSize(?string $connection = null): array
    {
        $connection = $connection ?: config('database.default');
        $cfg = $this->connectionConfig($connection);
        if (!$cfg) {
            return ['size' => 0, 'database' => null, 'driver' => null, 'connection' => $connection, 'ok' => false, 'tables' => null];
        }

        $driver = $cfg['driver'] ?? 'mysql';
        $database = $cfg['database'] ?? null;
        $size = 0;
        $tables = null;
        $ok = true;

        try {
            switch ($driver) {
                case 'mysql':
                case 'mariadb':
                    $row = DB::connection($connection)->selectOne(
                        "SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes,
                                COALESCE(SUM(CASE WHEN TABLE_TYPE = 'BASE TABLE' THEN 1 ELSE 0 END), 0) AS tbls
                           FROM information_schema.TABLES
                          WHERE TABLE_SCHEMA = DATABASE()"
                    );
                    $size = (int) ($row->bytes ?? 0);
                    $tables = (int) ($row->tbls ?? 0);
                    break;
                case 'pgsql':
                case 'postgres':
                    $size = (int) (DB::connection($connection)->selectOne(
                        'SELECT pg_database_size(current_database()) AS bytes'
                    )->bytes ?? 0);
                    $tables = (int) (DB::connection($connection)->selectOne(
                        "SELECT COUNT(*) AS tbls
                           FROM pg_class c
                           JOIN pg_namespace n ON n.oid = c.relnamespace
                          WHERE c.relkind = 'r' AND n.nspname = current_schema()"
                    )->tbls ?? 0);
                    break;
                case 'sqlite':
                    if (is_file((string) $database)) {
                        $size = (int) filesize((string) $database);
                        $tables = (int) (DB::connection($connection)->selectOne(
                            "SELECT COUNT(*) AS tbls FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
                        )->tbls ?? 0);
                    } else {
                        $ok = false;
                    }
                    break;
            }
        } catch (Throwable) {
            $size = 0;
            $tables = null;
            $ok = false;
        }

        return [
            'size' => $size,
            'database' => $database,
            'driver' => $driver,
            'connection' => $connection,
            'ok' => $ok,
            'tables' => $tables,
        ];
    }

    /**
     * Combined live size of every configured database, regardless of the
     * automatic-backup scope. MySQL/MariaDB connections sharing one server
     * are aggregated in a single information_schema query; other drivers
     * fall back to a per-connection databaseSize() call.
     *
     * @return array{size:int, count:int, missing:int}
     */
    public function databasesSizeSummary(): array
    {
        $total = 0;
        $counted = 0;
        $missing = 0;

        $mysqlGroups = [];
        $others = [];

        foreach ($this->allBackupConnections() as $conn) {
            $cfg = $this->connectionConfig($conn);
            if (!$cfg) {
                $missing++;
                continue;
            }
            $driver = $cfg['driver'] ?? 'mysql';
            if (in_array($driver, ['mysql', 'mariadb'], true) && !empty($cfg['database'])) {
                $key = ($cfg['host'] ?? '') . ':' . ($cfg['port'] ?? '') . ':' . ($cfg['username'] ?? '');
                $mysqlGroups[$key]['conn'] ??= $conn;
                $mysqlGroups[$key]['schemas'][(string) $cfg['database']] = true;
            } else {
                $others[] = $conn;
            }
        }

        foreach ($mysqlGroups as $group) {
            $schemas = array_keys($group['schemas']);
            try {
                $placeholders = implode(',', array_fill(0, count($schemas), '?'));
                $rows = DB::connection($group['conn'])->select(
                    "SELECT TABLE_SCHEMA AS db, COALESCE(SUM(data_length + index_length), 0) AS bytes
                       FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA IN ({$placeholders})
                      GROUP BY TABLE_SCHEMA",
                    $schemas
                );
                foreach ($rows as $row) {
                    $total += (int) $row->bytes;
                    $counted++;
                }
                // Schemas absent from information_schema don't exist (or are
                // invisible to this user) — count them as unreachable.
                $missing += count($schemas) - count($rows);
            } catch (Throwable) {
                $missing += count($schemas);
            }
        }

        foreach ($others as $conn) {
            $size = $this->databaseSize($conn);
            if ($size['ok']) {
                $total += (int) $size['size'];
                $counted++;
            } else {
                $missing++;
            }
        }

        return ['size' => $total, 'count' => $counted, 'missing' => $missing];
    }

    public function listTables(?string $connection = null): array
    {
        $connection = $connection ?: config('database.default');
        $cfg = $this->connectionConfig($connection);
        if (!$cfg) {
            throw new RuntimeException("Connection [{$connection}] is not configured.");
        }

        $driver = $cfg['driver'] ?? 'mysql';

        return match ($driver) {
            'mysql', 'mariadb' => $this->listMysqlTables($connection),
            'pgsql', 'postgres' => $this->listPostgresTables($connection),
            'sqlite' => $this->listSqliteTables($connection),
            default => throw new RuntimeException("Unsupported driver [{$driver}]."),
        };
    }

    protected function listMysqlTables(string $connection): array
    {
        $rows = DB::connection($connection)->select(
            'SELECT TABLE_NAME AS table_name,
                    TABLE_ROWS AS table_rows,
                    COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS size_bytes
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = "BASE TABLE"
             ORDER BY TABLE_NAME'
        );
        return array_map(fn ($r) => [
            'name' => $r->table_name,
            'rows' => (int) ($r->table_rows ?? 0),
            'size' => (int) ($r->size_bytes ?? 0),
        ], $rows);
    }

    protected function listPostgresTables(string $connection): array
    {
        $rows = DB::connection($connection)->select(
            "SELECT c.relname AS table_name,
                    COALESCE(c.reltuples, 0)::bigint AS table_rows,
                    pg_total_relation_size(c.oid) AS size_bytes
               FROM pg_class c
               JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE c.relkind = 'r' AND n.nspname = current_schema()
              ORDER BY c.relname"
        );
        return array_map(fn ($r) => [
            'name' => $r->table_name,
            'rows' => (int) ($r->table_rows ?? 0),
            'size' => (int) ($r->size_bytes ?? 0),
        ], $rows);
    }

    protected function listSqliteTables(string $connection): array
    {
        $rows = DB::connection($connection)->select(
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );

        $db = DB::connection($connection);
        $out = [];
        foreach ($rows as $r) {
            $count = 0;
            try {
                $count = (int) ($db->selectOne('SELECT COUNT(*) AS c FROM "' . str_replace('"', '""', $r->name) . '"')->c ?? 0);
            } catch (Throwable) {
                // virtual / shadow table — skip count
            }
            $out[] = ['name' => $r->name, 'rows' => $count, 'size' => 0];
        }
        return $out;
    }

    public function isEncryptionEnabled(): bool
    {
        return (bool) config('backup-station.encryption.enabled')
            && (string) config('backup-station.encryption.password', '') !== '';
    }

    /**
     * Resolve the archive format used for new backups.
     * Returns: 'zip' | 'gzip' | 'none' | 'encrypted-zip'.
     */
    public function archiveFormat(): string
    {
        if ($this->isEncryptionEnabled()) return 'encrypted-zip';

        $archive = config('backup-station.archive');
        if (in_array($archive, ['zip', 'gzip', 'none'], true)) return $archive;

        // Backward compat with the old `compress` boolean.
        return config('backup-station.compress', true) ? 'gzip' : 'none';
    }

    /**
     * Formats a manual run may pick, as format => label. With encryption on
     * the only choice is the encrypted ZIP, so a run cannot skip it.
     *
     * @return array<string,string>
     */
    public function archiveFormatOptions(): array
    {
        if ($this->isEncryptionEnabled()) {
            return ['encrypted-zip' => 'Encrypted ZIP (.sql.zip)'];
        }

        return [
            'zip' => 'ZIP (.sql.zip)',
            'gzip' => 'Gzip (.sql.gz)',
            'none' => 'Plain SQL (.sql)',
        ];
    }

    /** The configured format, or the one picked for this run when allowed. */
    protected function runArchiveFormat(): string
    {
        $picked = $this->runOverrides['archive'] ?? null;

        return is_string($picked) && isset($this->archiveFormatOptions()[$picked])
            ? $picked
            : $this->archiveFormat();
    }

    protected function extensionFor(string $format): string
    {
        return match ($format) {
            'gzip' => '.sql.gz',
            'zip', 'encrypted-zip' => '.sql.zip',
            default => '.sql',
        };
    }

    /**
     * The note saved on a successful backup. When none was given and the
     * backup kept some tables' structure without their data, say so —
     * e.g. "without activity log data" — so nobody restores it expecting
     * those rows. More than three such tables are counted, not named.
     */
    protected function noteForBackup(?string $note, string $connection): ?string
    {
        if ($note !== null && trim($note) !== '') {
            return $note;
        }

        [$structureTables, $dataTables] = $this->resolveTableSelection($connection);
        $structureOnly = array_values(array_unique(array_merge(
            array_diff($structureTables, $dataTables),
            $this->tablesWithoutData($connection)
        )));
        if (!$structureOnly) {
            return $note;
        }

        if (count($structureOnly) > 3) {
            return 'without data for ' . count($structureOnly) . ' tables';
        }

        return 'without ' . implode(', ', array_map(fn ($t) => str_replace('_', ' ', $t), $structureOnly)) . ' data';
    }

    protected function backupConnection(string $connection, ?string $note = null): array
    {
        $startedAt = microtime(true);

        $config = $this->connectionConfig($connection);

        if (!$config) {
            throw new RuntimeException("Connection [{$connection}] is not configured.");
        }

        $driver = $config['driver'] ?? 'mysql';
        $database = $config['database'] ?? 'database';

        $format = $this->runArchiveFormat();
        // Stream gzip during the dump only when the final format is gzip;
        // for zip/encrypted-zip we want a raw .sql we can wrap afterwards.
        $compressDuringDump = ($format === 'gzip');

        $extension = $this->extensionFor($format);
        $filename = $this->buildFilename($connection, $database) . $extension;

        // Always dump to a local temp file first. The (optional) zip wrap
        // also happens locally; only the final artifact is uploaded.
        $rawTemp = $this->newTempPath('raw_' . $filename);
        $uploadTemp = $rawTemp;

        try {
            $this->run?->stage('dumping');
            $withoutData = $this->tablesWithoutData($connection);
            match ($driver) {
                'mysql', 'mariadb' => $this->dumpMysql($config, $rawTemp, $compressDuringDump, $withoutData),
                'pgsql', 'postgres' => $this->dumpPostgres($config, $rawTemp, $compressDuringDump, $withoutData),
                'sqlite' => $this->dumpSqlite($config, $rawTemp, $compressDuringDump, $withoutData),
                default => throw new RuntimeException("Unsupported driver [{$driver}]."),
            };

            if (!file_exists($rawTemp) || filesize($rawTemp) === 0) {
                throw new RuntimeException("Backup file was not created or is empty.");
            }

            if ($format === 'zip' || $format === 'encrypted-zip') {
                $this->run?->throwIfStopped();
                $zippedTemp = $this->newTempPath($filename);
                $innerName = preg_replace('/\.zip$/i', '', $filename); // ".sql"
                $this->run?->stage($format === 'encrypted-zip' ? 'encrypting' : 'compressing', (int) filesize($rawTemp));
                if ($format === 'encrypted-zip') {
                    $this->encryptZip($rawTemp, $zippedTemp, $innerName, (string) config('backup-station.encryption.password'));
                } else {
                    $this->plainZip($rawTemp, $zippedTemp, $innerName);
                }
                $uploadTemp = $zippedTemp;
            }

            // The last point to stop at: past it the file is on the disk and
            // must get its metadata entry.
            $this->run?->throwIfStopped();
            $this->run?->stage('saving', (int) filesize($uploadTemp));
            $finalPath = $this->moveIntoStorage($uploadTemp, $filename);
            $size = $this->size($filename);
        } finally {
            if (file_exists($rawTemp)) @unlink($rawTemp);
            if ($uploadTemp !== $rawTemp && file_exists($uploadTemp)) @unlink($uploadTemp);
        }

        $entry = [
            'id' => (string) Str::uuid(),
            'group_id' => $this->groupId,
            'connection' => $connection,
            'database' => $database,
            'driver' => $driver,
            'disk' => $this->diskName(),
            'filename' => $filename,
            'path' => $finalPath,
            'size' => $size,
            'created_at' => now()->toIso8601String(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'note' => $this->noteForBackup($note, $connection),
            'status' => 'success',
            'error' => null,
            'pinned' => false,
            'monthly_keep' => $this->shouldFlagAsMonthlyKeep($connection),
            'archive' => $format,
            'encrypted' => $format === 'encrypted-zip',
        ];

        $this->appendMetadata($entry);

        $this->notifier()->send('success', [
            'filename' => $filename,
            'connection' => $connection,
            'database' => $database,
            'driver' => $driver,
            'size' => $this->formatBytes((int) $entry['size']),
            'duration' => $this->formatDuration((int) $entry['duration_ms']),
            'tables' => $this->describeTableSelection(),
            'mode' => $this->describeMode(),
            'note' => $note,
            'time' => now()->toDateTimeString(),
        ]);

        return $entry;
    }

    /**
     * Short human description of the table-selection currently in effect.
     * E.g. "users + 4 more (structure + data)" or "all tables".
     */
    protected function describeTableSelection(): ?string
    {
        [$structure, $data] = $this->resolveTableSelection();
        $all = array_values(array_unique(array_merge($structure, $data)));
        if (!$all) return null;
        $count = count($all);
        $preview = implode(', ', array_slice($all, 0, 3));
        return $count > 3 ? "{$preview}, +" . ($count - 3) . ' more' : $preview;
    }

    protected function describeMode(): ?string
    {
        [$structure, $data] = $this->resolveTableSelection();
        if (!$structure && !$data) return null;

        $both = array_intersect($structure, $data);
        $structureOnly = array_diff($structure, $data);
        $dataOnly = array_diff($data, $structure);

        $parts = [];
        if (count($both)) $parts[] = count($both) . ' full';
        if (count($structureOnly)) $parts[] = count($structureOnly) . ' structure-only';
        if (count($dataOnly)) $parts[] = count($dataOnly) . ' data-only';

        return $parts ? implode(' · ', $parts) : null;
    }

    protected function notifier(): BackupNotifier
    {
        return app(BackupNotifier::class);
    }

    /* -------------------------------------------------------------------- */
    /* Storage adapter                                                       */
    /* -------------------------------------------------------------------- */

    protected function newTempPath(string $filename): string
    {
        $dir = sys_get_temp_dir() . '/backup-station';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir . '/' . uniqid('bs_', true) . '_' . $filename;
    }

    /**
     * Move a freshly dumped temp file into the configured storage location.
     * Returns the final path (absolute for local, disk-relative for remote).
     */
    protected function moveIntoStorage(string $tempPath, string $filename): string
    {
        $stream = fopen($tempPath, 'rb');
        try {
            $this->disk()->writeStream($this->pathFor($filename), $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        return $this->pathFor($filename);
    }

    public function fileExists(string $filename): bool
    {
        return $this->diskFileExists($this->pathFor($filename));
    }

    public function size(string $filename): int
    {
        return $this->diskFileSize($this->pathFor($filename)) ?? 0;
    }

    public function deleteFile(string $filename): void
    {
        if ($this->fileExists($filename)) {
            $this->disk()->delete($this->pathFor($filename));
        }
    }

    public function moveFile(string $from, string $to): void
    {
        $this->disk()->move($this->pathFor($from), $this->pathFor($to));
    }

    public function downloadResponse(array $entry): StreamedResponse
    {
        $filename = $entry['filename'] ?? null;
        if (!$filename || !$this->fileExists($filename)) {
            throw new RuntimeException('Backup file not found.');
        }

        $path = $this->pathFor($filename);

        // Provide Content-Length explicitly so Laravel's download() does not
        // issue its own size() HEAD request, which some S3 backends (e.g. Garage
        // behind Cloudflare) answer with 403.
        $headers = [];
        $size = $this->diskFileSize($path);
        if ($size !== null) {
            $headers['Content-Length'] = (string) $size;
        }

        return $this->disk()->download($path, $filename, $headers);
    }

    /**
     * Bundle several backups into one ZIP and return it as a download.
     *
     * Each file is staged from the storage disk into a local temp file
     * (works for local and remote disks alike), then added to the archive
     * with STORE compression — the backups are already gzip/zip compressed,
     * so deflating them again would only burn CPU. The archive and staged
     * files are removed once the response has been sent.
     */
    public function downloadBundleResponse(array $entries): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required for multi-file download.');
        }

        $bundleName = 'backups-' . now()->format('Ymd-His') . '.zip';
        $zipPath = $this->newTempPath($bundleName);
        $staged = [];

        try {
            $zip = new \ZipArchive();
            $rc = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if ($rc !== true) {
                throw new RuntimeException("Cannot create archive (libzip error {$rc}).");
            }

            $added = 0;
            $usedNames = [];
            foreach ($entries as $entry) {
                $filename = $entry['filename'] ?? null;
                if (!$filename || !$this->fileExists($filename)) {
                    continue;
                }

                $stagedPath = $this->newTempPath($filename);
                $stream = $this->disk()->readStream($this->pathFor($filename));
                if (!is_resource($stream)) {
                    continue;
                }
                $out = fopen($stagedPath, 'wb');
                try {
                    stream_copy_to_stream($stream, $out);
                } finally {
                    fclose($out);
                    if (is_resource($stream)) fclose($stream);
                }
                $staged[] = $stagedPath;

                // Guard against two entries sharing a filename.
                $innerName = basename($filename);
                if (isset($usedNames[$innerName])) {
                    $innerName = substr((string) ($entry['id'] ?? uniqid()), 0, 8) . '_' . $innerName;
                }
                $usedNames[$innerName] = true;

                if (!$zip->addFile($stagedPath, $innerName)) {
                    throw new RuntimeException("Failed to add [{$innerName}] to archive.");
                }
                if (defined('ZipArchive::CM_STORE')) {
                    @$zip->setCompressionName($innerName, \ZipArchive::CM_STORE);
                }
                $added++;
            }

            if ($added === 0) {
                $zip->close();
                throw new RuntimeException('None of the selected backup files exist on storage.');
            }

            if (!$zip->close()) {
                throw new RuntimeException('Failed to write archive.');
            }
        } catch (Throwable $e) {
            @unlink($zipPath);
            throw $e;
        } finally {
            foreach ($staged as $f) {
                @unlink($f);
            }
        }

        return response()->download($zipPath, $bundleName, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) filesize($zipPath),
        ])->deleteFileAfterSend(true);
    }

    /* -------------------------------------------------------------------- */
    /* Database dump implementations                                         */
    /* -------------------------------------------------------------------- */

    protected function dumpMysql(array $config, string $output, bool $compress, array $withoutData = []): void
    {
        $bin = $this->resolveBinary('mysqldump');
        $opts = (array) config('backup-station.mysqldump_options', []);
        $database = $config['database'];
        $defaultsFile = $this->writeMysqlDefaultsFile($config);

        [$structureTables, $dataTables, $exclude] = $this->resolveTableSelection($config['connection'] ?? null);

        $excludeOpts = [];
        foreach ($exclude as $t) {
            $excludeOpts[] = '--ignore-table=' . $database . '.' . $t;
        }

        $baseArgs = array_merge(
            [$bin, '--defaults-extra-file=' . $defaultsFile],
            $opts,
            $excludeOpts,
            [
                '-h', $config['host'] ?? '127.0.0.1',
                '-P', (string) ($config['port'] ?? 3306),
            ]
        );

        // Build the table groupings.
        $bothTables = array_values(array_intersect($structureTables, $dataTables));
        $structureOnly = array_values(array_diff($structureTables, $dataTables));
        $dataOnly = array_values(array_diff($dataTables, $structureTables));

        if (empty($bothTables) && empty($structureOnly) && empty($dataOnly)) {
            // No selection ⇒ full database dump (backward compat).
            $withoutData = array_values(array_diff($withoutData, $exclude));
            try {
                $this->withDumpOutput($output, $compress, function (callable $writer) use ($baseArgs, $database, $withoutData) {
                    $ignore = [];
                    if ($withoutData) {
                        // Structure first, so a view that reads one of these
                        // tables finds it when the dump is restored.
                        $writer("\n-- ----- Structure only -----\n");
                        $this->streamDumpCommand(array_merge(
                            $baseArgs,
                            ['--no-data', '--skip-routines', '--skip-events', $database],
                            $withoutData
                        ), $writer);
                        $writer("\n-- ----- Everything else -----\n");
                        $ignore = array_map(fn ($t) => '--ignore-table=' . $database . '.' . $t, $withoutData);
                    }
                    $this->streamDumpCommand(array_merge($baseArgs, $ignore, [$database]), $writer);
                });
            } finally {
                @unlink($defaultsFile);
            }
            return;
        }

        try {
            $this->withDumpOutput($output, $compress, function (callable $writer) use ($baseArgs, $database, $bothTables, $structureOnly, $dataOnly) {
                $writer("-- Backup Station — multi-pass MySQL dump\n");

                if ($bothTables) {
                    $writer("\n-- ----- Structure + Data -----\n");
                    $this->streamDumpCommand(array_merge($baseArgs, [$database], $bothTables), $writer);
                }
                if ($structureOnly) {
                    $writer("\n-- ----- Structure only -----\n");
                    $this->streamDumpCommand(array_merge($baseArgs, ['--no-data'], [$database], $structureOnly), $writer);
                }
                if ($dataOnly) {
                    $writer("\n-- ----- Data only -----\n");
                    $this->streamDumpCommand(array_merge($baseArgs, ['--no-create-info'], [$database], $dataOnly), $writer);
                }
            });
        } finally {
            @unlink($defaultsFile);
        }
    }

    /**
     * Resolve [structureTables[], dataTables[], exclude[]] for the run.
     *
     * Priority:
     *   1. Explicit `tables_structure` + `tables_data` arrays (UI per-row).
     *   2. Legacy `tables` whitelist + `mode` (full/structure/data).
     *   3. Empty selection ⇒ caller falls back to whole-DB dump.
     */
    protected function resolveTableSelection(?string $connection = null): array
    {
        [$structure, $data, $exclude] = $this->requestedTableSelection();

        return [
            $structure,
            array_values(array_diff($data, $this->sanitizeTableNames((array) ($this->runOverrides['without_data'] ?? [])))),
            $exclude,
        ];
    }

    /**
     * The run's `without_data` tables that exist in this database.
     *
     * @return string[]
     */
    protected function tablesWithoutData(string $connection): array
    {
        $tables = $this->sanitizeTableNames((array) ($this->runOverrides['without_data'] ?? []));

        return $tables
            ? array_values(array_intersect($tables, array_column($this->listTables($connection), 'name')))
            : [];
    }

    /** Table the Run dialog's "Without activity log data" option applies to. */
    public function activityLogTable(): string
    {
        return (string) (config('backup-station.activity_log_table')
            ?: config('activitylog.table_name')
            ?: 'activity_log');
    }

    /** @return string[] */
    protected function sanitizeTableNames(array $list): array
    {
        $out = [];
        foreach ($list as $t) {
            $t = trim((string) $t);
            if ($t === '' || !preg_match('/^[A-Za-z0-9_]+$/', $t)) continue;
            $out[] = $t;
        }
        return array_values(array_unique($out));
    }

    /** The selection as asked for, before `without_data` is applied. */
    protected function requestedTableSelection(): array
    {
        $sanitize = fn (array $list): array => $this->sanitizeTableNames($list);

        $structure = $this->runOverrides['tables_structure'] ?? null;
        $data = $this->runOverrides['tables_data'] ?? null;

        if ($structure !== null || $data !== null) {
            return [
                $sanitize((array) ($structure ?? [])),
                $sanitize((array) ($data ?? [])),
                $sanitize((array) ($this->runOverrides['exclude'] ?? [])),
            ];
        }

        // Legacy fallback: tables[] + mode
        $legacyTables = $sanitize((array) ($this->runOverrides['tables'] ?? []));
        $mode = $this->runOverrides['mode'] ?? 'full';

        if (empty($legacyTables)) {
            // No selection at all — caller will fall back to a whole-DB dump.
            return [[], [], $sanitize((array) ($this->runOverrides['exclude'] ?? []))];
        }

        return match ($mode) {
            'structure' => [$legacyTables, [], $sanitize((array) ($this->runOverrides['exclude'] ?? []))],
            'data' => [[], $legacyTables, $sanitize((array) ($this->runOverrides['exclude'] ?? []))],
            default => [$legacyTables, $legacyTables, $sanitize((array) ($this->runOverrides['exclude'] ?? []))],
        };
    }

    /**
     * Write a temporary MySQL options file (chmod 0600) containing the
     * username/password. This keeps the credentials out of `ps aux`,
     * which would expose them to every user on the host when passed on
     * the command line via `-pSECRET`.
     */
    protected function writeMysqlDefaultsFile(array $config): string
    {
        $dir = sys_get_temp_dir() . '/backup-station';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $path = $dir . '/.my-' . bin2hex(random_bytes(8)) . '.cnf';

        $user = (string) ($config['username'] ?? '');
        $pass = (string) ($config['password'] ?? '');

        $contents = "[client]\n"
            . 'user = "' . addslashes($user) . "\"\n"
            . 'password = "' . addslashes($pass) . "\"\n";

        file_put_contents($path, $contents);
        @chmod($path, 0600);

        return $path;
    }

    protected function dumpPostgres(array $config, string $output, bool $compress, array $withoutData = []): void
    {
        $bin = $this->resolveBinary('pg_dump');
        [$structureTables, $dataTables, $exclude] = $this->resolveTableSelection($config['connection'] ?? null);

        $env = ['PGPASSWORD' => (string) ($config['password'] ?? '')];

        $baseArgs = [
            $bin,
            '-h', $config['host'] ?? '127.0.0.1',
            '-p', (string) ($config['port'] ?? 5432),
            '-U', (string) ($config['username'] ?? 'postgres'),
            '-d', $config['database'],
            '--no-owner',
            '--no-privileges',
        ];
        foreach ($exclude as $t) $baseArgs[] = '--exclude-table=' . $t;

        $bothTables = array_values(array_intersect($structureTables, $dataTables));
        $structureOnly = array_values(array_diff($structureTables, $dataTables));
        $dataOnly = array_values(array_diff($dataTables, $structureTables));

        if (empty($bothTables) && empty($structureOnly) && empty($dataOnly)) {
            foreach ($withoutData as $t) $baseArgs[] = '--exclude-table-data=' . $t;
            $this->withDumpOutput($output, $compress, function (callable $writer) use ($baseArgs, $env) {
                $this->streamDumpCommand($baseArgs, $writer, $env);
            });
            return;
        }

        $tableArgs = fn (array $tables) => array_reduce($tables, fn ($carry, $t) => array_merge($carry, ['-t', $t]), []);

        $this->withDumpOutput($output, $compress, function (callable $writer) use ($baseArgs, $env, $bothTables, $structureOnly, $dataOnly, $tableArgs) {
            $writer("-- Backup Station — multi-pass PostgreSQL dump\n");

            if ($bothTables) {
                $writer("\n-- ----- Structure + Data -----\n");
                $this->streamDumpCommand(array_merge($baseArgs, $tableArgs($bothTables)), $writer, $env);
            }
            if ($structureOnly) {
                $writer("\n-- ----- Structure only -----\n");
                $this->streamDumpCommand(array_merge($baseArgs, ['--schema-only'], $tableArgs($structureOnly)), $writer, $env);
            }
            if ($dataOnly) {
                $writer("\n-- ----- Data only -----\n");
                $this->streamDumpCommand(array_merge($baseArgs, ['--data-only'], $tableArgs($dataOnly)), $writer, $env);
            }
        });
    }

    protected function dumpSqlite(array $config, string $output, bool $compress, array $withoutData = []): void
    {
        $bin = $this->resolveBinary('sqlite3');
        $dbPath = $config['database'] ?? '';

        if (!file_exists($dbPath)) {
            throw new RuntimeException("SQLite database not found at [{$dbPath}].");
        }

        // `.dump` can't leave out one table's rows, so dump a copy without them.
        $copy = null;
        try {
            if ($withoutData) {
                $copy = $this->newTempPath('copy_' . bin2hex(random_bytes(8)) . '.sqlite');
                $ignoreOutput = static function (string $data): void {};
                $this->streamDumpCommand([$bin, $dbPath, ".backup '" . str_replace("'", "''", $copy) . "'"], $ignoreOutput);
                foreach ($withoutData as $t) {
                    $this->streamDumpCommand([$bin, $copy, 'DELETE FROM "' . $t . '";'], $ignoreOutput);
                }
            }

            $source = $copy ?? $dbPath;
            $this->withDumpOutput($output, $compress, function (callable $writer) use ($bin, $source) {
                $this->streamDumpCommand([$bin, $source, '.dump'], $writer);
            });
        } finally {
            if ($copy !== null && file_exists($copy)) @unlink($copy);
        }
    }

    /**
     * Resolve a binary by name. Looks in (1) the configured path,
     * (2) the system PATH via `which`/`where`, then (3) the
     * `binary_paths` lookup table.
     *
     * Throws if nothing is found, with a helpful message including the
     * places that were searched so the user knows what to install or
     * configure.
     */
    public function resolveBinary(string $name): string
    {
        $cached =& self::$resolvedBinaries[$name];
        if ($cached !== null) {
            return $cached;
        }

        $configured = config("backup-station.binaries.{$name}");
        if ($configured && $this->isExecutable($configured)) {
            return $cached = $configured;
        }

        if ($found = $this->lookupOnPath($name)) {
            return $cached = $found;
        }

        $candidates = (array) config("backup-station.binary_paths.{$name}", []);
        foreach ($candidates as $path) {
            if ($this->isExecutable($path)) {
                return $cached = $path;
            }
        }

        $searched = array_merge(
            $configured ? ["configured: {$configured}"] : [],
            ['system PATH'],
            $candidates
        );

        throw new RuntimeException(
            "Unable to locate `{$name}` binary. Install it or set BACKUP_STATION_"
            . strtoupper($name) . " in your .env. Searched:\n  - "
            . implode("\n  - ", $searched)
        );
    }

    /** @var array<string,string|null> */
    protected static array $resolvedBinaries = [];

    protected function isExecutable(string $path): bool
    {
        if ($path === '' || !file_exists($path)) {
            return false;
        }
        // On Windows is_executable() is unreliable for .exe files — file_exists is enough.
        if (DIRECTORY_SEPARATOR === '\\') {
            return true;
        }
        return is_executable($path);
    }

    protected function lookupOnPath(string $name): ?string
    {
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $cmd = $isWindows ? ['where', $name] : ['command', '-v', $name];

        try {
            $process = new Process($cmd);
            $process->run();
            if ($process->isSuccessful()) {
                $first = trim(strtok($process->getOutput(), "\n") ?: '');
                if ($first !== '' && $this->isExecutable($first)) {
                    return $first;
                }
            }
        } catch (Throwable) {
            // ignore — fall back to candidates
        }

        // `which` as a final attempt (POSIX without `command` builtin shells)
        if (!$isWindows) {
            try {
                $process = new Process(['which', $name]);
                $process->run();
                if ($process->isSuccessful()) {
                    $first = trim(strtok($process->getOutput(), "\n") ?: '');
                    if ($first !== '' && $this->isExecutable($first)) {
                        return $first;
                    }
                }
            } catch (Throwable) {
                // ignore
            }
        }

        return null;
    }

    /**
     * Run one dump command and pipe its stdout through $writer (a callable
     * that accepts chunks of bytes). Used by both single-pass dumps and the
     * multi-pass per-table-mode flow.
     */
    protected function streamDumpCommand(array $cmd, callable $writer, array $env = []): void
    {
        $timeout = (int) config('backup-station.timeout', 1800);
        $process = new Process($cmd);
        $process->setTimeout($timeout);

        if ($env) {
            $process->setEnv(array_replace($_SERVER ?: [], $env));
        }

        $errorBuffer = '';
        $process->start();
        $idle = 0;
        try {
            // Non-blocking, so a dump that prints nothing (e.g. waiting for a
            // table lock) still reports that it is alive and can be stopped.
            foreach ($process->getIterator(Process::ITER_NON_BLOCKING) as $type => $data) {
                $this->run?->throwIfStopped(false);
                if ($data === '') {
                    $this->run?->heartbeat();
                    $idle = min(100, max(1, $idle * 2));
                    usleep($idle * 1000);
                    continue;
                }
                $idle = 0;
                if ($type === Process::OUT) {
                    $writer($data);
                } else {
                    $errorBuffer .= $data;
                }
            }
            $process->wait();
        } catch (Throwable $e) {
            $process->stop(0);
            throw $e;
        }

        if (!$process->isSuccessful()) {
            throw new RuntimeException('Dump command failed: ' . trim($errorBuffer ?: $process->getErrorOutput()));
        }
    }

    /**
     * Open the output file (compressed or not) and call $body with a writer.
     * Cleans up the file if the body throws.
     */
    protected function withDumpOutput(string $output, bool $compress, callable $body): void
    {
        if ($compress) {
            $gz = gzopen($output, 'wb6');
            if ($gz === false) throw new RuntimeException("Cannot open gzip stream for [{$output}].");
            $writer = fn (string $d) => gzwrite($gz, $d);
            $closer = fn () => gzclose($gz);
        } else {
            $h = fopen($output, 'wb');
            if ($h === false) throw new RuntimeException("Cannot open output file [{$output}] for writing.");
            $writer = fn (string $d) => fwrite($h, $d);
            $closer = fn () => fclose($h);
        }

        $writer = $this->trackDumpProgress($writer);

        try {
            $body($writer);
            $closer();
        } catch (\Throwable $e) {
            $closer();
            @unlink($output);
            throw $e;
        }
    }

    protected function buildFilename(string $connection, string $database): string
    {
        $now = now();
        $format = (string) config('backup-station.filename_format', 'backup_{database}_{datetime}');

        $name = strtr($format, [
            '{database}' => $this->slug($database),
            '{connection}' => $this->slug($connection),
            '{date}' => $now->format('Y-m-d'),
            '{time}' => $now->format('His'),
            '{datetime}' => $now->format('Y-m-d_His'),
            '{timestamp}' => (string) $now->timestamp,
        ]);

        return $this->slug($name);
    }

    protected function slug(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_\-\.]+/', '_', $value) ?: 'backup';
    }

    /** The first successful backup of this database on a configured day. */
    protected function shouldFlagAsMonthlyKeep(string $connection): bool
    {
        $rule = config('backup-station.retention.monthly_keep', []);

        if (empty($rule['enabled'])) {
            return false;
        }

        $rawDays = $rule['day'] ?? 1;
        $days = array_values(array_filter(
            array_map('intval', (array) $rawDays),
            fn ($d) => $d >= 1 && $d <= 31
        ));

        if (empty($days) || !in_array(now()->day, $days, true)) {
            return false;
        }

        $todayKey = now()->format('Y-m-d');

        foreach ($this->loadMetadata() as $entry) {
            if (($entry['status'] ?? null) !== 'success' || ($entry['connection'] ?? null) !== $connection) {
                continue;
            }
            $created = Carbon::parse($entry['created_at']);
            if ($created->format('Y-m-d') === $todayKey && !empty($entry['monthly_keep'])) {
                return false;
            }
        }

        return true;
    }

    /* -------------------------------------------------------------------- */
    /* Metadata (JSON)                                                       */
    /* -------------------------------------------------------------------- */

    /** Per-request cache to avoid repeated disk reads of backups.json. */
    protected ?array $metadataCache = null;

    public function loadMetadata(): array
    {
        if ($this->metadataCache !== null) {
            return $this->metadataCache;
        }

        $disk = $this->disk();
        $path = $this->metadataPath();

        if (!$this->diskFileExists($path)) {
            return $this->metadataCache = [];
        }

        $raw = $disk->get($path);
        $data = json_decode($raw ?: '[]', true);
        return $this->metadataCache = (is_array($data) ? $data : []);
    }

    public function saveMetadata(array $entries): void
    {
        $entries = array_values($entries);

        // Enforce the JSON-size cap by pruning oldest entries (and their
        // backup files) until the encoded payload fits.
        $entries = $this->enforceMetadataSizeCap($entries);

        $this->disk()->put(
            $this->metadataPath(),
            json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
        $this->metadataCache = $entries;
    }

    protected function enforceMetadataSizeCap(array $entries): array
    {
        $capKb = (int) config('backup-station.retention.metadata_max_size_kb', 0);
        if ($capKb <= 0) return $entries;

        $capBytes = $capKb * 1024;

        $encode = fn ($e) => json_encode(array_values($e), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (strlen($encode($entries)) <= $capBytes) {
            return $entries;
        }

        // Sort newest first so we drop oldest. Pinned + monthly_keep are
        // protected last (only dropped if nothing else can be pruned).
        usort($entries, fn ($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

        $protected = [];
        $unprotected = [];
        foreach ($entries as $e) {
            if (!empty($e['pinned']) || !empty($e['monthly_keep'])) {
                $protected[] = $e;
            } else {
                $unprotected[] = $e;
            }
        }

        // Drop oldest unprotected first.
        while (!empty($unprotected) && strlen($encode(array_merge($protected, $unprotected))) > $capBytes) {
            $dropped = array_pop($unprotected);
            if (!empty($dropped['filename'])) {
                $this->deleteFile($dropped['filename']);
            }
        }

        $remaining = array_merge($protected, $unprotected);

        // If we're still over (only protected entries left), drop those too.
        while (!empty($remaining) && strlen($encode($remaining)) > $capBytes) {
            $dropped = array_pop($remaining);
            if (!empty($dropped['filename'])) {
                $this->deleteFile($dropped['filename']);
            }
        }

        return $remaining;
    }

    public function appendMetadata(array $entry): void
    {
        $this->withMetadataLock(function () use ($entry) {
            $this->metadataCache = null;
            $all = $this->loadMetadata();
            $all[] = $entry;
            $this->saveMetadata($all);
        });
    }

    /**
     * Run a callback while holding an exclusive lock on backups.json so
     * concurrent backup runs / cleanup commands don't clobber each other.
     */
    /**
     * Run $cb under an exclusive file lock so concurrent processes don't
     * corrupt backups.json. Uses a local lockfile (flock) instead of the
     * Laravel cache, so the package keeps working even when the user's
     * cache/session driver is broken (e.g. database driver pointing at a
     * non-existent DB during a fresh restore).
     */
    protected function withMetadataLock(\Closure $cb): void
    {
        $lockFile = $this->lockFilePath();
        $fp = @fopen($lockFile, 'c');

        if (!is_resource($fp)) {
            // Filesystem failed to give us a handle — run unlocked rather than fail.
            $cb();
            return;
        }

        try {
            // Try to acquire exclusive lock with a 10s soft timeout.
            $deadline = microtime(true) + 10;
            $acquired = false;
            do {
                if (flock($fp, LOCK_EX | LOCK_NB)) {
                    $acquired = true;
                    break;
                }
                usleep(100_000); // 100ms
            } while (microtime(true) < $deadline);

            try {
                $cb();
            } finally {
                if ($acquired) {
                    flock($fp, LOCK_UN);
                }
            }
        } finally {
            fclose($fp);
        }
    }

    protected function lockFilePath(): string
    {
        $dir = sys_get_temp_dir() . '/backup-station';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // Disambiguate per-app so two Laravel apps on the same host don't
        // contend on the same lockfile.
        $key = substr(sha1((string) config('app.url') . '|' . base_path()), 0, 12);
        return $dir . '/metadata-' . $key . '.lock';
    }

    public function findById(string $id): ?array
    {
        foreach ($this->loadMetadata() as $entry) {
            if (($entry['id'] ?? null) === $id) {
                return $entry;
            }
        }
        return null;
    }

    public function updateEntry(string $id, array $changes): ?array
    {
        $updated = null;
        $this->withMetadataLock(function () use ($id, $changes, &$updated) {
            $this->metadataCache = null;
            $all = $this->loadMetadata();
            foreach ($all as $i => $entry) {
                if (($entry['id'] ?? null) === $id) {
                    $all[$i] = array_merge($entry, $changes);
                    $updated = $all[$i];
                    break;
                }
            }
            if ($updated) {
                $this->saveMetadata($all);
            }
        });
        return $updated;
    }

    /* -------------------------------------------------------------------- */
    /* Operations                                                            */
    /* -------------------------------------------------------------------- */

    public function deleteBackup(string $id): bool
    {
        $entry = $this->findById($id);
        if (!$entry) {
            return false;
        }

        if (!empty($entry['filename'])) {
            $this->deleteFile($entry['filename']);
        }

        $remaining = array_values(array_filter($this->loadMetadata(), fn ($e) => ($e['id'] ?? null) !== $id));
        $this->saveMetadata($remaining);

        return true;
    }

    public function rename(string $id, string $newName): array
    {
        $entry = $this->findById($id);
        if (!$entry) {
            throw new RuntimeException('Backup not found.');
        }

        if (($entry['status'] ?? null) !== 'success' || empty($entry['filename'])) {
            throw new RuntimeException('Cannot rename a failed backup.');
        }

        $extension = '';
        if (str_ends_with($entry['filename'], '.sql.gz')) {
            $extension = '.sql.gz';
        } elseif (str_ends_with($entry['filename'], '.sql')) {
            $extension = '.sql';
        }

        $base = $this->slug(pathinfo($newName, PATHINFO_FILENAME));
        if ($base === '') {
            throw new RuntimeException('Invalid filename.');
        }

        $newFilename = $base . $extension;

        if ($newFilename === $entry['filename']) {
            return $entry;
        }

        if ($this->fileExists($newFilename)) {
            throw new RuntimeException('A file with this name already exists.');
        }

        $this->moveFile($entry['filename'], $newFilename);

        return $this->updateEntry($id, [
            'filename' => $newFilename,
            'path' => $this->pathFor($newFilename),
        ]);
    }

    /**
     * Import an existing backup file from an uploaded file or absolute path.
     * Supported extensions: .sql, .sql.gz, .sql.zip, .gz, .zip
     */
    public function import(string $sourcePath, string $originalName, ?string $note = null): array
    {
        $startedAt = microtime(true);

        if (!file_exists($sourcePath) || filesize($sourcePath) === 0) {
            throw new RuntimeException('Uploaded file is empty or unreadable.');
        }

        $this->assertWithinQuota((int) filesize($sourcePath));

        $base = $this->slug(pathinfo($originalName, PATHINFO_FILENAME));
        $ext = $this->detectImportExtension($originalName);

        if ($ext === null) {
            throw new RuntimeException('Unsupported file type. Allowed: .sql, .sql.gz, .gz, .zip');
        }

        if ($base === '') {
            $base = 'imported_' . now()->format('Y-m-d_His');
        }

        $filename = $base . $ext;

        // Avoid collision
        $i = 1;
        while ($this->fileExists($filename)) {
            $filename = $base . '_' . $i . $ext;
            $i++;
        }

        $tempPath = $this->newTempPath($filename);
        copy($sourcePath, $tempPath);

        $finalPath = $this->moveIntoStorage($tempPath, $filename);
        $size = $this->size($filename);

        $context = $this->captureRequestContext();

        $entry = [
            'id' => (string) Str::uuid(),
            'connection' => null,
            'database' => null,
            'driver' => null,
            'disk' => $this->diskName(),
            'filename' => $filename,
            'path' => $finalPath,
            'size' => $size,
            'created_at' => now()->toIso8601String(),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'note' => $note,
            'status' => 'success',
            'error' => null,
            'pinned' => false,
            'monthly_keep' => false,
            'imported' => true,
            'import' => [
                'original_name' => $originalName,
                'started_at' => date('c', (int) $startedAt),
                'finished_at' => now()->toIso8601String(),
                'ip' => $context['ip'],
                'user_agent' => $context['user_agent'],
                'user_id' => $context['user_id'],
                'user_name' => $context['user_name'],
            ],
        ];

        $this->appendMetadata($entry);

        $this->notifier()->send('success', [
            'filename' => $filename,
            'size' => $this->formatBytes((int) $entry['size']),
            'duration' => $this->formatDuration((int) $entry['duration_ms']),
            'user' => $context['user_name'] ?? null,
            'note' => $note ?: 'IMPORT (' . $originalName . ')',
            'time' => now()->toDateTimeString(),
        ]);

        return $entry;
    }

    protected function detectImportExtension(string $name): ?string
    {
        $lower = strtolower($name);

        if (str_ends_with($lower, '.sql.gz')) return '.sql.gz';
        if (str_ends_with($lower, '.sql.zip')) return '.sql.zip';
        if (str_ends_with($lower, '.sql')) return '.sql';
        if (str_ends_with($lower, '.gz')) return '.gz';
        if (str_ends_with($lower, '.zip')) return '.zip';

        return null;
    }

    /**
     * Restore a stored backup into its source database connection.
     * Streams the file from the configured disk → temp file → SQL client.
     */
    public function restore(string $id): array
    {
        $startedAt = microtime(true);
        $entry = $this->findById($id);
        if (!$entry) {
            throw new RuntimeException('Backup not found.');
        }
        if (($entry['status'] ?? null) !== 'success' || empty($entry['filename'])) {
            throw new RuntimeException('Cannot restore an incomplete backup.');
        }
        if (!$this->fileExists($entry['filename'])) {
            throw new RuntimeException('Backup file is missing on the storage disk.');
        }

        $connection = $entry['connection'] ?? config('database.default');
        $dbConfig = $this->connectionConfig($connection);
        if (!$dbConfig) {
            throw new RuntimeException("Connection [{$connection}] is not configured.");
        }

        $context = $this->captureRequestContext();

        try {
            $this->doRestore($entry, $dbConfig);
        } catch (Throwable $e) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->recordRestoreAttempt($id, [
                'status' => 'failed',
                'started_at' => date('c', (int) $startedAt),
                'finished_at' => now()->toIso8601String(),
                'duration_ms' => $durationMs,
                'connection' => $connection,
                'database' => $dbConfig['database'] ?? null,
                'driver' => $dbConfig['driver'] ?? null,
                'error' => $e->getMessage(),
            ] + $context);

            $this->notifier()->send('failure', [
                'filename' => $entry['filename'],
                'connection' => $connection,
                'database' => $dbConfig['database'] ?? null,
                'driver' => $dbConfig['driver'] ?? null,
                'size' => $this->formatBytes((int) ($entry['size'] ?? 0)),
                'duration' => $this->formatDuration($durationMs),
                'user' => $context['user_name'] ?? null,
                'note' => 'RESTORE',
                'error' => $e->getMessage(),
                'time' => now()->toDateTimeString(),
            ]);

            throw $e;
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $this->recordRestoreAttempt($id, [
            'status' => 'success',
            'started_at' => date('c', (int) $startedAt),
            'finished_at' => now()->toIso8601String(),
            'duration_ms' => $durationMs,
            'connection' => $connection,
            'database' => $dbConfig['database'] ?? null,
            'driver' => $dbConfig['driver'] ?? null,
            'error' => null,
        ] + $context);

        $this->notifier()->send('success', [
            'filename' => $entry['filename'],
            'connection' => $connection,
            'database' => $dbConfig['database'] ?? null,
            'driver' => $dbConfig['driver'] ?? null,
            'size' => $this->formatBytes((int) ($entry['size'] ?? 0)),
            'duration' => $this->formatDuration($durationMs),
            'user' => $context['user_name'] ?? null,
            'note' => 'RESTORE',
            'time' => now()->toDateTimeString(),
        ]);

        return $this->findById($id) ?? $entry;
    }

    /**
     * Pull the file from storage, decompress if needed, and pipe into the
     * matching SQL client. Extracted so restore() can wrap it for logging.
     */
    protected function doRestore(array $entry, array $dbConfig): void
    {
        $filename = $entry['filename'];

        // Stage 1 — pull file from storage to a local temp file.
        $stagedPath = $this->newTempPath($filename);
        $stream = $this->disk()->readStream($this->pathFor($filename));
        if (!is_resource($stream)) {
            throw new RuntimeException('Cannot read backup from storage.');
        }
        $out = fopen($stagedPath, 'wb');
        try {
            stream_copy_to_stream($stream, $out);
        } finally {
            fclose($out);
            if (is_resource($stream)) fclose($stream);
        }

        $tempFiles = [$stagedPath];

        // Stage 2 — if the file is a ZIP (encrypted or plain), extract it.
        $lower = strtolower($filename);
        if (str_ends_with($lower, '.zip')) {
            $password = (string) config('backup-station.encryption.password', '');
            $extracted = $this->newTempPath('ext_' . $filename);
            $this->extractZip($stagedPath, $extracted, $password);
            $stagedPath = $extracted;
            $tempFiles[] = $extracted;
            $lower = preg_replace('/\.zip$/', '', $lower);
        }

        // Stage 3 — gunzip if needed.
        $sqlPath = $stagedPath;
        if (str_ends_with($lower, '.sql.gz') || str_ends_with($lower, '.gz')) {
            $tempSql = $this->newTempPath('restore_' . pathinfo($filename, PATHINFO_FILENAME) . '.sql');
            $this->gunzipTo($stagedPath, $tempSql);
            $sqlPath = $tempSql;
            $tempFiles[] = $tempSql;
        }

        try {
            $driver = $dbConfig['driver'] ?? 'mysql';
            match ($driver) {
                'mysql', 'mariadb' => $this->restoreMysql($dbConfig, $sqlPath),
                'pgsql', 'postgres' => $this->restorePostgres($dbConfig, $sqlPath),
                'sqlite' => $this->restoreSqlite($dbConfig, $sqlPath),
                default => throw new RuntimeException("Unsupported driver [{$driver}]."),
            };
        } finally {
            foreach ($tempFiles as $tf) {
                if (file_exists($tf)) @unlink($tf);
            }
        }
    }

    /**
     * Append a single restore attempt to the entry's history and refresh
     * the convenience "last_restore_*" fields. Capped to the most recent
     * 20 attempts to keep backups.json small.
     */
    protected function recordRestoreAttempt(string $id, array $attempt): void
    {
        // 1) Update the source backup entry with the latest restore summary
        //    + append to its bounded history array.
        $this->updateEntry($id, [
            'last_restored_at' => $attempt['finished_at'] ?? null,
            'last_restore_ms' => $attempt['duration_ms'] ?? null,
            'last_restore_status' => $attempt['status'] ?? null,
        ]);

        $source = $this->findById($id);
        if ($source) {
            $history = (array) ($source['restores'] ?? []);
            $history[] = $attempt;
            if (count($history) > 20) {
                $history = array_slice($history, -20);
            }
            $this->updateEntry($id, ['restores' => $history]);
        }

        // 2) Append a NEW top-level entry recording the restore as its own
        //    event row in backups.json — so it shows up in the dashboard
        //    just like a backup entry.
        $this->appendMetadata([
            'id' => (string) Str::uuid(),
            'type' => 'restore',
            'source_id' => $id,
            'source_filename' => $source['filename'] ?? null,
            'connection' => $attempt['connection'] ?? null,
            'database' => $attempt['database'] ?? null,
            'driver' => $attempt['driver'] ?? null,
            'disk' => $this->diskName(),
            'filename' => $source['filename'] ?? null,
            'path' => null,
            'size' => 0,
            'created_at' => $attempt['finished_at'] ?? now()->toIso8601String(),
            'duration_ms' => $attempt['duration_ms'] ?? null,
            'note' => 'Restore of ' . ($source['filename'] ?? '—'),
            'status' => $attempt['status'] ?? null,
            'error' => $attempt['error'] ?? null,
            'pinned' => false,
            'monthly_keep' => false,
            'restored_by' => [
                'ip' => $attempt['ip'] ?? null,
                'user_id' => $attempt['user_id'] ?? null,
                'user_name' => $attempt['user_name'] ?? null,
                'user_agent' => $attempt['user_agent'] ?? null,
            ],
        ]);
    }

    /**
     * Snapshot of the HTTP request that triggered the operation, for the
     * audit trail. Safe to call from CLI — returns nulls in that case.
     */
    protected function captureRequestContext(): array
    {
        try {
            $req = app('request');
            $user = $req->user();
            return [
                'ip' => $req->ip(),
                'user_agent' => substr((string) $req->userAgent(), 0, 250),
                'user_id' => optional($user)->getAuthIdentifier(),
                'user_name' => $this->resolveUserName($user),
            ];
        } catch (Throwable) {
            return ['ip' => null, 'user_agent' => null, 'user_id' => null, 'user_name' => null];
        }
    }

    /**
     * Best-effort resolution of a human name for the authenticated user.
     * Order: name → full_name → first_name+last_name → username → email.
     */
    protected function resolveUserName(mixed $user): ?string
    {
        if (!$user) return null;

        $get = function (string $key) use ($user) {
            try {
                $v = data_get($user, $key);
                return is_string($v) && $v !== '' ? $v : null;
            } catch (Throwable) {
                return null;
            }
        };

        if ($v = $get('name')) return $v;
        if ($v = $get('full_name')) return $v;

        $first = $get('first_name');
        $last = $get('last_name');
        if ($first || $last) {
            return trim(($first ?? '') . ' ' . ($last ?? '')) ?: null;
        }

        if ($v = $get('username')) return $v;
        if ($v = $get('email')) return $v;

        return null;
    }

    public function formatDuration(?int $ms): string
    {
        if (!$ms || $ms < 0) return '—';
        if ($ms < 1000) return $ms . ' ms';
        $s = $ms / 1000;
        if ($s < 60) return rtrim(rtrim(number_format($s, 2), '0'), '.') . ' s';
        $m = floor($s / 60);
        $rem = $s - $m * 60;
        return $m . 'm ' . round($rem) . 's';
    }

    /**
     * Wrap a file in a password-protected ZIP using AES-256.
     * The user can extract it later with any standard archive tool.
     */
    /**
     * Wrap a file in a plain (unencrypted) ZIP. Used when archive='zip'.
     *
     * Tries the system `zip` CLI first — its archives are universally
     * accepted (including by macOS Archive Utility, which sometimes
     * rejects PHP/libzip-generated archives as "unsupported format").
     * Falls back to PHP's ZipArchive when the binary isn't available.
     */
    protected function plainZip(string $source, string $zipPath, string $innerName): void
    {
        try {
            $bin = $this->resolveBinary('zip');
            $this->plainZipViaCli($bin, $source, $zipPath, $innerName);
            $this->verifyZip($zipPath);
            return;
        } catch (BackupStoppedException $e) {
            throw $e;
        } catch (Throwable $e) {
            // CLI not available or failed — fall back to ZipArchive.
        }

        $this->plainZipViaPhp($source, $zipPath, $innerName);
        $this->verifyZip($zipPath);
    }

    protected function plainZipViaCli(string $bin, string $source, string $zipPath, string $innerName): void
    {
        // Stage the source so the entry name matches `$innerName` exactly:
        // `zip` records the path as given on the command line, so we copy
        // it next to the archive as the desired inner name.
        $stageDir = dirname($zipPath);
        $stagedFile = $stageDir . '/' . $innerName;

        $cleanup = function () use ($stagedFile) {
            if (is_file($stagedFile)) @unlink($stagedFile);
        };

        if ($source !== $stagedFile) {
            if (!@copy($source, $stagedFile)) {
                throw new RuntimeException('Failed to stage file for system zip.');
            }
        }

        try {
            $process = new Process([$bin, '-q', '-j', '-9', $zipPath, $stagedFile], $stageDir);
            $process->setTimeout((int) config('backup-station.timeout', 1800));
            // Poll instead of run() so a long zip keeps the run's progress
            // fresh and the dashboard does not take it for a dead process.
            $process->start();
            while ($process->isRunning()) {
                usleep(500000);
                $process->checkTimeout();
                $this->run?->heartbeat();
                $this->run?->throwIfStopped(false);
            }
            $process->wait();

            if (!$process->isSuccessful()) {
                @unlink($zipPath);
                throw new RuntimeException('System zip failed: ' . trim($process->getErrorOutput() ?: $process->getOutput()));
            }
        } catch (BackupStoppedException $e) {
            $process->stop(0);
            foreach (glob($zipPath . '*') ?: [] as $f) @unlink($f);
            throw $e;
        } finally {
            $cleanup();
        }
    }

    protected function plainZipViaPhp(string $source, string $zipPath, string $innerName): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required for ZIP archives.');
        }

        $zip = new \ZipArchive();
        $rc = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($rc !== true) {
            throw new RuntimeException("Cannot create archive [{$zipPath}] (libzip error {$rc}).");
        }

        if (!$zip->addFile($source, $innerName)) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException('Failed to add file to archive.');
        }

        if (defined('ZipArchive::CM_DEFLATE')) {
            @$zip->setCompressionName($innerName, \ZipArchive::CM_DEFLATE);
        }

        $this->trackZipProgress($zip);

        if (!$zip->close()) {
            @unlink($zipPath);
            throw new RuntimeException('Failed to write archive.');
        }
    }

    /**
     * Sanity-check a freshly written ZIP. Catches corruption / malformed
     * entries early so we never upload a broken archive to S3.
     */
    protected function verifyZip(string $zipPath): void
    {
        $check = new \ZipArchive();
        $rc = $check->open($zipPath, \ZipArchive::CHECKCONS);
        if ($rc !== true) {
            @unlink($zipPath);
            throw new RuntimeException("Generated ZIP failed integrity check (libzip error {$rc}).");
        }
        $check->close();
    }

    protected function encryptZip(string $source, string $zipPath, string $innerName, string $password): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required for encryption.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create encrypted archive [{$zipPath}].");
        }

        if (!$zip->setPassword($password)) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException('Failed to set archive password.');
        }

        if (!$zip->addFile($source, $innerName)) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException('Failed to add file to encrypted archive.');
        }

        if (defined('ZipArchive::CM_DEFLATE')) {
            @$zip->setCompressionName($innerName, \ZipArchive::CM_DEFLATE);
        }

        // AES-256 — strong encryption (requires libzip 1.2.0+).
        if (!@$zip->setEncryptionName($innerName, \ZipArchive::EM_AES_256, $password)) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException(
                'AES-256 ZIP encryption is not supported by this PHP build. '
                . 'Upgrade libzip to 1.2.0+ or disable encryption.'
            );
        }

        $this->trackZipProgress($zip);

        if (!$zip->close()) {
            @unlink($zipPath);
            throw new RuntimeException('Failed to write encrypted archive.');
        }
    }

    /**
     * ZipArchive does all the compression inside close(). Where libzip
     * reports progress (PHP 8.0+, libzip 1.3+), pass it to the active run.
     */
    protected function trackZipProgress(\ZipArchive $zip): void
    {
        $run = $this->run;
        if ($run && method_exists($zip, 'registerProgressCallback')) {
            $zip->registerProgressCallback(0.01, fn (float $rate) => $run->stageFraction($rate));
        }
    }

    /**
     * Extract the first member of a password-protected ZIP into $outPath.
     */
    /**
     * Extract the first member of a ZIP archive into $outPath.
     * Pass an empty password for plain (unencrypted) archives.
     */
    protected function extractZip(string $zipPath, string $outPath, string $password = ''): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('PHP zip extension is required to read this backup.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Cannot open archive.');
        }
        if ($password !== '') {
            $zip->setPassword($password);
        }

        if ($zip->numFiles < 1) {
            $zip->close();
            throw new RuntimeException('Archive is empty.');
        }

        $innerName = $zip->getNameIndex(0);
        $stream = $zip->getStream($innerName);
        if (!$stream) {
            $zip->close();
            throw new RuntimeException(
                $password !== ''
                    ? 'Wrong password or corrupted archive.'
                    : 'Archive entry is encrypted — set BACKUP_STATION_ENCRYPT_PASSWORD to extract.'
            );
        }

        $out = fopen($outPath, 'wb');
        try {
            while (!feof($stream)) {
                fwrite($out, fread($stream, 1024 * 1024));
            }
        } finally {
            fclose($stream);
            if (is_resource($out)) fclose($out);
            $zip->close();
        }
    }

    /** @deprecated alias kept for backward compatibility */
    protected function decryptZip(string $zipPath, string $outPath, string $password): void
    {
        $this->extractZip($zipPath, $outPath, $password);
    }

    protected function gunzipTo(string $gzPath, string $sqlPath): void
    {
        $in = gzopen($gzPath, 'rb');
        if ($in === false) {
            throw new RuntimeException('Cannot open gzip stream for decompression.');
        }
        $out = fopen($sqlPath, 'wb');
        try {
            while (!gzeof($in)) {
                fwrite($out, gzread($in, 1024 * 1024));
            }
        } finally {
            gzclose($in);
            if (is_resource($out)) fclose($out);
        }
    }

    protected function restoreMysql(array $config, string $sqlFile): void
    {
        $bin = $this->resolveBinary('mysql');
        $defaultsFile = $this->writeMysqlDefaultsFile($config);

        try {
            if (config('backup-station.restore_auto_create_database', true)) {
                $this->ensureMysqlDatabaseExists($bin, $defaultsFile, $config);
            }

            $cmd = [
                $bin,
                '--defaults-extra-file=' . $defaultsFile,
                '-h', $config['host'] ?? '127.0.0.1',
                '-P', (string) ($config['port'] ?? 3306),
                '--default-character-set=utf8mb4',
                $config['database'],
            ];

            $this->runRestoreCommand($cmd, $sqlFile);
        } finally {
            @unlink($defaultsFile);
        }
    }

    protected function ensureMysqlDatabaseExists(string $bin, string $defaultsFile, array $config): void
    {
        $database = (string) ($config['database'] ?? '');
        if ($database === '') return;

        $charset = $config['charset'] ?? 'utf8mb4';
        $collation = $config['collation'] ?? 'utf8mb4_unicode_ci';

        // Backtick-escape DB name for the CREATE statement.
        $safe = '`' . str_replace('`', '``', $database) . '`';
        $sql = sprintf('CREATE DATABASE IF NOT EXISTS %s CHARACTER SET %s COLLATE %s;', $safe, $charset, $collation);

        $cmd = [
            $bin,
            '--defaults-extra-file=' . $defaultsFile,
            '-h', $config['host'] ?? '127.0.0.1',
            '-P', (string) ($config['port'] ?? 3306),
            '-e', $sql,
        ];

        $process = new Process($cmd);
        $process->setTimeout(60);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new RuntimeException('Failed to create database: ' . trim($process->getErrorOutput() ?: $process->getOutput()));
        }
    }

    protected function restorePostgres(array $config, string $sqlFile): void
    {
        $bin = $this->resolveBinary('psql');
        $env = ['PGPASSWORD' => (string) ($config['password'] ?? '')];

        if (config('backup-station.restore_auto_create_database', true)) {
            $this->ensurePostgresDatabaseExists($bin, $config, $env);
        }

        $cmd = [
            $bin,
            '-h', $config['host'] ?? '127.0.0.1',
            '-p', (string) ($config['port'] ?? 5432),
            '-U', (string) ($config['username'] ?? 'postgres'),
            '-d', $config['database'],
            '-v', 'ON_ERROR_STOP=1',
        ];

        $this->runRestoreCommand($cmd, $sqlFile, $env);
    }

    protected function ensurePostgresDatabaseExists(string $bin, array $config, array $env): void
    {
        $database = (string) ($config['database'] ?? '');
        if ($database === '') return;

        // Check if it already exists.
        $checkCmd = [
            $bin,
            '-h', $config['host'] ?? '127.0.0.1',
            '-p', (string) ($config['port'] ?? 5432),
            '-U', (string) ($config['username'] ?? 'postgres'),
            '-d', 'postgres',
            '-tAc', "SELECT 1 FROM pg_database WHERE datname = '" . str_replace("'", "''", $database) . "'",
        ];
        $check = new Process($checkCmd);
        $check->setEnv(array_replace($_SERVER ?: [], $env));
        $check->setTimeout(60);
        $check->run();

        if (trim($check->getOutput()) === '1') {
            return;
        }

        // Create it.
        $safe = '"' . str_replace('"', '""', $database) . '"';
        $createCmd = [
            $bin,
            '-h', $config['host'] ?? '127.0.0.1',
            '-p', (string) ($config['port'] ?? 5432),
            '-U', (string) ($config['username'] ?? 'postgres'),
            '-d', 'postgres',
            '-c', "CREATE DATABASE {$safe}",
        ];
        $create = new Process($createCmd);
        $create->setEnv(array_replace($_SERVER ?: [], $env));
        $create->setTimeout(60);
        $create->run();

        if (!$create->isSuccessful()) {
            throw new RuntimeException('Failed to create database: ' . trim($create->getErrorOutput() ?: $create->getOutput()));
        }
    }

    protected function restoreSqlite(array $config, string $sqlFile): void
    {
        $bin = $this->resolveBinary('sqlite3');
        $dbPath = $config['database'];

        // Auto-create: ensure the parent dir exists; sqlite3 creates the file on first write.
        if (config('backup-station.restore_auto_create_database', true)) {
            $dir = dirname($dbPath);
            if ($dir && !is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }

        $cmd = [$bin, $dbPath];
        $this->runRestoreCommand($cmd, $sqlFile);
    }

    protected function runRestoreCommand(array $cmd, string $sqlFile, array $env = []): void
    {
        $timeout = (int) config('backup-station.timeout', 1800);
        $process = new Process($cmd);
        $process->setTimeout($timeout);
        $process->setInput(fopen($sqlFile, 'rb'));

        if ($env) {
            $process->setEnv(array_replace($_SERVER ?: [], $env));
        }

        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException('Restore command failed: ' . trim($process->getErrorOutput() ?: $process->getOutput()));
        }
    }

    public function togglePin(string $id): ?array
    {
        $entry = $this->findById($id);
        if (!$entry) {
            return null;
        }
        return $this->updateEntry($id, ['pinned' => !($entry['pinned'] ?? false)]);
    }

    /* -------------------------------------------------------------------- */
    /* Retention                                                             */
    /* -------------------------------------------------------------------- */

    /**
     * Predict which existing backups the retention policy will delete
     * within the next $days days, based on today's max_backups, age limit,
     * and monthly cap. Read-only — does not mutate metadata.
     *
     * @return array{
     *     entries: array<int,array<string,mixed>>,
     *     reasons: array<string,string>,
     *     by_day: array<string,int>,
     * }
     */
    public function forecastRetention(int $days = 7): array
    {
        $entries = $this->loadMetadata();
        usort($entries, fn ($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

        $maxBackups = (int) (config('backup-station.retention.max_backups') ?? 0);
        $keepDays = (int) (config('backup-station.retention.keep_for_days') ?? 0);
        $monthlyRule = config('backup-station.retention.monthly_keep', []);
        $monthlyEnabled = !empty($monthlyRule['enabled']);
        $monthlyKeepCount = (int) ($monthlyRule['keep_months'] ?? 0);

        $window = now()->copy()->addDays($days);
        $doomed = [];   // id => entry
        $reasons = [];  // id => reason
        $byDay = [];    // YYYY-MM-DD => count

        $markDoomed = function (array $entry, string $reason, ?\Carbon\Carbon $deletionDate = null) use (&$doomed, &$reasons, &$byDay) {
            $id = $entry['id'] ?? null;
            if (!$id || isset($doomed[$id])) return;
            $doomed[$id] = $entry;
            $reasons[$id] = $reason;
            $key = ($deletionDate ?? now())->toDateString();
            $byDay[$key] = ($byDay[$key] ?? 0) + 1;
        };

        // Every rule counts per database, so a run over many databases never
        // pushes out another database's backups.
        $byConnection = [];
        foreach ($entries as $e) {
            $byConnection[(string) ($e['connection'] ?? '')][] = $e;
        }

        foreach ($byConnection as $own) {
            $isMonthly = fn ($e) => $monthlyEnabled && !empty($e['monthly_keep']);

            // 1) Monthly cap — extras beyond keep_months.
            if ($monthlyKeepCount > 0) {
                $monthly = array_values(array_filter($own, fn ($e) => $isMonthly($e) && ($e['status'] ?? null) === 'success'));
                foreach (array_slice($monthly, $monthlyKeepCount) as $e) {
                    if (!empty($e['pinned'])) continue;
                    $markDoomed($e, 'monthly cap exceeded');
                }
            }

            // Protected and monthly backups are outside the two rules below.
            $regular = array_values(array_filter($own, fn ($e) => empty($e['pinned']) && !$isMonthly($e)));

            // 2) Age-based pruning — entries that will cross the cutoff inside the window.
            if ($keepDays > 0) {
                foreach ($regular as $e) {
                    if (empty($e['created_at'])) continue;
                    $expiresAt = \Carbon\Carbon::parse($e['created_at'])->addDays($keepDays);
                    if ($expiresAt->lessThanOrEqualTo($window)) {
                        $markDoomed($e, 'age limit (' . $keepDays . 'd) reached on ' . $expiresAt->toDateString(), $expiresAt);
                    }
                }
            }

            // 3) Count cap — oldest regular entries beyond max_backups.
            if ($maxBackups > 0) {
                foreach (array_slice($regular, $maxBackups) as $e) {
                    $markDoomed($e, 'max copies per database (' . $maxBackups . ') exceeded');
                }
            }
        }

        ksort($byDay);

        return [
            'entries' => array_values($doomed),
            'reasons' => $reasons,
            'by_day' => $byDay,
        ];
    }

    /** Delete what the retention rules (see forecastRetention()) no longer keep. */
    public function applyRetentionPolicy(): array
    {
        $deleted = [];
        foreach ($this->forecastRetention(0)['entries'] as $entry) {
            $this->deleteBackup($entry['id']);
            $deleted[] = $entry['id'];
        }

        return $deleted;
    }

    /* -------------------------------------------------------------------- */
    /* Helpers                                                               */
    /* -------------------------------------------------------------------- */

    public function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);
        return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
    }

    /**
     * Free / total space of the server filesystem holding the backups.
     *
     * Returns ['available' => false, 'reason' => …] instead of throwing:
     * remote disks (s3, ftp, …) expose no capacity, and disk_free_space()
     * may be disabled or blocked by open_basedir on some hosts.
     *
     * @return array{available:bool, reason?:string, free?:int, total?:int, used?:int, used_percent?:float}
     */
    public function serverDiskSpace(): array
    {
        try {
            $driver = (string) config('filesystems.disks.' . $this->diskName() . '.driver', '');
            if ($driver !== 'local') {
                return ['available' => false, 'reason' => 'Not available for ' . ($driver ?: 'this') . ' disk'];
            }

            if (!function_exists('disk_free_space') || !function_exists('disk_total_space')) {
                return ['available' => false, 'reason' => 'Disk functions are disabled on this server'];
            }

            // The backup folder may not exist yet — measure its nearest
            // existing ancestor, which lives on the same filesystem.
            $path = $this->disk()->path('');
            while ($path !== '' && !@is_dir($path) && dirname($path) !== $path) {
                $path = dirname($path);
            }

            $free = @disk_free_space($path);
            $total = @disk_total_space($path);
            if ($free === false || $total === false || $total <= 0) {
                return ['available' => false, 'reason' => 'Could not read disk space'];
            }

            $used = max(0, $total - $free);

            return [
                'available' => true,
                'free' => (int) $free,
                'total' => (int) $total,
                'used' => (int) $used,
                'used_percent' => round($used / $total * 100, 1),
            ];
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => 'Could not read disk space'];
        }
    }

    public function totalSize(): int
    {
        return array_sum(array_map(fn ($e) => (int) ($e['size'] ?? 0), $this->loadMetadata()));
    }

    /**
     * Aggregate figures for the dashboard cards. Pass a subset of metadata
     * entries (e.g. the currently filtered listing) to scope every figure
     * to it; defaults to all entries.
     */
    public function stats(?array $entries = null): array
    {
        $all = $entries ?? $this->loadMetadata();
        $success = array_filter($all, fn ($e) => ($e['status'] ?? null) === 'success');
        $failed = array_filter($all, fn ($e) => ($e['status'] ?? null) === 'failed');
        $monthly = array_filter($all, fn ($e) => !empty($e['monthly_keep']));
        $pinned = array_filter($all, fn ($e) => !empty($e['pinned']));

        $latest = null;
        foreach ($success as $entry) {
            if ($latest === null || strcmp($entry['created_at'] ?? '', $latest['created_at'] ?? '') > 0) {
                $latest = $entry;
            }
        }

        // Backup-only figures — restore events also live in the metadata
        // (with status success/failed), so exclude them from backup stats.
        $isBackup = fn ($e) => ($e['type'] ?? null) !== 'restore';
        $successBackups = array_filter($success, $isBackup);
        $failedBackups = array_filter($failed, $isBackup);

        $firstSuccessAt = null;
        $lastSuccessAt = null;
        $sizeSum = 0;
        $durationSum = 0;
        $durationCount = 0;
        foreach ($successBackups as $entry) {
            $sizeSum += (int) ($entry['size'] ?? 0);
            if (!empty($entry['duration_ms'])) {
                $durationSum += (int) $entry['duration_ms'];
                $durationCount++;
            }
            if (empty($entry['created_at'])) {
                continue;
            }
            $at = $entry['created_at'];
            if ($firstSuccessAt === null || strcmp($at, $firstSuccessAt) < 0) {
                $firstSuccessAt = $at;
            }
            if ($lastSuccessAt === null || strcmp($at, $lastSuccessAt) > 0) {
                $lastSuccessAt = $at;
            }
        }

        $attempts = count($successBackups) + count($failedBackups);

        return [
            'total' => count($all),
            'success' => count($success),
            'failed' => count($failed),
            'monthly' => count($monthly),
            'pinned' => count($pinned),
            'total_size' => array_sum(array_map(fn ($e) => (int) ($e['size'] ?? 0), $all)),
            'latest' => $latest,
            'first_success_at' => $firstSuccessAt,
            'last_success_at' => $lastSuccessAt,
            'backups_total' => $attempts,
            'backups_success' => count($successBackups),
            'backups_failed' => count($failedBackups),
            'success_rate' => $attempts > 0 ? (int) round(count($successBackups) / $attempts * 100) : null,
            'avg_size' => count($successBackups) > 0 ? (int) round($sizeSum / count($successBackups)) : 0,
            'avg_duration_ms' => $durationCount > 0 ? (int) round($durationSum / $durationCount) : null,
        ];
    }

}
