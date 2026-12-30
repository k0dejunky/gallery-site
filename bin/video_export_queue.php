<?php

declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

use App\Models\VideoProject;

$php = is_executable('/usr/bin/php') ? '/usr/bin/php' : PHP_BINARY;
$worker = __DIR__ . '/video_export_worker.php';
$once = in_array('--once', $argv, true);

do {
    VideoProject::recoverStaleExports();
    try {
        $jobId = VideoProject::claimNextExport();
    } catch (Throwable $error) {
        error_log('[video-queue] claim failed: ' . $error->getMessage());
        \App\Core\Cache::waitSignal('gallery:wake:video-export', 10);
        continue;
    }

    if ($jobId === null) {
        if ($once) break;
        // Idle in Redis BLPOP; VideoProject::createExport signals this key so
        // the export starts immediately without a 5 s poll loop.
        \App\Core\Cache::waitSignal('gallery:wake:video-export', 15);
        continue;
    }

    $command = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . $jobId . ' 2>&1';
    exec($command, $output, $status);
    if ($status !== 0) {
        VideoProject::requeueExport($jobId);
        error_log('[video-queue] export #' . $jobId . ' failed (attempt limit is 3)');
    }
} while (!$once);
