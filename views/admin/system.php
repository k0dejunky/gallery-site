<?php $title = 'System'; ?>
<?php
// The system page mixes reading (the disk, the queues, the logs) with
// operations that change what every visitor sees or delete files. The
// operations need the 'system_ops' permission, which only the super admin
// holds, so the page only offers the controls the admin may use.
$canOperate = \App\Core\Auth::can('system_ops');

$phpErrors = $phpErrors ?? ['since' => 0, 'lines' => [], 'reviewed_at' => null, 'size' => 0, 'truncated' => false];
$mysqlSlow = $mysqlSlowQueries ?? ['available' => false, 'path' => '', 'total' => 0, 'entries' => [], 'files' => 0];

$diskFreeGb  = $diskFree !== false ? (float) $diskFree / 1073741824 : null;
$diskTotalGb = (!empty($diskTotal) && (float) $diskTotal > 0) ? (float) $diskTotal / 1073741824 : null;
$diskFreePct = ($diskFreeGb !== null && $diskTotalGb !== null && $diskTotalGb > 0)
    ? ($diskFreeGb / $diskTotalGb * 100) : null;
$diskUsedPct = $diskFreePct !== null ? max(0, min(100, 100 - $diskFreePct)) : null;

$appSlowCount    = count($slowQueries);
$mysqlSlowCount  = !empty($mysqlSlow['available']) ? (int) $mysqlSlow['total'] : null;
$phpErrorCount   = (int) $phpErrors['since'];
$migrationsTable = !empty($diagnostics['migrations']['table']);
$migrationsApplied = (int) ($diagnostics['migrations']['applied'] ?? 0);
$migrationsPending = (int) ($diagnostics['migrations']['pending'] ?? 0);

$cronJobsCount = is_array($cronJobs) ? count($cronJobs) : 0;
$cronOkCount   = $cronJobsCount > 0
    ? count(array_filter($cronJobs, static fn (array $j): bool => !empty($j['ok']))) : 0;

$apiOkCount = 0;
$apiBadCount = 0;
$apiOtherCount = 0;
foreach ($apiHealth as $apiRow) {
    $st = (string) ($apiRow['status'] ?? '');
    if ($st === 'ok') {
        $apiOkCount++;
    } elseif ($st === 'bad') {
        $apiBadCount++;
    } else {
        $apiOtherCount++;
    }
}

$dbTablesCount = count($dbTables);
$dbTablesMb = 0.0;
foreach ($dbTables as $tableRow) {
    $dbTablesMb += (float) ($tableRow['size_mb'] ?? 0);
}
?>

<section class="sys-hero" aria-label="System health summary">
    <div class="sys-hero-top">
        <div>
            <p class="sys-hero-kicker">Operations console</p>
            <h2 class="sys-hero-title">System health at a glance</h2>
            <p class="sys-hero-sub">Live service checks and the tools to keep the site running.</p>
        </div>
    </div>

    <?php if ($diskFreePct !== null && $diskFreePct < 10): ?>
        <div class="sys-alert-err">
            <b>Danger:</b> only <?= number_format((float) $diskFreeGb, 1) ?> GB free (<?= number_format((float) $diskFreePct, 1) ?>%).
            Free disk space is critically low — clean up or extend the volume soon.
        </div>
    <?php elseif ($diskFreePct !== null && $diskFreePct < 25): ?>
        <div class="sys-alert-warn">
            <b>Warning:</b> <?= number_format((float) $diskFreeGb, 1) ?> GB free (<?= number_format((float) $diskFreePct, 1) ?>%).
            Consider cleaning up or extending storage.
        </div>
    <?php endif; ?>

    <div class="sys-status-grid">
        <div class="sys-status-tile <?= $diagnostics['db'] ? 'is-ok' : 'is-bad' ?>">
            <span class="sys-status-label">Database</span>
            <strong class="sys-status-value"><?= $diagnostics['db'] ? 'Connected' : 'Unavailable' ?></strong>
            <span class="sys-status-meta"><?= $migrationsTable ? number_format($migrationsApplied) . ' migrations · ' . ($migrationsPending > 0 ? $migrationsPending . ' pending' : 'up to date') : 'Migration table unavailable' ?></span>
        </div>
        <div class="sys-status-tile <?= !$diagnostics['storage'] ? 'is-bad' : (($diskFreePct !== null && $diskFreePct < 25) ? 'is-warn' : 'is-ok') ?>">
            <span class="sys-status-label">Storage</span>
            <strong class="sys-status-value"><?= $diagnostics['storage'] ? 'Writable' : 'Read-only' ?></strong>
            <span class="sys-status-meta"><?= $diskFreeGb !== null ? number_format($diskFreeGb, 1) . ' GB free' . ($diskUsedPct !== null ? ' · ' . number_format($diskUsedPct, 0) . '% used' : '') : 'Disk usage unknown' ?></span>
        </div>
        <div class="sys-status-tile <?= $diagnostics['smtp'] ? 'is-ok' : 'is-warn' ?>">
            <span class="sys-status-label">SMTP</span>
            <strong class="sys-status-value"><?= $diagnostics['smtp'] ? 'Configured' : 'Not configured' ?></strong>
            <span class="sys-status-meta"><?= $diagnostics['smtp'] ? 'Admin mail configured' : 'Check SMTP settings' ?></span>
        </div>
        <div class="sys-status-tile <?= $migrationsPending > 0 ? 'is-warn' : 'is-ok' ?>">
            <span class="sys-status-label">Migrations</span>
            <strong class="sys-status-value"><?= $migrationsPending > 0 ? $migrationsPending . ' pending' : 'Up to date' ?></strong>
            <span class="sys-status-meta"><?= $migrationsTable ? number_format($migrationsApplied) . ' applied' : 'Table unavailable' ?></span>
        </div>
        <div class="sys-status-tile <?= $phpErrorCount > 0 ? 'is-bad' : 'is-ok' ?>">
            <span class="sys-status-label">PHP errors</span>
            <strong class="sys-status-value"><?= $phpErrorCount > 0 ? number_format($phpErrorCount) . ' new' : 'None new' ?></strong>
            <span class="sys-status-meta"><?= !empty($phpErrors['reviewed_at']) ? 'Reviewed ' . e((string) $phpErrors['reviewed_at']) : 'Never reviewed' ?></span>
        </div>
        <div class="sys-status-tile <?= $appSlowCount > 0 ? 'is-warn' : 'is-ok' ?>">
            <span class="sys-status-label">Slow queries</span>
            <strong class="sys-status-value"><?= number_format($appSlowCount) ?> app</strong>
            <span class="sys-status-meta"><?= $mysqlSlowCount !== null ? number_format($mysqlSlowCount) . ' MySQL slow log' : 'MySQL slow log unavailable' ?></span>
        </div>
    </div>
