<?php

declare(strict_types=1);

/**
 * Event-driven background job worker.
 *
 * Runs as a long-lived systemd service per group (gallery-jobs@media.service
 * and gallery-jobs@admin.service). While idle it blocks in Redis BLPOP on the
 * group's wake list - zero CPU and no database polling; enqueue() pushes a wake
 * signal so the matching worker reacts immediately. The short blocking timeout
 * (10 s) is only a safety net if Redis was unreachable when the job was queued
 * or a retried job's available_at becomes due without a new signal.
 *
 * `--once` drains the queue for a group and exits (manual debugging/tests).
 * The media group stands down while an AI vision worker holds its lock, exactly
 * like the old rendition worker did: transcoding alongside a model call starves
 * the model and the site.
 *
 * Usage:
 *   /usr/bin/php bin/jobs_worker.php --group=media          (systemd)
 *   /usr/bin/php bin/jobs_worker.php --group=admin          (systemd)
 *   /usr/bin/php bin/jobs_worker.php --group=media --once [--max-jobs=N]
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Cache;
use App\Core\Heartbeat;
use App\Core\TestSuite;
use App\Models\BackgroundJob;

$group = 'admin';
$once = false;
$maxJobs = 0;

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--group=(admin|media|chapters)$/', $arg, $m)) {
        $group = $m[1];
    } elseif ($arg === '--once') {
        $once = true;
    } elseif (preg_match('/^--max-jobs=(\d+)$/', $arg, $m)) {
        $maxJobs = (int) $m[1];
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php bin/jobs_worker.php --group=media|chapters|admin [--once] [--max-jobs=N]\n";
        exit(0);
    }
}

if (!isset(BackgroundJob::GROUPS[$group])) {
    fwrite(STDERR, "jobs_worker: unknown group '{$group}'\n");
    exit(2);
}

$root   = dirname(__DIR__);
$logDir = $root . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}

$heartbeatName = [
    'media'    => 'jobs-media',
    'admin'    => 'jobs-admin',
    'chapters' => 'jobs-chapters',
][$group] ?? ('jobs-' . $group);
$heartbeat = $heartbeatName;
$logFile   = $logDir . '/jobs.log';

$log = static function (string $line) use ($logFile): void {
    @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n", FILE_APPEND | LOCK_EX);
};

// One long-lived loop per group. --once is allowed to run next to the service:
// claimNext() uses a transaction + FOR UPDATE so two workers cannot take the
// same row.
$lock = null;
if (!$once) {
    $lockFile = $logDir . '/jobs-' . $group . '.lock';
    $lock = @fopen($lockFile, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        exit(0); // another worker for this group is already running
    }
}

$workerName = substr((string) gethostname() . ':jobs-' . $group . ':' . getmypid(), 0, 80);

/**
 * Run a CLI worker command and capture its combined output. proc_open (not
 * exec) so the parent keeps touching its heartbeat while a multi-minute video
 * encode runs: otherwise the watchdog would call a healthy busy worker stale.
 */
$run = static function (array $args, int $timeout = 0) use ($heartbeat): array {
    $php = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : '/usr/bin/php';
    $cmd = escapeshellarg($php);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string) $arg);
    }

    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $desc, $pipes);
    if (!is_resource($proc)) {
        return [1, 'proc_open failed for ' . $cmd];
    }
    @fclose($pipes[0]);
    @stream_set_blocking($pipes[1], false);
    @stream_set_blocking($pipes[2], false);

    $out = '';
    $started = time();
    $lastBeat = 0;
    $exit = -1;
    $timedOut = false;

    while (true) {
        $out .= (string) @stream_get_contents($pipes[1]);
        $out .= (string) @stream_get_contents($pipes[2]);
        if (time() - $lastBeat >= 5) {
            Heartbeat::touch($heartbeat);
            $lastBeat = time();
        }

        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = (int) ($status['exitcode'] ?? -1);
            break;
        }
        if ($timeout > 0 && (time() - $started) >= $timeout) {
            $timedOut = true;
            @proc_terminate($proc, 15);
            usleep(500000);
            $status = proc_get_status($proc);
            if ($status['running']) {
                @proc_terminate($proc, 9);
            }
            break;
        }
        usleep(100000);
    }

    $out .= (string) @stream_get_contents($pipes[1]);
    $out .= (string) @stream_get_contents($pipes[2]);
    @fclose($pipes[1]);
    @fclose($pipes[2]);
    $closeRc = @proc_close($proc);
    if ($timedOut) {
        return [124, rtrim($out) . "\ntimed out after {$timeout}s"];
    }
    if ($exit === -1) {
        $exit = (int) $closeRc;
    }

    return [$exit, trim($out)];
};

