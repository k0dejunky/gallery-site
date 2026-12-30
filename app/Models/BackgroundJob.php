<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\Database;

/**
 * Event-driven background job queue.
 *
 * Derived media and admin background actions are work that only exists when
 * something happened (an upload, a live recording import, a click). Before this
 * queue every such task had its own cron scanner running on a timer, even when
 * there was nothing to do. Producers call enqueue(); a systemd worker blocks on
 * a Redis wake list (zero CPU while idle) and claims only queued rows.
 *
 * Dedupe key semantics: a (job_type, dedupe_key) pair is one row. Enqueueing
 * while it is queued/running is a no-op; enqueueing after done/error revives
 * the same row. NULL dedupe_key rows are always inserted.
 */
class BackgroundJob
{
    public const TYPE_VIDEO_PROCESS    = 'video_process';   // one video photo: poster + rungs + sample clip
    public const TYPE_VIDEO_CHAPTERS   = 'video_chapters';  // one video photo: full-decode scene detection
    public const TYPE_SAMPLE_SYNC      = 'sample_sync';     // one photo or one gallery: public SEO clip
    public const TYPE_VARIANTS_REGEN   = 'variants_regen';  // scan library for missing image variants / queue videos
    public const TYPE_BACKUP_CREATE    = 'backup_create';   // admin "Create backup now"
    public const TYPE_TEST_SUITE_RUN   = 'test_suite_run';  // admin test suite run
    public const TYPE_ANALYTICS_REPARSE = 'analytics_reparse'; // admin web-analytics re-parse

    /** Job types each worker group claims. */
    public const GROUPS = [
        'media' => [
            self::TYPE_VIDEO_PROCESS,
            self::TYPE_SAMPLE_SYNC,
            self::TYPE_VARIANTS_REGEN,
        ],
        // Chapter detection is a full video decode (minutes for a long clip),
        // so it runs on its own worker and never blocks poster/rung/sample
        // work (or an admin repair) behind one long analyse.
        'chapters' => [
            self::TYPE_VIDEO_CHAPTERS,
        ],
        'admin' => [
            self::TYPE_BACKUP_CREATE,
            self::TYPE_TEST_SUITE_RUN,
            self::TYPE_ANALYTICS_REPARSE,
        ],
    ];

    private const TABLE = 'background_jobs';

    public static function groupFor(string $type): ?string
    {
        foreach (self::GROUPS as $group => $types) {
            if (in_array($type, $types, true)) {
                return $group;
            }
        }

        return null;
    }

    public static function wakeKey(string $group): string
    {
        return 'gallery:jobs:wake:' . $group;
    }

    /**
     * Enqueue a job. Returns the row id. A null/empty dedupe key always inserts.
     * $availableAt (a DB DATETIME string) defers the job until that moment -
     * used for a scheduled gallery's sample-clip sync.
     */
    public static function enqueue(string $type, array $payload = [], ?string $dedupeKey = null, ?int $priority = null, ?string $availableAt = null): int
    {
        $group = self::groupFor($type);
        if ($group === null) {
            throw new \InvalidArgumentException('Unknown background job type: ' . $type);
        }

        if ($dedupeKey !== null && $dedupeKey !== '') {
            if (strlen($dedupeKey) > 190) {
                $dedupeKey = 'h:' . sha1($dedupeKey);
            }
        } else {
            $dedupeKey = null;
        }

        $priority = $priority === null ? 5 : max(1, min(9, $priority));
        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        $availableAt = ($availableAt !== null && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $availableAt))
            ? $availableAt : null;
        $pdo = Database::connection();
        $own = !$pdo->inTransaction();

        if ($own) {
            $pdo->beginTransaction();
        }

