<?php

namespace App\Models;

use App\Core\Database;

/**
 * Lightweight usage statistics for the admin dashboard: which categories
 * users are viewing and which search terms return nothing (missed searches).
 * Each metric compares the current window against the previous one so the
 * dashboard can show how everything is trending, and can be viewed across
 * several periods (daily, weekly, monthly, yearly or all time).
 */
class Stats
{
    /**
     * Supported trend periods. "days" is the length of each comparison window
     * (current window vs the same length before it); null means all time,
     * which reports totals only (no comparison). "range" is the human label
     * used in the dashboard column headers.
     */
    private const PERIODS = [
        'daily'   => ['label' => 'Daily',   'range' => 'last 24 hours',  'days' => 1],
        'weekly'  => ['label' => 'Weekly',  'range' => 'last 7 days',    'days' => 7],
        'monthly' => ['label' => 'Monthly', 'range' => 'last 30 days',   'days' => 30],
        'yearly'  => ['label' => 'Yearly',  'range' => 'last 12 months', 'days' => 365],
        'all'     => ['label' => 'All time', 'range' => 'all time',      'days' => null],
    ];

    /**
     * The period definitions, exposed to the dashboard so the period selector
     * and column labels share a single source of truth.
     */
    public static function periods(): array
    {
        return self::PERIODS;
    }

    /**
     * Validate a period key, falling back to weekly for anything unknown.
     */
    public static function normalizePeriod(string $period): string
    {
        return isset(self::PERIODS[$period]) ? $period : 'weekly';
    }

    /**
     * Lifetime headline numbers for the dashboard's stat cards: total gallery
     * views, the number of distinct photos in active galleries, the number
     * of non-soft-deleted galleries, and the number of currently active
     * members. Soft-deleted galleries and their (orphaned) photos are
     * excluded so the cards match the dashboard table.
     */
    public static function summary(): array
    {
        $row = Database::run(
            'SELECT
                (SELECT COALESCE(SUM(g.views), 0) FROM galleries g WHERE g.deleted_at IS NULL) AS total_views,
                (SELECT COUNT(*) FROM photos WHERE is_video = 0) AS photos,
                (SELECT COUNT(*) FROM photos WHERE is_video = 1) AS videos,
                (SELECT COUNT(DISTINCT gp.photo_id) FROM gallery_photo gp JOIN galleries g ON g.id = gp.gallery_id JOIN photos p ON p.id = gp.photo_id WHERE g.deleted_at IS NULL AND p.is_video = 0 AND g.published_at IS NOT NULL AND g.published_at > CURRENT_TIMESTAMP) AS queued_photos,
                (SELECT COUNT(DISTINCT gp.photo_id) FROM gallery_photo gp JOIN galleries g ON g.id = gp.gallery_id JOIN photos p ON p.id = gp.photo_id WHERE g.deleted_at IS NULL AND p.is_video = 1 AND g.published_at IS NOT NULL AND g.published_at > CURRENT_TIMESTAMP) AS queued_videos,
                (SELECT COUNT(DISTINCT gp.photo_id) FROM gallery_photo gp JOIN galleries g ON g.id = gp.gallery_id JOIN photos p ON p.id = gp.photo_id WHERE g.deleted_at IS NULL AND p.is_video = 0 AND (g.published_at IS NULL OR g.published_at <= CURRENT_TIMESTAMP)) AS published_photos,
                (SELECT COUNT(DISTINCT gp.photo_id) FROM gallery_photo gp JOIN galleries g ON g.id = gp.gallery_id JOIN photos p ON p.id = gp.photo_id WHERE g.deleted_at IS NULL AND p.is_video = 1 AND (g.published_at IS NULL OR g.published_at <= CURRENT_TIMESTAMP)) AS published_videos,
                (SELECT COUNT(*) FROM galleries g WHERE g.deleted_at IS NULL) AS galleries,
                (SELECT COUNT(DISTINCT s.user_id) FROM subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.status = ? AND (s.expires_at IS NULL OR s.expires_at > CURRENT_TIMESTAMP) AND p.level >= 1) AS total_members,
                (SELECT COUNT(*) FROM users WHERE role = ?) AS total_users,
                (SELECT COUNT(DISTINCT s.user_id) FROM subscriptions s JOIN users u ON u.id = s.user_id WHERE s.status = ? AND (s.expires_at IS NULL OR s.expires_at > CURRENT_TIMESTAMP) AND u.last_seen_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)) AS logged_in_members',
            ['active', 'user', 'active']
        )->fetch();

