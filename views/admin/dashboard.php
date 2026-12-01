<?php $title = 'Dashboard'; ?>

<?php // Operational alert banners: failed backup, silent cron, login spike. ?>
<?php if (!empty($backupFailure)): ?>
    <div class="alert alert-error">
        <b>Last background backup failed:</b> <?= e((string) $backupFailure) ?> — see <a href="<?= url('/admin/system') ?>">System → Backups</a>.
    </div>
<?php endif; ?>
<?php if ($cronAgeMin !== null && $cronAgeMin > 45): ?>
    <div class="alert alert-warning">
        <b>Housekeeping cron quiet for <?= (int) $cronAgeMin ?> min</b> (expected ~15). Check /etc/cron.d on the server.
    </div>
<?php elseif ($cronAgeMin === null): ?>
    <div class="alert alert-warning">
        <b>Housekeeping cron has never run.</b> Install the cron entry from System page instructions.
    </div>
<?php endif; ?>
<?php if ((int) $security['fails_hour'] >= 25): ?>
    <div class="alert alert-error">
        <b>Login-failure spike:</b> <?= number_format((int) $security['fails_hour']) ?> failed attempts in the last hour —
        <a href="<?= url('/admin/system') ?>">review offenders</a>.
    </div>
<?php endif; ?>

<?php
// Things that need a human, each linking to the page that fixes it. The
// strip only exists when something is actually waiting.
$attention = $attention ?? [];
?>
<?php if ($attention !== []): ?>
    <div class="attention-strip" role="status" aria-label="Needs attention">
        <span class="attention-label">Needs attention</span>
        <?php foreach ($attention as $item): ?>
            <a class="attention-item attention-<?= e((string) ($item['tone'] ?? 'info')) ?>"
               href="<?= e((string) $item['url']) ?>">
                <b><?= number_format((int) $item['count']) ?></b> <?= e((string) $item['label']) ?>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php // One-click entry points for the most common admin tasks, plus an
     // optional auto-refresh toggle that reloads the dashboard every minute. ?>
<div class="quick-actions">
    <span class="qa-label">Quick actions</span>
    <a class="btn btn-sm" href="<?= url('/admin/galleries/create') ?>">New Gallery</a>
    <a class="btn btn-sm" href="<?= url('/admin/galleries') ?>">Manage Galleries</a>
    <a class="btn btn-sm" href="<?= url('/admin/auto-poster') ?>">Auto-Poster<?php if ((int) ($autopostCounts['failed'] ?? 0) > 0): ?> <span class="pill pill-err"><?= (int) $autopostCounts['failed'] ?> failed</span><?php endif; ?></a>
    <a class="btn btn-sm" href="<?= url('/admin/test-suite') ?>">Run Test Suite</a>
    <a class="btn btn-sm btn-outline" href="<?= e(url('/admin/funnel')) ?>">Funnel</a>
    <form class="inline" method="post" action="<?= url('/admin/system/backup') ?>" data-confirm="Create a full site backup now?">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-sm btn-outline" aria-label="Create a site backup now">Backup now</button>
    </form>
    <label class="qa-live" title="Reload this page automatically every 60 seconds">
        <input type="checkbox" id="qa-live-refresh">
        Auto-refresh (60s)
    </label>
</div>

<?php // Failed auto-posts need attention: show the most recent ones here with
     // a one-click retry instead of hiding them in the Auto Poster page. ?>
<?php if (!empty($autopostFailed)): ?>
<div class="sys-card u-mt-lg">
    <div class="adm-row-between">
        <h2 class="u-m0">Auto-poster failures <span class="pill pill-err"><?= count($autopostFailed) ?> need attention</span></h2>
        <a href="<?= url('/admin/auto-poster') ?>" class="btn btn-sm">Auto Poster</a>
    </div>
    <table>
        <thead><tr><th>#</th><th>Gallery</th><th>Error</th><th class="u-right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($autopostFailed as $item): ?>
            <tr>
                <td><?= (int) $item['id'] ?></td>
                <td><?= e((string) $item['gallery_title']) ?></td>
                <td class="adm-trunc-340" title="<?= e((string) $item['error']) ?>">
                    <span class="pill pill-err">failed</span> <?= e((string) $item['error']) ?>
                </td>
                <td class="adm-cell-right">
                    <form class="inline" method="post" action="<?= url('/admin/auto-poster/queue/retry') ?>" data-confirm="Retry post #<?= (int) $item['id'] ?> now?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="queue_id" value="<?= (int) $item['id'] ?>">
                        <input type="hidden" name="redirect_to" value="<?= url('/admin') ?>">
                        <button type="submit" class="btn btn-sm" aria-label="Retry failed post #<?= (int) $item['id'] ?>">Retry</button>
                    </form>
                    <form class="inline" method="post" action="<?= url('/admin/auto-poster/queue/dismiss') ?>" data-confirm="Dismiss this failed post?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="queue_id" value="<?= (int) $item['id'] ?>">
                        <input type="hidden" name="redirect_to" value="<?= url('/admin') ?>">
                        <button type="submit" class="btn btn-sm btn-danger" aria-label="Dismiss failed post #<?= (int) $item['id'] ?>">Dismiss</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php // A dashboard this long only reads if it has structure, so the blocks
     // below are grouped into labelled sections instead of one flat run. ?>
