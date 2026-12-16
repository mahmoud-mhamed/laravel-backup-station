<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup Station</title>
    @include('backup-station::partials.styles')
    <script>@include('backup-station::partials.theme-js')</script>
</head>
<body>
<div class="layout">
    @include('backup-station::partials.nav')

    <div class="container">
        @if(session('flash'))
            <div class="flash flash-success">{{ session('flash') }}</div>
        @endif
        @if(session('flash_error'))
            <div class="flash flash-error">{{ session('flash_error') }}</div>
        @endif
        @if(!empty($quota['exceeded']))
            <div class="flash flash-error" role="alert">
                <div>⚠ Storage quota exceeded: new backups are refused, scheduled ones included.</div>
                <div style="font-weight:400;margin-top:4px">
                    Stored backups use {{ $service->formatBytes($quota['used']) }} of the {{ $service->formatBytes($quota['cap']) }} cap{{ $quota['reclaimable'] > 0
                        ? ' (' . $service->formatBytes($quota['after_retention']) . ' after the retention policy frees ' . $service->formatBytes($quota['reclaimable']) . ')'
                        : '' }}.
                    Raise <code>BACKUP_STATION_TOTAL_QUOTA_KB</code> or delete old backups.
                </div>
                @if(!empty($suggestedQuota))
                    <div style="font-weight:400;margin-top:4px">
                        Suggested: <code>BACKUP_STATION_TOTAL_QUOTA_KB={{ $suggestedQuota['kb'] }}</code> ({{ $service->formatBytes($suggestedQuota['bytes']) }}).
                        Room for {{ $suggestedQuota['count'] }} backups of about {{ $service->formatBytes($suggestedQuota['per_backup']) }}
                        ({{ $suggestedQuota['regular'] }} recent, {{ $suggestedQuota['monthly'] }} monthly, {{ $suggestedQuota['in_flight'] }} being written{{ $suggestedQuota['pinned'] ? ', plus ' . $suggestedQuota['pinned'] . ' protected' : '' }}),
                        plus 20% for growth.
                    </div>
                    @if(!empty($serverDisk['available']) && $suggestedQuota['bytes'] > $serverDisk['free'] + $quota['used'])
                        <div style="font-weight:400;margin-top:4px">
                            This server cannot hold that: {{ $service->formatBytes($serverDisk['free']) }} free plus {{ $service->formatBytes($quota['used']) }} already used by backups.
                            Keep fewer backups (<code>keep_for_days</code>, <code>keep_months</code>) or store them on another disk.
                        </div>
                    @endif
                @endif
                <div style="font-weight:400;margin-top:4px">
                    Last successful backup:
                    @if($lastSuccessAt)
                        {{ \Carbon\Carbon::parse($lastSuccessAt)->format('Y-m-d H:i') }} ({{ \Carbon\Carbon::parse($lastSuccessAt)->locale('en')->diffForHumans() }})
                    @else
                        none
                    @endif
                </div>
            </div>
        @endif

        @if(\MahmoudMhamed\BackupStation\Progress\BackupRun::enabled())
            <div id="bs-runs" class="bs-runs" aria-live="polite"
                 data-url="{{ route('backup-station.runs') }}"
                 data-dismiss-url="{{ route('backup-station.runs.dismiss') }}"
                 data-stop-url="{{ route('backup-station.runs.stop') }}"
                 data-csrf="{{ csrf_token() }}"></div>
            <script type="application/json" id="bs-runs-data">@json(['runs' => $runs ?? [], 'now' => now()->utc()->toIso8601String()])</script>
        @endif

        @php
            $bsRate = $stats['success_rate'] ?? null;
            $bsRateColor = $bsRate === null ? 'var(--text-muted)'
                : ($bsRate >= 90 ? 'var(--success-text)' : ($bsRate >= 70 ? 'var(--warning-text)' : 'var(--danger-text)'));
            $bsTargets = count($connectionLabels ?? []);
        @endphp
        <div class="stat-grid">
            <div class="stat">
                <div class="label">Total Backups</div>
                <div class="value">{{ $stats['backups_total'] ?? $stats['total'] }}</div>
                <div class="sub">
                    <span style="color:var(--success-text)">✓ {{ $stats['backups_success'] ?? $stats['success'] }} success</span>
                    <span style="color:var(--danger-text)">· ✗ {{ $stats['backups_failed'] ?? $stats['failed'] }} failed</span>
                </div>
                <div class="sub">{{ $stats['monthly'] }} monthly · 🔒 {{ $stats['pinned'] }} protected</div>
            </div>
            <div class="stat" style="border-left: 3px solid {{ $bsRateColor }}">
                <div class="label">Success Rate</div>
                <div class="value" style="color: {{ $bsRateColor }}">{{ $bsRate === null ? '—' : $bsRate . '%' }}</div>
                <div class="sub">avg duration {{ $service->formatDuration($stats['avg_duration_ms'] ?? null) }}</div>
            </div>
            <div class="stat" style="border-left: 3px solid var(--primary)">
                <div class="label">Total Size</div>
                <div class="value" style="color: var(--primary)">{{ $service->formatBytes($stats['total_size']) }}</div>
                <div class="sub">on <code>{{ $service->diskName() }}</code> · avg {{ $service->formatBytes((int) ($stats['avg_size'] ?? 0)) }}/backup</div>
            </div>
            <div class="stat" style="border-left: 3px solid var(--info-text)">
                @if(!empty($dbSizeSummary))
                    <div class="label">Databases Size</div>
                    <div class="value" style="color: var(--info-text)">{{ $service->formatBytes((int) $dbSizeSummary['size']) }}</div>
                    <div class="sub">total of {{ $dbSizeSummary['count'] }} databases</div>
                    @if($dbSizeSummary['missing'] > 0)
                        <div class="sub" style="color:var(--danger-text)">{{ $dbSizeSummary['missing'] }} unreachable</div>
                    @endif
                @else
                    <div class="label">Database Size</div>
                    <div class="value" style="color: var(--info-text)">{{ $service->formatBytes((int)($dbSize['size'] ?? 0)) }}</div>
                    <div class="sub">
                        <code>{{ $dbSize['database'] ?? '—' }}</code>
                        <span class="muted">· {{ $dbSize['driver'] ?? '' }}</span>
                    </div>
                @endif
            </div>
            <div class="stat" style="border-left: 3px solid var(--success-text)">
                <div class="label">Latest Backup</div>
                <div class="value" style="font-size:13px; line-height:1.6">
                    @if($stats['latest'])
                        <div class="filename stat-filename" title="{{ $stats['latest']['filename'] }}">{{ $stats['latest']['filename'] }}</div>
                        <div class="muted" style="font-size:12px">{{ \Carbon\Carbon::parse($stats['latest']['created_at'])->locale('en')->diffForHumans() }} · {{ \Carbon\Carbon::parse($stats['latest']['created_at'])->format('Y-m-d H:i') }}</div>
                        @if(!empty($stats['first_success_at']) && !empty($stats['last_success_at']))
                            @php
                                $bsFirst = \Carbon\Carbon::parse($stats['first_success_at']);
                                $bsLast = \Carbon\Carbon::parse($stats['last_success_at']);
                            @endphp
                            <div><span class="muted">First:</span> {{ $bsFirst->format('Y-m-d H:i') }}</div>
                            <div class="muted">Span: {{ $bsFirst->equalTo($bsLast) ? '—' : $bsFirst->locale('en')->diffForHumans($bsLast, ['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2]) }}</div>
                        @endif
                    @else
                        <span class="muted">No backups yet</span>
                    @endif
                </div>
            </div>
            @if(!empty($serverDisk['available']))
                @php
                    $bsDiskPct = $serverDisk['used_percent'] ?? null;
                    $bsDiskColor = $bsDiskPct === null ? 'var(--text-muted)'
                        : ($bsDiskPct >= 90 ? 'var(--danger-text)' : ($bsDiskPct >= 75 ? 'var(--warning-text)' : 'var(--success-text)'));
                @endphp
                <div class="stat" style="border-left: 3px solid {{ $bsDiskColor }}">
                    <div class="label">Server Disk</div>
                    <div class="value" style="color: {{ $bsDiskColor }}">{{ $service->formatBytes($serverDisk['free']) }} <span style="font-size:12px;font-weight:500" class="muted">free</span></div>
                    <div class="sub">of {{ $service->formatBytes($serverDisk['total']) }} total · {{ $bsDiskPct }}% used</div>
                    <div style="height:6px;margin-top:8px;border-radius:3px;background:var(--border);overflow:hidden" title="{{ $service->formatBytes($serverDisk['used']) }} used">
                        <div style="height:100%;width:{{ min(100, $bsDiskPct) }}%;background:{{ $bsDiskColor }}"></div>
                    </div>
                </div>
            @endif
        </div>

        <div class="card">
            <div class="toolbar">
                <button class="btn btn-primary" type="button" onclick="openRunDialog()">+ Run Backup Now</button>
                @if(config('backup-station.allow_delete', true))
                    <form method="POST" action="{{ route('backup-station.cleanup') }}" id="cleanup-form" style="display:inline" data-loading="Running cleanup…">
                        @csrf
                        <button class="btn js-cleanup" type="button" title="Apply retention policy now">Cleanup</button>
                    </form>
                    <form method="POST" action="{{ route('backup-station.clear-all') }}" id="clear-all-form" style="display:none" data-loading="Deleting all backups…">
                        @csrf
                    </form>
                @endif

                @if(config('backup-station.allow_import', false))
                    <button class="btn" type="button" onclick="openImport()" title="Upload an existing backup file">⬆ Import Backup</button>
                @endif

                @php $bsCanDelete = (bool) config('backup-station.allow_delete', true); @endphp
                <button class="btn" type="button" id="bs-select-toggle"
                        title="{{ $bsCanDelete ? 'Select several backups to download as one ZIP or delete' : 'Select several backups and download them as one ZIP' }}">{{ $bsCanDelete ? '☑ Select Multiple' : '⬇ Download Multiple' }}</button>

                @php $curStatus = $status ?: 'all'; $curPinned = $pinned ?: 'all'; @endphp

                <form method="GET" id="filter-form" style="margin-left:auto; display:flex; gap:8px; flex-wrap:wrap; align-items:center; justify-content:flex-end;">
                    <input type="hidden" name="status" id="f-status" value="{{ $curStatus }}">
                    <input type="hidden" name="pinned" id="f-pinned" value="{{ $curPinned }}">
                    <input type="hidden" name="within" id="f-within" value="{{ $within ?: '' }}">
                    <input type="text" name="q" value="{{ $search }}" placeholder="Search filename or db…" />
                    <label class="muted" style="font-size:12px;">From
                        <input type="date" name="from" value="{{ $from }}" />
                    </label>
                    <label class="muted" style="font-size:12px;">To
                        <input type="date" name="to" value="{{ $to }}" />
                    </label>
                    @php
                        $bsToday = now()->toDateString();
                        $bsYesterday = now()->subDay()->toDateString();
                    @endphp
                    <span class="filter-group">
                        <button type="button" class="filter-pill js-date-preset {{ (!$within && $from === $bsToday && $to === $bsToday) ? 'active' : '' }}"
                                data-date="{{ $bsToday }}" title="Backups created today">Today</button>
                        <button type="button" class="filter-pill js-date-preset {{ (!$within && $from === $bsYesterday && $to === $bsYesterday) ? 'active' : '' }}"
                                data-date="{{ $bsYesterday }}" title="Backups created yesterday">Yesterday</button>
                        @php
                            $bsWithinLabels = [30 => 'Last 30 minutes', 60 => 'Last hour', 180 => 'Last 3 hours', 360 => 'Last 6 hours', 720 => 'Last 12 hours'];
                            $bsWithinShort = [30 => '30m', 60 => '1h', 180 => '3h', 360 => '6h', 720 => '12h'];
                        @endphp
                        <span class="bs-within">
                            <button type="button" class="filter-pill bs-within-btn {{ $within ? 'active' : '' }}" id="bs-within-btn"
                                    title="{{ $within ? $bsWithinLabels[$within] : 'Recent backups (last N hours)' }}">🕒{{ $within ? ' ' . $bsWithinShort[$within] : '' }} ▾</button>
                            <span class="bs-within-menu" id="bs-within-menu">
                                @foreach($bsWithinLabels as $bsMin => $bsLabel)
                                    <button type="button" class="bs-within-opt js-within {{ $within === $bsMin ? 'active' : '' }}" data-minutes="{{ $bsMin }}">{{ $bsLabel }}</button>
                                @endforeach
                                @if($within)
                                    <button type="button" class="bs-within-opt js-within bs-within-clear" data-minutes="">✕ Clear</button>
                                @endif
                            </span>
                        </span>
                    </span>
                    @if(count($connectionLabels ?? []) > 1)
                        <select name="connection" title="Filter by database">
                            <option value="">All databases</option>
                            @foreach($connectionLabels as $bsName => $bsLabel)
                                <option value="{{ $bsName }}" @selected($connection === $bsName)>{{ $bsLabel }}</option>
                            @endforeach
                        </select>
                    @endif
                    <select name="per_page">
                        @foreach(config('backup-station.viewer.per_page_options', [10,25,50,100]) as $opt)
                            <option value="{{ $opt }}" @selected($perPage == $opt)>{{ $opt }} / page</option>
                        @endforeach
                    </select>
                    <button class="btn" type="submit">Filter</button>
                    @if($search || ($status && $status !== 'all') || ($pinned && $pinned !== 'all') || $from || $to || $within || $connection || $group)
                        <a class="btn" href="{{ route('backup-station.index') }}" title="Reset filters">✕ Reset</a>
                    @endif
                </form>

                {{-- Full-width second row: Status on the left, Pin on the right --}}
                <div style="width:100%; display:flex; gap:14px; flex-wrap:wrap; justify-content:space-between; align-items:center;">
                    <div class="filter-group">
                        <span class="filter-label">Status</span>
                        <button type="button" class="filter-pill {{ $curStatus === 'all' ? 'active' : '' }}"     data-field="f-status" data-value="all">All</button>
                        <button type="button" class="filter-pill {{ $curStatus === 'success' ? 'active' : '' }}" data-field="f-status" data-value="success">Success</button>
                        <button type="button" class="filter-pill {{ $curStatus === 'failed' ? 'active' : '' }}"  data-field="f-status" data-value="failed">Failed</button>
                    </div>
                    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-left:auto;">
                    @if($groups)
                        {{-- Part of the filter form (form=), but shown on this row. --}}
                        <select name="group" form="filter-form" id="f-group" title="Backups created together by one run">
                            <option value="">All groups</option>
                            @foreach($groups as $bsGroup)
                                <option value="{{ $bsGroup['id'] }}" @selected($group === $bsGroup['id'])>{{ \Carbon\Carbon::parse($bsGroup['created_at'])->format('Y-m-d H:i') }} · {{ $bsGroup['count'] }} databases{{ $bsGroup['note'] ? ' · ' . $bsGroup['note'] : '' }}</option>
                            @endforeach
                        </select>
                        @if(($bsGroup = $groups[$group] ?? null) && $bsGroup['count'])
                            <form method="POST" action="{{ route('backup-station.download-multiple') }}" id="group-dl-form" style="display:inline">
                                @csrf
                                <input type="hidden" name="group" value="{{ $bsGroup['id'] }}">
                                <input type="hidden" name="download_password" value="" id="group-dl-pw">
                                <button type="submit" class="btn btn-success"
                                        title="Every backup of this group in one ZIP, whatever the other filters show{{ $bsGroup['failed'] ? ' (' . $bsGroup['failed'] . ' failed, not included)' : '' }}">↓ Download group ({{ $bsGroup['count'] }} · {{ $service->formatBytes($bsGroup['size']) }})</button>
                            </form>
                        @endif
                    @endif
                    <div class="filter-group">
                        <span class="filter-label">Mark</span>
                        <button type="button" class="filter-pill {{ $curPinned === 'all' ? 'active' : '' }}"      data-field="f-pinned" data-value="all">All</button>
                        <button type="button" class="filter-pill {{ $curPinned === 'pinned' ? 'active' : '' }}"   data-field="f-pinned" data-value="pinned">🔒 Protected</button>
                        <button type="button" class="filter-pill {{ $curPinned === 'unpinned' ? 'active' : '' }}" data-field="f-pinned" data-value="unpinned">Not protected</button>
                    </div>
                    </div>
                </div>
            </div>

            <div class="bs-select-bar" id="bs-select-bar">
                <label class="bs-select-all-label">
                    <input type="checkbox" id="bs-select-all"> Select all
                </label>
                <span class="muted"><strong id="bs-select-count">0</strong> selected</span>
                <span style="margin-left:auto; display:flex; gap:8px;">
                    <button type="button" class="btn btn-sm btn-success" id="bs-select-download" disabled>↓ Download Selected</button>
                    @if($bsCanDelete)
                        <button type="button" class="btn btn-sm btn-danger" id="bs-select-delete" disabled>🗑 Delete Selected</button>
                    @endif
                    <button type="button" class="btn btn-sm" id="bs-select-cancel">Cancel</button>
                </span>
            </div>
            <form method="POST" action="{{ route('backup-station.download-multiple') }}" id="bulk-dl-form" style="display:none">
                @csrf
                <input type="hidden" name="download_password" value="" id="bulk-dl-pw">
                <div id="bulk-dl-ids"></div>
            </form>
            @if($bsCanDelete)
                <form method="POST" action="{{ route('backup-station.delete-multiple') }}" id="bulk-del-form" style="display:none">
                    @csrf
                    <div id="bulk-del-ids"></div>
                </form>
            @endif

            <table class="bk-table">
                <thead>
                <tr>
                    <th class="bs-sel-col"></th>
                    <th style="width:36px"></th>
                    <th>Filename</th>
                    <th>Database</th>
                    <th>Size</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th style="text-align:right">Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse($paginator as $b)
                    @php
                        $id = $b['id'];
                        $bsDownloadable = ($b['status'] ?? null) === 'success'
                            && ($b['type'] ?? null) !== 'restore'
                            && ($b['_exists'] ?? true);
                        $bsIsNew = isset($newBackupIds[$id]);
                    @endphp
                    <tr @class(['bs-row-new' => $bsIsNew])>
                        <td class="bs-sel-col">
                            @if($bsDownloadable || $bsCanDelete)
                                <input type="checkbox" class="bs-row-cb" value="{{ $id }}" data-downloadable="{{ $bsDownloadable ? '1' : '0' }}" data-pinned="{{ empty($b['pinned']) ? '0' : '1' }}"
                                       title="{{ $bsDownloadable ? 'Select' : 'Select (delete only — not downloadable)' }}">
                            @endif
                        </td>
                        <td>
                            <form method="POST" action="{{ route('backup-station.pin') }}" style="display:inline">
                                @csrf
                                <input type="hidden" name="id" value="{{ $id }}">
                                <button type="submit" class="pin {{ empty($b['pinned']) ? 'off' : '' }}" title="{{ empty($b['pinned']) ? 'Keep forever — never auto-deleted' : 'Protected — never auto-deleted (click to remove protection)' }}" style="background:none;border:none;font-size:16px;cursor:pointer;padding:2px 4px;">🔒</button>
                            </form>
                        </td>
                        <td>
                            @php $isRestore = ($b['type'] ?? null) === 'restore'; @endphp
                            <div class="filename">
                                @if($bsIsNew)<span class="badge badge-new" style="margin-right:6px" title="Created by a backup run that just finished">New</span>@endif
                                @if($isRestore)<span class="badge badge-info" style="margin-right:6px">↺ Restore</span>@endif
                                {{ $b['filename'] ?? '—' }}
                            </div>
                            @if(!empty($b['note']))<div class="muted bk-note js-note" data-id="{{ $id }}" data-note="{{ $b['note'] }}" title="Click to edit note">{{ $b['note'] }}</div>@endif
                            @if(!empty($b['pinned']))<span class="badge badge-warning" style="margin-top:4px" title="Never deleted by the retention policy — only a manual delete removes it">🔒 Protected</span>@endif
                            @if(($bsRowGroup = $groups[$b['group_id'] ?? ''] ?? null) && $group !== $bsRowGroup['id'])
                                <a class="badge badge-info" style="margin-top:4px;text-decoration:none" href="{{ route('backup-station.index', ['group' => $bsRowGroup['id']]) }}" title="Show the backups created together with this one">📦 Group of {{ $bsRowGroup['count'] + $bsRowGroup['failed'] }}</a>
                            @endif
                            @if(!empty($b['monthly_keep']))<span class="badge badge-info" style="margin-top:4px">Monthly</span>@endif
                            @if(!$isRestore && !empty($b['encrypted']))
                                <span class="badge badge-warning" style="margin-top:4px" title="AES-256 password protected">🔒 Encrypted</span>
                            @elseif(!$isRestore && !empty($b['filename']) && str_ends_with(strtolower($b['filename']), '.zip'))
                                <span class="badge badge-info" style="margin-top:4px" title="ZIP archive (no password)">🗜 ZIP</span>
                            @endif
                            @if($isRestore && !empty($b['restored_by']['user_name']))
                                <div class="muted" style="font-size:11px;margin-top:3px">by {{ $b['restored_by']['user_name'] }}</div>
                            @endif
                        </td>
                        <td>
                            <div>{{ $b['database'] ?? '—' }}</div>
                            <div class="muted">{{ $b['driver'] ?? '' }} · {{ $b['connection'] ?? '' }}</div>
                        </td>
                        <td>
                            <div>{{ $service->formatBytes((int)($b['size'] ?? 0)) }}</div>
                            @if(!empty($b['duration_ms']))
                                <div class="muted" title="Time to create this backup">⏱ {{ $service->formatDuration($b['duration_ms']) }}</div>
                            @endif
                        </td>
                        <td>
                            @if(($b['status'] ?? null) === 'success')
                                @if(!($b['_exists'] ?? true))
                                    <span class="badge badge-warning" title="File not found on storage disk">⚠ Missing file</span>
                                @else
                                    <span class="badge badge-success">Success</span>
                                @endif
                            @else
                                <span class="badge badge-danger">Failed</span>
                            @endif
                        </td>
                        <td>
                            <div>{{ \Carbon\Carbon::parse($b['created_at'])->format('Y-m-d H:i') }}</div>
                            <div class="muted">{{ \Carbon\Carbon::parse($b['created_at'])->locale('en')->diffForHumans() }}</div>
                            @if(!empty($b['last_restored_at']))
                                @php
                                    $lastStatus = $b['last_restore_status'] ?? 'success';
                                    $color = $lastStatus === 'failed' ? 'var(--danger-text)' : 'var(--info-text)';
                                    $lastUser = collect((array)($b['restores'] ?? []))->last()['user_name'] ?? null;
                                @endphp
                                <div class="muted" style="margin-top:4px;color:{{ $color }}" title="Last restore">
                                    ↺ Restored {{ \Carbon\Carbon::parse($b['last_restored_at'])->locale('en')->diffForHumans() }}
                                    @if(!empty($b['last_restore_ms']))
                                        <span style="opacity:0.8">({{ $service->formatDuration($b['last_restore_ms']) }})</span>
                                    @endif
                                    @if($lastUser)
                                        <span style="opacity:0.8">— by {{ $lastUser }}</span>
                                    @endif
                                </div>
                            @endif
                            @if(!empty($b['imported']) && !empty($b['import']['user_name']))
                                <div class="muted" style="margin-top:2px;font-size:11px;opacity:0.85">
                                    ⬆ Imported by {{ $b['import']['user_name'] }}
                                </div>
                            @endif
                        </td>
                        <td>
                            <div class="row-actions">
                                @php $exists = $b['_exists'] ?? true; @endphp
                                @if($isRestore)
                                    @if(!empty($b['error']))
                                        <button type="button" class="btn btn-sm btn-danger js-view-error" data-error="{{ $b['error'] }}">View error</button>
                                    @endif
                                @elseif(($b['status'] ?? null) === 'success' && $exists)
                                    @if(config('backup-station.download_password'))
                                        <form method="POST" action="{{ route('backup-station.download', $id) }}" style="display:inline" id="dl-form-{{ $id }}">
                                            @csrf
                                            <input type="hidden" name="download_password" value="" id="dl-pw-{{ $id }}">
                                            <button type="button" class="btn btn-sm btn-success js-download"
                                                    data-id="{{ $id }}">↓ Download</button>
                                        </form>
                                    @else
                                        <a class="btn btn-sm btn-success" href="{{ route('backup-station.download', $id) }}">↓ Download</a>
                                    @endif
                                    @if(config('backup-station.allow_restore', false))
                                        <form method="POST" action="{{ route('backup-station.restore') }}" style="display:inline" id="restore-form-{{ $id }}" data-loading="Restoring backup…">
                                            @csrf
                                            <input type="hidden" name="id" value="{{ $id }}">
                                            <input type="hidden" name="restore_password" value="" id="restore-pw-{{ $id }}">
                                            <button type="button" class="btn btn-sm js-restore"
                                                    data-id="{{ $id }}"
                                                    data-filename="{{ $b['filename'] ?? '' }}"
                                                    data-database="{{ $b['database'] ?? '' }}"
                                                    data-needs-pw="{{ config('backup-station.restore_password') ? '1' : '0' }}">↺ Restore</button>
                                        </form>
                                    @endif
                                    <button type="button" class="btn btn-sm js-rename"
                                            data-id="{{ $id }}"
                                            data-filename="{{ $b['filename'] ?? '' }}">Rename</button>
                                @elseif(($b['status'] ?? null) === 'success' && !$exists)
                                    <span class="muted" style="font-size:12px">File missing</span>
                                @elseif(!empty($b['error']))
                                    <button type="button" class="btn btn-sm btn-danger js-view-error"
                                            data-error="{{ $b['error'] }}">View error</button>
                                @endif

                                <button type="button" class="btn btn-sm js-note"
                                        data-id="{{ $id }}"
                                        data-note="{{ $b['note'] ?? '' }}"
                                        title="{{ empty($b['note']) ? 'Add a note' : 'Edit note' }}">✎ Note</button>

                                @if(config('backup-station.allow_delete', true))
                                    <form method="POST" action="{{ route('backup-station.delete') }}" style="display:inline" id="del-form-{{ $id }}">
                                        @csrf
                                        <input type="hidden" name="id" value="{{ $id }}">
                                        <button type="button" class="btn btn-sm btn-danger js-delete"
                                                data-id="{{ $id }}"
                                                data-filename="{{ $b['filename'] ?? '—' }}"
                                                data-pinned="{{ empty($b['pinned']) ? '0' : '1' }}"
                                                data-disk="{{ $service->diskName() }}">Delete</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" style="padding:30px; text-align:center; color:var(--text-muted)">No backups yet. Click <strong>Run Backup Now</strong> to create one.</td></tr>
                @endforelse
                </tbody>
            </table>

            @if($paginator->hasPages())
                <div class="pagination-bar">
                    <div>
                        Showing {{ $paginator->firstItem() }}-{{ $paginator->lastItem() }} of {{ number_format($paginator->total()) }}
                    </div>
                    <div class="page-links">
                        @if($paginator->onFirstPage())
                            <span class="disabled">{!! '&#8592;' !!}</span>
                        @else
                            <a href="{{ $paginator->previousPageUrl() }}">{!! '&#8592;' !!}</a>
                        @endif

                        @foreach($paginator->getUrlRange(max(1, $paginator->currentPage()-2), min($paginator->lastPage(), $paginator->currentPage()+2)) as $p => $url)
                            @if($p == $paginator->currentPage())
                                <span class="current">{{ $p }}</span>
                            @else
                                <a href="{{ $url }}">{{ $p }}</a>
                            @endif
                        @endforeach

                        @if($paginator->hasMorePages())
                            <a href="{{ $paginator->nextPageUrl() }}">{!! '&#8594;' !!}</a>
                        @else
                            <span class="disabled">{!! '&#8594;' !!}</span>
                        @endif
                    </div>
                </div>
            @else
                <div class="pagination-bar">
                    <span>{{ number_format($paginator->total()) }} entries</span>
                </div>
            @endif
        </div>
    </div>
</div>

<div class="bs-loading" id="bs-loading">
    <div class="box">
        <div class="bs-spinner"></div>
        <div class="title" id="bs-loading-title">Working…</div>
        <div class="sub" id="bs-loading-sub">Please wait, this can take a while for large databases.</div>
    </div>
</div>

<div class="modal-backdrop" id="run-modal">
    <form method="POST" action="{{ route('backup-station.run') }}" class="modal" style="max-width:720px;max-height:88vh;display:flex;flex-direction:column;" data-loading="Creating backup…" id="run-form" onsubmit="return serializeRunSelection();">
        @csrf
        <input type="hidden" name="tables_structure_json" id="run-structure-json" value="">
        <input type="hidden" name="tables_data_json" id="run-data-json" value="">
        <h3>Run Backup</h3>

        @php
            $bsRunTargets = $connectionLabels ?? [];
        @endphp
        @if(count($bsRunTargets) > 1)
            <div style="margin:10px 0 12px">
                <label class="muted" style="font-size:12px">Backup target</label>
                <select name="connections[]" id="run-connection" multiple data-exclusive="{{ json_encode(['', \MahmoudMhamed\BackupStation\Http\Controllers\BackupStationController::TARGET_SCHEDULED]) }}" style="width:100%;margin-top:4px;padding:8px 10px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);color:var(--text);font-size:13px">
                    <option value="" selected>All databases ({{ count($bsRunTargets) }})</option>
                    <option value="{{ \MahmoudMhamed\BackupStation\Http\Controllers\BackupStationController::TARGET_SCHEDULED }}">Will auto-backup ({{ count($scheduledTargets ?? []) }})</option>
                    @foreach($bsRunTargets as $bsName => $bsLabel)
                        <option value="{{ $bsName }}">{{ $bsLabel === $bsName ? $bsName : $bsLabel . ' — ' . $bsName }}</option>
                    @endforeach
                </select>
                <div class="muted" style="font-size:11px;margin-top:4px" id="run-target-hint">Full dump of every database listed above.</div>
                <div class="muted" style="font-size:11px;margin-top:4px;display:none" id="run-selected-hint">
                    Full dump of each selected database:
                    <div id="run-selected-list" style="max-height:96px;overflow:auto;margin-top:4px;padding:6px 8px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg)"></div>
                </div>
                <div class="muted" style="font-size:11px;margin-top:4px;display:none" id="run-scheduled-hint">
                    Full dump of only the databases the next automatic (scheduled) run will back up:
                    <div style="max-height:96px;overflow:auto;margin-top:4px;padding:6px 8px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg)">
                        @forelse($scheduledTargets ?? [] as $bsName)
                            @php $bsLabel = $bsRunTargets[$bsName] ?? $bsName; @endphp
                            <div>{{ $bsLabel === $bsName ? $bsName : $bsLabel . ' — ' . $bsName }}</div>
                        @empty
                            <div>No database is in scope for automatic backups.</div>
                        @endforelse
                    </div>
                </div>
            </div>
        @endif

        <div id="run-tables-section" style="flex:1;min-height:0;display:flex;flex-direction:column">
            <p class="muted" style="margin:6px 0 14px">For each table, choose whether to dump its <em>structure</em> (CREATE TABLE) and/or its <em>data</em> (rows).</p>

            <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px">
                <input type="text" id="run-table-search" placeholder="Filter tables…" style="flex:1;padding:6px 10px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);color:var(--text);font-size:12px;">
            </div>

            <div id="run-tables-wrapper" style="flex:1;overflow-y:auto;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);min-height:200px;max-height:380px">
                <div id="run-tables-list">
                    <div class="muted" style="text-align:center;padding:30px">Loading tables…</div>
                </div>
            </div>
            <div class="muted" style="font-size:11px;margin-top:6px">
                <span id="run-struct-count">0</span> structure · <span id="run-data-count">0</span> data
            </div>
        </div>

        {{-- Hidden by JS once the chosen database is known not to have the table. --}}
        <div id="run-activity-log-option" style="margin-top:12px">
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:13px;cursor:pointer">
                <input type="checkbox" name="without_activity_log" id="run-without-activity-log" value="1" style="width:15px;height:15px;margin:0;cursor:pointer">
                Without activity log data
            </label>
            <div class="muted" style="font-size:11px;margin-top:4px">
                Keeps the <code>{{ $service->activityLogTable() }}</code> table but not its rows<span id="run-activity-log-multi">, in every chosen database that has it</span>.
            </div>
        </div>

        @php
            $bsFormats = $service->archiveFormatOptions();
            $bsDefaultFormat = $service->archiveFormat();
        @endphp
        <div style="margin-top:12px;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);gap:10px">
            <div>
                <label class="muted" style="font-size:12px" for="run-archive">Format</label>
                <select name="archive" id="run-archive" @disabled(count($bsFormats) < 2) style="width:100%;padding:8px 10px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);color:var(--text);font-size:13px">
                    @foreach($bsFormats as $bsFormat => $bsFormatLabel)
                        <option value="{{ $bsFormat }}" @selected($bsFormat === $bsDefaultFormat)>{{ $bsFormatLabel }}{{ $bsFormat === $bsDefaultFormat ? ' · default' : '' }}</option>
                    @endforeach
                </select>
                @if(count($bsFormats) < 2)
                    <div class="muted" style="font-size:11px;margin-top:4px">Encryption is on, so backups are always a password-protected ZIP.</div>
                @endif
            </div>
            <div>
                <label class="muted" style="font-size:12px">Note (optional)</label>
                <input type="text" name="note" placeholder="e.g. Pre-deploy" style="width:100%;padding:8px 10px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--bg);color:var(--text);font-size:13px">
            </div>
        </div>

        <div class="modal-actions">
            <button type="button" class="btn" onclick="closeRunDialog()">Cancel</button>
            <button type="submit" class="btn btn-primary">+ Run Backup</button>
        </div>
    </form>
</div>

<style>
    .bs-sel-col { display:none; width:34px; text-align:center; padding-right:0 !important; }
    body.bs-select-mode .bs-sel-col { display:table-cell; }
    .bs-sel-col input { width:15px; height:15px; cursor:pointer; vertical-align:middle; }
    .bs-select-bar { display:none; align-items:center; gap:14px; padding:10px 14px; border-bottom:1px solid var(--border); background:var(--bg); font-size:13px; }
    body.bs-select-mode .bs-select-bar { display:flex; }
    body.bs-select-mode #bs-select-toggle { display:none; }
    .bs-select-all-label { display:inline-flex; align-items:center; gap:6px; cursor:pointer; user-select:none; }
    .bs-select-all-label input { width:15px; height:15px; cursor:pointer; }
    body.bs-select-mode tr.bs-row-selected td { background:var(--primary-glow); }

    .run-tbl-table { width:100%; border-collapse:collapse; font-size:12.5px; }
    .run-tbl-table th { position:sticky; top:0; background:var(--bg-card); padding:8px 12px; text-align:left; border-bottom:1px solid var(--border); font-size:11px; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted); font-weight:600; z-index:1; }
    .run-tbl-table th input { vertical-align:middle; }
    .run-tbl-table td { padding:7px 12px; border-bottom:1px solid var(--border-light); }
    .run-tbl-table tr:hover td { background:var(--hover); }
    .run-tbl-table .col-cb { width:30px; text-align:center; }
    .run-tbl-table .col-name { font-family:var(--font-mono); }
    .run-tbl-table .rows-tag { font-size:11px; color:var(--text-light); margin-left:6px; }
    .run-tbl-table th.run-sort { cursor:pointer; user-select:none; }
    .run-tbl-table th.run-sort:hover { color:var(--primary); }

    /* Searchable database dropdown (filter bar + run dialog) */
    .bs-combo { position:relative; display:inline-block; min-width:190px; }
    .bs-combo:has(#f-group) { width:340px; max-width:100%; }
    #run-modal .bs-combo { display:block; width:100%; margin-top:4px; }
    .bs-combo-btn { width:100%; text-align:left; padding:7px 28px 7px 10px; border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:13px; cursor:pointer; position:relative; font-family:inherit; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .bs-combo-btn:focus { border-color:var(--primary); box-shadow:0 0 0 3px var(--primary-glow); outline:none; }
    .bs-combo-btn::after { content:'▾'; position:absolute; right:9px; top:50%; transform:translateY(-50%); color:var(--text-muted); font-size:11px; }
    .bs-combo-panel { display:none; position:absolute; top:calc(100% + 4px); left:0; right:0; background:var(--bg-card); border:1px solid var(--border); border-radius:var(--radius-sm); box-shadow:var(--shadow-lg); z-index:60; padding:6px; }
    .bs-combo-panel.open { display:block; }
    .bs-combo-search { width:100%; padding:7px 10px; border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:12.5px; outline:none; margin-bottom:6px; font-family:inherit; }
    .bs-combo-search:focus { border-color:var(--primary); box-shadow:0 0 0 3px var(--primary-glow); }
    .bs-combo-list { max-height:240px; overflow-y:auto; }
    .bs-combo-opt { padding:7px 10px; border-radius:var(--radius-sm); cursor:pointer; font-size:12.5px; }
    .bs-combo-opt:hover { background:var(--hover); }
    .bs-combo-opt.active { background:var(--primary); color:#fff; }
    .bs-within { position:relative; display:inline-flex; }
    .bs-within-menu { display:none; position:absolute; top:calc(100% + 6px); right:0; min-width:160px; background:var(--bg-card); border:1px solid var(--border); border-radius:var(--radius-sm); box-shadow:var(--shadow-lg); z-index:60; padding:6px; flex-direction:column; }
    .bs-within-menu.open { display:flex; }
    .bs-within-opt { text-align:left; padding:7px 10px; border:0; background:transparent; color:var(--text); border-radius:var(--radius-sm); cursor:pointer; font-size:12.5px; font-family:inherit; white-space:nowrap; }
    .bs-within-opt:hover { background:var(--hover); }
    .bs-within-opt.active { background:var(--primary); color:#fff; }
    .bs-within-clear { color:var(--text-muted); border-top:1px solid var(--border-light); border-radius:0; margin-top:4px; padding-top:8px; }
    .bs-combo-opt.bs-check { display:flex; align-items:center; gap:8px; }
    .bs-combo-opt.bs-check input { width:14px; height:14px; margin:0; flex-shrink:0; pointer-events:none; }
    .bs-combo-empty { padding:10px; color:var(--text-muted); font-size:12px; text-align:center; }
</style>

<div class="modal-backdrop" id="confirm-modal">
    <div class="modal" style="max-width:440px">
        <h3 id="confirm-title">Are you sure?</h3>
        <div id="confirm-message" class="muted" style="margin:8px 0 4px; line-height:1.6;"></div>
        <div class="modal-actions">
            <button type="button" class="btn" id="confirm-cancel">Cancel</button>
            <button type="button" class="btn btn-danger" id="confirm-ok">Confirm</button>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="error-modal">
    <div class="modal" style="max-width:640px">
        <h3 style="color:var(--danger-text)">Backup error</h3>
        <pre id="error-text" style="background:var(--bg);padding:12px;border-radius:var(--radius-sm);font-family:var(--font-mono);font-size:12px;color:var(--danger-text);white-space:pre-wrap;word-break:break-word;max-height:380px;overflow:auto;border:1px solid var(--danger-border);margin-top:6px;"></pre>
        <div class="modal-actions">
            <button type="button" class="btn" onclick="document.getElementById('error-modal').classList.remove('open')">Close</button>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="import-modal">
    <form method="POST" action="{{ route('backup-station.import') }}" enctype="multipart/form-data" class="modal" data-loading="Uploading backup…">
        @csrf
        <h3>Import Backup</h3>
        <p class="muted" style="margin-bottom:14px">Upload an existing backup file (<code>.sql</code>, <code>.sql.gz</code>, <code>.gz</code>, or <code>.zip</code>).</p>
        <label for="import-file">Backup file</label>
        <input type="file" name="file" id="import-file" accept=".sql,.gz,.zip,.sql.gz" required>
        <div style="margin-top:12px">
            <label for="import-note">Note (optional)</label>
            <input type="text" name="note" id="import-note" placeholder="e.g. Pre-migration snapshot">
        </div>
        @if(config('backup-station.import_password'))
            <div style="margin-top:12px">
                <label for="import-pw">Confirmation password</label>
                <input type="password" name="import_password" id="import-pw" autocomplete="new-password" required>
            </div>
        @endif
        <div class="modal-actions">
            <button type="button" class="btn" onclick="closeImport()">Cancel</button>
            <button type="submit" class="btn btn-primary">Upload</button>
        </div>
    </form>
</div>

<div class="modal-backdrop" id="rename-modal">
    <form method="POST" action="{{ route('backup-station.rename') }}" class="modal" onsubmit="return doRename(event);">
        @csrf
        <h3>Rename Backup</h3>
        <input type="hidden" name="id" id="rename-id">
        <label for="rename-name">New filename (extension is preserved)</label>
        <input type="text" name="name" id="rename-name" required autofocus>
        <div class="modal-actions">
            <button type="button" class="btn" onclick="closeRename()">Cancel</button>
            <button type="submit" class="btn btn-primary">Rename</button>
        </div>
    </form>
</div>

<div class="modal-backdrop" id="note-modal">
    <form method="POST" action="{{ route('backup-station.note') }}" class="modal">
        @csrf
        <h3>Edit Note</h3>
        <input type="hidden" name="id" id="note-id">
        <label for="note-text">Note (leave empty to remove)</label>
        <textarea name="note" id="note-text" maxlength="500" rows="3" placeholder="e.g. Pre-deploy snapshot"></textarea>
        <div class="modal-actions">
            <button type="button" class="btn" onclick="closeNote()">Cancel</button>
            <button type="submit" class="btn btn-primary">Save</button>
        </div>
    </form>
</div>

<script>
    function showError(text) {
        document.getElementById('error-text').textContent = text || '(no details)';
        document.getElementById('error-modal').classList.add('open');
    }
    document.getElementById('error-modal').addEventListener('click', (e) => {
        if (e.target.id === 'error-modal') e.currentTarget.classList.remove('open');
    });

    function confirmDialog({ title, message, confirm = 'Confirm', danger = false, onConfirm }) {
        const modal = document.getElementById('confirm-modal');
        document.getElementById('confirm-title').textContent = title || 'Are you sure?';
        document.getElementById('confirm-message').innerHTML = message || '';
        const ok = document.getElementById('confirm-ok');
        ok.textContent = confirm;
        ok.className = 'btn ' + (danger ? 'btn-danger' : 'btn-primary');
        modal.classList.add('open');

        const cleanup = () => { modal.classList.remove('open'); ok.onclick = null; };
        ok.onclick = () => { cleanup(); if (onConfirm) onConfirm(); };
        document.getElementById('confirm-cancel').onclick = cleanup;
        modal.onclick = (e) => { if (e.target === modal) cleanup(); };
    }

    const importModal = document.getElementById('import-modal');
    function openImport() { importModal && importModal.classList.add('open'); }
    function closeImport() { importModal && importModal.classList.remove('open'); }
    if (importModal) importModal.addEventListener('click', (e) => {
        if (e.target.id === 'import-modal') closeImport();
    });

    function openRename(id, current) {
        document.getElementById('rename-id').value = id;
        const base = (current || '').replace(/\.sql\.gz$/i, '').replace(/\.sql$/i, '');
        document.getElementById('rename-name').value = base;
        document.getElementById('rename-modal').classList.add('open');
        setTimeout(() => document.getElementById('rename-name').focus(), 50);
    }
    function closeRename() { document.getElementById('rename-modal').classList.remove('open'); }
    function doRename(e) {
        if (!document.getElementById('rename-name').value.trim()) { e.preventDefault(); return false; }
        return true;
    }
    document.getElementById('rename-modal').addEventListener('click', (e) => {
        if (e.target.id === 'rename-modal') closeRename();
    });

    function openNote(id, current) {
        document.getElementById('note-id').value = id;
        document.getElementById('note-text').value = current || '';
        document.getElementById('note-modal').classList.add('open');
        setTimeout(() => document.getElementById('note-text').focus(), 50);
    }
    function closeNote() { document.getElementById('note-modal').classList.remove('open'); }
    document.getElementById('note-modal').addEventListener('click', (e) => {
        if (e.target.id === 'note-modal') closeNote();
    });
    document.querySelectorAll('.js-note').forEach(el => {
        el.addEventListener('click', () => openNote(el.dataset.id, el.dataset.note));
    });

    // Bind row action buttons via data-* attributes (avoids inline onclick escaping issues).
    document.querySelectorAll('.js-rename').forEach(btn => {
        btn.addEventListener('click', () => openRename(btn.dataset.id, btn.dataset.filename));
    });

    document.querySelectorAll('.js-view-error').forEach(btn => {
        btn.addEventListener('click', () => showError(btn.dataset.error));
    });

    /* ---------- Run Backup dialog with table picker ---------- */
    const runModal = document.getElementById('run-modal');
    let runTablesLoaded = false;
    let runTablesRequest = 0;                            // ignores replies for an earlier choice
    const runActivityLogTable = @json($service->activityLogTable());
    const runWithoutLog = document.getElementById('run-without-activity-log');

    // Target selector — only rendered when more than one connection exists.
    // Value '' means "all databases". The table picker shows only when exactly
    // one database is chosen; several are always dumped in full, with no table
    // selection submitted.
    const runConnSelect = document.getElementById('run-connection');
    const runTablesSection = document.getElementById('run-tables-section');

    const runScheduledTarget = '{{ \MahmoudMhamed\BackupStation\Http\Controllers\BackupStationController::TARGET_SCHEDULED }}';

    function runTargets() {
        return runConnSelect ? Array.from(runConnSelect.selectedOptions).map(o => o.value) : [];
    }

    function runTargetIsScheduled() {
        return runTargets().includes(runScheduledTarget);
    }

    function runTargetIsMulti() {
        if (!runConnSelect) return false;
        const t = runTargets();
        return t.length !== 1 || t[0] === '' || t[0] === runScheduledTarget;
    }

    function syncRunTargetUi() {
        if (!runConnSelect) {
            syncActivityLogOption();
            if (!runTablesLoaded) loadRunTables();
            return;
        }
        const multi = runTargetIsMulti();
        const targets = runTargets();
        runTablesSection.style.display = multi ? 'none' : 'flex';
        const hint = document.getElementById('run-target-hint');
        if (hint) hint.style.display = targets.includes('') ? '' : 'none';
        const selectedHint = document.getElementById('run-selected-hint');
        if (selectedHint) {
            selectedHint.style.display = targets.length > 1 ? '' : 'none';
            document.getElementById('run-selected-list').innerHTML = Array.from(runConnSelect.selectedOptions)
                .map(o => '<div>' + escapeHtml(o.text) + '</div>').join('');
        }
        const scheduledHint = document.getElementById('run-scheduled-hint');
        if (scheduledHint) scheduledHint.style.display = runTargetIsScheduled() ? '' : 'none';
        syncActivityLogOption();
        if (!multi && !runTablesLoaded) loadRunTables(targets[0]);
    }

    if (runConnSelect) {
        runConnSelect.addEventListener('change', () => {
            runTablesLoaded = false;
            runTablesData = [];
            runTablesRequest++; // a reply for the previous choice is now stale
            document.getElementById('run-tables-list').innerHTML = '';
            syncRunTargetUi();
        });
    }

    /* ---------- Searchable database dropdowns ----------
       Wraps a native <select> in a button + search panel. The select stays
       in the DOM (hidden) so form submission and change listeners keep
       working untouched. Only used for the connection selects, which are
       rendered exclusively when more than one database is configured.
       On a <select multiple> every option gets a checkbox and the panel stays
       open; options listed in data-exclusive ("All databases"…) can't be
       combined with others, and the first one comes back when nothing is left. */
    function enhanceSearchableSelect(sel) {
        if (!sel || sel.dataset.bsEnhanced) return;
        sel.dataset.bsEnhanced = '1';

        const wrap = document.createElement('div');
        wrap.className = 'bs-combo';
        sel.parentNode.insertBefore(wrap, sel);
        wrap.appendChild(sel);
        sel.style.display = 'none';

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'bs-combo-btn';
        if (sel.title) btn.title = sel.title;
        wrap.appendChild(btn);

        const panel = document.createElement('div');
        panel.className = 'bs-combo-panel';
        panel.innerHTML = '<input type="text" class="bs-combo-search" placeholder="Search…">'
            + '<div class="bs-combo-list"></div>';
        wrap.appendChild(panel);

        const search = panel.querySelector('.bs-combo-search');
        const listEl = panel.querySelector('.bs-combo-list');

        const exclusive = sel.multiple ? JSON.parse(sel.dataset.exclusive || '[]') : [];

        const syncBtn = () => {
            const chosen = Array.from(sel.selectedOptions);
            btn.textContent = chosen.length > 1 ? chosen.length + ' databases selected' : (chosen[0]?.text || '');
        };
        syncBtn();

        function renderList(q) {
            const needle = (q || '').trim().toLowerCase();
            let html = '';
            Array.from(sel.options).forEach(o => {
                if (needle && !(o.text + ' ' + o.value).toLowerCase().includes(needle)) return;
                if (sel.multiple) {
                    html += '<div class="bs-combo-opt bs-check" data-value="' + escapeHtml(o.value) + '">'
                        + '<input type="checkbox" tabindex="-1"' + (o.selected ? ' checked' : '') + '>'
                        + '<span>' + escapeHtml(o.text) + '</span></div>';
                    return;
                }
                html += '<div class="bs-combo-opt' + (o.value === sel.value ? ' active' : '') + '" data-value="'
                    + escapeHtml(o.value) + '">' + escapeHtml(o.text) + '</div>';
            });
            listEl.innerHTML = html || '<div class="bs-combo-empty">No matches</div>';
        }

        function openPanel() {
            panel.classList.add('open');
            search.value = '';
            renderList('');
            setTimeout(() => search.focus(), 0);
        }
        // Multi-select: "change" waits until the panel closes, because it
        // resizes the dialog and the list would move under the pointer.
        let changed = false;
        function closePanel() {
            panel.classList.remove('open');
            if (changed) {
                changed = false;
                sel.dispatchEvent(new Event('change'));
            }
        }

        btn.addEventListener('click', () => {
            panel.classList.contains('open') ? closePanel() : openPanel();
        });
        search.addEventListener('input', () => renderList(search.value));
        search.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const first = listEl.querySelector('.bs-combo-opt');
                if (first) pick(first.dataset.value);
                if (sel.multiple) search.select();
            } else if (e.key === 'Escape') {
                closePanel();
                btn.focus();
            }
        });
        listEl.addEventListener('click', (e) => {
            const opt = e.target.closest('.bs-combo-opt');
            if (opt) pick(opt.dataset.value);
        });

        function toggle(value) {
            const options = Array.from(sel.options);
            const option = options.find(o => o.value === value);
            if (!option) return;

            if (exclusive.includes(value)) {
                options.forEach(o => { o.selected = o === option; });
            } else {
                option.selected = !option.selected;
                options.forEach(o => { if (exclusive.includes(o.value)) o.selected = false; });
                if (!sel.selectedOptions.length) {
                    options.forEach(o => { o.selected = o.value === exclusive[0]; });
                }
            }
            changed = true;
            syncBtn();

            const scroll = listEl.scrollTop;
            renderList(search.value);
            listEl.scrollTop = scroll;
        }

        function pick(value) {
            if (sel.multiple) {
                toggle(value);
                return;
            }
            if (sel.value !== value) {
                sel.value = value;
                sel.dispatchEvent(new Event('change'));
            }
            syncBtn();
            closePanel();
        }

        // composedPath, not contains(): a ticked row is re-rendered, so by now
        // it is no longer inside the wrapper.
        document.addEventListener('click', (e) => {
            if (!e.composedPath().includes(wrap)) closePanel();
        });
    }

    // Deep-link from the Config page: /backup-station?run=<connection>
    // preselects that database and opens the Run Backup dialog. The value
    // is set BEFORE the combo enhancement so its button label is correct.
    const bsRunParam = new URLSearchParams(window.location.search).get('run');
    if (bsRunParam !== null && runConnSelect
        && Array.from(runConnSelect.options).some(o => o.value === bsRunParam)) {
        runConnSelect.value = bsRunParam;
    }

    enhanceSearchableSelect(document.querySelector('#filter-form select[name="connection"]'));
    // Every filter dropdown (database, group, page size) applies at once.
    // The group select sits outside the form, tied to it with form=.
    document.querySelectorAll('#filter-form select, select[form="filter-form"]').forEach(sel => {
        sel.addEventListener('change', () => document.getElementById('filter-form').submit());
    });
    enhanceSearchableSelect(document.getElementById('f-group'));
    enhanceSearchableSelect(runConnSelect);

    if (bsRunParam !== null) {
        openRunDialog();
    }

    function openRunDialog() {
        runModal.classList.add('open');
        syncRunTargetUi();
    }
    function closeRunDialog() { runModal.classList.remove('open'); }
    runModal.addEventListener('click', (e) => {
        if (e.target.id === 'run-modal') closeRunDialog();
    });

    let runTablesData = [];                              // raw rows from API
    let runSort = { key: 'name', dir: 'asc' };           // active sort state

    function runActivityLogRow() {
        return Array.from(document.querySelectorAll('.run-table-row')).find(tr => tr.dataset.name === runActivityLogTable);
    }

    // With one database chosen, the option and that table's "data" checkbox in
    // the picker are the same choice, so each follows the other.
    function syncActivityLogOption() {
        const loaded = !runTargetIsMulti() && runTablesLoaded;
        const row = loaded ? runActivityLogRow() : null;
        const missing = loaded && !row;
        document.getElementById('run-activity-log-option').style.display = missing ? 'none' : '';
        document.getElementById('run-activity-log-multi').style.display = runTargetIsMulti() ? '' : 'none';
        runWithoutLog.disabled = missing;
        if (row) runWithoutLog.checked = !row.querySelector('.run-cb-data').checked;
    }

    runWithoutLog.addEventListener('change', () => {
        const row = runTargetIsMulti() ? null : runActivityLogRow();
        if (!row) return;
        const data = row.querySelector('.run-cb-data');
        data.checked = !runWithoutLog.checked;
        data.dispatchEvent(new Event('change'));
    });

    function loadRunTables(conn) {
        const request = ++runTablesRequest;
        const list = document.getElementById('run-tables-list');
        list.innerHTML = '<div class="muted" style="text-align:center;padding:30px">Loading tables…</div>';
        const url = '{{ route('backup-station.tables') }}' + (conn ? ('?connection=' + encodeURIComponent(conn)) : '');
        fetch(url, { credentials: 'same-origin' })
            .then(r => r.json())
            .then(data => {
                if (request !== runTablesRequest) return;
                if (data.error) {
                    list.innerHTML = '<div style="color:var(--danger-text);padding:10px">' + escapeHtml(data.error) + '</div>';
                    return;
                }
                runTablesData = (data.tables || []).map(t => ({
                    name: String(t.name),
                    rows: Number(t.rows || 0),
                    size: Number(t.size || 0),
                }));
                if (runTablesData.length === 0) {
                    list.innerHTML = '<div class="muted" style="text-align:center;padding:20px">No tables found.</div>';
                    return;
                }
                runTablesLoaded = true;
                renderRunTables();
            })
            .catch(err => {
                if (request !== runTablesRequest) return;
                list.innerHTML = '<div style="color:var(--danger-text);padding:10px">Failed to load tables: ' + escapeHtml(err.message) + '</div>';
            });
    }

    /**
     * Re-render the table preserving each row's current checkbox state
     * (keyed by table name) so sorting / filtering doesn't reset choices.
     */
    function renderRunTables() {
        const prev = collectRunSelection();
        const rows = sortRunTables([...runTablesData], runSort.key, runSort.dir);

        const arrow = (k) => runSort.key === k ? (runSort.dir === 'asc' ? ' ▲' : ' ▼') : '';

        let html = '<table class="run-tbl-table">'
            + '<thead><tr>'
            + '<th class="col-cb"><input type="checkbox" id="run-toggle-all" checked title="Toggle all"></th>'
            + '<th class="run-sort" data-key="name">Table' + arrow('name') + '</th>'
            + '<th class="run-sort" data-key="rows" style="text-align:right">Rows' + arrow('rows') + '</th>'
            + '<th class="run-sort" data-key="size" style="text-align:right">Size' + arrow('size') + '</th>'
            + '<th class="col-cb">Structure <input type="checkbox" id="run-toggle-structure" checked title="Toggle all structure"></th>'
            + '<th class="col-cb">Data <input type="checkbox" id="run-toggle-data" checked title="Toggle all data"></th>'
            + '</tr></thead><tbody>';

        for (const t of rows) {
            const safe = escapeHtml(t.name);
            const sChecked = (prev[t.name]?.s ?? true) ? 'checked' : '';
            const dChecked = (prev[t.name]?.d ?? !(runWithoutLog.checked && t.name === runActivityLogTable)) ? 'checked' : '';
            const rChecked = (sChecked || dChecked) ? 'checked' : '';
            html += '<tr class="run-table-row" data-name="' + safe + '">'
                + '<td class="col-cb"><input type="checkbox" class="run-row-toggle" ' + rChecked + '></td>'
                + '<td class="col-name">' + safe + '</td>'
                + '<td style="text-align:right;color:var(--text-muted)">' + (t.rows ? t.rows.toLocaleString() : '—') + '</td>'
                + '<td style="text-align:right;color:var(--text-muted)">' + (t.size ? formatBytes(t.size) : '—') + '</td>'
                + '<td class="col-cb"><input type="checkbox" class="run-cb-structure" value="' + safe + '" ' + sChecked + '></td>'
                + '<td class="col-cb"><input type="checkbox" class="run-cb-data" value="' + safe + '" ' + dChecked + '></td>'
                + '</tr>';
        }
        html += '</tbody></table>';

        document.getElementById('run-tables-list').innerHTML = html;

        bindRunTableEvents();
        bindRunSortHeaders();
        applyRunFilter();
        updateRunCounts();
    }

    // Collapse the per-row checkboxes into two JSON fields before submit.
    // Avoids PHP's max_input_vars (default 1000) silently dropping tables
    // when the database has many tables (e.g. 500+ → 1000+ inputs).
    function serializeRunSelection() {
        // Several databases (or tables not loaded yet) ⇒ submit no table
        // selection so every database gets a plain full dump.
        if (runTargetIsMulti() || !runTablesLoaded) {
            document.getElementById('run-structure-json').value = '';
            document.getElementById('run-data-json').value = '';
            return true;
        }

        const structure = [];
        const data = [];
        document.querySelectorAll('.run-table-row').forEach(tr => {
            const name = tr.dataset.name;
            if (tr.querySelector('.run-cb-structure')?.checked) structure.push(name);
            if (tr.querySelector('.run-cb-data')?.checked) data.push(name);
        });
        document.getElementById('run-structure-json').value = JSON.stringify(structure);
        document.getElementById('run-data-json').value = JSON.stringify(data);
        return true;
    }

    function collectRunSelection() {
        const map = {};
        document.querySelectorAll('.run-table-row').forEach(tr => {
            const name = tr.dataset.name;
            map[name] = {
                s: tr.querySelector('.run-cb-structure')?.checked,
                d: tr.querySelector('.run-cb-data')?.checked,
            };
        });
        return map;
    }

    function sortRunTables(rows, key, dir) {
        const mul = dir === 'asc' ? 1 : -1;
        return rows.sort((a, b) => {
            const av = a[key], bv = b[key];
            if (typeof av === 'number' && typeof bv === 'number') return (av - bv) * mul;
            return String(av).localeCompare(String(bv)) * mul;
        });
    }

    function bindRunSortHeaders() {
        document.querySelectorAll('.run-sort').forEach(th => {
            th.style.cursor = 'pointer';
            th.style.userSelect = 'none';
            th.addEventListener('click', () => {
                const key = th.dataset.key;
                if (runSort.key === key) {
                    runSort.dir = runSort.dir === 'asc' ? 'desc' : 'asc';
                } else {
                    runSort.key = key;
                    runSort.dir = key === 'name' ? 'asc' : 'desc';
                }
                renderRunTables();
            });
        });
    }

    function applyRunFilter() {
        const q = (document.getElementById('run-table-search').value || '').toLowerCase();
        document.querySelectorAll('.run-table-row').forEach(row => {
            const name = (row.dataset.name || '').toLowerCase();
            row.style.display = name.includes(q) ? '' : 'none';
        });
    }

    /** JS-side bytes formatter (mirrors PHP formatBytes). */
    function formatBytes(b) {
        if (!b || b <= 0) return '0 B';
        const u = ['B','KB','MB','GB','TB'];
        const i = Math.min(Math.floor(Math.log(b) / Math.log(1024)), u.length - 1);
        return (Math.round(b / Math.pow(1024, i) * 100) / 100) + ' ' + u[i];
    }

    function bindRunTableEvents() {
        // Header — select-all toggles every checkbox.
        const toggleAll = document.getElementById('run-toggle-all');
        const toggleS = document.getElementById('run-toggle-structure');
        const toggleD = document.getElementById('run-toggle-data');

        const visibleRows = () => Array.from(document.querySelectorAll('.run-table-row'))
            .filter(r => r.style.display !== 'none');

        toggleAll.addEventListener('change', () => {
            const c = toggleAll.checked;
            visibleRows().forEach(r => {
                r.querySelector('.run-row-toggle').checked = c;
                r.querySelector('.run-cb-structure').checked = c;
                r.querySelector('.run-cb-data').checked = c;
            });
            toggleS.checked = c; toggleD.checked = c;
            updateRunCounts();
        });

        toggleS.addEventListener('change', () => {
            const c = toggleS.checked;
            visibleRows().forEach(r => r.querySelector('.run-cb-structure').checked = c);
            updateRunCounts();
        });

        toggleD.addEventListener('change', () => {
            const c = toggleD.checked;
            visibleRows().forEach(r => r.querySelector('.run-cb-data').checked = c);
            updateRunCounts();
        });

        // Per-row toggles — flips both structure + data for that row.
        document.querySelectorAll('.run-row-toggle').forEach(cb => {
            cb.addEventListener('change', () => {
                const tr = cb.closest('tr');
                tr.querySelector('.run-cb-structure').checked = cb.checked;
                tr.querySelector('.run-cb-data').checked = cb.checked;
                updateRunCounts();
            });
        });

        document.querySelectorAll('.run-cb-structure, .run-cb-data').forEach(cb => {
            cb.addEventListener('change', () => {
                const tr = cb.closest('tr');
                const s = tr.querySelector('.run-cb-structure').checked;
                const d = tr.querySelector('.run-cb-data').checked;
                tr.querySelector('.run-row-toggle').checked = s || d;
                updateRunCounts();
            });
        });
    }

    function updateRunCounts() {
        document.getElementById('run-struct-count').textContent =
            document.querySelectorAll('.run-cb-structure:checked').length;
        document.getElementById('run-data-count').textContent =
            document.querySelectorAll('.run-cb-data:checked').length;
        syncActivityLogOption();
    }

    document.getElementById('run-table-search').addEventListener('input', applyRunFilter);

    // ---- Multi-select download ----------------------------------------
    (function () {
        const toggleBtn = document.getElementById('bs-select-toggle');
        const selectAll = document.getElementById('bs-select-all');
        const countEl = document.getElementById('bs-select-count');
        const dlBtn = document.getElementById('bs-select-download');
        const delBtn = document.getElementById('bs-select-delete');
        const cancelBtn = document.getElementById('bs-select-cancel');
        const rowCbs = Array.from(document.querySelectorAll('.bs-row-cb'));
        const needsPw = {{ config('backup-station.download_password') ? 'true' : 'false' }};

        // Above the guard: the group bar has nothing to do with select mode.
        document.getElementById('group-dl-form')?.addEventListener('submit', (e) => {
            if (!needsPw) return;
            const pw = window.prompt('Enter the download password:');
            if (!pw) { e.preventDefault(); return; }
            document.getElementById('group-dl-pw').value = pw;
        });

        if (!toggleBtn) return;

        function checked() { return rowCbs.filter(cb => cb.checked); }
        function checkedDownloadable() { return checked().filter(cb => cb.dataset.downloadable === '1'); }

        function refresh() {
            const n = checked().length;
            const d = checkedDownloadable().length;
            countEl.textContent = n;
            dlBtn.disabled = d === 0;
            dlBtn.textContent = '↓ Download Selected' + (d ? ' (' + d + ')' : '');
            if (delBtn) {
                delBtn.disabled = n === 0;
                delBtn.textContent = '🗑 Delete Selected' + (n ? ' (' + n + ')' : '');
            }
            selectAll.checked = rowCbs.length > 0 && n === rowCbs.length;
            selectAll.indeterminate = n > 0 && n < rowCbs.length;
            rowCbs.forEach(cb => cb.closest('tr').classList.toggle('bs-row-selected', cb.checked));
        }

        function setMode(on) {
            document.body.classList.toggle('bs-select-mode', on);
            if (!on) {
                rowCbs.forEach(cb => cb.checked = false);
                refresh();
            }
        }

        toggleBtn.addEventListener('click', () => setMode(true));
        cancelBtn.addEventListener('click', () => setMode(false));

        selectAll.addEventListener('change', () => {
            rowCbs.forEach(cb => cb.checked = selectAll.checked);
            refresh();
        });
        rowCbs.forEach(cb => cb.addEventListener('change', refresh));

        function fillIds(holderId, ids) {
            const holder = document.getElementById(holderId);
            holder.innerHTML = '';
            ids.forEach(id => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'ids[]';
                input.value = id;
                holder.appendChild(input);
            });
        }

        if (delBtn) {
            delBtn.addEventListener('click', () => {
                const ids = checked().map(cb => cb.value);
                if (!ids.length) return;
                const protectedCount = checked().filter(cb => cb.dataset.pinned === '1').length;
                confirmDialog({
                    title: 'Delete ' + ids.length + ' Backup(s)?',
                    message: (protectedCount
                            ? '<strong style="color:var(--danger-text)">🔒 ' + protectedCount + ' of them ' + (protectedCount === 1 ? 'is' : 'are') + ' protected (keep forever).</strong> They will be deleted too.<br><br>'
                            : '')
                        + 'The <strong>' + ids.length + '</strong> selected backup(s) will be permanently deleted. This cannot be undone.',
                    confirm: 'Delete ' + ids.length,
                    danger: true,
                    onConfirm: () => {
                        fillIds('bulk-del-ids', ids);
                        showLoading('Deleting ' + ids.length + ' backup(s)…');
                        document.getElementById('bulk-del-form').submit();
                    }
                });
            });
        }

        dlBtn.addEventListener('click', () => {
            const ids = checkedDownloadable().map(cb => cb.value);
            if (!ids.length) return;

            if (needsPw) {
                const pw = window.prompt('Enter the download password:');
                if (pw === null || pw === '') return;
                document.getElementById('bulk-dl-pw').value = pw;
            }

            fillIds('bulk-dl-ids', ids);
            document.getElementById('bulk-dl-form').submit();
        });

        refresh();
    })();

    document.querySelectorAll('.js-download').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            const pw = window.prompt('Enter the download password:');
            if (pw === null || pw === '') return;
            document.getElementById('dl-pw-' + id).value = pw;
            document.getElementById('dl-form-' + id).submit();
        });
    });

    document.querySelectorAll('.js-restore').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            const filename = btn.dataset.filename || '—';
            const database = btn.dataset.database || '—';
            const needsPw = btn.dataset.needsPw === '1';

            confirmDialog({
                title: '⚠ Restore Backup?',
                message: 'This will <strong>OVERWRITE</strong> the database <code>' + escapeHtml(database)
                    + '</code> with the contents of <code>' + escapeHtml(filename)
                    + '</code>. All current data may be replaced. This cannot be undone.',
                confirm: needsPw ? 'Continue' : 'Yes, restore',
                danger: true,
                onConfirm: () => {
                    if (needsPw) {
                        const pw = window.prompt('Enter the restore confirmation password:');
                        if (pw === null || pw === '') return;
                        document.getElementById('restore-pw-' + id).value = pw;
                    }
                    const form = document.getElementById('restore-form-' + id);
                    showLoading(form.dataset.loading || 'Restoring backup…');
                    form.submit();
                }
            });
        });
    });

    document.querySelectorAll('.js-delete').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            const filename = btn.dataset.filename || '—';
            const disk = btn.dataset.disk || '';
            const isProtected = btn.dataset.pinned === '1';
            confirmDialog({
                title: isProtected ? 'Delete Protected Backup?' : 'Delete Backup?',
                message: (isProtected
                        ? '<strong style="color:var(--danger-text)">🔒 This backup is protected (keep forever).</strong> Deleting it removes the protection too.<br><br>'
                        : '')
                    + 'The file <code>' + escapeHtml(filename) + '</code> will be permanently deleted'
                    + (disk ? ' from <code>' + escapeHtml(disk) + '</code>' : '')
                    + '. This cannot be undone.',
                confirm: isProtected ? 'Delete protected backup' : 'Delete',
                danger: true,
                onConfirm: () => {
                    const f = document.getElementById('del-form-' + id);
                    showLoading('Deleting backup…');
                    f.submit();
                }
            });
        });
    });

    document.querySelectorAll('.filter-pill[data-field]').forEach(btn => {
        btn.addEventListener('click', () => {
            const field = document.getElementById(btn.dataset.field);
            if (field) field.value = btn.dataset.value;
            document.getElementById('filter-form').submit();
        });
    });

    // Today / Yesterday presets — set both date bounds to the same day.
    document.querySelectorAll('.js-date-preset').forEach(btn => {
        btn.addEventListener('click', () => {
            const form = document.getElementById('filter-form');
            form.querySelector('[name=from]').value = btn.dataset.date;
            form.querySelector('[name=to]').value = btn.dataset.date;
            document.getElementById('f-within').value = '';
            form.submit();
        });
    });

    // "Last N minutes" dropdown — a relative window replaces the date bounds.
    (function () {
        const btn = document.getElementById('bs-within-btn');
        const menu = document.getElementById('bs-within-menu');
        if (!btn) return;
        btn.addEventListener('click', (e) => { e.stopPropagation(); menu.classList.toggle('open'); });
        document.addEventListener('click', (e) => { if (!menu.contains(e.target)) menu.classList.remove('open'); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') menu.classList.remove('open'); });
        menu.querySelectorAll('.js-within').forEach(opt => {
            opt.addEventListener('click', () => {
                const form = document.getElementById('filter-form');
                document.getElementById('f-within').value = opt.dataset.minutes;
                form.querySelector('[name=from]').value = '';
                form.querySelector('[name=to]').value = '';
                form.submit();
            });
        });
    })();

    // Picking a calendar date manually drops the relative window.
    document.querySelectorAll('#filter-form input[type=date]').forEach(inp => {
        inp.addEventListener('change', () => { document.getElementById('f-within').value = ''; });
    });

    document.querySelectorAll('.js-cleanup').forEach(btn => {
        btn.addEventListener('click', () => {
            const policyMsg = 'This will permanently delete backups that exceed the retention policy (max copies, age limit, monthly cap). Pinned and monthly snapshots are protected.';
            const allMsg = '<strong style="color:var(--danger-text)">Every backup will be permanently deleted</strong> — the retention policy is ignored and 🔒 protected and monthly snapshots are deleted too. This cannot be undone.';
            confirmDialog({
                title: 'Run Cleanup?',
                message: '<div id="cleanup-msg">' + policyMsg + '</div>'
                    + '<label style="display:flex;align-items:center;gap:8px;margin-top:14px;cursor:pointer;user-select:none;color:var(--text);">'
                    + '<input type="checkbox" id="cleanup-all-cb" style="width:15px;height:15px;cursor:pointer;"> Delete <strong>all</strong> backups (ignore retention policy)</label>',
                confirm: 'Run Cleanup',
                danger: true,
                onConfirm: () => {
                    const all = document.getElementById('cleanup-all-cb')?.checked;
                    const f = document.getElementById(all ? 'clear-all-form' : 'cleanup-form');
                    showLoading(f.dataset.loading || 'Running cleanup…');
                    f.submit();
                }
            });
            const cb = document.getElementById('cleanup-all-cb');
            const ok = document.getElementById('confirm-ok');
            cb.addEventListener('change', () => {
                document.getElementById('cleanup-msg').innerHTML = cb.checked ? allMsg : policyMsg;
                ok.textContent = cb.checked ? 'Delete All Backups' : 'Run Cleanup';
            });
        });
    });

    const bsLoading = document.getElementById('bs-loading');
    function showLoading(title) {
        document.getElementById('bs-loading-title').textContent = title || 'Working…';
        bsLoading.classList.add('open');
    }
    document.querySelectorAll('form[data-loading]').forEach(form => {
        form.addEventListener('submit', () => showLoading(form.dataset.loading));
    });

    // Backup run progress: rendered from JSON, polled every 2 s while a run
    // is active and every 20 s otherwise (to catch scheduled runs).
    (function () {
        const box = document.getElementById('bs-runs');
        if (!box) return;

        const ACTIVE = ['queued', 'running'];
        const TITLES = {
            queued: '⏳ Waiting to start', running: '⏳ Backup running', success: '✓ Backup finished',
            partial: '⚠ Backup finished with errors', failed: '✗ Backup failed', stale: '✗ Backup stopped responding', stopped: '■ Backup stopped',
        };
        const TRIGGERS = { dashboard: 'From the dashboard', scheduled: 'Scheduled run', command: 'Artisan command', api: 'From code' };
        const openDetails = new Set();
        let state = { runs: [], now: null };
        let clockOffset = 0;
        let timer = null;
        let reloading = false;

        try { state = JSON.parse(document.getElementById('bs-runs-data').textContent); } catch (e) {}

        const isActive = r => ACTIVE.includes(r.status);
        const anyActive = () => state.runs.some(isActive);
        const setClock = iso => { const t = Date.parse(iso || ''); if (!isNaN(t)) clockOffset = t - Date.now(); };
        const since = iso => { const t = Date.parse(iso || ''); return isNaN(t) ? null : Math.max(0, (Date.now() + clockOffset - t) / 1000); };

        function fmtBytes(n) {
            n = Number(n) || 0;
            const u = ['B', 'KB', 'MB', 'GB', 'TB'];
            let i = 0;
            while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
            return (i === 0 ? n : n.toFixed(n < 10 ? 2 : 1)) + ' ' + u[i];
        }
        function fmtDuration(s) {
            s = Math.round(s);
            if (s < 60) return s + 's';
            const m = Math.floor(s / 60);
            if (m < 60) return m + 'm ' + (s % 60) + 's';
            return Math.floor(m / 60) + 'h ' + (m % 60) + 'm';
        }
        // An estimate, so no more precise than minutes.
        function fmtRemaining(s) {
            if (s < 60) return 'less than a minute left';
            const m = Math.round(s / 60);
            return '~' + (m < 60 ? m + ' min' : Math.floor(m / 60) + 'h ' + (m % 60) + 'm') + ' left';
        }
        function fmtTime(iso) {
            const d = new Date(iso);
            return isNaN(d) ? '' : d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        }
        function el(tag, cls, text) {
            const e = document.createElement(tag);
            if (cls) e.className = cls;
            if (text != null) e.textContent = text;
            return e;
        }
        function bar(fraction) {
            const b = el('div', 'bs-bar' + (fraction == null ? ' is-indeterminate' : ''));
            const fill = el('span');
            if (fraction != null) fill.style.width = (Math.max(0, Math.min(1, fraction)) * 100).toFixed(1) + '%';
            // Same phase on every re-render, so polling does not restart the animation.
            else fill.style.animationDelay = -(Date.now() % 1200) + 'ms';
            b.appendChild(fill);
            return b;
        }
        function errorBox(label, message) {
            const box = el('div', 'bs-run-error');
            if (label) { box.appendChild(el('b', null, label + ': ')); }
            box.appendChild(document.createTextNode(message));
            return box;
        }

        // Share of the current database done: the dump is measured against
        // an estimate (so "~"), compression against libzip's own report.
        function stageFraction(c) {
            if (c.stage === 'dumping') return c.estimate ? Math.min(0.99, (c.bytes || 0) / c.estimate) : null;
            if (c.stage === 'compressing' || c.stage === 'encrypting') return c.stage_fraction != null ? c.stage_fraction : null;
            return null;
        }
        function connectionShare(c) {
            if (!c) return 0;
            const f = stageFraction(c);
            if (c.stage === 'dumping') return (f || 0) * 0.85;
            if (c.stage === 'compressing' || c.stage === 'encrypting') return 0.85 + (f || 0) * 0.1;
            if (c.stage === 'saving') return 0.97;
            return 0;
        }
        function stageText(c) {
            const f = stageFraction(c);
            switch (c.stage) {
                case 'preparing': return 'Preparing…';
                case 'dumping': {
                    let t = 'Dumping';
                    if (c.table) t += ' `' + c.table + '`';
                    if (c.tables_total) t += ' (table ' + Math.max(1, Math.min(c.tables_done || 0, c.tables_total)) + ' of ' + c.tables_total + ')';
                    t += ' · ' + fmtBytes(c.bytes) + (c.estimate ? ' of ~' + fmtBytes(c.estimate) : ' written');
                    return t + (f != null ? ' · ~' + Math.floor(f * 100) + '%' : '');
                }
                case 'compressing':
                case 'encrypting':
                    return (c.stage === 'compressing' ? 'Compressing ' : 'Encrypting ') + fmtBytes(c.stage_total)
                        + (f != null ? ' · ' + Math.floor(f * 100) + '%' : '…');
                case 'saving': return 'Saving ' + fmtBytes(c.stage_total) + ' to the backup disk…';
                default: return '';
            }
        }

        function renderRun(r) {
            const card = el('div', 'bs-run is-' + r.status);
            const total = r.total || 0;
            const n = r.counts || {};
            const active = isActive(r);

            const head = el('div', 'bs-run-head');
            head.appendChild(el('span', 'bs-run-title', active && r.stopping ? '⏳ Stopping the backup…' : (TITLES[r.status] || r.status)));
            const meta = [TRIGGERS[r.trigger] || r.trigger];
            if (r.started_at) meta.push('started ' + fmtTime(r.started_at));
            if (active) {
                const s = since(r.started_at || r.created_at);
                if (s != null) meta.push((r.status === 'queued' ? 'waiting ' : '') + fmtDuration(s));
            } else if (r.started_at && r.finished_at) {
                meta.push('took ' + fmtDuration((Date.parse(r.finished_at) - Date.parse(r.started_at)) / 1000));
            }
            if (active && !r.stopping && r.remaining_seconds) meta.push(fmtRemaining(r.remaining_seconds));
            if (r.note) meta.push('“' + r.note + '”');
            head.appendChild(el('span', 'bs-run-meta', meta.join(' · ')));
            if (active) {
                const stopBtn = el('button', 'btn btn-sm btn-danger', r.stopping ? 'Stopping…' : '■ Stop');
                stopBtn.type = 'button';
                stopBtn.style.marginLeft = 'auto';
                stopBtn.disabled = !!r.stopping;
                stopBtn.addEventListener('click', () => confirmStop(r));
                head.appendChild(stopBtn);
            } else {
                const x = el('button', 'bs-run-dismiss', '×');
                x.type = 'button';
                x.title = 'Hide';
                x.setAttribute('aria-label', 'Hide this run');
                x.addEventListener('click', () => dismiss(r.id));
                head.appendChild(x);
            }
            card.appendChild(head);

            if (total > 1) {
                const finished = (n.success || 0) + (n.failed || 0) + (n.skipped || 0);
                const line = el('div', 'bs-run-line');
                line.appendChild(el('span', null, active && r.current_connection
                    ? 'Database ' + Math.min(total, finished + 1) + ' of ' + total
                    : total + ' databases'));
                const tally = ['✓ ' + (n.success || 0)];
                if (n.failed) tally.push('✗ ' + n.failed);
                if (n.skipped) tally.push(n.skipped + ' skipped');
                line.appendChild(el('span', 'bs-run-sub', tally.join(' · ')));
                card.appendChild(line);
                if (active) card.appendChild(bar((finished + connectionShare(r.current_connection)) / total));
            }

            const c = r.current_connection;
            if (c && (active || r.status === 'stale')) {
                const line = el('div', 'bs-run-line');
                line.appendChild(el('strong', null, c.label || c.name));
                line.appendChild(el('span', 'bs-run-sub', stageText(c)));
                card.appendChild(line);
                if (active) card.appendChild(bar(stageFraction(c)));
            } else if (r.status === 'queued') {
                card.appendChild(el('div', 'bs-run-line bs-run-sub', r.stage === 'waiting'
                    ? 'Waiting for another backup to finish…' : 'Waiting for the backup to start…'));
                card.appendChild(bar(null));
            } else if (active && r.stage === 'retention') {
                card.appendChild(el('div', 'bs-run-line bs-run-sub', 'Applying the retention policy…'));
                card.appendChild(bar(null));
            }

            if (r.status === 'stopped') {
                card.appendChild(el('div', 'bs-run-line bs-run-sub', n.success
                    ? 'The ' + n.success + ' database(s) backed up before it stopped are kept.'
                    : 'Stopped before any backup was saved.'));
            }
            if (r.error) card.appendChild(errorBox(r.status === 'stale' || r.status === 'stopped' ? 'Reason' : 'Error', r.error));
            (r.failed_connections || []).forEach(f => card.appendChild(errorBox(total > 1 ? (f.label || f.name) : 'Error', f.error || 'Failed')));
            if ((n.failed || 0) > (r.failed_connections || []).length) {
                card.appendChild(el('div', 'bs-run-line bs-run-sub', 'and ' + (n.failed - r.failed_connections.length) + ' more failures in the list below'));
            }

            const done = r.done_connections || [];
            if (!active && done.length === 1 && total === 1) {
                const line = el('div', 'bs-run-line');
                line.appendChild(el('span', null, done[0].filename || done[0].label || done[0].name));
                line.appendChild(el('span', 'bs-run-sub', fmtBytes(done[0].size)));
                card.appendChild(line);
            } else if (done.length && total > 1) {
                const d = el('details');
                d.open = openDetails.has(r.id);
                d.addEventListener('toggle', () => { d.open ? openDetails.add(r.id) : openDetails.delete(r.id); });
                d.appendChild(el('summary', null, 'Backed up (' + (n.success || done.length) + ')'));
                const ul = el('ul', 'bs-run-list');
                done.forEach(x => ul.appendChild(el('li', null, '✓ ' + (x.label || x.name) + ' · ' + fmtBytes(x.size))));
                d.appendChild(ul);
                card.appendChild(d);
            }

            return card;
        }

        function render() {
            box.replaceChildren(...state.runs.map(renderRun));
            box.style.display = state.runs.length ? '' : 'none';
        }

        // A run just ended: reload once so the list and the cards include
        // it — but not while a dialog is open.
        function reloadWhenIdle() {
            reloading = true;
            if (document.querySelector('.modal-backdrop.open, .bs-loading.open')) {
                setTimeout(reloadWhenIdle, 2000);
                return;
            }
            location.reload();
        }

        function schedule() {
            clearTimeout(timer);
            if (!reloading) timer = setTimeout(poll, anyActive() ? 2000 : 20000);
        }

        function poll() {
            clearTimeout(timer);
            const wasActive = anyActive();
            fetch(box.dataset.url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(res => res.ok ? res.json() : Promise.reject(res))
                .then(data => {
                    state = { runs: data.runs || [], now: data.now };
                    setClock(data.now);
                    render();
                    if (wasActive && !anyActive()) setTimeout(reloadWhenIdle, 1500);
                })
                .catch(() => {})
                .finally(schedule);
        }

        function post(url, id) {
            const body = new FormData();
            body.append('id', id);
            body.append('_token', box.dataset.csrf);
            return fetch(url, {
                method: 'POST', body, credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
        }

        function dismiss(id) {
            state.runs = state.runs.filter(r => r.id !== id);
            render();
            post(box.dataset.dismissUrl, id).catch(() => {});
        }

        function confirmStop(r) {
            confirmDialog({
                title: 'Stop this backup?',
                message: (r.total || 0) > 1
                    ? 'Databases already backed up are kept. The one in progress is dropped and the rest are skipped.'
                    : 'The backup in progress is dropped and nothing is saved.',
                confirm: 'Stop backup',
                danger: true,
                onConfirm: () => post(box.dataset.stopUrl, r.id)
                    .then(res => { if (!res.ok) throw new Error('HTTP ' + res.status); poll(); })
                    .catch(err => showError('Could not stop the backup: ' + err.message)),
            });
        }

        setClock(state.now);
        render();
        schedule();
    })();

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }
</script>
</body>
</html>