        return [
            'total_views'       => (int) ($row['total_views'] ?? 0),
            'photos'            => (int) ($row['photos'] ?? 0),
            'videos'            => (int) ($row['videos'] ?? 0),
            'queued_photos'     => (int) ($row['queued_photos'] ?? 0),
            'queued_videos'     => (int) ($row['queued_videos'] ?? 0),
            'published_photos'  => (int) ($row['published_photos'] ?? 0),
            'published_videos'  => (int) ($row['published_videos'] ?? 0),
            'galleries'         => (int) ($row['galleries'] ?? 0),
            'total_members'     => (int) ($row['total_members'] ?? 0),
            'total_users'       => (int) ($row['total_users'] ?? 0),
            'logged_in_members' => (int) ($row['logged_in_members'] ?? 0),
        ];
    }

    /**
     * Gallery access-level breakdown for the dashboard: how many active
     * galleries require each membership level (0 = free for all registered
     * users), plus the totals that are member-gated vs open.
     */
    public static function galleryLevels(): array
    {
        $rows = Database::run(
            'SELECT min_level, COUNT(*) AS c
             FROM galleries
             WHERE deleted_at IS NULL
             GROUP BY min_level
             ORDER BY min_level ASC'
        )->fetchAll();

        $counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
        foreach ($rows as $row) {
            $level = (int) $row['min_level'];
            if (isset($counts[$level])) {
                $counts[$level] = (int) $row['c'];
            }
        }

        $totalGated = $counts[1] + $counts[2] + $counts[3] + $counts[4];

        return [
            'levels'      => $counts,
            'total'       => $counts[0] + $totalGated,
            'total_gated' => $totalGated,
        ];
    }

    /**
     * The day boundaries the dashboard's signup cards count against.
     *
     * Everything the admin SEES is rendered in the site timezone - the users
     * list's "Created" column (tzdate()), the traffic page's "Signed up"
     * column (site_time()) - so the cards have to start their windows at the
     * site's own midnight. They used CURDATE(), which is the DATABASE
     * server's day: prod runs MySQL in UTC while the site is
     * America/Denver, so a signup made after ~17:00 local time was counted
     * on the following day and the cards disagreed with the lists beside
     * them.
     *
     * users.created_at is written in UTC (PHP's date.timezone is UTC and the
     * column defaults to CURRENT_TIMESTAMP), so the boundaries are computed
     * in the site zone and handed back converted to UTC.
     *
     * @param string|null $nowUtc    'Y-m-d H:i:s' in UTC; null = now (tests pin it).
     * @param string|null $timezone  site timezone name; null = the configured one.
     * @return array{today_from:string,week_from:string,today_label:string,week_label:string}
     */
    public static function signupWindows(?string $nowUtc = null, ?string $timezone = null): array
    {
        $utcZone = new \DateTimeZone('UTC');

        $name = $timezone ?? site_timezone();
        try {
            $siteZone = new \DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (\Throwable $e) {
            $siteZone = $utcZone; // a bad configured zone must not blank the dashboard
        }

        $now     = new \DateTimeImmutable($nowUtc ?? 'now', $utcZone);
        $today   = $now->setTimezone($siteZone)->setTime(0, 0);
        $week    = $today->modify('-7 days');

        return [
            'today_from'  => $today->setTimezone($utcZone)->format('Y-m-d H:i:s'),
            'week_from'   => $week->setTimezone($utcZone)->format('Y-m-d H:i:s'),
            'today_label' => $today->format('M j'),
            'week_label'  => $week->format('M j') . ' – ' . $today->format('M j'),
        ];
    }

    /**
     * Membership growth figures for the admin dashboard: monthly recurring
     * revenue of the active paid memberships, recent signups, and how those
     * members are distributed across payment processors.
     *
     * The definition (owner, Nov 17 2026): monthly plans only, real member
     * accounts only. A free trial, a yearly plan, a lifetime plan and a staff
     * comp all contribute nothing - see Subscription::recurringWhereSql().
     */
    public static function growth(): array
    {
        $mrr = (float) Database::run(
            'SELECT COALESCE(SUM(' . Subscription::paidAmountSql() . '), 0)
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             JOIN users u ON u.id = s.user_id
             WHERE ' . Subscription::recurringWhereSql()
        )->fetchColumn();

        // The number of members behind that figure, for ARPU: dividing the
        // monthly revenue by every member (comps included) understated it.
        $payingMembers = (int) Database::run(
            'SELECT COUNT(DISTINCT s.user_id)
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             JOIN users u ON u.id = s.user_id
             WHERE ' . Subscription::recurringWhereSql()
        )->fetchColumn();

        // The windows are computed in the SITE's day (see signupWindows()),
        // not the database server's CURDATE().
        $window = self::signupWindows();

        $signups = Database::run(
            'SELECT
                (SELECT COUNT(*) FROM users WHERE created_at >= ?) AS today,
                (SELECT COUNT(*) FROM users WHERE created_at >= ?) AS week',
            [$window['today_from'], $window['week_from']]
        )->fetch();

        $byProcessor = Database::run(
            'SELECT COALESCE(pp.name, "(none selected)") AS name, COUNT(DISTINCT s.user_id) AS members,
                    COALESCE(SUM(' . Subscription::paidAmountSql() . '), 0) AS mrr
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             JOIN users u ON u.id = s.user_id
             LEFT JOIN payment_processors pp ON pp.id = s.payment_processor_id
             WHERE ' . Subscription::recurringWhereSql() . '
             GROUP BY pp.id, pp.name ORDER BY mrr DESC'
        )->fetchAll();

        return [
            'mrr'            => $mrr,
            'paying_members' => $payingMembers,
            'new_today'      => (int) ($signups['today'] ?? 0),
            'new_week'       => (int) ($signups['week'] ?? 0),
            'today_label'    => $window['today_label'],
            'week_label'     => $window['week_label'],
            'by_processor'   => $byProcessor,
        ];
    }

    /**
     * Finance series for the dashboard charts: per-month revenue (paid
     * activations), new paid subscriptions and cancellations/expiries over
     * the trailing N months, plus current ARPU. Pending placeholder rows
     * (PENDING-… references) never count as revenue.
     */
    /**
     * Revenue and churn for the trailing $months calendar months.
     *
     * Revenue is summed from the subscription_charges ledger, NOT from the
     * subscriptions table. A subscription row can only ever carry its FIRST
     * payment, so a renewal had no row of its own and every report missed it:
     * on 2026-11-23 November read $5.00 while $25.00 had been collected (a
     * $20 Platinum renewal on Nov 1 plus a $5 Silver signup on Nov 15).
     */
    public static function finance(int $months = 6): array
    {
        $since = date('Y-m-01 00:00:00', strtotime('-' . ($months - 1) . ' months'));

        $revRows = Database::run(
            "SELECT DATE_FORMAT(c.paid_at, '%b') AS label,
                    DATE_FORMAT(c.paid_at, '%Y-%m') AS ym,
                    SUM(c.amount) AS revenue,
                    SUM(c.kind = 'initial') AS paid
             FROM subscription_charges c
             JOIN users u ON u.id = c.user_id
             WHERE c.paid_at >= ?
               AND u.role = 'user'
             GROUP BY label, ym ORDER BY ym",
            [$since]
        )->fetchAll();

        $cancelRows = Database::run(
            "SELECT DATE_FORMAT(updated_at, '%b') AS label,
                    DATE_FORMAT(updated_at, '%Y-%m') AS ym,
                    COUNT(*) AS churn
             FROM subscriptions
             WHERE status IN ('cancelled', 'expired')
               AND updated_at >= ?
             GROUP BY label, ym ORDER BY ym",
            [$since]
        )->fetchAll();

        // Build a continuous month axis so gaps render as zero bars.
        $axis  = [];
        $rev   = [];
        $new   = [];
        $churn = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $key         = date('Y-m', strtotime("-$i months"));
            $axis[$key]  = date('M', strtotime("-$i months"));
            $rev[$key]   = 0.0;
            $new[$key]   = 0;
            $churn[$key] = 0;
        }

        foreach ($revRows as $r) {
            if (isset($rev[$r['ym']])) {
                $rev[$r['ym']] = (float) $r['revenue'];
                $new[$r['ym']] = (int) $r['paid'];
            }
        }

        foreach ($cancelRows as $r) {
            if (isset($churn[$r['ym']])) {
                $churn[$r['ym']] = (int) $r['churn'];
            }
        }

        // Current month-to-date revenue vs the same point last month.
        $mtd = (float) Database::run(
            "SELECT COALESCE(SUM(c.amount), 0)
             FROM subscription_charges c
             JOIN users u ON u.id = c.user_id
             WHERE c.paid_at >= ?
               AND u.role = 'user'",
            [date('Y-m-01 00:00:00')]
        )->fetchColumn();

        return [
            'labels' => array_values($axis),
            'revenue' => array_values($rev),
            'new_paid' => array_values($new),
            'churn' => array_values($churn),
            'mtd_revenue' => $mtd,
            'total_12mo' => (float) Database::run(
                "SELECT COALESCE(SUM(c.amount), 0)
                 FROM subscription_charges c
                 JOIN users u ON u.id = c.user_id
                 WHERE c.paid_at >= ?
                   AND u.role = 'user'",
                [date('Y-m-d 00:00:00', strtotime('-12 months'))]
            )->fetchColumn(),
        ];
    }

    /**
     * Monthly traffic series for the admin System page: gallery content views,
     * distinct members who viewed at least one gallery, and newly published
     * galleries, over the trailing $months calendar months. Returns aligned
     * label/value arrays so Charts::bars() can draw them directly.
     */
    public static function trafficMonthly(int $months = 6): array
    {
        $months = max(1, min(24, $months));
        $since  = date('Y-m-01 00:00:00', strtotime('-' . ($months - 1) . ' months'));

        $viewRows = Database::run(
            "SELECT DATE_FORMAT(view_date, '%Y-%m') AS ym, SUM(count) AS cnt
             FROM content_views
             WHERE entity_type = 'gallery' AND view_date >= ?
             GROUP BY ym ORDER BY ym",
            [$since]
        )->fetchAll();

        $uniqueRows = Database::run(
            "SELECT DATE_FORMAT(viewed_at, '%Y-%m') AS ym, COUNT(DISTINCT user_id) AS uniques
             FROM gallery_viewers
             WHERE viewed_at >= ?
             GROUP BY ym ORDER BY ym",
            [$since]
        )->fetchAll();

        $galleryRows = Database::run(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS cnt
             FROM galleries
             WHERE deleted_at IS NULL AND created_at >= ?
             GROUP BY ym ORDER BY ym",
            [$since]
        )->fetchAll();

        $axis = $views = $uniques = $new = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $key = date('Y-m', strtotime("-$i months"));
            $axis[$key]    = date('M', strtotime("-$i months"));
            $views[$key]   = 0;
            $uniques[$key] = 0;
            $new[$key]     = 0;
        }

        foreach ($viewRows as $r) {
            if (isset($views[$r['ym']])) {
                $views[$r['ym']] = (int) $r['cnt'];
            }
        }
        foreach ($uniqueRows as $r) {
            if (isset($uniques[$r['ym']])) {
                $uniques[$r['ym']] = (int) $r['uniques'];
            }
        }
        foreach ($galleryRows as $r) {
            if (isset($new[$r['ym']])) {
                $new[$r['ym']] = (int) $r['cnt'];
            }
        }

        return [
            'labels'        => array_values($axis),
            'views'         => array_values($views),
            'uniques'       => array_values($uniques),
            'new_galleries' => array_values($new),
        ];
    }

    /**
     * Mixed recent-activity feed for the dashboard: signups, completed
     * payments, failed logins and admin actions merged into one timeline.
     */
    public static function feed(int $limit = 14): array
    {
        $items = [];

        foreach (Database::run(
            "SELECT id, email, role, created_at FROM users ORDER BY id DESC LIMIT 5"
        )->fetchAll() as $u) {
            $items[] = [
                'type' => 'signup',
                'text' => 'New signup: ' . $u['email'] . ' (' . $u['role'] . ')',
                'at'   => $u['created_at'],
                'link' => '/admin/users/' . (int) $u['id'],
            ];
        }

        // Payments come from the charge ledger, dated by when the money moved.
        // subscriptions.updated_at is not a payment date: any bookkeeping
        // touch (a reconciliation key, a pause, an admin edit) moves it.
        foreach (Database::run(
            "SELECT c.subscription_id, c.user_id, c.paid_at, u.email, p.name AS plan
             FROM subscription_charges c
             JOIN subscriptions s ON s.id = c.subscription_id
             LEFT JOIN users u ON u.id = c.user_id
             LEFT JOIN plans p ON p.id = s.plan_id
             WHERE c.amount > 0
             ORDER BY c.paid_at DESC, c.id DESC LIMIT 5"
        )->fetchAll() as $s) {
            $items[] = [
                'type' => 'payment',
                'text' => 'Payment: ' . ($s['email'] ?? 'user#' . $s['user_id']) . ' — ' . $s['plan'],
                'at'   => $s['paid_at'],
                'link' => '/admin/users/' . (int) $s['user_id'],
            ];
        }

        $fails = Database::run(
            "SELECT COUNT(*) AS c, MAX(attempted_at) AS last FROM login_attempts WHERE attempted_at >= ?",
            [date('Y-m-d H:i:s', time() - 3600)]
        )->fetch();

        if ((int) ($fails['c'] ?? 0) > 0) {
            $items[] = [
                'type' => 'failed_login',
                'text' => sprintf('%d failed login(s) in the last hour', (int) $fails['c']),
                'at'   => $fails['last'],
                'link' => '/admin/system#security',
            ];
        }

        foreach (Database::run(
            "SELECT l.action, l.entity_type, l.entity_id, l.description, l.created_at, u.email AS actor
             FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id
             ORDER BY l.id DESC LIMIT 5"
        )->fetchAll() as $l) {
            $items[] = [
                'type' => 'admin',
                'text' => trim(($l['actor'] ?? 'admin') . ': ' . $l['description']),
                'at'   => $l['created_at'],
                'link' => '',
            ];
        }

        usort($items, fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($items, 0, $limit);
    }

    /**
     * Login-security snapshot: failures per hour (spike detection), the
     * most aggressive IPs/emails of the last 24h, and everything currently
     * locked out under Auth's thresholds.
     */
    public static function security(): array
    {
        $config = require dirname(__DIR__, 2) . '/config/app.php';
        $maxAttempts = (int) ($config['auth']['login_max_attempts'] ?? 5);
        $window      = (int) ($config['auth']['login_window_seconds'] ?? 900);
        $cutoffPair  = date('Y-m-d H:i:s', time() - $window);
        $cutoffDay   = date('Y-m-d H:i:s', time() - 86400);

        $failsHour = (int) Database::run(
            'SELECT COUNT(*) FROM login_attempts WHERE attempted_at >= ?',
            [date('Y-m-d H:i:s', time() - 3600)]
        )->fetchColumn();

        $topIps = Database::run(
            'SELECT ip, COUNT(*) AS c, MIN(attempted_at) AS first, MAX(attempted_at) AS last,
                    GROUP_CONCAT(DISTINCT email ORDER BY email SEPARATOR ", ") AS emails
             FROM login_attempts WHERE attempted_at >= ?
             GROUP BY ip ORDER BY c DESC LIMIT 5',
            [$cutoffDay]
        )->fetchAll();

        $topEmails = Database::run(
            'SELECT email, COUNT(*) AS c, MAX(attempted_at) AS last
             FROM login_attempts WHERE attempted_at >= ?
             GROUP BY email ORDER BY c DESC LIMIT 5',
            [$cutoffDay]
        )->fetchAll();

        $lockedPairs = Database::run(
            'SELECT email, ip, COUNT(*) AS c FROM login_attempts
             WHERE attempted_at >= ? GROUP BY email, ip HAVING COUNT(*) >= ? ORDER BY c DESC LIMIT 10',
            [$cutoffPair, $maxAttempts]
        )->fetchAll();

        $lockedIps = Database::run(
            'SELECT ip, COUNT(*) AS c FROM login_attempts
             WHERE attempted_at >= ? GROUP BY ip HAVING COUNT(*) >= ? ORDER BY c DESC LIMIT 10',
            [$cutoffPair, $maxAttempts * 3]
        )->fetchAll();

        return [
            'fails_hour'  => $failsHour,
            'max_pair'    => $maxAttempts,
            'max_ip'      => $maxAttempts * 3,
            'window_min'  => (int) round($window / 60),
            'top_ips'     => $topIps,
            'top_emails'  => $topEmails,
            'locked_pairs' => $lockedPairs,
            'locked_ips'  => $lockedIps,
        ];
    }

    /**
     * Storage usage over a selectable period, built from the housekeeping
     * snapshots (peak bytes per bucket).
     *
     * The bucket size adapts to how much history actually exists: hourly
     * buckets for spans up to 10 days, daily up to ~8 months, monthly
     * beyond that. A period whose window starts before the first snapshot
     * is clamped to the first snapshot, so growth that "day" shows is never
     * flattened away by empty leading buckets in wider windows — every
     * window containing the growth displays it.
     *
     * Periods: day / week / month / year / all.
     *
     * Returns labels + GB values plus summary stats:
     * current_gb, current_photos, current_videos, delta_gb, points,
     * granularity, first_snapshot (Y-m-d or null).
     */
    public static function storageTrend(?string $period = null): array
    {
        $periods = [
            'day'   => '-24 hours',
            'week'  => '-6 days',
            'month' => '-29 days',
            'year'  => '-11 months',
            'all'   => null,
        ];

        $period = is_string($period) && isset($periods[$period]) ? $period : 'week';

        try {
            $rows = Database::run(
                'SELECT captured_at, uploads_bytes, photos_count, video_count
                 FROM storage_snapshots ORDER BY captured_at LIMIT 200000'
            )->fetchAll();
        } catch (\Throwable $error) {
            // The snapshots table may not exist yet on a fresh/partial install;
            // treat it as "no history" rather than failing the whole dashboard.
            $rows = [];
        }

        if (!$rows) {
            return [
                'labels' => [], 'gb' => [], 'current_gb' => null,
                'current_photos' => null, 'current_videos' => null,
                'delta_gb' => null, 'points' => 0, 'granularity' => 'day',
                'first_snapshot' => null,
            ];
        }

        $now       = time();
        $oldestTs  = strtotime((string) $rows[0]['captured_at']);
        $windowRaw = $periods[$period] !== null ? strtotime($periods[$period], $now) : $oldestTs;

        // Never show a flat leading stretch of unknown history: start the
        // window at the first snapshot if it reaches back further.
        $start = max($windowRaw, $oldestTs);

        // Adaptive bucket size from the actual span: hour / day / month,
        // keeping the point count manageable (~240 max).
        $span    = max(3600, $now - $start);
        $gran    = $span <= 240 * 3600 ? 'hour' : ($span <= 240 * 86400 ? 'day' : 'month');
        $unitSec = $gran === 'hour' ? 3600 : ($gran === 'day' ? 86400 : 2635200);
        $fmtKey  = $gran === 'hour' ? 'Y-m-d H:00:00' : ($gran === 'day' ? 'Y-m-d 00:00:00' : 'Y-m-01 00:00:00');

        // Peak bytes per bucket key, in chronological order.
        $peaks    = [];
        $lastRow  = null;
        foreach ($rows as $r) {
            $ts   = strtotime((string) $r['captured_at']);
            $peak = (int) $r['uploads_bytes'];
            if ($ts >= $start) {
                $key = date($fmtKey, $ts);
                if (!isset($peaks[$key]) || $peak > $peaks[$key]) {
                    $peaks[$key] = $peak;
                }
            }
            $lastRow = ['at' => (string) $r['captured_at'], 'bytes' => $peak,
                        'photos' => (int) $r['photos_count'], 'videos' => (int) ($r['video_count'] ?? 0)];
        }

        // Bucket frames from the clamped window start to now.
        $bucketTs = [];
        $frameStart = strtotime(date($fmtKey, $start));
        if ($gran === 'month') {
            for ($t = $frameStart; $t <= $now; $t = strtotime('+1 month', $t)) {
                $bucketTs[] = strtotime(date('Y-m-01 00:00:00', $t));
            }
        } else {
            $step = $unitSec;
            for ($t = $frameStart; $t <= $now; $t += $step) {
                $bucketTs[] = strtotime(date($fmtKey, $t));
            }
        }

        // Carry-forward fill so interior gaps stay continuous. Leading
        // unknowns don't exist by construction (window starts at history).
        $labels = [];
        $gbs    = [];
        $carry  = null;
        foreach ($bucketTs as $i => $ts) {
            $key = date($fmtKey, $ts);
            if (array_key_exists($key, $peaks)) {
                $carry = $peaks[$key];
            }
            if ($carry === null && $i === count($bucketTs) - 1) {
                break;
            }
            if ($carry !== null) {
                if ($gran === 'hour') {
                    $labels[] = date('n/j G:00', $ts);
                } elseif ($gran === 'day') {
                    $labels[] = date('n/j', $ts);
                } else {
                    $labels[] = date('M y', $ts);
                }
                $gbs[] = round($carry / 1073741824, 2);
            }
        }
        // Ensure the final bucket reflects "now" even if no snapshot yet in
        // the newest bucket: repeat the last known value.
        if ($gbs && end($bucketTs) > strtotime(date($fmtKey, strtotime((string) $lastRow['at'])))) {
            $labels[] = $gran === 'hour' ? date('n/j G:00', end($bucketTs))
                      : ($gran === 'day' ? date('n/j', end($bucketTs)) : date('M y', end($bucketTs)));
            $gbs[] = round($lastRow['bytes'] / 1073741824, 2);
        }

        return [
            'labels'         => $labels,
            'gb'             => $gbs,
            'current_gb'     => round($lastRow['bytes'] / 1073741824, 2),
            'current_photos' => $lastRow['photos'],
            'current_videos' => $lastRow['videos'],
            'delta_gb'       => count($gbs) > 1 ? round(end($gbs) - reset($gbs), 2) : ($gbs ? 0.0 : null),
            'points'         => count($gbs),
            'granularity'    => $gran,
            'first_snapshot' => substr((string) $rows[0]['captured_at'], 0, 10),
        ];
    }

    /**
     * Record one view of a gallery or photo for the daily view-trends charts.
     * Called from Gallery::recordView() / Photo::recordView() so every
     * logged-in view also feeds the time-series (the lifetime totals are
     * still tracked on their own counters). One row per entity+date, upserted
     * so we never grow unbounded.
     */
    public static function recordContentView(string $entityType, int $entityId): void
    {
        if (!in_array($entityType, ['gallery', 'photo'], true) || $entityId <= 0) {
            return;
        }

        Database::run(
            'INSERT INTO content_views (entity_type, entity_id, view_date, count)
             VALUES (?, ?, CURDATE(), 1)
             ON DUPLICATE KEY UPDATE count = count + 1',
            [$entityType, $entityId]
        );
    }

    /**
     * Total views of galleries and photos over the selected period, for the
     * dashboard view-trends chart. Short periods (day/week/month) use daily
     * buckets; year and all time are bucketed by calendar month so the series
     * stays compact. Returns shared labels plus gallery/photo/total series.
     *
     * @return array{labels: array<int,string>, gallery: array<int,int>, photo: array<int,int>, total: array<int,int>, granularity: string, period: string}
     */
    public static function contentViewTrends(string $period = 'month'): array
    {
        $periods = [
            'day'   => ['days' => 1, 'gran' => 'day'],
            'week'  => ['days' => 7, 'gran' => 'day'],
            'month' => ['days' => 30, 'gran' => 'day'],
            'year'  => ['days' => null, 'gran' => 'month'],
            'all'   => ['days' => null, 'gran' => 'month'],
        ];
        $period = strtolower($period);
        $cfg    = $periods[$period] ?? $periods['month'];
        $gran   = $cfg['gran'];

        $params = [];
        $where  = '';
        if ($cfg['days'] !== null) {
            $where = 'WHERE view_date >= ?';
            $params[] = date('Y-m-d', time() - $cfg['days'] * 86400);
        }

        $rows = Database::run(
            "SELECT entity_type, view_date, SUM(count) AS cnt
             FROM content_views
             {$where}
             GROUP BY entity_type, view_date
             ORDER BY view_date ASC",
            $params
        )->fetchAll();

        $byType = ['gallery' => [], 'photo' => []];
        foreach ($rows as $row) {
            $type = (string) $row['entity_type'];
            if (!isset($byType[$type])) {
                continue;
            }

            $key                  = $gran === 'month' ? date('Y-m', strtotime((string) $row['view_date'])) : (string) $row['view_date'];
            $byType[$type][$key]  = ($byType[$type][$key] ?? 0) + (int) $row['cnt'];
        }

        $keys = self::viewTrendAxis($gran, $period, $byType);

        $labels  = [];
        $gallery = [];
        $photo   = [];
        $total   = [];
        foreach ($keys as $key) {
            $g         = $byType['gallery'][$key] ?? 0;
            $p         = $byType['photo'][$key] ?? 0;
            $labels[]  = $gran === 'month' ? date('M y', strtotime($key . '-01')) : date('n/j', strtotime($key));
            $gallery[] = $g;
            $photo[]   = $p;
            $total[]   = $g + $p;
        }

        return [
            'labels'      => $labels,
            'gallery'     => $gallery,
            'photo'       => $photo,
            'total'       => $total,
            'granularity' => $gran,
            'period'      => $period,
        ];
    }

    /**
     * Continuous axis of bucket keys for the view-trends period selector:
     * the trailing N calendar days, or a run of calendar months (11 trailing
     * months for "year", the recorded history for "all time"). Shared with the
     * page-IP visit series so both charts draw the same baseline.
     *
     * @param array<string, array<string, int>> $byType
     *
     * @return array<int, string>
     */
    private static function viewTrendAxis(string $gran, string $period, array $byType): array
    {
        if ($gran === 'day') {
            $days = ['day' => 1, 'week' => 7, 'month' => 30][$period] ?? 30;
            $out  = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $out[] = date('Y-m-d', time() - $i * 86400);
            }

            return $out;
        }

        $known = array_keys($byType['gallery'] + $byType['photo']);
        if ($period === 'all') {
            $start = $known !== [] ? min($known) : date('Y-m');
        } else {
            $start = date('Y-m', strtotime('-11 months', mktime(0, 0, 0, (int) date('n'), 1, (int) date('Y'))));
        }

        $out   = [];
        $ts    = mktime(0, 0, 0, (int) substr($start, 5, 2), 1, (int) substr($start, 0, 4));
        $until = time();
        $guard = 0;
        while ($ts <= $until && $guard < 1200) {
            $out[] = date('Y-m', $ts);
            $ts    = strtotime('+1 month', $ts);
            $guard++;
        }

        if (end($out) !== date('Y-m')) {
            $out[] = date('Y-m');
        }

        return $out;
    }

    /**
     * Content-position growth series for the dashboard: how many new
     * galleries/photos/videos and user signups were added in each of the
     * trailing $months months. Uses the counters' created_at columns, so no
     * new tracking is needed (unlike view trends).
     *
     * @return array{labels: array<int,string>, galleries: array<int,int>, photos: array<int,int>, videos: array<int,int>, users: array<int,int>}
     */
    public static function growthSeries(int $months = 6): array
    {
        $months = max(2, min(24, $months));
        $since  = date('Y-m-01 00:00:00', strtotime('-' . ($months - 1) . ' months'));

        $rows = Database::run(
            "SELECT kind, ym, SUM(cnt) AS cnt FROM (
                SELECT 'gallery' AS kind, DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS cnt
                FROM galleries WHERE created_at >= ? AND deleted_at IS NULL GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                UNION ALL
                SELECT 'photo', DATE_FORMAT(created_at, '%Y-%m'), COUNT(*) FROM photos WHERE created_at >= ? GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                UNION ALL
                SELECT 'video', DATE_FORMAT(created_at, '%Y-%m'), COUNT(*) FROM photos WHERE created_at >= ? AND is_video = 1 GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                UNION ALL
                SELECT 'user', DATE_FORMAT(created_at, '%Y-%m'), COUNT(*) FROM users WHERE created_at >= ? GROUP BY DATE_FORMAT(created_at, '%Y-%m')
            ) t GROUP BY kind, ym",
            [$since, $since, $since, $since]
        )->fetchAll();

        $map = ['gallery' => [], 'photo' => [], 'video' => [], 'user' => []];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            if (isset($map[$kind])) {
                $map[$kind][(string) $row['ym']] = (int) $row['cnt'];
            }
        }

        $labels = $galleries = $photos = $videos = $users = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $ym          = date('Y-m', strtotime("-$i months"));
            $labels[]    = date('M y', strtotime($ym . '-01'));
            $galleries[] = $map['gallery'][$ym] ?? 0;
            $photos[]    = $map['photo'][$ym] ?? 0;
            $videos[]    = $map['video'][$ym] ?? 0;
            $users[]     = $map['user'][$ym] ?? 0;
        }

        return [
            'labels'    => $labels,
            'galleries' => $galleries,
            'photos'    => $photos,
            'videos'    => $videos,
            'users'     => $users,
        ];
    }

    /**
     * Top content leaderboard for the dashboard: the most-viewed and
     * most-viewed-unique galleries and photos among non-soft-deleted content.
     */
    public static function topContent(int $limit = 5): array
    {
        $limit = max(1, min(20, $limit));

        $galleries = Database::run(
            "SELECT g.id, g.title, g.views, g.unique_views, g.type,
                    COUNT(gp.photo_id) AS media_count
             FROM galleries g
             LEFT JOIN gallery_photo gp ON gp.gallery_id = g.id
             WHERE g.deleted_at IS NULL
             GROUP BY g.id
             ORDER BY g.views DESC
             LIMIT $limit"
        )->fetchAll();

        $photos = Database::run(
            "SELECT p.id, p.filename, p.caption, p.views, p.unique_views, p.is_video,
                    (SELECT MIN(g2.title) FROM gallery_photo gc2 JOIN galleries g2 ON g2.id = gc2.gallery_id WHERE gc2.photo_id = p.id AND g2.deleted_at IS NULL) AS gallery
             FROM photos p
             ORDER BY p.views DESC
             LIMIT $limit"
        )->fetchAll();

        return ['galleries' => $galleries, 'photos' => $photos];
    }

    /**
     * Membership plan distribution for the dashboard: how many active members
     * each plan has (with its tier/level and recurring revenue), plus a
     * per-tier rollup. Only currently-active subscriptions are counted.
     *
     * "Members" is a headcount (a trial or a comp is still a member), while
     * the MRR column is the owner's recurring figure: monthly plans on real
     * member accounts only. A yearly or lifetime plan - and a staff comp -
     * shows 0 there.
     */
    public static function planDistribution(): array
    {
        $rows = Database::run(
            'SELECT p.id, p.name, p.level, p.billing_cycle, p.price,
                    COUNT(DISTINCT s.user_id) AS members,
                    SUM(CASE WHEN s.id IS NULL THEN 0 ELSE ' . Subscription::recurringValueSql() . ' END) AS mrr
             FROM plans p
             LEFT JOIN subscriptions s ON s.plan_id = p.id
                 AND s.status = ?
                 AND (s.expires_at IS NULL OR s.expires_at > CURRENT_TIMESTAMP)
             LEFT JOIN users u ON u.id = s.user_id
             WHERE p.active = 1
             GROUP BY p.id, p.name, p.level, p.billing_cycle, p.price
             ORDER BY p.level ASC, p.name ASC',
            ['active']
        )->fetchAll();

        $tierNames  = [1 => 'Silver', 2 => 'Gold', 3 => 'Platinum'];
        $byTier     = [];
        $totalMembers = 0;

        foreach ($rows as $row) {
            $level = (int) $row['level'];
            $tier  = $tierNames[$level] ?? 'Level ' . $level;
            if (!isset($byTier[$tier])) {
                $byTier[$tier] = ['level' => $level, 'members' => 0, 'mrr' => 0.0];
            }
            $byTier[$tier]['members'] += (int) $row['members'];
            $byTier[$tier]['mrr']     += (float) $row['mrr'];
            $totalMembers             += (int) $row['members'];
        }

        return [
            'plans'        => $rows,
            'by_tier'      => $byTier,
            'total_members' => $totalMembers,
        ];
    }

    /**
     * Support ticket workload for the dashboard: open vs resolved counts,
     * new tickets in the last 7 days/30 days, and average first-response time
     * (in hours) for resolved tickets that have an admin reply.
     */
    public static function supportStats(): array
    {
        $counts = Database::run(
            "SELECT
                COALESCE(SUM(status IN ('new','read','postponed')), 0) AS open,
                COALESCE(SUM(status IN ('resolved','ignored')), 0) AS closed,
                COUNT(*) AS total,
                COALESCE(SUM(created_at >= CURDATE() - INTERVAL 7 DAY), 0) AS new_7d,
                COALESCE(SUM(created_at >= CURDATE() - INTERVAL 30 DAY), 0) AS new_30d
             FROM support_messages"
        )->fetch();

        // Average first-response time: minutes from ticket creation to the
        // earliest admin reply, among resolved/ignored tickets that have one.
        $avgMins = Database::run(
            "SELECT COALESCE(AVG(TIMESTAMPDIFF(MINUTE, m.created_at, r.first_reply)), 0) AS avg_min
             FROM support_messages m
             JOIN (
                 SELECT ticket_id, MIN(created_at) AS first_reply
                 FROM support_replies WHERE author_role = 'admin'
                 GROUP BY ticket_id
             ) r ON r.ticket_id = m.id
             WHERE r.first_reply > m.created_at"
        )->fetchColumn();

        return [
            'open'        => (int) ($counts['open'] ?? 0),
            'closed'      => (int) ($counts['closed'] ?? 0),
            'total'       => (int) ($counts['total'] ?? 0),
            'new_7d'      => (int) ($counts['new_7d'] ?? 0),
            'new_30d'     => (int) ($counts['new_30d'] ?? 0),
            'avg_response_min' => round((float) $avgMins),
        ];
    }

    /**
     * Record a category selection: every time a logged-in user opens a
     * category page it counts as one view of that category.
     */
    public static function recordCategoryView(int $categoryId, int $userId): void
    {
        if ($categoryId <= 0) {
            return;
        }

        Database::run(
            'INSERT INTO category_views (category_id, user_id, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)',
            [$categoryId, $userId > 0 ? $userId : null]
        );
    }

    /**
     * Record a missed search: a search term that returned no results. The
     * term is stored exactly as typed (trimmed, capped at 255 chars) and
     * grouped case-insensitively when reported.
     */
    public static function recordMissedSearch(string $term, int $userId): void
    {
        self::recordSearch($term, $userId, false);
    }

    /**
     * Record a search and whether it found anything.
     *
     * The table used to hold only the searches that found NOTHING, so the
     * site could not tell what the members are actually looking for. The
     * "popular searches" on the empty state are the ones that hit.
     */
    public static function recordSearch(string $term, int $userId, bool $found): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        if (mb_strlen($term) > 255) {
            $term = mb_substr($term, 0, 255);
        }

        Database::run(
            'INSERT INTO search_stats (term, found, user_id, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)',
            [$term, $found ? 1 : 0, $userId > 0 ? $userId : null]
        );
    }

    /**
     * The searches that found something, most popular first - what the
     * member sees as "Popular searches" when their own search came up
     * empty.
     */
    public static function popularSearches(int $limit = 8): array
    {
        $rows = Database::run(
            'SELECT LOWER(term) AS term_key, MAX(term) AS term, COUNT(*) AS n
             FROM search_stats
             WHERE found = 1
             GROUP BY LOWER(term)
             ORDER BY n DESC, term ASC
             LIMIT ' . max(1, (int) $limit)
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[] = (string) $row['term'];
        }

        return $out;
    }

    /**
     * Per-category view counts for the current period and the one before it,
     * every category listed (categories with no views simply read zero).
     * Sorted by current-period views so the busiest categories are on top.
     * The "all" period reports lifetime totals instead of a comparison.
     */
    public static function categoryTrends(string $period = 'weekly'): array
    {
        $period = self::normalizePeriod($period);
        $days   = self::PERIODS[$period]['days'];

        if ($days === null) {
            $rows = Database::run(
                'SELECT c.id, c.name, c.slug,
                        (SELECT COUNT(*) FROM gallery_category gc2
                         INNER JOIN galleries g2 ON g2.id = gc2.gallery_id
                         WHERE gc2.category_id = c.id AND g2.deleted_at IS NULL) AS gallery_count,
                        COUNT(cv.id) AS cur_count,
                        0 AS prev_count
                 FROM categories c
                 LEFT JOIN category_views cv ON cv.category_id = c.id
                 GROUP BY c.id, c.name, c.slug
                 ORDER BY cur_count DESC, c.name ASC'
            )->fetchAll();

            return self::decorate($rows, true);
        }

        [$currentLow, $previousLow] = self::windows($days);

        $rows = Database::run(
            'SELECT c.id, c.name, c.slug,
                    (SELECT COUNT(*) FROM gallery_category gc2
                     INNER JOIN galleries g2 ON g2.id = gc2.gallery_id
                     WHERE gc2.category_id = c.id AND g2.deleted_at IS NULL) AS gallery_count,
                    COALESCE(SUM(CASE WHEN cv.created_at >= ? THEN 1 ELSE 0 END), 0) AS cur_count,
                    COALESCE(SUM(CASE WHEN cv.created_at >= ? AND cv.created_at < ? THEN 1 ELSE 0 END), 0) AS prev_count
             FROM categories c
             LEFT JOIN category_views cv ON cv.category_id = c.id AND cv.created_at >= ?
             GROUP BY c.id, c.name, c.slug
             ORDER BY cur_count DESC, prev_count DESC, c.name ASC',
            [$currentLow, $previousLow, $currentLow, $previousLow]
        )->fetchAll();

        return self::decorate($rows);
    }

    /**
     * Per-term counts of missed searches for the current period and the one
     * before it. Only terms with activity in the combined window appear.
     * Sorted by current-period searches so the most-searched terms are on
     * top. The "all" period reports lifetime totals instead.
     *
     * A MISS is a search that found nothing: the rows carry found = 0 and
     * only those are counted. The panel this feeds is titled "Missed
     * Searches", and it used to count every search - a term that hit eight
     * times looked like eight misses, and a term that exists as a category
     * was offered as a new one. The hits are still reported next to the
     * misses ("hits"), so the admin can see the difference.
     */
    public static function searchTrends(string $period = 'weekly'): array
    {
        $period = self::normalizePeriod($period);
        $days   = self::PERIODS[$period]['days'];

        if ($days === null) {
            $rows = Database::run(
                'SELECT LOWER(term) AS term_key, MAX(term) AS term,
                        SUM(CASE WHEN found = 0 THEN 1 ELSE 0 END) AS cur_count,
                        SUM(CASE WHEN found = 1 THEN 1 ELSE 0 END) AS hits,
                        0 AS prev_count
                 FROM search_stats
                 WHERE dismissed = 0
                 GROUP BY LOWER(term)
                 HAVING cur_count > 0
                 ORDER BY cur_count DESC, term ASC'
            )->fetchAll();

            return self::decorate($rows, true);
        }

        [$currentLow, $previousLow] = self::windows($days);

        $rows = Database::run(
            'SELECT LOWER(term) AS term_key, MAX(term) AS term,
                    COALESCE(SUM(CASE WHEN found = 0 AND created_at >= ? THEN 1 ELSE 0 END), 0) AS cur_count,
                    COALESCE(SUM(CASE WHEN found = 0 AND created_at >= ? AND created_at < ? THEN 1 ELSE 0 END), 0) AS prev_count,
                    COALESCE(SUM(CASE WHEN found = 1 THEN 1 ELSE 0 END), 0) AS hits
             FROM search_stats
             WHERE dismissed = 0 AND created_at >= ?
             GROUP BY LOWER(term)
             HAVING cur_count > 0
             ORDER BY cur_count DESC, prev_count DESC, term ASC',
            [$currentLow, $previousLow, $currentLow, $previousLow]
        )->fetchAll();

        return self::decorate($rows);
    }

    /**
     * Lifetime counts of every missed search term, keyed by its lowercase
     * form. Used to flag terms that have been searched often enough to be
     * worth promoting to a real category, independent of the period chosen
     * on the Trends page.
     *
     * Only real misses count (found = 0): a search that found something is
     * not a demand for a new category. Dismissed terms are left out too -
     * the admin has already dealt with them.
     *
     * @return array<string, int>
     */
    public static function missedSearchLifetimeCounts(): array
    {
        $rows = Database::run(
            'SELECT LOWER(term) AS term_key, COUNT(*) AS total
             FROM search_stats
             WHERE found = 0 AND dismissed = 0
             GROUP BY LOWER(term)'
        )->fetchAll();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row['term_key']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * All missed search terms whose lifetime count exceeds the given
     * threshold, regardless of the period selected on the Trends page.
     * Sorted by lifetime count so the most-searched terms are on top.
     *
     * A term is only offered when the site really does not have it:
     *
     *  - it must be a MISS (found = 0). A term that hit is not a demand.
     *  - it must not be DISMISSED. The admin has been through it.
     *  - it must not already be a CATEGORY. Offering "pussy" for approval
     *    when the category "pussy" exists produced a dead end: the promote
     *    action refused it, so the only way out was to dismiss it - and
     *    dismissing used to delete the search history.
     *
     * @return array<int, array{term_key: string, term: string, count: int}>
     */
    public static function pendingCategoryApprovals(int $threshold): array
    {
        $rows = Database::run(
            'SELECT LOWER(s.term) AS term_key, MAX(s.term) AS term, COUNT(*) AS total
             FROM search_stats s
             WHERE s.found = 0 AND s.dismissed = 0
               AND NOT EXISTS (SELECT 1 FROM categories c WHERE LOWER(c.name) = LOWER(s.term))
             GROUP BY LOWER(s.term)
             HAVING COUNT(*) > ?
             ORDER BY total DESC, term ASC',
            [$threshold]
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'term_key' => (string) $row['term_key'],
            'term'     => (string) $row['term'],
            'count'    => (int) $row['total'],
        ], $rows);
    }

    /**
     * The missed terms that are NOT offered for approval because the site
     * already has a category with that name. The admin page shows them as
     * a note, so a term that disappears from the list does not look like
     * lost data.
     *
     * @return array<int, array{term_key: string, term: string, count: int}>
     */
    public static function skippedCategoryTerms(int $threshold): array
    {
        $rows = Database::run(
            'SELECT LOWER(s.term) AS term_key, MAX(s.term) AS term, COUNT(*) AS total
             FROM search_stats s
             WHERE s.found = 0 AND s.dismissed = 0
               AND EXISTS (SELECT 1 FROM categories c WHERE LOWER(c.name) = LOWER(s.term))
             GROUP BY LOWER(s.term)
             HAVING COUNT(*) > ?
             ORDER BY total DESC, term ASC',
            [$threshold]
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'term_key' => (string) $row['term_key'],
            'term'     => (string) $row['term'],
            'count'    => (int) $row['total'],
        ], $rows);
    }

    /**
     * Category trends across multiple periods simultaneously. Returns
     * each category with per-period cur/prev/trend data, so the view
     * can render a comparison table with daily/weekly/monthly columns.
     *
     * @return array<int, array{id: int, name: string, slug: string, gallery_count: int, periods: array<string, array{cur: int, prev: int|null, trend: array{label: string, pct: int}}}>
     */
    public static function categoryTrendsMulti(): array
    {
        $galleryCounts = [];
        $gcRows = Database::run(
            'SELECT gc2.category_id, COUNT(*) AS cnt
             FROM gallery_category gc2
             INNER JOIN galleries g2 ON g2.id = gc2.gallery_id
             WHERE g2.deleted_at IS NULL
             GROUP BY gc2.category_id'
        )->fetchAll();
        foreach ($gcRows as $r) {
            $galleryCounts[(int) $r['category_id']] = (int) $r['cnt'];
        }

        $categories = Database::run(
            'SELECT id, name, slug FROM categories ORDER BY name ASC'
        )->fetchAll();

        $periodKeys = ['daily', 'weekly', 'monthly'];
        $allTrends = [];

        foreach ($periodKeys as $periodKey) {
            $days = self::PERIODS[$periodKey]['days'];
            [$currentLow, $previousLow] = self::windows($days);

            $rows = Database::run(
                'SELECT c.id,
                        COALESCE(SUM(CASE WHEN cv.created_at >= ? THEN 1 ELSE 0 END), 0) AS cur_count,
                        COALESCE(SUM(CASE WHEN cv.created_at >= ? AND cv.created_at < ? THEN 1 ELSE 0 END), 0) AS prev_count
                 FROM categories c
                 LEFT JOIN category_views cv ON cv.category_id = c.id AND cv.created_at >= ?
                 GROUP BY c.id',
                [$currentLow, $previousLow, $currentLow, $previousLow]
            )->fetchAll();

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $cur = (int) $row['cur_count'];
                $prev = (int) $row['prev_count'];
                $allTrends[$id][$periodKey] = [
                    'cur'  => $cur,
                    'prev' => $prev,
                    'trend' => self::trend($cur, $prev),
                ];
            }
        }

        $result = [];
        foreach ($categories as $cat) {
            $id = (int) $cat['id'];
            $result[] = [
                'id'            => $id,
                'name'          => $cat['name'],
                'slug'          => $cat['slug'],
                'gallery_count' => $galleryCounts[$id] ?? 0,
                'periods'       => $allTrends[$id] ?? [],
            ];
        }

        usort($result, static function (array $a, array $b): int {
            $sumA = array_sum(array_column($a['periods'], 'cur'));
            $sumB = array_sum(array_column($b['periods'], 'cur'));
            return $sumB <=> $sumA ?: strcmp($a['name'], $b['name']);
        });

        return $result;
    }

    /**
     * Daily view counts for many categories in a single query, so the
     * compare-mode trends view loads every sparkline without an N+1 round of
     * per-category SELECTs.
     *
     * @param array<int, int> $categoryIds
     * @return array<int, array<string, int>> keyed by category id, each value a
     *                                          [Y-m-d => count] map for $days days
     */
    public static function categoryViewHistoryBulk(array $categoryIds, int $days = 30): array
    {
        $categoryIds = array_values(array_unique(array_map('intval', $categoryIds)));
        $result = [];

        if ($categoryIds === []) {
            return $result;
        }

        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));

        $rows = Database::run(
            "SELECT category_id, DATE(created_at) AS dt, COUNT(*) AS cnt
             FROM category_views
             WHERE category_id IN ($placeholders) AND created_at >= ?
             GROUP BY category_id, DATE(created_at)
             ORDER BY dt ASC",
            array_merge($categoryIds, [$since])
        )->fetchAll();

        $start = new \DateTime('-' . $days . ' days');
        $end = new \DateTime();
        $end->modify('+1 day');
        $period = new \DatePeriod($start, new \DateInterval('P1D'), $end);

        foreach ($categoryIds as $id) {
            $countsByDate = [];
            foreach ($rows as $row) {
                if ((int) $row['category_id'] === $id) {
                    $countsByDate[(string) $row['dt']] = (int) $row['cnt'];
                }
            }

            $series = [];
            foreach ($period as $date) {
                $key = $date->format('Y-m-d');
                $series[$key] = $countsByDate[$key] ?? 0;
            }
            $result[$id] = $series;
        }

        return $result;
    }

    /**
     * Attach a human/machine-readable trend to each row: "new" when there
     * was no previous activity, "up"/"down" with the percentage change, or
     * "flat" when counts match (including when there is no activity). For the
     * all-time period there is nothing to compare against, so rows carry a
     * "total" trend and a null previous count.
     */
    private static function decorate(array $rows, bool $allTime = false): array
    {
        return array_map(static function (array $row) use ($allTime): array {
            $row['cur']  = (int) $row['cur_count'];
            $row['prev'] = $allTime ? null : (int) $row['prev_count'];
            $row['trend'] = $allTime
                ? ['label' => 'total', 'pct' => 0]
                : self::trend($row['cur'], $row['prev']);

            return $row;
        }, $rows);
    }

    /**
     * Compute the trend for a pair of counts.
     *
     * @return array{label: string, pct: int}
     */
    private static function trend(int $cur, int $prev): array
    {
        if ($cur === 0 && $prev === 0) {
            return ['label' => 'flat', 'pct' => 0];
        }

        if ($prev === 0) {
            return ['label' => 'new', 'pct' => 100];
        }

        $pct = (int) round(($cur - $prev) / $prev * 100);

        if ($pct === 0) {
            return ['label' => 'flat', 'pct' => 0];
        }

        return ['label' => $pct > 0 ? 'up' : 'down', 'pct' => $pct];
    }

    /**
     * Boundary timestamps for the two comparison windows: the current window
     * runs from $previousLow to now, the previous one from $previousLow back
     * one more window.
     *
     * @return array{0: string, 1: string} [currentLow, previousLow]
     */
    private static function windows(int $days): array
    {
        $days        = max(1, $days);
        $currentLow  = date('Y-m-d H:i:s', time() - $days * 86400);
        $previousLow = date('Y-m-d H:i:s', time() - 2 * $days * 86400);

        return [$currentLow, $previousLow];
    }
}
