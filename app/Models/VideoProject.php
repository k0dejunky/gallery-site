<?php

namespace App\Models;

use App\Core\Database;

class VideoProject
{
    public static function findForUser(int $photoId, int $userId): ?array
    {
        $row = Database::run(
            'SELECT * FROM video_projects WHERE source_photo_id = ? AND user_id = ? LIMIT 1',
            [$photoId, $userId]
        )->fetch();
        return $row ?: null;
    }

    public static function find(int $id): ?array
    {
        $row = Database::run('SELECT * FROM video_projects WHERE id = ? LIMIT 1', [$id])->fetch();
        return $row ?: null;
    }

    public static function create(int $photoId, int $userId, string $title, array $project): array
    {
        Database::run(
            'INSERT INTO video_projects (source_photo_id, user_id, title, project_json, version)
             VALUES (?, ?, ?, ?, 1)',
            [$photoId, $userId, $title, json_encode($project, JSON_UNESCAPED_SLASHES)]
        );
        return self::find((int) Database::connection()->lastInsertId());
    }

    public static function save(int $id, int $userId, string $title, array $project, int $version): ?array
    {
        $changed = Database::run(
            'UPDATE video_projects SET title = ?, project_json = ?, version = version + 1,
             updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ? AND version = ?',
            [$title, json_encode($project, JSON_UNESCAPED_SLASHES), $id, $userId, $version]
        )->rowCount();
        return $changed ? self::find($id) : null;
    }

    public static function createExport(int $projectId, bool $saveOverOriginal = false, float $exportStart = 0, float $exportEnd = 0, int $exportWidth = 0, int $exportHeight = 0): int
    {
        $metadata = json_encode([
            'save_over_original' => $saveOverOriginal,
            'export_start' => $exportStart,
            'export_end' => $exportEnd,
            'export_width' => $exportWidth,
            'export_height' => $exportHeight,
        ]);
        Database::run(
            'INSERT INTO video_export_jobs (project_id, status, progress, metadata_json) VALUES (?, \'queued\', 0, ?)',
            [$projectId, $metadata]
        );
        $id = (int) Database::connection()->lastInsertId();
        \App\Core\Cache::signal('gallery:wake:video-export');

        return $id;
    }

    public static function exportJob(int $id, int $userId): ?array
    {
        $row = Database::run(
            'SELECT j.*, p.user_id, p.source_photo_id FROM video_export_jobs j
             JOIN video_projects p ON p.id = j.project_id
             WHERE j.id = ? AND p.user_id = ? LIMIT 1',
            [$id, $userId]
        )->fetch();
        return $row ?: null;
    }

    public static function updateExport(int $id, string $status, int $progress, ?string $output = null, ?string $error = null): void
    {
        Database::run(
            'UPDATE video_export_jobs SET status = ?, progress = ?, output_file = COALESCE(?, output_file),
             error = ?, started_at = CASE WHEN ? = \'running\' AND started_at IS NULL THEN CURRENT_TIMESTAMP ELSE started_at END,
             finished_at = CASE WHEN ? IN (\'completed\', \'failed\') THEN CURRENT_TIMESTAMP ELSE finished_at END
             WHERE id = ?',
            [$status, $progress, $output, $error, $status, $status, $id]
        );
    }

    /** Claim the oldest queued export for the supervised worker. */
    public static function claimNextExport(): ?int
    {
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $driver = (string) (require __DIR__ . '/../../config/database.php')['driver'];
            $lock = $driver === 'mysql' ? ' FOR UPDATE' : '';
            $job = Database::run(
                "SELECT id FROM video_export_jobs WHERE status = 'queued' ORDER BY created_at ASC, id ASC LIMIT 1" . $lock
            )->fetch();
            if (!$job) {
                $db->commit();
                return null;
            }
            $id = (int) $job['id'];
            Database::run(
                "UPDATE video_export_jobs SET status = 'running', progress = 1, attempts = attempts + 1, started_at = CURRENT_TIMESTAMP, error = NULL WHERE id = ? AND status = 'queued'",
                [$id]
            );
            $db->commit();
            return $id;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    public static function requeueExport(int $id): void
    {
        Database::run(
            "UPDATE video_export_jobs SET status = 'queued', progress = 0, finished_at = NULL WHERE id = ? AND status = 'failed' AND attempts < 3",
            [$id]
        );
    }

    public static function recoverStaleExports(): void
    {
        // Local time: matches CURRENT_TIMESTAMP semantics used when the job
        // was marked running (a UTC cutoff would misjudge staleness).
        $cutoff = date('Y-m-d H:i:s', time() - 6 * 3600);

        Database::run(
            "UPDATE video_export_jobs SET status = 'queued', progress = 0, finished_at = NULL WHERE status = 'running' AND started_at < ? AND attempts < 3",
            [$cutoff]
        );
    }
}