<section class="adm-section">
    <div class="adm-section-head"><h2>At a glance</h2></div>
    <?php // Headline stat cards: lifetime totals for the whole site. These are
         // the numbers an operator checks first, so they lead as hero KPIs.
         // There used to be a second .stat-cards wrapper around this one, so
         // the KPI band was a grid inside a grid - the outer grid had a
         // single child and its own auto-fill did nothing. ?>
    <div class="stat-cards">
        <div class="stat-card kpi"><b><?= number_format($summary['total_views']) ?></b><small>Total Views</small></div>
        <div class="stat-card kpi"><b><?= number_format($summary['galleries']) ?></b><small>Galleries</small></div>
        <div class="stat-card kpi"><b><?= number_format($summary['total_members']) ?></b><small>Members</small></div>
        <div class="stat-card kpi"><b><?= number_format($summary['total_users']) ?></b><small>Users</small></div>
        <div class="stat-card kpi"><b><?= number_format($summary['logged_in_members']) ?></b><small>Logged In Members</small></div>
    </div>

    <?php // Membership growth cards: recurring revenue + recent signups.
         // The two period cards name the exact window they count, because the
         // window starts at the SITE's midnight (Stats::signupWindows()), not
         // the database server's day - otherwise "today" is ambiguous. ?>
    <div class="stat-cards">
        <div class="stat-card"><b>$<?= number_format((float) $growth['mrr'], 2) ?></b><small>Recurring / month</small></div>
        <div class="stat-card"><b><?= number_format($growth['new_today']) ?></b><small>Signups Today (<?= e((string) ($growth['today_label'] ?? '')) ?>)</small></div>
        <div class="stat-card"><b><?= number_format($growth['new_week']) ?></b><small>Signups 7 Days (<?= e((string) ($growth['week_label'] ?? '')) ?>)</small></div>
        <?php foreach (array_slice($growth['by_processor'], 0, 2) as $proc): ?>
            <div class="stat-card"><b><?= number_format((int) $proc['members']) ?> · $<?= number_format((float) $proc['mrr'], 0) ?>/mo</b><small>via <?= e((string) $proc['name']) ?></small></div>
        <?php endforeach; ?>
    </div>
</section>

<section class="adm-section">
    <div class="adm-section-head"><h2>Content</h2></div>
<?php // Media statistics: total, queued (scheduled for future publish) and
    // currently-published photos/videos. ?>
<div class="sys-card u-mt-lg">
    <h2 class="adm-mb-md">Media statistics</h2>
    <div class="adm-grid-stats">
        <div class="stat-card"><b><?= number_format($summary['photos']) ?></b><small>Total Photos</small></div>
        <div class="stat-card"><b><?= number_format($summary['videos']) ?></b><small>Total Videos</small></div>
        <div class="stat-card"><b><?= number_format($summary['queued_photos']) ?></b><small>Queued Photos</small></div>
        <div class="stat-card"><b><?= number_format($summary['queued_videos']) ?></b><small>Queued Videos</small></div>
        <div class="stat-card"><b><?= number_format($summary['published_photos']) ?></b><small>Published Photos</small></div>
        <div class="stat-card"><b><?= number_format($summary['published_videos']) ?></b><small>Published Videos</small></div>
    </div>
</div>

<?php // Gallery access-level breakdown: how many galleries are behind each tier. ?>
<div class="sys-card u-mt-lg">
    <div class="adm-row-between">
        <h2 class="u-m0">Galleries by access level</h2>
        <a href="<?= url('/admin/galleries/create') ?>" class="btn btn-sm">Gallery Management</a>
    </div>
    <div class="adm-row-start">
        <div class="adm-col-320">
            <table>
                <tbody>
                    <tr><td><b>Free</b> <span class="muted">(all registered users)</span></td><td class="u-right"><?= number_format($galleryLevels['levels'][0]) ?></td></tr>
                    <tr><td><b>Silver</b></td><td class="u-right"><?= number_format($galleryLevels['levels'][1]) ?></td></tr>
                    <tr><td><b>Gold</b></td><td class="u-right"><?= number_format($galleryLevels['levels'][2]) ?></td></tr>
                    <tr><td><b>Platinum</b></td><td class="u-right"><?= number_format($galleryLevels['levels'][3]) ?></td></tr>
                    <tr><td><b>Total</b></td><td class="u-right"><?= number_format($galleryLevels['total']) ?></td></tr>
                </tbody>
            </table>
        </div>
        <div class="adm-col-240">
            <div class="stat-card adm-accent-bar">
                <b class="adm-kpi-value"><?= number_format($galleryLevels['total_gated']) ?></b>
                <small>Member-gated galleries (behind a paid tier)</small>
            </div>
        </div>
    </div>
