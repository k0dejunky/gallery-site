<?php

declare(strict_types=1);

/**
 * Manual video media backfill tool.
 *
 * Automatic processing is event-driven: an upload, a live recording import, a
 * video-editor export/purge, a watermark re-encode or a gallery visibility
 * change enqueues video_process / sample_sync jobs and gallery-jobs@media
 * consumes them immediately (see app/Core/VideoPipeline.php). There is no cron
 * scan any more - the old every-10-minute worker probed all 502 sources and
 * rungs with ffprobe every tick (133 s) even when every derivative was current.
 *
 * This CLI remains for explicit maintenance after a restore/migration:
 *
 *   php bin/video_rendition_worker.php --once --limit=0          # queue all needing work
 *   php bin/video_rendition_worker.php --once --mismatched --limit=50
 *   php bin/video_rendition_worker.php --once --direct --limit=10  # run inline
 *   php bin/video_rendition_worker.php --once --photos=12,34       # specific photos
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Heartbeat;
use App\Core\VideoPipeline;
use App\Models\BackgroundJob;

Heartbeat::touch('rendition');

$limit = 0;
$mismatchOnly = false;
$direct = false;
$photos = [];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    } elseif ($arg === '--mismatched' || $arg === '--mismatched=1') {
        $mismatchOnly = true;
    } elseif ($arg === '--direct') {
        $direct = true;
    } elseif (preg_match('/^--photos=([\d,]+)$/', $arg, $m)) {
        $photos = array_values(array_filter(array_map('intval', explode(',', $m[1]))));
    }
}

$logDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$lock = @fopen($logDir . '/rendition.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "rendition: cannot open lock file\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "rendition: another backfill is already running\n";
    exit(0);
}

$say = static function (string $line): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n";
};

if ($photos !== []) {
    $failed = 0;
    foreach ($photos as $photoId) {
        try {
            $res = VideoPipeline::processPhoto($photoId, $say);
            $say('photo ' . $photoId . ': ' . json_encode($res, JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            $failed++;
            $say('photo ' . $photoId . ' FAILED: ' . $e->getMessage());
        }
    }
    exit($failed > 0 ? 1 : 0);
}

$rows = VideoPipeline::videosNeedingWork($mismatchOnly, $limit);
$queued = 0;
$failed = 0;

foreach ($rows as $row) {
    $photoId = (int) $row['id'];
    if ($direct) {
        try {
            VideoPipeline::processPhoto($photoId, $say);
            $queued++;
        } catch (\Throwable $e) {
            $failed++;
            $say('photo ' . $photoId . ' FAILED: ' . $e->getMessage());
        }
    } else {
        try {
            BackgroundJob::enqueueVideoProcess($photoId);
            $queued++;
        } catch (\Throwable $e) {
            $failed++;
            $say('could not queue photo ' . $photoId . ': ' . $e->getMessage());
        }
    }
}

$say('backfill ' . ($direct ? 'processed' : 'queued') . '=' . $queued . ' failed=' . $failed . ' candidates=' . count($rows));
exit($failed > 0 ? 1 : 0);
