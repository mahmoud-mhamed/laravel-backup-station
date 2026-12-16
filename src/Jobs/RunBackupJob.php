<?php

namespace MahmoudMhamed\BackupStation\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use MahmoudMhamed\BackupStation\BackupStationService;
use MahmoudMhamed\BackupStation\Progress\BackupRun;
use Throwable;

class RunBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * Seconds the worker lets the whole run take. Laravel only reads this as
     * a property; it replaces the worker's own --timeout.
     */
    public int $timeout = self::DEFAULT_TIMEOUT;

    protected const DEFAULT_TIMEOUT = 7200;

    /**
     * Progress run created by the dashboard. A plain property with a
     * default, not a promoted one, so a job queued before this existed
     * still unserializes.
     */
    public ?string $runId = null;

    /**
     * @param string|string[]|null $targetConnection Database connection(s) to back up (null = every connection in scope).
     *                                      Not named `$connection`: that property belongs to Queueable
     *                                      (the queue connection) and redeclaring it is a fatal error.
     */
    public function __construct(
        public string|array|null $targetConnection = null,
        public ?string $note = null,
        public array $overrides = [],
        public bool $scheduled = false,
        ?string $runId = null,
    ) {
        $this->runId = $runId;
        // `backup-station.timeout` limits one dump; a run may hold dozens.
        $this->timeout = (int) (config('backup-station.queue.timeout')
            ?: max(self::DEFAULT_TIMEOUT, (int) config('backup-station.timeout', 1800)));

        // Per-job queue/connection routing from config — falls back to the
        // application's default queue connection / queue when not set.
        $conn = config('backup-station.queue.connection') ?: config('queue.default');
        $queue = config('backup-station.queue.queue')
            ?: config("queue.connections.{$conn}.queue", 'default');

        $this->onConnection($conn);
        $this->onQueue($queue);
    }

    public function handle(BackupStationService $service): void
    {
        // When run after the HTTP response (no queue worker), keep going even
        // though the client is gone and PHP's max_execution_time would hit.
        ignore_user_abort(true);
        @set_time_limit(0);

        // On a worker, wait for a backup already running. After the response
        // (the sync queue) that would keep a web process busy for nothing.
        $wait = $this->job !== null && !$this->job instanceof SyncJob;

        $service->runBackup($this->targetConnection, $this->note, $this->overrides, $this->scheduled, $this->runId, $wait);
    }

    /**
     * The queue gave up on the job — e.g. the worker hit the job timeout and
     * was killed mid-backup. Show that as the run's failure reason.
     */
    public function failed(?Throwable $e = null): void
    {
        if (!$this->runId) {
            return;
        }

        // The queue's `retry_after` is shorter than the backup, so a second
        // worker picked up the job while the first is still on it. Not a
        // failure: leave the run to the worker that has it.
        if ($e instanceof MaxAttemptsExceededException && !$e instanceof TimeoutExceededException
            && app(BackupStationService::class)->isBackupActive()) {
            return;
        }

        $run = BackupRun::find(app(BackupStationService::class), $this->runId);
        if ($run && $run->isActive()) {
            $run->finish('The backup job failed: ' . ($e ? $e->getMessage() : 'unknown error'));
        }
    }
}
