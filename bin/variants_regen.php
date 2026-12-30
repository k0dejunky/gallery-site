<?php

declare(strict_types=1);

/**
 * Regenerate missing media variants (admin "Regenerate missing" button /
 * variants_regen job): image thumb+web variants are rebuilt immediately; videos
 * with missing thumbs get one and videos that need the rest of the pipeline are
 * queued as individual video_process / sample_sync jobs rather than scanned on
 * a timer for ever.
 *
 * Usage: sudo -u www-data /usr/bin/php bin/variants_regen.php
 */

require __DIR__ . '/../app/bootstrap.php';

try {
    $out = \App\Core\VideoPipeline::regenerateMissing(static function (string $line): void {
        echo '[' . date('H:i:s') . '] ' . $line . "\n";
    });
    @unlink(dirname(__DIR__) . '/storage/cache/system-variant-stats.json');
    echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'variants_regen: ' . $e->getMessage() . "\n");
    exit(1);
}
