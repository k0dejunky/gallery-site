<?php

declare(strict_types=1);

/**
 * Process one video photo: display dimensions + duration, poster frame, the
 * configured ladder rungs, the public SEO sample clip (created or pruned by
 * visibility) and scene-detected chapters.
 *
 * Normally launched by bin/jobs_worker.php for a queued video_process job that
 * was enqueued by the upload / live recording import / video editor /
 * watermark path. It can also be run by hand for one photo:
 *
 *   sudo -u www-data /usr/bin/php bin/video_process.php --photo=123
 */

require __DIR__ . '/../app/bootstrap.php';

$photoId = 0;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--photo=(\d+)$/', $arg, $m)) {
        $photoId = (int) $m[1];
    } elseif (ctype_digit($arg) && $photoId === 0) {
        $photoId = (int) $arg;
    }
}

if ($photoId <= 0) {
    fwrite(STDERR, "Usage: php bin/video_process.php --photo=ID\n");
    exit(2);
}

try {
    $result = \App\Core\VideoPipeline::processPhoto($photoId, static function (string $line): void {
        echo '[' . date('H:i:s') . '] ' . $line . "\n";
    });
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'video_process: ' . $e->getMessage() . "\n");
    exit(1);
}