</div>
</section>

<section class="adm-section">
    <div class="adm-section-head"><h2>Operations</h2>
        <p>AI, storage and access health</p>
    </div>
<?php // Chat statistics: AI master switch, training queue, base model. ?>
<div class="stat-cards u-mt-lg">
    <div class="stat-card <?= !empty($chatStats['aiEnabled']) ? 'adm-border-ok' : 'adm-border-err' ?>">
        <b><?= !empty($chatStats['aiEnabled']) ? 'ON' : 'OFF' ?></b>
        <small>AI master switch</small>
    </div>
    <div class="stat-card">
        <b><?= number_format((int) ($chatStats['pairsWaiting'] ?? 0)) ?></b>
        <small>Training pairs waiting</small>
    </div>
    <div class="stat-card">
        <b><?= number_format((int) ($chatStats['pairsTrained'] ?? 0)) ?></b>
        <small>Pairs trained</small>
    </div>
    <div class="stat-card">
        <b class="<?= !empty($chatStats['baseOnline']) ? 'is-ok' : 'is-err' ?>"><?= !empty($chatStats['baseOnline']) ? 'Online' : 'Offline' ?></b>
        <small>Base AI status</small>
    </div>
    <div class="stat-card <?= !empty($liveStatus['live']) ? 'adm-border-err' : 'adm-border-idle' ?>">
        <b class="<?= !empty($liveStatus['live']) ? 'is-err' : 'is-idle' ?>"><?= !empty($liveStatus['live']) ? 'LIVE' : 'Offline' ?></b>
        <small>Live stream</small>
    </div>
</div>