</section>

<nav class="adm-jump" aria-label="Jump to section">
    <span class="adm-jump-label">Sections</span>
    <a href="#sys-overview">Overview</a>
    <a href="#sys-health">Health &amp; logs</a>
    <a href="#sys-operations">Operations</a>
    <a href="#sys-storage">Storage &amp; data</a>
    <a href="#sys-security">Security</a>
</nav>

<!-- ============================================================ Overview -->
<section class="adm-section" id="sys-overview">
    <div class="adm-section-head">
        <h2>Overview</h2>
        <p>Revenue, memberships and visitor growth over the last six months.</p>
    </div>
    <div class="sys-grid">
        <div class="sys-card sys-span-2">
            <h2>Traffic &amp; revenue</h2>
            <?php $fin = $analytics['finance']; $tr = $analytics['traffic']; ?>
            <div class="sys-kpi-row">
                <div class="sys-kpi">
                    <span class="sys-kpi-label">Revenue MTD</span>
                    <strong class="sys-kpi-value">$<?= number_format((float) $fin['mtd_revenue'], 2) ?></strong>
                </div>
                <div class="sys-kpi">
                    <span class="sys-kpi-label">Revenue 12 months</span>
                    <strong class="sys-kpi-value">$<?= number_format((float) $fin['total_12mo'], 2) ?></strong>
                </div>
                <div class="sys-kpi">
                    <span class="sys-kpi-label">Active members</span>
                    <strong class="sys-kpi-value"><?= number_format((int) $analytics['plans']['total_members']) ?></strong>
                </div>
                <div class="sys-kpi">
                    <span class="sys-kpi-label">Gallery views (30d)</span>
                    <strong class="sys-kpi-value"><?= number_format((int) $tr['views'][count($tr['views']) - 1]) ?></strong>
                </div>
                <div class="sys-kpi">
                    <span class="sys-kpi-label">Unique viewers (30d)</span>
                    <strong class="sys-kpi-value"><?= number_format((int) $tr['uniques'][count($tr['uniques']) - 1]) ?></strong>
                </div>
                <div class="sys-kpi">
                    <span class="sys-kpi-label">New galleries (30d)</span>
                    <strong class="sys-kpi-value"><?= number_format((int) $tr['new_galleries'][count($tr['new_galleries']) - 1]) ?></strong>
                </div>
            </div>
            <div class="sys-chart-grid">
                <div class="sys-chart-tile">
                    <p class="sys-chart-label">Revenue per month</p>
                    <?= \App\Core\Charts::bars($fin['labels'], $fin['revenue'], 340, 110, '#16a34a', '$%.0f') ?>
                </div>
                <div class="sys-chart-tile">
                    <p class="sys-chart-label">New paid subscriptions per month</p>
                    <?= \App\Core\Charts::bars($fin['labels'], $fin['new_paid'], 340, 110, '#2563eb', '%d') ?>
                </div>
                <div class="sys-chart-tile">
                    <p class="sys-chart-label">Gallery views per month</p>
                    <?= \App\Core\Charts::bars($tr['labels'], $tr['views'], 340, 110, '#6d2ea8', '%s') ?>
                </div>
                <div class="sys-chart-tile">
                    <p class="sys-chart-label">Unique viewers per month</p>
                    <?= \App\Core\Charts::bars($tr['labels'], $tr['uniques'], 340, 110, '#d946ef', '%s') ?>
                </div>
                <div class="sys-chart-tile">
                    <p class="sys-chart-label">New galleries per month</p>
                    <?= \App\Core\Charts::bars($tr['labels'], $tr['new_galleries'], 340, 110, '#0ea5e9', '%d') ?>
                </div>
                <div class="sys-chart-tile sys-chart-tile-pie">
                    <p class="sys-chart-label">Members by tier</p>
                    <?= \App\Core\Charts::pie(array_values(array_map(
                        static fn (string $tier, array $t): array => ['label' => $tier . ' (' . $t['members'] . ')', 'value' => $t['members'], 'color' => ['#6d2ea8', '#2563eb', '#16a34a'][min((int) $t['level'] - 1, 2)]],
                        array_keys($analytics['plans']['by_tier']),
                        array_values($analytics['plans']['by_tier'])
                    )), 180, 140) ?>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================= Health & logs -->
