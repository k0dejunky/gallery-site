<?php

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

use App\Models\PhotoJob;

$php    = is_executable('/usr/bin/php') ? '/usr/bin/php' : PHP_BINARY;
$worker = __DIR__ . '/photo_edit_worker.php';
$once   = in_array('--once', $argv, true);

do {
    PhotoJob::recoverStale();
    try {
        $jobId = PhotoJob::claimNext();
    } catch (Throwable $error) {
        error_log('[photo-edit] claim failed: ' . $error->getMessage());
        \App\Core\Cache::waitSignal('gallery:wake:photo-edit', 10);
        continue;
    }

    if ($jobId === null) {
        if ($once) {
            break;
        }
        // Idle in Redis BLPOP; PhotoJob::createBulk* signals this key so a
        // queued edit starts immediately without a 5 s poll loop. The timeout
        // is only the safety net for a missed signal / Redis restart.
        \App\Core\Cache::waitSignal('gallery:wake:photo-edit', 15);
        continue;
    }

    $command = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . $jobId . ' 2>&1';
    exec($command, $output, $status);
    if ($status !== 0) {
        PhotoJob::requeue($jobId);
        error_log('[photo-edit] job #' . $jobId . ' failed (attempt limit is 3)');
    }
} while (!$once);