<?php // System health: disk space pie + security summary. ?>
<?php if (!empty($disk)): ?>
    <?php if ((float) $disk['total'] > 0): ?>
        <?php
            $diskFreePct = (float) $disk['free'] / (float) $disk['total'] * 100;
            if ($diskFreePct < 10): ?>
            <div class="adm-alert is-err">
                <b>Danger:</b> only <?= number_format((float) $disk['free'] / 1073741824, 1) ?> GB free (<?= number_format($diskFreePct, 1) ?>%).
                Free disk space is critically low — clean up or extend the volume soon.
            </div>
        <?php elseif ($diskFreePct < 25): ?>
            <div class="adm-alert is-warn">
                <b>Warning:</b> <?= number_format((float) $disk['free'] / 1073741824, 1) ?> GB free (<?= number_format($diskFreePct, 1) ?>%).
                Consider cleaning up or extending storage.
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php
        $diskSlices = array_values(array_filter([
            ['key' => 'free', 'label' => 'Free disk',        'value' => (float) $disk['free'],         'color' => '#16a34a'],
            ['key' => 'images', 'label' => 'Images',           'value' => (float) $disk['images'],       'color' => '#0ea5e9'],
            ['key' => 'videos', 'label' => 'Videos',           'value' => (float) $disk['videos'],       'color' => '#a855f7'],
            ['key' => 'web', 'label' => 'Web variants',     'value' => (float) $disk['web'],          'color' => '#f97316'],
            ['key' => 'thumb', 'label' => 'Thumb variants',   'value' => (float) $disk['thumb'],        'color' => '#eab308'],
            ['key' => 'pending', 'label' => 'Pending uploads',  'value' => (float) $disk['pending'],      'color' => '#d946ef'],
            ['key' => 'chat', 'label' => 'Chat media',       'value' => (float) $disk['chat'],         'color' => '#ec4899'],
            ['key' => 'previews', 'label' => 'Sample previews',  'value' => (float) $disk['previews'],     'color' => '#14b8a6'],
            ['key' => 'exports', 'label' => 'Video projects',   'value' => (float) $disk['exports'],      'color' => '#84cc16'],
            ['key' => 'orphan', 'label' => 'Orphan thumb cache','value' => (float) $disk['orphanThumbs'],'color' => '#10b981'],
            ['key' => 'backups', 'label' => 'Backups',          'value' => (float) $disk['backups'],      'color' => '#f43f5e'],
            ['key' => 'logs', 'label' => 'Logs',             'value' => (float) $disk['logs'],         'color' => '#9ca3af'],
            ['key' => 'testruns', 'label' => 'Test runs',        'value' => (float) $disk['testruns'],     'color' => '#a8a29e'],
            ['key' => 'config', 'label' => 'Config & state',   'value' => (float) $disk['config'],       'color' => '#b45309'],
            ['key' => 'misc', 'label' => 'Misc storage',     'value' => (float) $disk['misc'],         'color' => '#52525b'],
            ['key' => 'db', 'label' => 'Database',         'value' => (float) $disk['db'],           'color' => '#f59e0b'],
            ['key' => 'ai', 'label' => 'AI models',        'value' => (float) $disk['ai'],           'color' => '#22d3ee'],
            ['key' => 'os', 'label' => 'OS',               'value' => (float) $disk['os'],           'color' => '#64748b'],
        ], static fn (array $s): bool => (float) $s['value'] > 0));
    ?>
    <div class="sys-card u-mt-lg">
        <div class="adm-row-between">
            <h2 class="u-m0">Disk space</h2>
            <span class="muted u-fs-085">
                <?= format_bytes((float) $disk['total']) ?> total · <?= format_bytes((float) $disk['free']) ?> free
            </span>
        </div>
        <div class="adm-row-center">
            <div class="adm-col-320f">
                <?= \App\Core\Charts::pie($diskSlices, 260, 260, static fn (float $b): string => format_bytes($b), 'Storage by folder') ?>
            </div>
            <div class="adm-col-520">
                <div class="adm-grid-2">
                    <?php foreach ($diskSlices as $slice): ?>
                        <div class="adm-slice">
                            <i class="adm-swatch adm-slice-<?= e($slice['key']) ?>"></i>
                            <span class="adm-slice-label" title="<?= e($slice['label']) ?>"><?= e($slice['label']) ?></span>
                            <progress class="adm-disk-bar adm-slice-<?= e($slice['key']) ?>"
                                      value="<?= (float) $slice['value'] ?>" max="<?= max(1.0, (float) $disk['total']) ?>"></progress>
                            <b class="adm-slice-value">
                                <?= format_bytes((float) $slice['value']) ?>
                                <span class="muted u-fs-078">(<?= number_format((float) $slice['value'] / (float) $disk['total'] * 100, 1) ?>%)</span>
                            </b>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="muted adm-note-md">
                    Images/Videos = original uploads; Web/Thumb variants = the generated display copies.
                    Pending uploads, chat media, sample previews, video projects, orphan thumb cache,
                    logs, test runs and config/state are separate site-storage slices.
                    OS = the operating system and app code. A slice only appears once it holds data.
                </p>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="stat-cards u-mt-lg">
    <?php if ((int) $security['locked_ips'] > 0 || (int) $security['locked_pairs'] > 0): ?>
        <div class="stat-card adm-card-err">
            <b class="adm-kpi-value is-err"><?= count($security['locked_ips']) + count($security['locked_pairs']) ?></b>
            <small>Active lockouts (last <?= (int) $security['window_min'] ?>m)</small>
        </div>
    <?php endif; ?>
    <?php if (!empty($security['top_ips'])): ?>
        <div class="stat-card">
            <b><?= number_format((int) $security['top_ips'][0]['c']) ?></b>
            <small>Top offender IPs (24h)</small>
        </div>
    <?php endif; ?>
    <?php if ((int) $security['fails_hour'] > 0 && (int) $security['fails_hour'] < 25): ?>
        <div class="stat-card">
            <b><?= number_format((int) $security['fails_hour']) ?></b>
            <small>Login fails (last hour)</small>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($security['locked_ips']) || !empty($security['locked_pairs'])): ?>
<div class="sys-card u-mt-lg">
    <div class="adm-row-between">
        <h2 class="u-m0">Security — active lockouts</h2>
        <a href="<?= url('/admin/system') ?>" class="btn btn-sm">System → Security</a>
    </div>
    <div class="adm-row-top">
        <?php if (!empty($security['locked_ips'])): ?>
            <div class="adm-col-200">
                <h3 class="adm-h-sm">Locked IPs</h3>
                <table class="u-w-full">
                    <tbody>
                    <?php foreach (array_slice($security['locked_ips'], 0, 5) as $row): ?>
                        <tr>
                            <td class="muted adm-mono"><?= e((string) $row['ip']) ?></td>
                            <td class="adm-cell-right"><b><?= (int) $row['c'] ?></b> fails</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (!empty($security['locked_pairs'])): ?>
            <div class="adm-col-200">
                <h3 class="adm-h-sm">Locked email + IP pairs</h3>
                <table class="u-w-full">
                    <tbody>
                    <?php foreach (array_slice($security['locked_pairs'], 0, 5) as $row): ?>
                        <tr>
                            <td class="muted u-fs-085"><?= e((string) $row['email']) ?></td>
                            <td class="muted adm-mono"><?= e((string) $row['ip']) ?></td>
                            <td class="adm-cell-right"><b><?= (int) $row['c'] ?></b></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