<section class="adm-section" id="sys-health">
    <div class="adm-section-head">
        <h2>Health &amp; logs</h2>
        <p>Service diagnostics, API probes, PHP errors and slow-query reports.</p>
    </div>
    <div class="sys-grid">
        <div class="sys-card" id="sys-diagnostics">
            <h2>Operational diagnostics</h2>
            <table>
                <tr><th>Database</th><td class="<?= $diagnostics['db'] ? 'sys-ok' : 'sys-bad' ?>"><?= $diagnostics['db'] ? 'connected' : 'unavailable' ?></td></tr>
                <tr><th>Storage writable</th><td class="<?= $diagnostics['storage'] ? 'sys-ok' : 'sys-bad' ?>"><?= $diagnostics['storage'] ? 'yes' : 'no' ?></td></tr>
                <tr><th>SMTP configured</th><td><?= $diagnostics['smtp'] ? 'yes' : 'no' ?></td></tr>
                <tr><th>PayPal</th><td><?= $diagnostics['paypal']['configured'] ? 'configured' : 'not configured' ?><?= $diagnostics['paypal']['enabled'] ? ' / enabled' : '' ?></td></tr>
                <tr><th>Migrations</th><td><?= $migrationsTable ? number_format($migrationsApplied) . ' applied, ' . number_format($migrationsPending) . ' pending' : 'table unavailable' ?></td></tr>
            </table>
            <form class="sys-actions" method="post" action="<?= url('/admin/system/smtp-test') ?>">
                <?= csrf_field() ?>
                <button class="btn" type="submit">Test SMTP</button>
                <span class="muted">Send a test email to <?= e(\App\Core\Mailer::adminEmail() ?: '(no admin email)') ?></span>
            </form>
        </div>

        <div class="sys-card" id="sys-ai">
            <h2>AI (Ollama)</h2>
            <table>
                <tr><th>Server</th><td class="<?= $ai['ollama_up'] ? 'sys-ok' : 'sys-bad' ?>"><?= $ai['ollama_up'] ? 'up' : 'down (watchdog restarts it)' ?></td></tr>
                <tr><th>Base model</th><td><?= e(\App\Core\ChatAi::BASE_MODEL) ?> — <?= $ai['base_ok'] ? '<span class="sys-ok">installed</span>' : '<span class="sys-bad">missing</span>' ?></td></tr>
                <tr><th>Fine-tuned model</th><td><?= $ai['fine_tuned'] ? e($ai['fine_tuned']) : '<span class="sys-bad">none installed</span>' ?>
                    <?php if ($ai['fine_tuned_healthy'] === true): ?><span class="sys-ok"> · healthy</span>
                    <?php elseif ($ai['fine_tuned_healthy'] === false): ?><span class="sys-bad"> · broken (chat uses base)</span>
                    <?php else: ?><a href="<?= e(url('/admin/system') . '?ai_check=1') ?>" class="muted"> · run the model check</a><?php endif; ?>
                </td></tr>
                <tr><th>Models</th><td class="muted"><?= e(implode(', ', $ai['models']) ?: '—') ?></td></tr>
                <?php if (!empty($ai['finetuned_meta'])): ?>
                <tr><th>Last adapter</th><td class="muted"><?= (int) ($ai['finetuned_meta']['pair_count'] ?? 0) ?> pairs · trained <?= e((string) ($ai['finetuned_meta']['trained_at'] ?? '')) ?>
                    <?php if (!empty($ai['finetuned_meta']['rebuild_error'])): ?><span class="sys-bad"> · rebuild error: <?= e((string) $ai['finetuned_meta']['rebuild_error']) ?></span><?php endif; ?>
                </td></tr>
                <?php endif; ?>
            </table>
            <?php if ($canOperate): ?><form class="sys-actions" method="post" action="<?= url('/admin/system/ai-rebuild') ?>">
                <?= csrf_field() ?>
                <button class="btn" type="submit">Rebuild fine-tuned model</button>
                <span class="muted">Re-applies the installed LoRA adapter to the base model and smoke-tests it.</span>
            </form><?php endif; ?>
        </div>

        <details class="sys-card sys-span-2" id="php-errors"<?= $phpErrorCount > 0 ? ' open' : '' ?>>
            <summary>
                <h2>PHP errors</h2>
                <span class="collapsible-meta"><?= $phpErrorCount > 0 ? $phpErrorCount . ' new' : 'none new' ?> · <?= (int) $phpErrors['size'] ?> bytes logged</span>
            </summary>
            <p class="muted sys-80-mb-sm">
                Newest fatal / parse errors from <code>storage/logs/php-error.log</code>.
                <?php if (!empty($phpErrors['reviewed_at'])): ?>
                    Last reviewed <?= e((string) $phpErrors['reviewed_at']) ?>.
                <?php else: ?>
                    Never reviewed.
                <?php endif; ?>
            </p>
            <?php if (empty($phpErrors['lines'])): ?>
                <p class="sys-ok">No PHP fatal or parse errors in the log.</p>
            <?php else: ?>
                <?php if (!empty($phpErrors['truncated'])): ?>
                    <p class="muted sys-80">Showing the newest errors only.</p>
                <?php endif; ?>
                <pre tabindex="0" class="u-fs-075 sys-log-box"><?php
                    foreach (array_slice($phpErrors['lines'], -10) as $phpLine) {
                        echo e($phpLine), "\n";
                    }
                ?></pre>
                <?php if ($phpErrorCount > 0): ?>
                    <form method="post" action="<?= url('/admin/system/php-errors/ack') ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm">Mark as reviewed</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </details>

        <details class="sys-card sys-span-2" id="api-health">
            <summary>
                <h2>API health</h2>
                <span class="collapsible-meta"><?= $apiOkCount ?> ok · <?= $apiBadCount ?> failed · <?= $apiOtherCount ?> untested / not configured</span>
            </summary>
            <table class="sys-api-table sys-input-full">
                <thead>
                    <tr><th class="ap-integ-col u-left">Integration</th><th class="ap-status-col u-left">Status</th><th class="ap-summary-col u-left">Detail</th><th class="ap-test-col"></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($apiHealth as $api): ?>
                        <tr>
                            <td class="ap-integ-col"><?= e((string) $api['label']) ?></td>
                            <td class="ap-status-col">
                                <?php if ($api['status'] === 'ok'): ?>
                                    <span class="sys-ok">&#10003; ok</span>
                                <?php elseif ($api['status'] === 'bad'): ?>
                                    <span class="sys-bad">&#9888; failed</span>
                                <?php elseif ($api['status'] === 'none'): ?>
                                    <span class="muted">not configured</span>
                                <?php else: ?>
                                    <span class="muted">untested</span>
                                <?php endif; ?>
                            </td>
                            <td class="ap-summary-col muted u-fs-078"><?= e((string) $api['summary']) ?></td>
                            <td class="ap-test-col">
                                <form class="inline" method="post" action="<?= url('/admin/system/api-test/' . rawurlencode((string) $api['id'])) ?>">
                                    <?= csrf_field() ?>
                                    <button class="btn btn-sm" type="submit">Test</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="sys-actions">
                <form class="inline" method="post" action="<?= url('/admin/system/api-test/all') ?>">
                    <?= csrf_field() ?>
                    <button class="btn" type="submit">Test all APIs</button>
                </form>
            </div>
            <p class="muted sys-75-mt-lh">
                Live probes run only when a test button is pressed and are cached in
                <code>storage/logs/api_health.json</code>. X/Reddit use the Auto Poster credentials, PayPal probes the
                enabled processor, mail sends a probe message over SMTP, and the offsite row reflects the last backup sync.
            </p>
        </details>

        <!-- Application slow queries: from the app's own >1s instrumentation -->
        <details class="sys-card sys-span-2" id="sys-app-slow-queries">
            <summary>
                <h2>Application slow queries</h2>
                <span class="collapsible-meta"><?= count($slowQueries) ?> over 1s</span>
            </summary>
            <?php if (empty($slowQueries)): ?>
                <p class="sys-ok">No application slow queries over 1 second.</p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Seconds</th><th>At</th><th>Query</th></tr></thead>
                    <tbody>
                        <?php foreach (array_slice($slowQueries, 0, 50) as $sq): ?>
                            <tr>
                                <td class="sys-bad sys-nowrap"><?= (float) $sq['seconds'] ?>s</td>
                                <td class="sys-nowrap"><?= e((string) $sq['at']) ?></td>
                                <td><code class="u-fs-075"><?= e((string) $sq['sql']) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <p class="muted sys-80-mt-sm">Queries slower than 1 second from the app's database layer are logged to <code>storage/logs/slow-queries.json</code> (last 50) and the server error log as <code>[db-slow]</code>.</p>
        </details>

        <!-- MySQL server slow queries: from MySQL's own slow log, unfiltered -->
        <details class="sys-card sys-span-2" id="sys-mysql-slow-queries">
            <summary>
                <h2>MySQL server slow queries</h2>
                <span class="collapsible-meta">
                    <?php if (!empty($mysqlSlow['available'])): ?>
                        <?= number_format((int) $mysqlSlow['total']) ?> entr<?= (int) $mysqlSlow['total'] === 1 ? 'y' : 'ies' ?><?= (int) $mysqlSlow['files'] > 1 ? ' · with rotated logs' : '' ?><?php if (!empty($mysqlSlow['entries'][0]['at'])): ?> · newest <?= e((string) $mysqlSlow['entries'][0]['at']) ?> UTC<?php endif; ?>
                    <?php else: ?>
                        unavailable
                    <?php endif; ?>
                </span>
            </summary>
            <?php if (empty($mysqlSlow['available'])): ?>
                <p class="muted">Could not read the MySQL slow log<?= !empty($mysqlSlow['path']) ? ' at <code>' . e((string) $mysqlSlow['path']) . '</code>' : '' ?>. Check that the web user can read the slow log and that <code>slow_query_log</code> is on.</p>
            <?php elseif (empty($mysqlSlow['entries'])): ?>
                <p class="sys-ok">The MySQL slow log has no entries.</p>
            <?php else: ?>
                <p class="muted sys-80-mb-sm">Read directly from MySQL's slow log (<code><?= e((string) $mysqlSlow['path']) ?></code>) — unfiltered, so backups and maintenance queries are included alongside application queries.</p>
                <div class="sys-slow-table-wrap">
                    <table class="sys-slow-table">
                        <thead><tr><th>When (UTC)</th><th>Seconds</th><th>Rows examined</th><th>User</th><th>Query</th></tr></thead>
                        <tbody>
                            <?php foreach ($mysqlSlow['entries'] as $msq): ?>
                                <tr>
                                    <td class="sys-nowrap"><?= e((string) $msq['at']) ?></td>
                                    <td class="sys-bad sys-nowrap"><?= number_format((float) $msq['seconds'], 2) ?>s</td>
                                    <td><?= number_format((int) $msq['rows_examined']) ?></td>
                                    <td><?= e((string) $msq['user']) ?></td>
                                    <td><code class="u-fs-075"><?= e((string) $msq['sql']) ?></code></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ((int) $mysqlSlow['total'] > count($mysqlSlow['entries'])): ?>
                    <p class="muted sys-80-mt-sm">Showing the newest <?= number_format(count($mysqlSlow['entries'])) ?> of <?= number_format((int) $mysqlSlow['total']) ?> entries.</p>
                <?php endif; ?>
            <?php endif; ?>
        </details>
    </div>
