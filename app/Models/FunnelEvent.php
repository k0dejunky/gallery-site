<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * The four questions usability work needs answered.
 *
 * Traffic analytics count hits, visits and addresses. They cannot say whether
 * a search found anything, whether the paywall was seen and then clicked,
 * whether a video was finished, or whether a new chat message got an answer.
 * These events are tiny and append-only, and recording one must never break
 * the page that fired it.
 */
final class FunnelEvent
{
    public const SEARCH          = 'search';
    public const SEARCH_EMPTY    = 'search_empty';
    public const PAYWALL_SEEN    = 'paywall_seen';
    public const UPGRADE_CLICK   = 'upgrade_click';
    public const VIDEO_START     = 'video_start';
    public const VIDEO_FINISH    = 'video_finish';
    public const CHAT_SEND       = 'chat_send';
    public const CHAT_REPLY      = 'chat_reply';

    /** Every event the admin page reports, in reading order. */
    public const ALL = [
        self::SEARCH,
        self::SEARCH_EMPTY,
        self::PAYWALL_SEEN,
        self::UPGRADE_CLICK,
        self::VIDEO_START,
        self::VIDEO_FINISH,
        self::CHAT_SEND,
        self::CHAT_REPLY,
    ];

    private static bool $failed = false;

    /**
     * Record one event. Never throws: a page must not fail because its
     * measuring failed.
     */
    public static function record(string $name, ?int $userId = null, string $meta = ''): void
    {
        if (self::$failed || !in_array($name, self::ALL, true)) {
            return;
        }

        try {
            Database::run(
                'INSERT INTO funnel_events (name, user_id, meta, created_at) VALUES (?, ?, ?, NOW())',
                [$name, $userId !== null && $userId > 0 ? $userId : null, $meta !== '' ? mb_substr($meta, 0, 255) : null]
            );
        } catch (\Throwable $e) {
            // One warning per request at most, then stay quiet for the rest
            // of the process: a missing table must not fill the error log.
            if (!self::$failed) {
                self::$failed = true;
                error_log('[funnel] could not record ' . $name . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Counts per event for a window, newest window first.
     *
     * `$offsetDays` moves the window back: counts(7, 7) is the seven days
     * BEFORE the last seven, which is what makes a period-over-period delta
     * possible without a second method.
     *
     * @return array<string, int>
     */
    public static function counts(int $days = 7, int $offsetDays = 0): array
    {
        $out = array_fill_keys(self::ALL, 0);

        $days   = max(1, min(365, $days));
        $offset = max(0, min(3650, $offsetDays));

        // The current window ends at NOW() INCLUSIVE: an event recorded in
        // the same second the page is rendered must still be counted (a
        // strict `<` dropped it). Only a shifted window needs a real upper
        // bound, and that one is exclusive so the windows never overlap.
        $sql = 'SELECT name, COUNT(*) AS n FROM funnel_events
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)';
        $params = [$days + $offset];
        if ($offset > 0) {
            $sql     .= ' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)';
            $params[] = $offset;
        } else {
            $sql .= ' AND created_at <= NOW()';
        }
        $sql .= ' GROUP BY name';

        try {
            $rows = Database::run($sql, $params)->fetchAll();
        } catch (\Throwable $e) {
            return $out;
        }

        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if (isset($out[$name])) {
                $out[$name] = (int) $row['n'];
            }
        }

        return $out;
    }

    /**
     * Guests (no account) versus signed-in members, per event. The paywall
     * only converts logged-out traffic, so the split is the difference
     * between "people see the wall" and "buyers see the wall".
     *
     * @return array<string, array{guests: int, members: int}>
     */
    public static function audience(int $days = 7): array
    {
        $out = [];
        foreach (self::ALL as $name) {
            $out[$name] = ['guests' => 0, 'members' => 0];
        }

        try {
            $rows = Database::run(
                'SELECT name,
                        SUM(user_id IS NULL)     AS guests,
                        SUM(user_id IS NOT NULL) AS members
                 FROM funnel_events
                 WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                 GROUP BY name',
                [max(1, min(365, $days))]
            )->fetchAll();
        } catch (\Throwable $e) {
            return $out;
        }

        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if (isset($out[$name])) {
                $out[$name] = ['guests' => (int) $row['guests'], 'members' => (int) $row['members']];
            }
        }

        return $out;
    }

    /**
     * Per-day totals for the activity chart, oldest day first, with every
     * event broken out. A day with nothing recorded is a zero row, never a
     * gap. The day list is built from the DATABASE's CURDATE() so it lines up
     * with DATE(created_at) even when the PHP and MySQL timezones differ
     * (they do on the dev box).
     *
     * @return array<int, array{day: string, label: string, total: int, by: array<string, int>}>
     */
    public static function daily(int $days = 14): array
    {
        $days = max(1, min(90, $days));

        $byDay = [];
        try {
            $rows = Database::run(
                'SELECT DATE(created_at) AS day, name, COUNT(*) AS n
                 FROM funnel_events
                 WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                 GROUP BY day, name',
                [$days - 1]
            )->fetchAll();

            foreach ($rows as $row) {
                $day = (string) $row['day'];
                if (!isset($byDay[$day])) {
                    $byDay[$day] = array_fill_keys(self::ALL, 0);
                }
                $name = (string) $row['name'];
                if (isset($byDay[$day][$name])) {
                    $byDay[$day][$name] = (int) $row['n'];
                }
            }
        } catch (\Throwable $e) {
            // Fall through with empty buckets: the page still renders.
        }

        try {
            $today = (string) Database::run('SELECT CURDATE()')->fetchColumn();
        } catch (\Throwable $e) {
            $today = date('Y-m-d');
        }
        $anchor = new \DateTimeImmutable($today !== '' ? $today : date('Y-m-d'));

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $anchor->sub(new \DateInterval('P' . $i . 'D'))->format('Y-m-d');
            $by  = $byDay[$day] ?? array_fill_keys(self::ALL, 0);
            $out[] = [
                'day'   => $day,
                'label' => date('D j M', (int) strtotime($day)),
                'total' => array_sum($by),
                'by'    => $by,
            ];
        }

        return $out;
    }