<?php endif; ?>
</div>

<script nonce="<?= csp_nonce() ?>">
    // Optional live dashboard: auto-reload once a minute while the toggle is on.
    (function () {
        var toggle = document.getElementById('qa-live-refresh');
        if (!toggle) return;
        var KEY = 'admin_live_refresh';
        var on = false;
        try { on = localStorage.getItem(KEY) === '1'; } catch (ignore) {}
        toggle.checked = on;
        toggle.addEventListener('change', function () {
            var enable = toggle.checked;
            try { localStorage.setItem(KEY, enable ? '1' : '0'); } catch (ignore) {}
            if (enable) scheduleReload();
        });
        function scheduleReload() {
            try { if (localStorage.getItem(KEY) !== '1') return; } catch (ignore) {}
            setTimeout(function () { window.location.reload(); }, 60000);
        }
        if (on) scheduleReload();
    })();
</script>
</div>
<?php endif; ?>
</section>

<section class="adm-section">
    <div class="adm-section-head"><h2>Reports</h2>
        <p>Each panel remembers whether you left it open</p>
    </div>
<?php // Revenue & churn: monthly bars + trailing totals, all server-rendered SVG. ?>
<details class="sys-card u-mt-lg" data-collapse-key="finance" open>
    <summary><h2>Revenue &amp; churn — last 6 months</h2></summary>
    <?php
        $mrrNow = (float) $growth['mrr'];
        // ARPU divides the recurring revenue by the members who actually pay
        // it. Using every member (trials, comps, free accounts) understated it.
        $payingMembers = max(1, (int) ($growth['paying_members'] ?? 0));
    ?>
    <div class="adm-row adm-items-start">
        <div class="adm-col-420">
            <p class="adm-my-xs"><b class="adm-lead">$<?= number_format((float) $finance['mtd_revenue'], 2) ?></b>
                <span class="muted">month-to-date</span> ·
                <b>$<?= number_format((float) $finance['total_12mo'], 2) ?></b> <span class="muted">trailing 12 mo</span></p>
            <div class="adm-w-680">
                <?= \App\Core\Charts::bars(
                    array_map(fn ($l, $i) => $l, $finance['labels'], array_keys($finance['labels'])),
                    $finance['revenue'],
                    480, 120, '#16a34a',
                    '$%s'
                ) ?>
                <p class="muted adm-note">Bars = collected revenue per month (hover for exact).</p>
            </div>
        </div>
        <div class="adm-col-200">
            <table class="adm-table-auto">
                <tr><th><span class="adm-sr-only">Period</span></th><th>New paid</th><th>Churn</th></tr>
                <?php foreach ($finance['labels'] as $i => $label): ?>
                    <tr>
                        <td><b><?= e($label) ?></b></td>
                        <td><?= number_format((int) $finance['new_paid'][$i]) ?></td>
                        <td<?= (int) $finance['churn'][$i] > 0 ? ' class="is-warn"' : '' ?>><?= number_format((int) $finance['churn'][$i]) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr><td><b>ARPU</b></td><td colspan="2">$<?= number_format($mrrNow / $payingMembers, 2) ?>/mo</td></tr>
            </table>
        </div>
    </div>
</details>