        try {
            $id = 0;

            if ($dedupeKey !== null) {
                $lock = self::forUpdateSql();
                $existing = Database::run(
                    'SELECT id, status FROM ' . self::TABLE . ' WHERE job_type = ? AND dedupe_key = ?' . $lock,
                    [$type, $dedupeKey]
                )->fetch();

                if ($existing !== false) {
                    $id = (int) $existing['id'];
                    if (in_array((string) $existing['status'], ['queued', 'running'], true)) {
                        if ($availableAt !== null) {
                            Database::run(
                                'UPDATE ' . self::TABLE . ' SET payload_json = ?, priority = ?, available_at = ? WHERE id = ?',
                                [$payloadJson, $priority, $availableAt, $id]
                            );
                        } elseif ((string) $existing['status'] === 'queued') {
                            // A new event woke a deferred/retry-delayed job: it
                            // is needed now (e.g. a scheduled gallery was
                            // published immediately). Running rows are left
                            // alone - the worker already has them.
                            Database::run(
                                'UPDATE ' . self::TABLE . ' SET payload_json = ?, priority = ?, available_at = CURRENT_TIMESTAMP WHERE id = ?',
                                [$payloadJson, $priority, $id]
                            );
                        } else {
                            Database::run(
                                'UPDATE ' . self::TABLE . ' SET payload_json = ?, priority = ? WHERE id = ?',
                                [$payloadJson, $priority, $id]
                            );
                        }
                    } else {
                        Database::run(
                            'UPDATE ' . self::TABLE . ' SET status = ?, payload_json = ?, priority = ?, attempts = 0, '
                            . 'available_at = ' . ($availableAt !== null ? '?' : 'CURRENT_TIMESTAMP') . ', '
                            . 'started_at = NULL, finished_at = NULL, error = NULL, result_json = NULL, worker = NULL '
                            . 'WHERE id = ?',
                            array_merge(['queued', $payloadJson, $priority], $availableAt !== null ? [$availableAt, $id] : [$id])
                        );
                    }
                } else {
                    try {
                        if ($availableAt !== null) {
                            Database::run(
                                'INSERT INTO ' . self::TABLE . ' (job_type, dedupe_key, payload_json, status, priority, available_at) '
                                . 'VALUES (?, ?, ?, ?, ?, ?)',
                                [$type, $dedupeKey, $payloadJson, 'queued', $priority, $availableAt]
                            );
                        } else {
                            Database::run(
                                'INSERT INTO ' . self::TABLE . ' (job_type, dedupe_key, payload_json, status, priority) '
                                . 'VALUES (?, ?, ?, ?, ?)',
                                [$type, $dedupeKey, $payloadJson, 'queued', $priority]
                            );
                        }
                        $id = (int) $pdo->lastInsertId();
                    } catch (\PDOException $e) {
                        // A concurrent enqueue won the unique key race; adopt its row.
                        if ((string) $e->getCode() !== '23000') {
                            throw $e;
                        }
                        $row = Database::run(
                            'SELECT id FROM ' . self::TABLE . ' WHERE job_type = ? AND dedupe_key = ? LIMIT 1',
                            [$type, $dedupeKey]
                        )->fetch();
                        if ($row === false) {
                            throw $e;
                        }
                        $id = (int) $row['id'];
                    }
                }
            } else {
                if ($availableAt !== null) {
                    Database::run(
                        'INSERT INTO ' . self::TABLE . ' (job_type, dedupe_key, payload_json, status, priority, available_at) '
                        . 'VALUES (?, NULL, ?, ?, ?, ?)',
                        [$type, $payloadJson, 'queued', $priority, $availableAt]
                    );
                } else {
                    Database::run(
                        'INSERT INTO ' . self::TABLE . ' (job_type, dedupe_key, payload_json, status, priority) '
                        . 'VALUES (?, NULL, ?, ?, ?)',
                        [$type, $payloadJson, 'queued', $priority]
                    );
                }
                $id = (int) $pdo->lastInsertId();
            }

            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Wake the matching worker. If Redis is down the worker still sweeps
        // on its short blocking timeout, so a lost signal only adds latency.
        Cache::signal(self::wakeKey($group));

        return $id;
    }

    /**
     * Enqueue derived-media processing for one video photo: the poster/rung/
     * sample pipeline on the media worker plus chapter detection on its own
     * chapters worker (a full decode must not stall uploads/admin repairs).
     */
    public static function enqueueVideoProcess(int $photoId): int
    {
        $id = self::enqueue(
            self::TYPE_VIDEO_PROCESS,
            ['photo_id' => $photoId],
            'video:' . $photoId,
            5
        );
        try {
            self::enqueueChapters($photoId);
        } catch (\Throwable $e) {
            error_log('[jobs] could not queue chapters for photo ' . $photoId . ': ' . $e->getMessage());
        }

        return $id;
    }

