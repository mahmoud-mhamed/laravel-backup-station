# Laravel Backup Station

Automatic database backups for Laravel — schedule, retention rules, monthly snapshots, rename, download, and a beautiful dashboard. Built in the same style as [`laravel-logman`](https://github.com/mahmoud-mhamed/laravel-logman).

## Features

- 📅 **Scheduled backups** — hourly / daily / weekly / monthly / custom cron, no scheduler boilerplate
- 🗂️ **Max copies retention** — hard cap on the number of backup files
- 🗓️ **Monthly keep rule** — keep one backup from a chosen day-of-month for N months
- ⏳ **Age-based pruning** — delete backups older than X days
- 🔒 **Protect** important backups (keep forever) so retention never deletes them
- ↺ **Restore** any successful backup back into its database with one click
- ⚠ **Missing-file detection** — entries whose file no longer exists on the disk are flagged in the dashboard
- 🐬 **Multi-driver** — MySQL/MariaDB, PostgreSQL, SQLite
- 🗜️ **ZIP / Gzip / Plain** — backups default to `.sql.zip` (opens with any tool); switch to `.sql.gz` or plain `.sql` via `BACKUP_STATION_ARCHIVE`
- ⬇️ **Download** any backup with one click, or **Select Multiple** — tick several rows (or select all) and download them as a single ZIP or delete them in one go
- ✏️ **Rename** backups in place (extension preserved) and **edit the note** on any entry
- 🔍 **Search & filter** by filename, database, status
- 🌑 **Dark mode** with persistent preference
- 🔒 **Password protection** + authorize callback for the dashboard
- 📒 **JSON metadata** stored in `backups.json` next to the SQL files
- 🛠️ **Artisan commands** for manual run / cleanup / install
- 🔁 **Multi-connection** support — back up several DB connections in one run
- 🏢 **Multi-tenant ready** — a `BackupConnectionProvider` supplies dynamic connections (e.g. one database per tenant) at runtime
- 🎯 **Automatic-backup scope** — exclude databases from scheduled runs, or restrict them to a single database; managed from the dashboard or from config
- 🗄️ **Databases page** — live size, tables count, reachability and last successful backup per database, with search / sort / filters and per-row "Backup now"
- 🎛️ **Run-target selector** — back up everything, or tick one or several databases in the Run dialog (with a searchable dropdown)
- 🧾 **Without activity log data** — a checkbox in the Run dialog that keeps the `activity_log` table but leaves its rows out
- 📣 **Notifications** — Mail / Slack / Telegram / Discord / Log, with per-event routing
- 🚀 **Async by default** — Mail, Telegram, Discord deliver via the queue (`afterResponse`) so the dashboard never blocks

## Installation

```bash
composer require mahmoud-mhamed/laravel-backup-station
php artisan backup-station:install
```

Open `/backup-station` in your browser.

## Configuration

Edit `config/backup-station.php`:

```php
'schedule' => [
    'enabled' => true,
    'frequency' => 'daily',          // hourly|daily|twiceDaily|monthly|cron
    'time' => '02:00',
    'days' => ['*'],                 // every day; or ['monday','wednesday','friday'], or [1,3,5]
    'day_of_month' => 1,             // used by frequency=monthly
    'cron' => '0 2 * * *',
],

'storage' => [
    'disk' => env('BACKUP_STATION_DISK'),     // null = filesystems.default; or 's3', 'minio', 'spaces'…
    'path' => env('BACKUP_STATION_PATH', 'backup-station'),
],

'notifications' => [
    'on_success' => ['enabled' => true, 'channels' => ['log']],
    'on_failure' => ['enabled' => true, 'channels' => ['log', 'mail']],

    'channels' => [
        'mail' => [
            // Either a literal array or a comma-separated env value.
            'to' => ['admin@example.com', 'devops@example.com'],
            // or: 'to' => env('BACKUP_STATION_MAIL_TO'),
            'from' => env('BACKUP_STATION_MAIL_FROM', env('MAIL_FROM_ADDRESS')),
            'mailer' => env('BACKUP_STATION_MAILER', env('MAIL_MAILER')),
            'queue' => true,    // async by default
        ],
        'slack' => [
            'webhook' => env('BACKUP_STATION_SLACK_WEBHOOK', env('LOG_SLACK_WEBHOOK_URL')),
            'queue' => false,   // webhook is fast; sync is fine
        ],
        'telegram' => [
            'bot_token' => env('BACKUP_STATION_TELEGRAM_BOT_TOKEN'),
            'chat_id' => env('BACKUP_STATION_TELEGRAM_CHAT_ID'),
            'queue' => true,    // async by default
        ],
        'discord' => [
            'webhook' => env('BACKUP_STATION_DISCORD_WEBHOOK'),
            'queue' => true,    // async by default
        ],
    ],
],

'retention' => [
    'max_backups' => 30,         // per database (0 = unlimited)
    'keep_for_days' => 14,       // delete older than (0 = forever)
    'monthly_keep' => [
        'enabled' => true,
        'day' => 1,              // keep the 1st of each month
        'keep_months' => 12,     // for 12 months
    ],
],
```

Every retention rule counts **per database**: `max_backups` keeps that many recent backups of each database (monthly and protected ones are not counted), and the monthly snapshot is the first successful backup of each database on the chosen day. A run over many databases never pushes another database's backups out.

### One backup at a time

Only one backup runs at a time (per storage). A second one started from the dashboard or `backup-station:run` is refused with *Another backup is already running*; scheduled runs and queued jobs wait for the running one instead (up to `timeout`), shown as "Waiting for another backup to finish…". The lock is a file lock in `storage/app`, so a process that dies frees it at once, and the dashboard marks its run as stopped responding right away instead of after `progress.stale_after`. Runs on other servers are seen through the shared run records.

### Queue worker

With `BACKUP_STATION_QUEUE=true` dashboard backups run on a queue worker, which a deploy does not cut short (`queue:restart` waits for the job, while a php-fpm reload kills a backup running after the response). The job allows `BACKUP_STATION_QUEUE_TIMEOUT` seconds (default 7200) for the whole run; set the queue connection's `retry_after` above it, or run the worker for that queue on a connection of its own.

The package auto-registers its scheduler — just make sure Laravel's `schedule:run` is wired up (Laravel 11+ does this for you).

### Storage quota

`import.total_quota_kb` (`BACKUP_STATION_TOTAL_QUOTA_KB`, default 5 GB, `0` = no cap) limits the total size of stored backups.

- A backup is refused when the stored backups exceed the cap. Backups that the retention policy deletes after the run count as free, so old backups never block the backup that would remove them.
- A refused backup is saved as a failed entry in the dashboard and sends the `on_failure` notification. On a multi-connection run, the first refusal stops the run.
- While the next backup would be refused, the dashboard shows a red alert at the top with the used size, the cap, what retention will free, and the date of the last successful backup. `BackupStation::quotaStatus()` returns the same figures.
- Imports are refused when the stored backups plus the uploaded file would exceed the cap.
- Size the cap to hold every backup the retention policy keeps (`keep_for_days` daily copies plus `keep_months` monthly ones). A smaller cap stops backups once it fills up.
- The alert also suggests a `BACKUP_STATION_TOTAL_QUOTA_KB` value: the latest backup size of each database times the copies the retention policy keeps (recent, monthly, protected, plus the run being written), plus 20% for growth. It warns when the server disk cannot hold that. `BackupStation::suggestedQuota()` returns the same figures.
- The refusal throws `MahmoudMhamed\BackupStation\Exceptions\QuotaExceededException`, which extends `RuntimeException`.

## Backup Progress

Every backup run (the dashboard button, the scheduler, `backup-station:run` or `BackupStation::runBackup()`) records its progress, and the dashboard shows it live, polling every 2 seconds while a run is active:

- the database being backed up, and on a multi-database run its position (`Database 14 of 40`), an overall bar and the count of done, failed and skipped databases;
- the stage: dumping (current table, table count, bytes written against an estimate from the database size, shown with `~` because a dump is rarely the same size as the tables), compressing or encrypting (with a percentage where libzip reports one), and saving to the disk;
- about how long is left, from how long each database's last backup took and the pace of the current run;
- why it failed, per database: the dump error, a full quota, or a PHP fatal error such as running out of memory;
- a run that stops updating for `progress.stale_after` seconds as "stopped responding", and a queued run that no worker picks up.

Progress is saved as `runs/<id>.json` on the backup disk, so it works when the backup runs after the response, on a queue worker on another server, or from the scheduler. Successful runs stay on the dashboard for 10 minutes, failed ones for 24 hours or until dismissed. Set `BACKUP_STATION_PROGRESS=false` to turn it off. See the `progress` config section for the timings.

**■ Stop** on a waiting or running backup ends it within a few seconds (a compress or upload step in progress finishes first). Databases already backed up are kept, the one in progress is dropped without a failed entry or a notification, and the rest are skipped. If the process had already died, the run is closed after about a minute. From code: `BackupStation::stopRun($runId)`.

When a backup has no note and keeps some tables' structure without their data, the note says so, e.g. `without activity log data`.

## Multi-Tenant / Dynamic Connections

When the set of databases is not known at config time (e.g. one database
per tenant), implement the provider contract and register it:

```php
// config/backup-station.php
'connections_provider' => \App\Services\MyBackupConnectionProvider::class,
```

```php
use MahmoudMhamed\BackupStation\Contracts\BackupConnectionProvider;

class MyBackupConnectionProvider implements BackupConnectionProvider
{
    /** Connection names a full run should cover. */
    public function connections(): array
    {
        return ['mysql', ...Tenant::all()->map(fn ($t) => $t->database()->getName())];
    }

    /** DB config for names Laravel doesn't know (same shape as database.connections.*). */
    public function configFor(string $name): ?array
    {
        return Tenant::findByDatabase($name)?->database()->connection();
    }

    /** Human labels shown in the dashboard (dropdowns, Databases page). */
    public function labels(): array
    {
        return ['mysql' => 'Central', /* db name => tenant name, … */];
    }
}
```

Provider-resolved configs are registered into `database.connections` at
runtime, so dumps, restores, table listings and size queries all work on
them transparently. On a full run, one broken database (e.g. a stale
tenant) is recorded as a failed entry and the run continues with the rest.

### Filtering automatic runs

To skip some provider databases on **scheduled** runs only (e.g. tenants
without an active subscription), also implement
`FiltersScheduledConnections`. Manual runs, dashboard listings, labels,
downloads and restores still see every connection.

```php
use MahmoudMhamed\BackupStation\Contracts\FiltersScheduledConnections;

class MyBackupConnectionProvider implements BackupConnectionProvider, FiltersScheduledConnections
{
    // …

    public function scheduledConnections(array $connections): array
    {
        $active = Tenant::active()->get()->map(fn ($t) => $t->database()->getName());

        return array_values(array_intersect($connections, ['mysql', ...$active]));
    }
}
```

The filter runs before the [automatic backup scope](#automatic-backup-scope)
settings.

### Custom route registration

Multi-tenant apps often need the dashboard registered per domain group
(central domains vs tenant domains) with different middleware. Disable
auto-registration and load the routes file yourself:

```php
// config/backup-station.php
'viewer' => ['register_routes' => false, /* … */],

// e.g. bootstrap/app.php
Route::middleware($centralMiddleware)->domain($domain)
    ->group(base_path('vendor/mahmoud-mhamed/laravel-backup-station/routes/web.php'));
Route::middleware($tenantMiddleware)
    ->group(base_path('vendor/mahmoud-mhamed/laravel-backup-station/routes/web.php'));
```

The `backup-station` middleware group and throttle alias are still
registered by the package; `viewer.middleware` applies inside every
registration.

## Automatic Backup Scope

Scheduled runs can skip databases, or be restricted to specific ones.
**Manual runs always ignore this scope** — an explicit target or a manual
"All databases" run covers everything.

```php
// config/backup-station.php
'scope' => [
    // 'ui'     — manage from the dashboard Databases page (stored in
    //            settings.json on the storage disk). Default.
    // 'config' — the arrays below are authoritative; dashboard toggles
    //            are disabled.
    'source' => env('BACKUP_STATION_SCOPE_SOURCE', 'ui'),

    'only' => [],      // when non-empty, scheduled runs cover ONLY these
    'exclude' => [],   // otherwise these are skipped on scheduled runs
],
```

In `ui` mode the Databases page shows per-row **Exclude / Include** and
**Only this** buttons plus a *Will back up / Skipped* badge for each
database.

## Artisan Commands

```bash
php artisan backup-station:run                 # back up now
php artisan backup-station:run --connection=mysql --note="Pre-deploy"
php artisan backup-station:cleanup             # apply retention policy now
php artisan backup-station:install             # publish config
php artisan backup-station:install --force     # overwrite existing config
```

> Use `--force` when re-running install after a package upgrade if you
> want the published `config/backup-station.php` overwritten with the
> latest defaults. Without `--force`, your existing file is preserved.

## Programmatic API

```php
use MahmoudMhamed\BackupStation\Facades\BackupStation;

BackupStation::runBackup();                 // manual run — covers every connection
BackupStation::runBackup(scheduled: true);  // respects the automatic-backup scope
BackupStation::runBackup('mysql');          // one explicit connection
BackupStation::applyRetentionPolicy();      // returns deleted IDs
BackupStation::stats();                     // dashboard stats
BackupStation::allBackupConnections();      // every configured connection
BackupStation::backupConnections();         // connections a scheduled run covers
BackupStation::databasesSizeSummary();      // combined live size of all databases
```

## Loading Indicator

Long-running operations (creating a backup, importing a backup file,
running retention cleanup) display a full-screen spinner overlay while
the request is in flight, so the user can see the action is in progress
and won't double-submit.

## Dashboard

The dashboard at `/backup-station` shows:
- Stat cards that mirror the active filters: totals, success rate with
  average duration, sizes (total + average per backup), combined live
  size of every configured database, and the latest backup with the
  first-success date and coverage span, plus a **Server Disk** card (free /
  total space with a usage bar) — only for `local` storage disks; remote
  disks such as S3 (or any read failure) hide the card. Hide it always with
  `viewer.show_server_disk_space => false`
- Backups created by a run still shown in the progress panel are highlighted
  in the list with a **New** badge, until the run leaves the panel or is
  dismissed
- Full list with **Download**, **Rename**, **🔒 Protect**, **Delete** actions.
  Protected backups (`"pinned": true` in `backups.json`) show a *🔒 Protected*
  badge, are never removed by the retention policy, and deleting one by hand
  asks for an explicit confirmation
- **Select Multiple** — toggles a checkbox column with select-all; the
  selected backups are bundled into one `backups-<timestamp>.zip`
  (respects `BACKUP_STATION_DOWNLOAD_PASSWORD` when set) or deleted together
  (when `allow_delete` is on)
- **Groups** — backups created together by one run over several databases
  share a `group_id`. Filter by group (or click the 📦 badge on a row) and
  **Download all** gets the whole group as one ZIP, across all pages. Backups
  made before this feature have no group
- **Cleanup** applies the retention policy; tick "Delete all backups" in the
  dialog to wipe every backup instead (pinned/monthly included)
- "Run Backup Now" with a target selector — all databases, *Will auto-backup*
  (exactly the databases the next scheduled run covers), or one or several
  ticked databases (searchable dropdown; the per-table structure/data picker
  shows when exactly one is chosen) — and a
  **Format** picker (ZIP, gzip or plain SQL; defaults to `archive`). With
  encryption on, the only format is the encrypted ZIP
- **Without activity log data** in the same dialog keeps the activity log
  table's structure and skips its rows, in every chosen database that has it.
  The table is `activity_log_table` in the config, else Spatie's
  `activitylog.table_name`, else `activity_log`. From code:
  `BackupStation::runBackup(['mysql', 'tenant_a'], null, ['without_data' => ['activity_log']])`
- Search, date range (plus Today / Yesterday and a 🕒 "last 30 min / 1h /
  3h / 6h / 12h" dropdown), status and database filters, per-page control
- **Databases** page — one row per configured database with live size,
  tables count, reachability, last successful backup, auto-backup scope
  toggles and a **Backup now** shortcut (`/backup-station?run=<connection>`
  deep-links into the Run dialog preselected)
- Config viewer page
- About page with the full feature list

## Security

```php
// config/backup-station.php
'viewer' => [
    'password' => env('BACKUP_STATION_PASSWORD'),
    'middleware' => ['web', 'auth'],
    'authorize' => fn ($req) => $req->user()?->isAdmin(),
],
```

When `authorize` is `null`, the dashboard is only reachable in `local` env.

Backups contain raw SQL. When the active storage disk is publicly served
(the `public` disk, or any local disk rooted inside a web folder), the
dashboard shows a prominent warning banner on every page — set
`BACKUP_STATION_DISK` to a private disk (e.g. `local`, `s3`) to clear it.

## License

MIT