<?php // Storage growth trend (from housekeeping snapshots), selectable window. ?>
<details class="sys-card u-mt-lg" data-collapse-key="storage" open id="storage-trend">
    <summary><h2 class="u-m0">Storage trend</h2></summary>
    <div class="storage-periods adm-mt-sm" role="navigation" aria-label="Storage trend period">
        <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year', 'all' => 'All time'] as $p => $label): ?>
            <a class="btn btn-sm<?= $storagePeriod === $p ? ' storage-period-active' : '' ?>"
               data-collapse-preserve
               href="<?= e(url('/admin?period=' . $p)) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
        <?php if (empty($storageTrend['gb'])): ?>
        <?= admin_empty('activity', 'No snapshots yet', 'The housekeeping cron records one every 15 minutes.') ?>
    <?php else: ?>
        <?php
            $cur    = (float) ($storageTrend['current_gb'] ?? 0);
            $delta  = (float) ($storageTrend['delta_gb'] ?? 0);
            $photos = (int) ($storageTrend['current_photos'] ?? 0);
            $videos = (int) ($storageTrend['current_videos'] ?? 0);
            $granLabels = ['hour' => 'hourly points', 'day' => 'daily points', 'month' => 'monthly points'];
            $winLabels  = ['day' => 'last 24 hours', 'week' => 'last 7 days', 'month' => 'last 30 days', 'year' => 'last 12 months', 'all' => 'all recorded history'];
        ?>
        <div class="stat-cards adm-my-md">
            <div class="stat-card">
                <span class="muted">Current uploads storage</span>
                <b class="adm-kpi-value"><?= number_format($cur, 2) ?> GB</b>
                <span class="muted u-fs-08"><?= number_format($photos) ?> photos · <?= number_format($videos) ?> videos tracked</span>
            </div>
            <div class="stat-card">
                <span class="muted">Change over <?= e($winLabels[$storagePeriod] ?? $storagePeriod) ?></span>
                <b class="adm-kpi-value <?= $delta > 0 ? 'is-ok' : ($delta < 0 ? 'is-err' : '') ?>">
                    <?= $delta > 0 ? '+' : '' ?><?= number_format($delta, 2) ?> GB
                </b>
                <span class="muted u-fs-08"><?= e((string) reset($storageTrend['gb'])) ?> GB → <?= e((string) end($storageTrend['gb'])) ?> GB</span>
            </div>
        </div>
        <div class="adm-w-760">
            <?= \App\Core\Charts::sparkline($storageTrend['gb'], 720, 90, '#0ea5e9') ?>
            </div>
        <p class="muted adm-note">
            <?= count($storageTrend['gb']) ?> <?= e($granLabels[$storageTrend['granularity']] ?? 'points') ?>
            · snapshots every ~15 min<?php if (!empty($storageTrend['first_snapshot'])): ?>
            · history begins <?= e(tzdate('n/j/Y', $storageTrend['first_snapshot'])) ?><?php endif; ?>
        </p>
    <?php endif; ?>
</details>

<?php // View trends (content_views log + login/signup unique-IP page visits),
    // with a selectable period like the storage trend. ?>
<?php
    $vtWinLabels = ['day' => 'today', 'week' => 'last 7 days', 'month' => 'last 30 days', 'year' => 'last 12 months', 'all' => 'all recorded history'];
    $vtSumLabels = ['day' => 'today', 'week' => '7 days', 'month' => '30 days', 'year' => '12 months', 'all' => 'all time'];
    $vtWin       = $vtWinLabels[$viewPeriod] ?? 'last 30 days';
    $vtSum       = $vtSumLabels[$viewPeriod] ?? '30 days';
    $viewTotals  = array_sum($viewTrends['total']);
    $anyVisits   = $pageVisits['unique_login'] > 0 || $pageVisits['unique_signup'] > 0;
?>
<details class="sys-card u-mt-lg" data-collapse-key="views" open id="view-trends">
    <summary><h2 class="u-m0">View trends — <?= e($vtWin) ?></h2></summary>
    <div class="storage-periods adm-mt-sm" role="navigation" aria-label="View trends period">
        <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year', 'all' => 'All time'] as $vp => $label): ?>
            <a class="btn btn-sm<?= $viewPeriod === $vp ? ' storage-period-active' : '' ?>"
               data-collapse-preserve
               href="<?= e(url('/admin?vt=' . $vp)) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ($viewTotals <= 0 && !$anyVisits): ?>
        <?= admin_empty('image', 'No tracked views yet', 'A logged-in visit to a gallery or photo, and a visit to the login or signup page, record a daily count from now on') ?>
    <?php else: ?>
        <div class="stat-cards adm-my-md">
            <div class="stat-card"><span class="muted">Views (<?= e($vtSum) ?>)</span><b class="adm-kpi-value"><?= number_format($viewTotals) ?></b></div>
            <div class="stat-card"><span class="muted">Unique IPs — login page</span><b class="adm-kpi-value"><?= number_format($pageVisits['unique_login']) ?></b></div>
            <div class="stat-card"><span class="muted">Unique IPs — signup page</span><b class="adm-kpi-value"><?= number_format($pageVisits['unique_signup']) ?></b></div>
        </div>
        <div class="adm-row">
            <div class="adm-col-400">
                <div class="adm-w-640">
                    <?= \App\Core\Charts::bars($viewTrends['labels'], $viewTrends['total'], 520, 140, '#0ea5e9', '%s') ?>
                    <p class="muted adm-note-tight">Gallery + photo views</p>
                </div>
            </div>
            <div class="adm-col-180">
                <p class="muted adm-h-xs">Gallery vs photo views</p>
                <?= \App\Core\Charts::sparkline($viewTrends['gallery'], 200, 44, '#0ea5e9') ?>
                <p class="muted adm-note-tight2">Galleries</p>
                <?= \App\Core\Charts::sparkline($viewTrends['photo'], 200, 44, '#a855f7') ?>
                <p class="muted adm-note-tight">Photos</p>
            </div>
        </div>

        <h3 class="adm-h-sub">Unique visitors — login &amp; signup pages</h3>
        <div class="adm-row">
            <div class="adm-col-400">
                <?php if (!$anyVisits): ?>
                    <?= admin_empty('trend', 'No page visits tracked yet', 'A visit to the login or signup form records a unique-IP count from now on.') ?>
                <?php else: ?>
                    <div class="adm-w-640">
                        <?= \App\Core\Charts::bars($pageVisits['labels'], $pageVisits['total'], 520, 140, '#2563eb', '%s') ?>
                        <p class="muted adm-note-tight">Unique IPs on the login + signup pages<?php if ($pageVisits['granularity'] === 'month'): ?> per month<?php endif; ?></p>
                    </div>
                <?php endif; ?>
            </div>
            <div class="adm-col-180">
                <p class="muted adm-h-xs">Login page uniques</p>
                <?= \App\Core\Charts::sparkline($pageVisits['login'], 200, 44, '#2563eb') ?>
                <p class="muted adm-note-tight2">Signup page uniques</p>
                <?= \App\Core\Charts::sparkline($pageVisits['signup'], 200, 44, '#a855f7') ?>
            </div>
        </div>
        <?php if (!empty($pageVisits['first_visit'])): ?>
            <p class="muted adm-note-soft">Page-visit history begins <?= e(tzdate('n/j/Y', (string) $pageVisits['first_visit'] . ' UTC')) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</details>