    /** Enqueue full-decode chapter detection for one video photo. */
    public static function enqueueChapters(int $photoId): int
    {
        return self::enqueue(
            self::TYPE_VIDEO_CHAPTERS,
            ['photo_id' => $photoId],
            'chapters:' . $photoId,
            6
        );
    }

    /** Enqueue sample-clip sync for one photo (or a removed photo's filename). */
    public static function enqueueSampleSync(int $photoId, string $filename = ''): int
    {
        return self::enqueue(
            self::TYPE_SAMPLE_SYNC,
            ['photo_id' => $photoId, 'filename' => $filename],
            'photo:' . $photoId,
            4
        );
    }

    /**
     * Enqueue sample-clip sync for every video in a gallery (visibility change).
     * Pass $availableAt (the gallery's scheduled published_at) to defer the
     * sync until a scheduled gallery actually becomes visible.
     */
    public static function enqueueGallerySampleSync(int $galleryId, ?string $availableAt = null): int
    {
        return self::enqueue(
            self::TYPE_SAMPLE_SYNC,
            ['gallery_id' => $galleryId],
            'gallery:' . $galleryId,
            4,
            $availableAt
        );
    }

    /**
     * Claim the next runnable job for a worker group. Returns the row (with a
     * decoded `payload` array) or null.
     */
    public static function claimNext(string $group, string $worker): ?array
    {
        $types = self::GROUPS[$group] ?? [];
        if ($types === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($types), '?'));
        $pdo = Database::connection();
        $own = !$pdo->inTransaction();

        if ($own) {
            $pdo->beginTransaction();
        }

        try {
            $row = Database::run(
                'SELECT * FROM ' . self::TABLE . ' WHERE status = ? AND job_type IN (' . $placeholders . ') '
                . 'AND available_at <= CURRENT_TIMESTAMP ORDER BY priority ASC, id ASC LIMIT 1' . self::forUpdateSql(),
                array_merge(['queued'], $types)
            )->fetch();

            if ($row === false) {
                if ($own) {
                    $pdo->commit();
                }
                return null;
            }

            Database::run(
                'UPDATE ' . self::TABLE . ' SET status = ?, attempts = attempts + 1, '
                . 'started_at = CURRENT_TIMESTAMP, worker = ?, error = NULL WHERE id = ?',
                ['running', substr($worker, 0, 80), (int) $row['id']]
            );

            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $decoded = json_decode((string) ($row['payload_json'] ?? ''), true);
        $row['payload'] = is_array($decoded) ? $decoded : [];
        $row['id'] = (int) $row['id'];
        $row['status'] = 'running';
        $row['attempts'] = (int) ($row['attempts'] ?? 0) + 1;

        return $row;
    }

    public static function complete(int $id, ?array $result = null): void
    {
        Database::run(
            'UPDATE ' . self::TABLE . ' SET status = ?, finished_at = CURRENT_TIMESTAMP, error = NULL, result_json = ? WHERE id = ?',
            ['done', $result === null ? null : (json_encode($result, JSON_UNESCAPED_SLASHES) ?: '{}'), $id]
        );
    }