</section>

<!-- ========================================================== Operations -->
<section class="adm-section" id="sys-operations">
    <div class="adm-section-head">
        <h2>Operations</h2>
        <p>Site switches, background job queues and scheduled tasks.</p>
    </div>
    <div class="sys-grid">
        <!-- Maintenance mode + housekeeping -->
        <div class="sys-card sys-span-2" id="sys-site">
            <h2>Site status</h2>
            <div class="sys-mode-grid">
                <div class="sys-mode-tile">
                    <div class="sys-mode-head">
                        <h3>Maintenance mode</h3>
                        <span class="sys-badge <?= !empty($maintenance) ? 'sys-badge-bad' : 'sys-badge-ok' ?>"><?= !empty($maintenance) ? 'On' : 'Live' ?></span>
                    </div>
                    <p class="sys-mode-copy"><?= !empty($maintenance) ? 'Visitors see a downtime page; staff can still browse.' : 'The site is live for everyone.' ?></p>
                    <?php if (!empty($maintenance)): ?>
                        <?php if ($canOperate): ?><form class="sys-actions" method="post" action="<?= url('/admin/system/maintenance') ?>">
                            <?= csrf_field() ?><input type="hidden" name="mode" value="off">
                            <button class="btn" type="submit">Turn off maintenance mode</button>
                        </form><?php endif; ?>
                    <?php else: ?>
                        <?php if ($canOperate): ?><form class="sys-actions" method="post" action="<?= url('/admin/system/maintenance') ?>"
                              data-confirm="Take the site down for everyone except staff?">
                            <?= csrf_field() ?><input type="hidden" name="mode" value="on">
                            <button class="btn btn-danger" type="submit">Enable maintenance mode</button>
                        </form><?php endif; ?>
                    <?php endif; ?>
                </div>

                <div class="sys-mode-tile">
                    <div class="sys-mode-head">
                        <h3>18+ age gate</h3>
                        <span class="sys-badge <?= $ageGateEnabled ? 'sys-badge-ok' : 'sys-badge-warn' ?>"><?= $ageGateEnabled ? 'On' : 'Off' ?></span>
                    </div>
                    <p class="sys-mode-copy">Guests must confirm they are 18 or older once per session before browsing; logged-in members are never gated.</p>
                    <?php if ($canOperate): ?><form class="sys-actions" method="post" action="<?= url('/admin/system/age-gate') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="enabled" value="<?= $ageGateEnabled ? '0' : '1' ?>">
                        <button class="btn<?= $ageGateEnabled ? '' : ' btn-outline' ?>" type="submit">
                            <?= $ageGateEnabled ? 'Turn off age gate' : 'Turn on age gate' ?>
                        </button>
                    </form><?php endif; ?>
                </div>

                <div class="sys-mode-tile">
                    <div class="sys-mode-head">
                        <h3>Scheduled housekeeping</h3>
                        <?php $cronStateLabel = ($cronAgeMin === null) ? 'Never run' : (($cronAgeMin > 45) ? 'Last run ' . (int) $cronAgeMin . ' min ago' : 'Last run ' . (int) $cronAgeMin . ' min ago'); ?>
                        <span class="sys-badge <?= ($cronAgeMin === null || $cronAgeMin > 45) ? 'sys-badge-warn' : 'sys-badge-ok' ?>"><?= e($cronStateLabel) ?></span>
                    </div>
                    <p class="sys-mode-copy">
                        Expires overdue subscriptions, removes staging folders idle 72h+, keeps the
                        <?= (int) $retention ?> newest backups, and snapshots storage usage.
                        Cron endpoint: <b><?= $cronKeySet ? 'configured ✓' : 'GALLERY_CRON_KEY missing in .env' ?></b>
                    </p>
                    <div class="sys-actions">
                        <form class="inline" method="post" action="<?= url('/admin/system/housekeeping') ?>">
                            <?= csrf_field() ?>
                            <button class="btn" type="submit">Run housekeeping now</button>
                        </form>
                        <form class="inline" method="post" action="<?= url('/admin/system/paypal-reconcile') ?>">
                            <?= csrf_field() ?>
                            <button class="btn" type="submit">Run PayPal reconciliation now</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- Video export queue -->
        <div class="sys-card">
            <h2>Background jobs</h2>
            <table>
                <tr><th>Export worker</th><td class="<?= $exportQueue['service_active'] ? 'sys-ok' : 'sys-bad' ?>"><?= $exportQueue['service_active'] ? 'installed' : 'not installed' ?></td></tr>
                <tr><th>Queued</th><td class="<?= $exportQueue['queued'] ? 'sys-bad' : 'sys-ok' ?>"><?= (int) $exportQueue['queued'] ?></td></tr>
                <tr><th>Running</th><td class="<?= $exportQueue['running'] ? '' : 'sys-ok' ?>"><?= (int) $exportQueue['running'] ?><?= $exportQueue['stale'] ? ' <span class="sys-bad">(' . (int) $exportQueue['stale'] . ' stale)</span>' : '' ?></td></tr>
                <tr><th>Completed</th><td><?= (int) $exportQueue['completed'] ?></td></tr>
                <tr><th>Failed</th><td class="<?= $exportQueue['failed'] ? 'sys-bad' : 'sys-ok' ?>"><?= (int) $exportQueue['failed'] ?></td></tr>
                <tr><th>Last export</th><td class="muted"><?= $exportQueue['latest'] ? e((string) $exportQueue['latest']) : 'never' ?></td></tr>
            </table>
        </div>

        <!-- Photo edit queue -->
        <div class="sys-card">
            <h2>Photo edit queue</h2>
            <table>
                <tr><th>Edit worker</th><td class="<?= $photoEditQueue['service_active'] ? 'sys-ok' : 'sys-bad' ?>"><?= $photoEditQueue['service_active'] ? 'installed' : 'not installed' ?></td></tr>
                <tr><th>Queued</th><td class="<?= $photoEditQueue['queued'] ? 'sys-bad' : 'sys-ok' ?>"><?= (int) $photoEditQueue['queued'] ?></td></tr>
                <tr><th>Running</th><td><?= (int) $photoEditQueue['running'] ?></td></tr>
                <tr><th>Completed</th><td><?= (int) $photoEditQueue['completed'] ?></td></tr>
                <tr><th>Failed</th><td class="<?= $photoEditQueue['failed'] ? 'sys-bad' : 'sys-ok' ?>"><?= (int) $photoEditQueue['failed'] ?></td></tr>
                <tr><th>Last edit</th><td class="muted"><?= $photoEditQueue['latest'] ? e((string) $photoEditQueue['latest']) : 'never' ?></td></tr>
            </table>
        </div>

        <!-- Cron jobs -->
        <details class="sys-card sys-span-2" id="sys-tasks">
            <summary>
                <h2>Scheduled tasks (cron)</h2>
                <span class="collapsible-meta"><?= $cronJobsCount === 0 ? 'no cron jobs detected' : (int) $cronOkCount . ' of ' . $cronJobsCount . ' healthy' ?></span>
            </summary>
            <?php if (empty($cronJobs)): ?>
                <p class="muted sys-mt-sm-85">
                    No scheduled-task log files found. Install the cron entries from
                    <code>docs/MIGRATION.md</code> (gallery-housekeeping, gallery-autopost,
                    gallery-backup, gallery-restore-drill) and they will appear here.
                </p>
            <?php else: ?>
                <?php
                    $cronCardJobs = [
                        'web-analytics'  => ['Web analytics', 'Fold the Apache access logs into the web_stats_* tables (yesterday is re-read until logrotate retires it)'],
                        'housekeeping'   => ['Housekeeping', 'Expire overdue subscriptions, purge stale staging dirs, prune old backups, snapshot storage'],
                        'autopost'       => ['Auto-poster', 'Publish queued auto-posts to X/Reddit once their scheduled time passes'],
                        'paypal-reconcile' => ['PayPal reconciliation', 'Auto-approve paid PayPal memberships by confirming their status with PayPal'],
                        'daily-chat'     => ['Daily chat', 'Deliver scheduled daily chat broadcasts to chat-eligible members'],
                        'backup'         => ['Backup', 'Monthly full DB + media archive (day of month), split into 4 GB parts and synced offsite'],
                        'db-dump'        => ['DB dump (daily)', 'Small daily database snapshot so the DB stays recoverable between monthly full backups'],
                        'restore-drill'  => ['Restore drill', 'Restore a recent backup into a scratch DB to prove backups are restorable'],
                    ];
                    $cronCardStates = [];
                    foreach ($cronJobs as $cronJob) {
                        $cronCardStates[$cronJob['id']] = $cronJob;
                    }
                    $cronMinFields = [
                        'web-analytics'  => 'cron_web_analytics_min',
                        'housekeeping'   => 'cron_housekeeping_min',
                        'autopost'       => 'cron_autopost_min',
                        'paypal-reconcile' => 'cron_paypal_reconcile_min',
                        'daily-chat'     => 'cron_daily_chat_min',
                    ];
                ?>
                <div class="cron-card-grid">
                    <?php foreach ($cronCardJobs as $cronCardId => $cronCard): ?>
                        <?php $cronState = $cronCardStates[$cronCardId] ?? null; ?>
                        <div class="cron-card">
                            <h3><?= e($cronCard[0]) ?></h3>
                            <p class="cron-desc"><?= e($cronCard[1]) ?></p>
                            <?php if ($cronState): ?>
                                <div class="cron-meta">
                                    <b><?= e((string) $cronState['id']) ?></b> &middot;
                                    <?= $cronState['lastRun']
                                        ? 'last run ' . e((string) $cronState['lastAgo'])
                                        : 'never run' ?>
                                    &middot;
                                    <?php if ($cronState['ok']): ?>
                                        <b class="sys-ok">&#10003; ok</b>
                                    <?php else: ?>
                                        <b class="sys-bad">&#9888; <?= $cronState['lastRun'] ? 'stale / failed' : 'not run' ?></b>
                                    <?php endif; ?>
                                    <?php if (!empty($cronState['note'])): ?>
                                        <br><span class="muted"><?= e((string) $cronState['note']) ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($cronScheduleIsSuper)): ?>
                                <form method="post" action="<?= url('/admin/system/cron-schedule/' . e($cronCardId)) ?>">
                                    <?= csrf_field() ?>
                                    <div class="cron-fields">
                                        <?php if (isset($cronMinFields[$cronCardId])): ?>
                                            every
                                            <input type="number" name="<?= e($cronMinFields[$cronCardId]) ?>"
                                                   min="<?= $cronCardId === 'web-analytics' ? 5 : 1 ?>" max="1440"
                                                   value="<?php
                                                        $cronSchedKey = ['daily-chat' => 'daily_chat', 'web-analytics' => 'web_analytics'][$cronCardId] ?? $cronCardId;
                                                        $cronDefaultMin = ['web-analytics' => 60, 'housekeeping' => 15, 'autopost' => 1, 'paypal-reconcile' => 5, 'daily-chat' => 5];
                                                        echo (int) ($cronSchedule[$cronSchedKey]['every_minutes'] ?? $cronDefaultMin[$cronCardId]);
                                                   ?>"
                                                   aria-label="<?= e($cronCard[0]) ?> interval in minutes">
                                            <span class="muted">min</span>
                                        <?php elseif ($cronCardId === 'backup'): ?>
                                            monthly on the
                                            <input type="number" name="cron_backup_day" min="1" max="28"
                                                   value="<?= (int) ($cronSchedule['backup']['day_of_month'] ?? 1) ?>" class="sys-w-34"
                                                   aria-label="Backup day of month">
                                            at
                                            <input type="number" name="cron_backup_hour" min="0" max="23"
                                                   value="<?= (int) ($cronSchedule['backup']['hour'] ?? 3) ?>" class="sys-w-34"
                                                   aria-label="Backup hour">
                                            :
                                            <input type="number" name="cron_backup_minute" min="0" max="59"
                                                   value="<?= (int) ($cronSchedule['backup']['minute'] ?? 0) ?>" class="sys-w-34"
                                                   aria-label="Backup minute">
                                        <?php elseif ($cronCardId === 'db-dump'): ?>
                                            daily at
                                            <input type="number" name="cron_db_dump_hour" min="0" max="23"
                                                   value="<?= (int) ($cronSchedule['db_dump']['hour'] ?? 4) ?>" class="sys-w-34"
                                                   aria-label="DB dump hour">
                                            :
                                            <input type="number" name="cron_db_dump_minute" min="0" max="59"
                                                   value="<?= (int) ($cronSchedule['db_dump']['minute'] ?? 0) ?>" class="sys-w-34"
                                                   aria-label="DB dump minute">
                                        <?php elseif ($cronCardId === 'restore-drill'): ?>
                                            <select name="cron_drill_dow" aria-label="Restore drill day of week">
                                                <?php $cronDow = (int) ($cronSchedule['restore-drill']['dow'] ?? 0); ?>
                                                <?php foreach ([0=>'Sunday',1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday'] as $cronD => $cronLabel): ?>
                                                    <option value="<?= $cronD ?>"<?= $cronD === $cronDow ? ' selected' : '' ?>><?= $cronLabel ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            at
                                            <input type="number" name="cron_drill_hour" min="0" max="23"
                                                   value="<?= (int) ($cronSchedule['restore-drill']['hour'] ?? 4) ?>" class="sys-w-34"
                                                   aria-label="Restore drill hour">
                                            :
                                            <input type="number" name="cron_drill_minute" min="0" max="59"
                                                   value="<?= (int) ($cronSchedule['restore-drill']['minute'] ?? 0) ?>" class="sys-w-34"
                                                   aria-label="Restore drill minute">
                                        <?php endif; ?>
                                    </div>
                                    <button class="btn cron-save" type="submit">Save &amp; apply</button>
                                </form>
                                <p class="muted sys-72-m0">
                                    Writes <code>storage/cron/schedules.json</code> and applies to
                                    <code>/etc/cron.d/</code>, restarting the worker services.
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </details>
    </div>
</section>

<!-- ======================================================= Storage & data -->
<section class="adm-section" id="sys-storage">
    <div class="adm-section-head">
        <h2>Storage &amp; data</h2>
        <p>Media variants, duplicate galleries, backups, database health and exports.</p>
    </div>
    <div class="sys-grid">
        <div class="sys-card" id="sys-media">
            <h2>Media thumbnails</h2>
            <?php if ($variants['running']): ?>
                <p><b class="is-warn">Regeneration in progress… refresh to update.</b></p>
            <?php endif; ?>
            <p class="muted u-fs-085">
                <?= number_format((int) $variants['total']) ?> media items ·
                missing thumbs: <b class="<?= $variants['missing_thumb'] ? 'sys-bad' : 'sys-ok' ?>"><?= number_format((int) $variants['missing_thumb']) ?></b> ·
                missing web copies: <b class="<?= $variants['missing_web'] ? 'sys-bad' : 'sys-ok' ?>"><?= number_format((int) $variants['missing_web']) ?></b> ·
                originals gone: <b class="<?= $variants['broken'] ? 'sys-bad' : 'sys-ok' ?>"><?= number_format((int) $variants['broken']) ?></b>
            </p>
            <?php if ($canOperate): ?><form class="sys-actions" method="post" action="<?= url('/admin/system/variants') ?>">
                <?= csrf_field() ?>
                <button class="btn" type="submit"<?= !empty($variants['running']) ? ' disabled' : '' ?>>Regenerate missing</button>
            </form><?php endif; ?>
            <?php if (!empty($storageTrend['gb'])): ?>
                <h3 class="u-mt-1">Storage growth (GB)</h3>
                <?= \App\Core\Charts::sparkline($storageTrend['gb'], 300, 48, '#0ea5e9') ?>
                <p class="muted sys-80-mt-xs">
                    <?= e((string) reset($storageTrend['gb'])) ?> GB → <b><?= e((string) end($storageTrend['gb'])) ?> GB</b>
                    over last <?= count($storageTrend['gb']) ?> day(s)
                </p>
            <?php endif; ?>
        </div>

        <div class="sys-card">
            <h2>Duplicate galleries</h2>
            <?php $dup = $duplicateReport ?? []; ?>
            <?php $dupExact = $dup['exact'] ?? []; ?>
            <?php $dupRedundant = 0; foreach ($dupExact as $g) { $dupRedundant += max(0, count($g['galleries']) - 1); } ?>
            <p class="muted u-fs-085">
                Galleries that reference the same media under different names (re-imports).
                Scanned <?= e((string) ($dup['scanned_at'] ?? 'never')) ?> ·
                <?= count($dupExact) ?> identical group<?= count($dupExact) === 1 ? '' : 's' ?> ·
                <?= $dupRedundant ?> redundant gallery<?= $dupRedundant === 1 ? '' : 's' ?> ·
                <?= count($dup['near'] ?? []) ?> near-duplicate pair<?= count($dup['near'] ?? []) === 1 ? '' : 's' ?>.
            </p>
            <?php if ($dupExact !== []): ?>
                <ul class="sys-list">
                    <?php foreach (array_slice($dupExact, 0, 6) as $g): ?>
                        <li class="u-fs-085">
                            <?php foreach ($g['galleries'] as $i => $gg): ?>
                                <?= $i > 0 ? ' <span class="muted">vs</span> ' : '' ?>
                                <a href="<?= url('/admin/galleries/' . (int) $gg['id']) ?>"><?= e((string) $gg['title']) ?></a>
                            <?php endforeach; ?>
                            <span class="muted">(<?= (int) $g['photos'] ?> photos)</span>
                        </li>
                    <?php endforeach; ?>
                    <?php if (count($dupExact) > 6): ?>
                        <li class="muted u-fs-085">… and <?= count($dupExact) - 6 ?> more group<?= count($dupExact) - 6 === 1 ? '' : 's' ?>.</li>
                    <?php endif; ?>
                </ul>
            <?php else: ?>
                <p class="muted sys-my">No duplicate galleries found.</p>
            <?php endif; ?>
            <form class="sys-actions" method="post" action="<?= url('/admin/system/duplicates/scan') ?>">
                <?= csrf_field() ?>
                <button class="btn" type="submit">Scan now</button>
            </form>
            <p class="muted sys-80-mt-sm">Remove copies from the gallery management page's <b>Duplicate galleries</b> section (soft-delete; shared media is preserved). A summary is also emailed weekly when duplicates exist.</p>
        </div>

        <!-- Backups -->
        <div class="sys-card sys-span-2">
            <h2>Backups</h2>
            <?php if (!empty($backupFailure)): ?>
                <p class="sys-alert-err-inline">
                    <b>Last run failed:</b> <?= e((string) $backupFailure) ?>
                </p>
            <?php endif; ?>
            <?php if (!empty($lastSync)): ?>
                <p class="sys-85-my">
                    Last archive: <code><?= e((string) $lastSync['file'] ?? '') ?></code>
                    at <?= e((string) $lastSync['at'] ?? '') ?>
                    — verify ✓, offsite copy
                    <?php if ((int) ($lastSync['sync_rc'] ?? -1) === 0): ?>
                        <b class="sys-ok-text">synced ✓</b>
                    <?php else: ?>
                        <b class="is-warn">not configured / rc=<?= (int) $lastSync['sync_rc'] ?></b>
                    <?php endif; ?>
                    (BACKUP_SYNC_CMD)
                </p>
            <?php endif; ?>
            <form class="sys-actions" method="post" action="<?= url('/admin/system/backup') ?>">
                <?= csrf_field() ?>
                <button class="btn" type="submit"<?= !empty($backupRunning) ? ' disabled' : '' ?>>Create backup now</button>
                <?php if (!empty($backupRunning)): ?>
                    <b class="is-warn">Backup in progress… refresh to update.</b>
                <?php else: ?>
                    <span class="muted">Database + uploaded media (.tar.gz, split into 4 GB parts for parallel offsite sync)</span>
                <?php endif; ?>
            </form>
            <?php if (!empty($backups)): ?>
                <div class="sys-table-scroll">
                    <table class="u-mt-075">
                        <thead><tr><th>File</th><th>Size</th><th>Created</th><th><span class="adm-sr-only">Actions</span></th></tr></thead>
                        <tbody>
                            <?php foreach ($backups as $backup): ?>
                                <tr>
                                    <td><code><?= e($backup['name']) ?></code></td>
                                    <td><?= number_format($backup['size'] / 1048576, 1) ?> MB<?= !empty($backup['parts']) ? ' <span class="muted">(' . (int) $backup['parts'] . ' parts)</span>' : '' ?></td>
                                    <td><?= e(tzdate('Y-m-d H:i', $backup['time'])) ?></td>
                                    <td class="sys-nowrap">
                                        <a class="btn btn-sm" href="<?= url('/admin/system/backups/' . rawurlencode($backup['name'])) ?>">Download</a>
                                        <?php if ($canOperate): ?><form class="inline" method="post" action="<?= url('/admin/system/backups/' . rawurlencode($backup['name']) . '/delete') ?>"
                                              data-confirm="Delete this backup?">
                                            <?= csrf_field() ?><button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form><?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="muted sys-mt-sm">No backups yet.</p>
            <?php endif; ?>
        </div>

        <!-- Schema health -->
        <div class="sys-card">
            <h2>Schema health</h2>
            <?php if (empty($schemaDiff)): ?>
                <p><span class="sys-ok">&#10003;</span> Live database matches <code>schema.sql</code>.</p>
            <?php else: ?>
                <p><span class="sys-bad">&#9888;</span> Drift detected between <code>schema.sql</code> and the live DB:</p>
                <div class="sys-table-scroll">
                    <table>
                        <?php foreach ($schemaDiff as $table => $info): ?>
                            <tr>
                                <td><code><?= e((string) $table) ?></code></td>
                                <td>
                                    <?php if (!empty($info['missing_table'])): ?>
                                        <span class="sys-bad">missing entirely</span>
                                    <?php else: ?>
                                        <?php if (!empty($info['missing_cols'])): ?>
                                            missing: <span class="sys-bad"><?= e(implode(', ', $info['missing_cols'])) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($info['extra_cols'])): ?>
                                            <?= !empty($info['missing_cols']) ? ' · ' : '' ?>live-only: <?= e(implode(', ', $info['extra_cols'])) ?>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Uploads + exports shortcuts -->
        <div class="sys-card" id="sys-data">
            <h2>Uploads &amp; exports</h2>
            <p class="muted sys-80-mb-sm">Download current data as CSV for spreadsheets and accounting, or clean up uploads and orphaned files.</p>
            <div class="sys-actions">
                <a class="btn" href="<?= url('/admin/abandoned-uploads') ?>">Uploads &amp; Orphans</a>
                <a class="btn" href="<?= url('/admin/export/users') ?>">Users CSV</a>
                <a class="btn" href="<?= url('/admin/export/subscriptions') ?>">Subscriptions CSV</a>
            </div>
            <p class="muted sys-80-mt-sm">Abandoned uploads and orphaned files are handled on the <a href="<?= url('/admin/abandoned-uploads') ?>">Uploads &amp; Orphans</a> page.</p>
        </div>

        <!-- Database tables -->
        <details class="sys-card sys-span-2" id="sys-database">
            <summary>
                <h2>Database tables</h2>
                <span class="collapsible-meta"><?= number_format($dbTablesCount) ?> tables · <?= number_format($dbTablesMb, 1) ?> MB</span>
            </summary>
            <div class="sys-table-scroll sys-table-scroll-lg">
                <table>
                    <thead><tr><th>Table</th><th>Rows</th><th>Size</th><th><span class="adm-sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        <?php foreach ($dbTables as $table): ?>
                            <tr>
                                <td><code><?= e((string) $table['name']) ?></code></td>
                                <td><?= number_format((float) $table['rows']) ?></td>
                                <td><?= e((string) $table['size_mb']) ?> MB</td>
                                <td><?php if ($canOperate): ?><form class="inline" method="post" action="<?= url('/admin/system/db/optimize') ?>">
                                        <?= csrf_field() ?><input type="hidden" name="table" value="<?= e((string) $table['name']) ?>">
                                        <button class="btn btn-sm" type="submit">Optimize</button></form><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($canOperate): ?><form class="sys-actions" method="post" action="<?= url('/admin/system/db/optimize') ?>"
                  data-confirm="Optimize every table? May take a moment.">
                <?= csrf_field() ?><input type="hidden" name="table" value="__all">
                <button class="btn" type="submit">Optimize all</button>
            </form><?php endif; ?>
        </details>
    </div>
</section>

<!-- ============================================================= Security -->
<section class="adm-section" id="sys-security">
    <div class="adm-section-head">
        <h2>Security</h2>
        <p>Recent failed logins and current lockouts.</p>
    </div>
    <div class="sys-grid">
        <div class="sys-card sys-span-2">
            <div class="sys-card-head">
                <h2>Login security</h2>
                <span class="sys-badge <?= $security['fails_hour'] >= 25 ? 'sys-badge-bad' : 'sys-badge-ok' ?>"><?= number_format((int) $security['fails_hour']) ?> failed in the last hour</span>
            </div>
            <p class="muted sys-80-mb-sm">
                Lockout: <?= (int) $security['max_pair'] ?> per account+IP,
                <?= (int) $security['max_ip'] ?> per IP, <?= (int) $security['max_ip'] ?> per account —
                <?= (int) $security['window_min'] ?> min window.
            </p>
            <div class="sys-security-grid">
                <table>
                    <tr><th>Top IPs (24h)</th><th>Fails</th><th>Targeting</th></tr>
                    <?php foreach ($security['top_ips'] as $row): ?>
                        <tr>
                            <td><code><?= e((string) $row['ip']) ?></code></td>
                            <td><?= number_format((int) $row['c']) ?></td>
                            <td class="muted"><?= e((string) $row['emails']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$security['top_ips']): ?><tr><td colspan="3" class="muted">No failures in the last 24h.</td></tr><?php endif; ?>
                </table>
                <table>
                    <tr><th>Targeted accounts (24h)</th><th>Fails</th></tr>
                    <?php foreach ($security['top_emails'] as $row): ?>
                        <tr><td><?= e((string) $row['email']) ?></td><td><?= number_format((int) $row['c']) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$security['top_emails']): ?><tr><td colspan="2" class="muted">None.</td></tr><?php endif; ?>
                </table>
            </div>
            <?php if ($security['locked_pairs'] || $security['locked_ips']): ?>
                <p class="sys-mt-md-85"><b>Currently locked out:</b></p>
                <ul class="sys-list-85">
                    <?php foreach ($security['locked_ips'] as $row): ?>
                        <li>IP <code><?= e((string) $row['ip']) ?></code> — <?= (int) $row['c'] ?> fails</li>
                    <?php endforeach; ?>
                    <?php foreach ($security['locked_pairs'] as $row): ?>
                        <li><?= e((string) $row['email']) ?> from <code><?= e((string) $row['ip']) ?></code> — <?= (int) $row['c'] ?> fails</li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="muted sys-mt-sm">Nothing currently locked out.</p>
            <?php endif; ?>
        </div>
    </div>
</section>