<?php // Content & membership growth over the trailing months. ?>
<details class="sys-card u-mt-lg" data-collapse-key="growth" open>
    <summary><h2>Content &amp; membership growth — last 6 months</h2></summary>
    <div class="adm-row">
        <div class="adm-col-420">
            <div class="adm-w-640">
                <p class="muted adm-h-xs">New galleries</p>
                <?= \App\Core\Charts::sparkline($growthSeries['galleries'], 520, 40, '#16a34a') ?>
                <p class="muted adm-note-soft2">New photos</p>
                <?= \App\Core\Charts::sparkline($growthSeries['photos'], 520, 40, '#0ea5e9') ?>
                <p class="muted adm-note-soft2">New signups</p>
                <?= \App\Core\Charts::sparkline($growthSeries['users'], 520, 40, '#a855f7') ?>
                <p class="muted adm-note-xs">Labels across the series: <?= e(implode(' · ', $growthSeries['labels'])) ?></p>
            </div>
        </div>
        <div class="adm-col-240b">
            <table>
                <thead><tr><th>Month</th><th class="u-right">Gal.</th><th class="u-right">Photos</th><th class="u-right">Videos</th><th class="u-right">Users</th></tr></thead>
                <tbody>
                <?php foreach ($growthSeries['labels'] as $i => $label): ?>
                    <tr>
                        <td><b><?= e($label) ?></b></td>
                        <td class="u-right"><?= number_format($growthSeries['galleries'][$i]) ?></td>
                        <td class="u-right"><?= number_format($growthSeries['photos'][$i]) ?></td>
                        <td class="u-right"><?= number_format($growthSeries['videos'][$i]) ?></td>
                        <td class="u-right"><?= number_format($growthSeries['users'][$i]) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</details>