    /**
     * Mark a job failed. Retryable while attempts < max_attempts, with a small
     * backoff; after the cap the row stays as 'error' for the admin to see.
     */
    public static function fail(int $id, string $error, int $delaySeconds = 0): void
    {
        $row = Database::run('SELECT attempts, max_attempts FROM ' . self::TABLE . ' WHERE id = ? LIMIT 1', [$id])->fetch();
        if ($row === false) {
            return;
        }

        $attempts = (int) $row['attempts'];
        $max      = max(1, (int) $row['max_attempts']);
        $message  = mb_substr($error, 0, 500);

        if ($attempts < $max) {
            $params = [$message];
            if ($delaySeconds > 0) {
                if (self::driver() === 'sqlite') {
                    $available = "datetime('now', '+' || ? || ' seconds')";
                    $params[] = $delaySeconds;
                } else {
                    $available = 'DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ? SECOND)';
                    $params[] = $delaySeconds;
                }
            } else {
                $available = 'CURRENT_TIMESTAMP';
            }
            $params[] = $id;
            Database::run(
                'UPDATE ' . self::TABLE . ' SET status = ?, error = ?, available_at = ' . $available
                . ', started_at = NULL, worker = NULL WHERE id = ?',
                array_merge(['queued'], $params)
            );
            return;
        }

        Database::run(
            'UPDATE ' . self::TABLE . ' SET status = ?, error = ?, finished_at = CURRENT_TIMESTAMP WHERE id = ?',
            ['error', $message, $id]
        );
    }

    /**
     * Re-queue jobs whose worker died mid-run (or permanently failed them once
     * the attempt cap is spent). Returns the number of rows touched.
     */
    public static function recoverStale(int $maxAgeSeconds = 7200): int
    {
        $sql = self::driver() === 'sqlite'
            ? "(julianday('now') - julianday(started_at)) * 86400 > ?"
            : 'TIMESTAMPDIFF(SECOND, started_at, CURRENT_TIMESTAMP) > ?';

        $rows = Database::run(
            'SELECT id, attempts, max_attempts FROM ' . self::TABLE . ' WHERE status = ? AND started_at IS NOT NULL AND ' . $sql,
            ['running', max(60, $maxAgeSeconds)]
        )->fetchAll();

        $touched = 0;
        foreach ($rows as $row) {
            if ((int) $row['attempts'] < (int) $row['max_attempts']) {
                Database::run(
                    'UPDATE ' . self::TABLE . ' SET status = ?, started_at = NULL, worker = NULL, '
                    . 'error = ? WHERE id = ?',
                    ['queued', 'worker stopped before finishing; retrying', (int) $row['id']]
                );
            } else {
                Database::run(
                    'UPDATE ' . self::TABLE . ' SET status = ?, finished_at = CURRENT_TIMESTAMP, '
                    . 'error = ? WHERE id = ?',
                    ['error', 'worker stopped before finishing (attempts exhausted)', (int) $row['id']]
                );
            }
            $touched++;
        }

        return $touched;
    }

    /** The newest active (queued/running) job of a type, or null. */
    public static function activeJobFor(string $type, ?string $dedupeKey = null): ?array
    {
        if ($dedupeKey !== null) {
            $row = Database::run(
                'SELECT * FROM ' . self::TABLE . ' WHERE job_type = ? AND dedupe_key = ? AND status IN (?, ?) '
                . 'ORDER BY id DESC LIMIT 1',
                [$type, $dedupeKey, 'queued', 'running']
            )->fetch();
        } else {
            $row = Database::run(
                'SELECT * FROM ' . self::TABLE . ' WHERE job_type = ? AND status IN (?, ?) ORDER BY id DESC LIMIT 1',
                [$type, 'queued', 'running']
            )->fetch();
        }

        return $row === false ? null : $row;
    }

    public static function isActiveType(string $type): bool
    {
        return self::activeJobFor($type) !== null;
    }

    /** Recent jobs for an admin status view. */
    public static function recent(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));

        return Database::run(
            'SELECT * FROM ' . self::TABLE . ' ORDER BY id DESC LIMIT ' . $limit
        )->fetchAll();
    }

    /** Delete old finished jobs (called by housekeeping). */
    public static function prune(int $days = 30): int
    {
        $days = max(1, $days);
        $sql = self::driver() === 'sqlite'
            ? "DELETE FROM " . self::TABLE . " WHERE status IN ('done','error') AND finished_at < datetime('now', '-' || ? || ' days')"
            : "DELETE FROM " . self::TABLE . " WHERE status IN ('done','error') AND finished_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? DAY)";

        return Database::run($sql, [$days])->rowCount();
    }

    private static function driver(): string
    {
        return (string) Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    private static function forUpdateSql(): string
    {
        return self::driver() === 'sqlite' ? '' : ' FOR UPDATE';
    }
}