    /**
     * The values carried in `meta` for one event - search terms, tiers,
     * photo ids - most frequent first. A row with no meta is folded into ''
     * so the counts still add up.
     *
     * @return array<int, array{meta: string, n: int}>
     */
    public static function byMeta(string $name, int $days = 7, int $limit = 0): array
    {
        if (!in_array($name, self::ALL, true)) {
            return [];
        }

        $sql = "SELECT COALESCE(meta, '') AS meta, COUNT(*) AS n
                FROM funnel_events
                WHERE name = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                GROUP BY COALESCE(meta, '')
                ORDER BY n DESC, meta ASC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . max(1, min(100, $limit));
        }

        try {
            $rows = Database::run($sql, [$name, max(1, min(365, $days))])->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }

        return array_map(
            static fn (array $row): array => ['meta' => (string) $row['meta'], 'n' => (int) $row['n']],
            $rows
        );
    }

    /**
     * The videos people start most, and how many of those starts finished.
     * Both events carry the photo id in `meta`.
     *
     * @return array<int, array{id: int, label: string, started: int, finished: int}>
     */
    public static function topVideos(int $days = 7, int $limit = 5): array
    {
        $days  = max(1, min(365, $days));
        $limit = max(1, min(25, $limit));

        $starts = self::byMeta(self::VIDEO_START, $days, $limit);
        $ids    = [];
        $counts = [];
        foreach ($starts as $row) {
            $meta = $row['meta'];
            if (!ctype_digit($meta)) {
                continue;
            }
            $ids[]            = (int) $meta;
            $counts[(int) $meta] = $row['n'];
        }
        if ($ids === []) {
            return [];
        }

        $in = implode(',', array_map('intval', $ids));

        try {
            $labels = Database::run(
                "SELECT id, caption, filename FROM photos WHERE id IN ($in)"
            )->fetchAll();

            $finishes = Database::run(
                "SELECT meta, COUNT(*) AS n FROM funnel_events
                 WHERE name = ? AND meta IN ($in) AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                 GROUP BY meta",
                [self::VIDEO_FINISH, $days]
            )->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }

        $names = [];
        foreach ($labels as $row) {
            $caption = trim((string) ($row['caption'] ?? ''));
            $names[(int) $row['id']] = $caption !== '' ? $caption : (string) $row['filename'];
        }

        $finished = [];
        foreach ($finishes as $row) {
            $finished[(int) $row['meta']] = (int) $row['n'];
        }

        $out = [];
        foreach ($counts as $id => $started) {
            $out[] = [
                'id'       => $id,
                'label'    => $names[$id] ?? ('Video #' . $id),
                'started'  => $started,
                'finished' => $finished[$id] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * When the newest event arrived, and how long ago that was, so an empty
     * page can be told apart from a producer that stopped firing.
     *
     * The age is measured on the DATABASE's clock - the one that wrote the
     * row - because a PHP-side diff drifts by the difference between the two
     * timezones (six hours on the dev box).
     *
     * @return array{at: ?string, age: ?int}
     */
    public static function freshness(): array
    {
        try {
            $row = Database::run(
                'SELECT MAX(created_at) AS at, TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) AS age
                 FROM funnel_events'
            )->fetch();
        } catch (\Throwable $e) {
            return ['at' => null, 'age' => null];
        }

        return [
            'at'  => !empty($row['at']) ? (string) $row['at'] : null,
            'age' => isset($row['age']) ? (int) $row['age'] : null,
        ];
    }

    /** Every event ever stored (the page's "since" figure). */
    public static function totalAll(): int
    {
        try {
            return (int) Database::run('SELECT COUNT(*) FROM funnel_events')->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The `meta` value a paywall_seen row carries: what was walled (a gallery,
     * an image or a video) plus the tier the wall asks for ("image:2").
     *
     * Every wall the site renders goes through this one helper: the gallery
     * page and the media viewer both. Older rows are a bare "image"/"video" -
     * they stay readable, just without a tier.
     */
    public static function paywallMeta(string $media, int $tier): string
    {
        $media = in_array($media, self::PAYWALL_MEDIA, true) ? $media : 'image';

        return $media . ':' . max(0, $tier);
    }

    /**
     * The three places the paywall is rendered. The gallery page matters as
     * much as the viewer: it was missing from the impressions for months, so
     * the click-through counted every wall while the denominator only counted
     * the viewer's, and the rate read far too high.
     */
    public const PAYWALL_MEDIA = ['gallery', 'image', 'video'];

    /** The media type inside a paywall_seen meta value, '' when unrecognised. */
    public static function paywallType(string $meta): string
    {
        $parts = explode(':', $meta, 2);
        $type  = strtolower(trim($parts[0]));

        return in_array($type, self::PAYWALL_MEDIA, true) ? $type : '';
    }

    /** The tier a wall asked for, or null when the row predates the tier. */
    public static function paywallTier(string $meta): ?int
    {
        $parts = explode(':', $meta, 2);

        return isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : null;
    }

    /**
     * The paywall's two splits for one window, folded from a single query:
     * how many walls were images versus videos, and which tier each asked
     * for. `untiered` counts the rows written before the tier was recorded,
     * so the numbers still add up.
     *
     * @return array{types: array<string, int>, tiers: array<int, int>, untiered: int, total: int}
     */
    public static function paywallBreakdown(int $days = 7): array
    {
        $types    = ['gallery' => 0, 'image' => 0, 'video' => 0];
        $tiers    = [];
        $untiered = 0;
        $total    = 0;

        foreach (self::byMeta(self::PAYWALL_SEEN, $days) as $row) {
            $meta    = $row['meta'];
            $n       = (int) $row['n'];
            $total  += $n;

            $type = self::paywallType($meta);
            if ($type !== '') {
                $types[$type] += $n;
            }

            $tier = self::paywallTier($meta);
            if ($tier === null) {
                $untiered += $n;
            } else {
                $tiers[$tier] = ($tiers[$tier] ?? 0) + $n;
            }
        }

        ksort($tiers);

        return ['types' => $types, 'tiers' => $tiers, 'untiered' => $untiered, 'total' => $total];
    }

    /** A short, human label for the admin page. */
    public static function label(string $name): string
    {
        return match ($name) {
            self::SEARCH        => 'Searches',
            self::SEARCH_EMPTY  => 'Searches with no result',
            self::PAYWALL_SEEN  => 'Paywall shown',
            self::UPGRADE_CLICK => 'Upgrade clicked from the paywall',
            self::VIDEO_START   => 'Videos started',
            self::VIDEO_FINISH  => 'Videos finished',
            self::CHAT_SEND     => 'Chat messages sent',
            self::CHAT_REPLY    => 'Chat replies from the operator',
            default             => ucfirst(str_replace('_', ' ', $name)),
        };
    }
}