<?php // Top content by views. ?>
<details class="sys-card u-mt-lg" data-collapse-key="topcontent" open>
    <summary><h2>Top content by views</h2></summary>
    <div class="adm-row">
        <div class="adm-col-340">
            <h3 class="adm-h-sm">Galleries</h3>
            <?php if (empty($topContentStats['galleries'])): ?>
                <p class="muted">No galleries yet — <a href="<?= url('/admin/galleries/create') ?>">create one</a>.</p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Gallery</th><th class="u-right">Views</th><th class="u-right">Unique</th></tr></thead>
                    <tbody>
                    <?php foreach ($topContentStats['galleries'] as $g): ?>
                        <tr>
                            <td class="adm-trunc-220">
                                <a href="<?= url('/admin/galleries/' . (int) $g['id']) ?>"><?= e((string) $g['title']) ?></a>
                                <span class="muted u-fs-08"> · <?= number_format((int) $g['media_count']) ?> media</span>
                            </td>
                            <td class="u-right"><?= number_format((int) $g['views']) ?></td>
                            <td class="u-right"><?= number_format((int) $g['unique_views']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <div class="adm-col-340">
            <h3 class="adm-h-sm">Photos</h3>
            <?php if (empty($topContentStats['photos'])): ?>
                <p class="muted">No photos yet — <a href="<?= url('/admin/galleries') ?>">upload some</a>.</p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Photo</th><th class="u-right">Views</th><th class="u-right">Unique</th></tr></thead>
                    <tbody>
                    <?php foreach ($topContentStats['photos'] as $p): ?>
                        <tr>
                            <td class="adm-trunc-220">
                                <a href="<?= url('/admin/photos/' . (int) $p['id'] . '/edit') ?>"><?= e($p['caption'] !== '' ? $p['caption'] : basename((string) $p['filename'])) ?></a>
                                <span class="muted u-fs-08"> · <?= $p['is_video'] ? 'video' : 'image' ?></span>
                            </td>
                            <td class="u-right"><?= number_format((int) $p['views']) ?></td>
                            <td class="u-right"><?= number_format((int) $p['unique_views']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</details>

<?php // Membership plan distribution. ?>
<details class="sys-card u-mt-lg" data-collapse-key="plans" open>
    <summary>
        <h2 class="u-m0">Membership by plan</h2>
    </summary>
    <div class="adm-row">
        <?php // Outside <summary>: a focusable control inside a summary is a
              // nested interactive element (axe nested-interactive). ?>
        <p class="adm-full"><a href="<?= url('/admin/subscriptions') ?>" class="btn btn-sm">Subscriptions</a></p>
        <div class="adm-col-340">
            <table>
                <thead><tr><th>Plan</th><th>Tier</th><th class="u-right">Members</th><th class="u-right">MRR</th></tr></thead>
                <tbody>
                <?php if (empty($planDistribution['plans'])): ?>
                    <tr><td colspan="4" class="muted">No plans yet — <a href="<?= url('/admin/plans/create') ?>">create a membership plan</a>.</td></tr>
                <?php endif; ?>
                <?php foreach ($planDistribution['plans'] as $plan): ?>
                    <tr>
                        <td><b><?= e($plan['name']) ?></b></td>
                        <td class="muted"><?= e(\App\Models\Subscription::levelLabel((int) $plan['level'])) ?></td>
                        <td class="u-right"><?= number_format((int) $plan['members']) ?></td>
                        <td class="u-right">$<?= number_format((float) $plan['mrr'], 2) ?>/mo</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="adm-col-260">
            <div class="stat-card adm-accent-bar">
                <b class="adm-kpi-value"><?= number_format((int) $planDistribution['total_members']) ?></b>
                <small>Active members</small>
            </div>
            <table class="u-mt-075">
                <tbody>
                <?php foreach ($planDistribution['by_tier'] as $tier => $info): ?>
                    <tr>
                        <td><b><?= e($tier) ?></b></td>
                        <td class="u-right"><?= number_format((int) $info['members']) ?> members</td>
                        <td class="u-right">$<?= number_format((float) $info['mrr'], 0) ?>/mo</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</details>
</section>

<section class="adm-section">
    <div class="adm-section-head"><h2>Support &amp; activity</h2></div>
<?php // Support ticket workload. ?>
<div class="sys-card u-mt-lg">
    <div class="adm-row-between">
        <h2 class="u-m0">Support</h2>
        <a href="<?= url('/admin/support') ?>" class="btn btn-sm">Support inbox</a>
    </div>
    <div class="stat-cards u-mt-075">
        <div class="stat-card"><b><?= number_format((int) $supportStats['open']) ?></b><small>Open tickets</small></div>
        <div class="stat-card"><b><?= number_format((int) $supportStats['closed']) ?></b><small>Resolved</small></div>
        <div class="stat-card"><b><?= number_format((int) $supportStats['new_7d']) ?></b><small>New (7 days)</small></div>
        <div class="stat-card"><b><?= number_format((int) $supportStats['new_30d']) ?></b><small>New (30 days)</small></div>
        <div class="stat-card"><b><?= number_format((int) $supportStats['avg_response_min']) ?>m</b><small>Avg first response</small></div>
    </div>
</div>

<div class="sys-card u-mt-lg">
    <h2>Recent activity</h2>
    <?php if (empty($feed)): ?>
        <p class="muted">Nothing recorded yet — activity appears here as actions are taken. See <a href="<?= url('/admin/logs') ?>">Logs</a>.</p>
    <?php else: ?>
        <table>
            <tbody>
            <?php foreach ($feed as $item): ?>
                <tr>
                    <?php // Every feed timestamp is UTC (the database's own
                          // clock); the admin reads the rest of the site in the
                          // site timezone, so the column is converted here the
                          // same way the users list converts Created. ?>
                    <td class="muted adm-cell-9em"><?= e(tzdate('m-d H:i', $item['at'])) ?></td>
                    <td>
                        <?php if (!empty($item['link'])): ?>
                            <a href="<?= url((string) $item['link']) ?>"><?= e((string) $item['text']) ?></a>
                        <?php else: ?>
                            <?= e((string) $item['text']) ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
</section>

