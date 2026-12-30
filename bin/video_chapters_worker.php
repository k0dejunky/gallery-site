<?php

declare(strict_types=1);

/**
 * Manual video chapter backfill tool.
 *
 * Chapters are produced as part of the watched video_process job on upload /
 * live recording import / edit, and by explicit re-analysis. This CLI stays for
 * maintenance and debugging:
 *
 *   php bin/video_chapters_worker.php [--limit=N] [--photos=1,2,3]
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Core\Heartbeat;
use App\Core\VideoPipeline;

Heartbeat::touch('chapters');

$limit = 0;
$photos = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    } elseif (preg_match('/^--photos=([\d,]+)$/', $arg, $m)) {
        $photos = array_values(array_filter(array_map('intval', explode(',', $m[1]))));
    }
}

$logDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$lock = @fopen($logDir . '/chapters.lock', 'c');
if ($lock === false) {
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

if ((bool) config('app.video_chapters.enabled', true) !== true) {
    echo "chapters disabled in config\n";
    exit(0);
}

if ($photos !== []) {
    $rows = [];
    foreach ($photos as $id) {
        $row = Database::run('SELECT id FROM photos WHERE id = ? AND is_video = 1', [$id])->fetch();
        if ($row) {
            $rows[] = $row;
        }
    }
} else {
    $sql = 'SELECT id FROM photos WHERE is_video = 1 ORDER BY id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }
    $rows = Database::run($sql)->fetchAll();
}

$counts = ['analysed' => 0, 'skipped' => 0, 'too_short' => 0, 'no_cuts' => 0, 'failed' => 0];
foreach ($rows as $row) {
    $res = VideoPipeline::analyseChapters((int) $row['id'], static function (string $line): void {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n";
    });
    $status = (string) ($res['status'] ?? 'skipped');
    $counts[$status] = ($counts[$status] ?? 0) + 1;
}

echo 'chapters: ' . json_encode($counts) . "\n";
exit($counts['failed'] > 0 ? 1 : 0);