/** Are the AI vision workers holding the CPU/lock? */
$aiLockHeld = static function () use ($logDir): ?string {
    foreach (['describer.lock', 'categorizer.lock'] as $name) {
        $fh = @fopen($logDir . '/' . $name, 'c');
        if ($fh !== false) {
            $busy = !flock($fh, LOCK_EX | LOCK_NB);
            @fclose($fh);
            if ($busy) {
                return $name;
            }
        }
    }

    return null;
};

$execute = static function (array $job) use ($root, $run, $log): array {
    $type    = (string) $job['job_type'];
    $payload = (array) ($job['payload'] ?? []);
    $bin     = $root . '/bin/';

    switch ($type) {
        case BackgroundJob::TYPE_VIDEO_PROCESS:
            $photoId = (int) ($payload['photo_id'] ?? 0);
            if ($photoId <= 0) {
                throw new \RuntimeException('video_process payload has no photo_id');
            }
            [$rc, $out] = $run([$bin . 'video_process.php', '--photo=' . $photoId], 10800);
            return [$rc, $out, ['photo_id' => $photoId]];

        case BackgroundJob::TYPE_VIDEO_CHAPTERS:
            $photoId = (int) ($payload['photo_id'] ?? 0);
            if ($photoId <= 0) {
                throw new \RuntimeException('video_chapters payload has no photo_id');
            }
            [$rc, $out] = $run([$bin . 'video_chapters_worker.php', '--photos=' . $photoId], 1800);
            return [$rc, $out, ['photo_id' => $photoId]];

        case BackgroundJob::TYPE_SAMPLE_SYNC:
            $args = [$bin . 'sample_sync.php'];
            $galleryId = (int) ($payload['gallery_id'] ?? 0);
            $photoId   = (int) ($payload['photo_id'] ?? 0);
            if ($galleryId > 0) {
                $args[] = '--gallery=' . $galleryId;
                [$rc, $out] = $run($args, 1800);
                return [$rc, $out, ['gallery_id' => $galleryId]];
            }
            if ($photoId <= 0) {
                throw new \RuntimeException('sample_sync payload has no photo_id or gallery_id');
            }
            $args[] = '--photo=' . $photoId;
            $filename = (string) ($payload['filename'] ?? '');
            if ($filename !== '') {
                $args[] = '--filename=' . $filename;
            }
            [$rc, $out] = $run($args, 900);
            return [$rc, $out, ['photo_id' => $photoId]];

        case BackgroundJob::TYPE_VARIANTS_REGEN:
            [$rc, $out] = $run([$bin . 'variants_regen.php'], 3600);
            return [$rc, $out, []];

        case BackgroundJob::TYPE_BACKUP_CREATE:
            // bin/gallery_backup.php is the same hardened writer cron uses: it
            // takes .running, writes and verifies the archive, syncs offsite and
            // clears .running. It detaches the multi-minute bash and returns.
            [$rc, $out] = $run([$bin . 'gallery_backup.php'], 300);
            return [$rc, $out, []];

        case BackgroundJob::TYPE_TEST_SUITE_RUN:
            $runId = (string) ($payload['run_id'] ?? '');
            if ($runId === '' || !preg_match('/^[A-Za-z0-9-]+$/', $runId)) {
                throw new \RuntimeException('test_suite_run payload has an invalid run_id');
            }
            [$rc, $out] = $run([$bin . 'test_runner.php', $runId], 7200);
            $state = null;
            try {
                $state = TestSuite::readRun($runId);
            } catch (\Throwable $e) {
                $state = null;
            }
            if (is_array($state) && (string) ($state['status'] ?? '') === 'complete') {
                // Exit code 3 means "the suite completed and some tests failed";
                // that is a finished job, not a crashed runner.
                return [0, $out, [
                    'run_id' => $runId,
                    'failed' => (int) ($state['failed'] ?? 0),
                    'passed' => (int) ($state['passed'] ?? 0),
                ]];
            }
            if ($rc !== 0) {
                // Make the admin page reflect a crashed runner instead of
                // leaving the run "pending" for ever.
                try {
                    if (is_array($state) && in_array((string) ($state['status'] ?? ''), ['pending', 'running'], true)) {
                        $state['status'] = 'failed';
                        $state['error'] = mb_substr('Worker exited with code ' . $rc . ': ' . $out, 0, 500);
                        $state['finished_at'] = date('c');
                        TestSuite::writeRun($state);
                    }
                } catch (\Throwable $e) {
                    // Best effort only; the job row records the failure.
                }
            }
            return [$rc, $out, ['run_id' => $runId]];

        case BackgroundJob::TYPE_ANALYTICS_REPARSE:
            $from = (string) ($payload['from'] ?? '');
            $to   = (string) ($payload['to'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                throw new \RuntimeException('analytics_reparse payload has invalid dates');
            }
            [$rc, $out] = $run([$bin . 'aggregate_access_log.php', '--from=' . $from, '--to=' . $to], 3600);
            return [$rc, $out, ['from' => $from, 'to' => $to]];
    }

    throw new \RuntimeException('unsupported job type: ' . $type);
};

$processed = 0;
$lastMaintenance = 0;

while (true) {
    Heartbeat::touch($heartbeat);

    $now = time();
    if ($now - $lastMaintenance >= 60) {
        try {
            $recovered = BackgroundJob::recoverStale(6 * 3600);
            if ($recovered > 0) {
                $log('group=' . $group . ' recovered stale jobs=' . $recovered);
            }
        } catch (\Throwable $e) {
            $log('group=' . $group . ' stale recovery failed: ' . $e->getMessage());
        }
        $lastMaintenance = $now;
    }

    if ($group === 'media' || $group === 'chapters') {
        $held = $aiLockHeld();
        if ($held !== null) {
            if ($once) {
                break;
            }
            Cache::waitSignal(BackgroundJob::wakeKey($group), 5);
            continue;
        }
    }

    try {
        $job = BackgroundJob::claimNext($group, $workerName);
    } catch (\Throwable $e) {
        $log('group=' . $group . ' claim failed: ' . $e->getMessage());
        if ($once) {
            exit(1);
        }
        Cache::waitSignal(BackgroundJob::wakeKey($group), 5);
        continue;
    }

    if ($job === null) {
        if ($once || ($maxJobs > 0 && $processed >= $maxJobs)) {
            break;
        }
        Cache::waitSignal(BackgroundJob::wakeKey($group), 10);
        continue;
    }

    $id     = (int) $job['id'];
    $type   = (string) $job['job_type'];
    $started = microtime(true);
    $log('start id=' . $id . ' type=' . $type . ' attempt=' . (int) $job['attempts'] . ' worker=' . $workerName);

    try {
        [$rc, $out, $result] = $execute($job);
        $seconds = round(microtime(true) - $started, 2);
        if ($rc === 0) {
            BackgroundJob::complete($id, $result + ['seconds' => $seconds]);
            $log('done id=' . $id . ' type=' . $type . ' seconds=' . $seconds);
        } else {
            $error = 'exit ' . $rc . ': ' . trim((string) preg_replace('/\s+/', ' ', $out));
            BackgroundJob::fail($id, $error, 60 * max(1, (int) $job['attempts']));
            $log('failed id=' . $id . ' type=' . $type . ' seconds=' . $seconds . ' ' . mb_substr($error, 0, 300));
        }
    } catch (\Throwable $e) {
        $seconds = round(microtime(true) - $started, 2);
        try {
            BackgroundJob::fail($id, $e->getMessage(), 60 * max(1, (int) $job['attempts']));
        } catch (\Throwable $failError) {
            $log('fail-write error id=' . $id . ': ' . $failError->getMessage());
        }
        $log('error id=' . $id . ' type=' . $type . ' seconds=' . $seconds . ' ' . mb_substr($e->getMessage(), 0, 300));
    }

    $processed++;
    if ($maxJobs > 0 && $processed >= $maxJobs) {
        break;
    }
}

exit(0);
