<?php

declare(strict_types=1);

/**
 * Sync the public SEO sample clip for one video photo (or every video in a
 * gallery). Enqueued by bin/jobs_worker.php as a sample_sync job when a
 * gallery's visibility / schedule / deletion state changes.
 *
 * Usage:
 *   php bin/sample_sync.php --photo=123 [--filename=abc.mp4]
 *   php bin/sample_sync.php --gallery=45
 */

require __DIR__ . '/../app/bootstrap.php';

$photoId   = 0;
$galleryId = 0;
$filename  = '';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--photo=(\d+)$/', $arg, $m)) {
        $photoId = (int) $m[1];
    } elseif (preg_match('/^--gallery=(\d+)$/', $arg, $m)) {
        $galleryId = (int) $m[1];
    } elseif (preg_match('/^--filename=(.+)$/', $arg, $m)) {
        $filename = $m[1];
    }
}

if ($galleryId > 0) {
    try {
        $out = \App\Core\VideoPipeline::syncGallerySamples($galleryId);
        echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'sample_sync: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($photoId <= 0) {
    fwrite(STDERR, "Usage: php bin/sample_sync.php --photo=ID | --gallery=ID\n");
    exit(2);
}

$out = \App\Core\VideoPipeline::syncSampleClip($photoId, $filename);
echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";

exit(($out['status'] ?? '') === 'failed' ? 1 : 0);
