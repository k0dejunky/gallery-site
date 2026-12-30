<?php

declare(strict_types=1);

/**
 * Manual public sample-clip sync (Google Video SEO). Automatic sync is
 * event-driven through video_process / sample_sync background jobs (enqueued
 * on upload, live recording import, and gallery visibility/deletion changes).
 *
 * Usage:
 *   php bin/generate_video_samples.php [--once] [--limit=N]
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Core\Heartbeat;
use App\Core\VideoPipeline;

Heartbeat::touch('video-samples');

$limit = 0;
$once  = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--once') {
        $once = true;
    } elseif (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    }
}

$logDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$lock = @fopen($logDir . '/video-samples.lock', 'c');
if ($lock === false) {
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$log = static function (string $line) use ($once): void {
    if (!$once) {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n";
    }
};

$rows = Database::run('SELECT id, filename FROM photos WHERE is_video = 1 ORDER BY id ASC')->fetchAll();
$counts = ['created' => 0, 'pruned' => 0, 'present' => 0, 'failed' => 0, 'not_public' => 0, 'no_source' => 0];
$seen = 0;

foreach ($rows as $row) {
    if ($limit > 0 && $seen >= $limit) {
        break;
    }
    $seen++;
    $res = VideoPipeline::syncSampleClip((int) $row['id'], (string) $row['filename'], $log);
    $status = (string) ($res['status'] ?? 'missing');
    $counts[$status] = ($counts[$status] ?? 0) + 1;
}

$log('sample clips: ' . json_encode($counts));
exit($counts['failed'] > 0 ? 1 : 0);
