-- 107 Event-driven background job queue.
--
-- Derived media (video renditions, posters, sample clips, chapters, dimensions)
-- used to be produced by cron workers that scanned the whole library on a
-- timer: video_rendition_worker probed 502 files every 10 minutes even when
-- every rung was already current. Jobs are now enqueued by the event that
-- creates the work (an upload, a live recording import, an admin action) and a
-- single Redis-woken worker claims only what is queued. The partial unique key
-- on (job_type, dedupe_key) keeps a re-enqueued photo/gallery to one active
-- row while still allowing many one-off jobs with dedupe_key NULL.
CREATE TABLE IF NOT EXISTS background_jobs (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_type     VARCHAR(40) NOT NULL,
    dedupe_key   VARCHAR(190) NULL DEFAULT NULL,
    payload_json TEXT NULL,
    status       ENUM('queued', 'running', 'done', 'error') NOT NULL DEFAULT 'queued',
    priority     TINYINT UNSIGNED NOT NULL DEFAULT 5,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at   DATETIME NULL,
    finished_at  DATETIME NULL,
    error        VARCHAR(500) NULL,
    result_json  TEXT NULL,
    worker       VARCHAR(80) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_background_jobs_dedupe (job_type, dedupe_key),
    KEY idx_background_jobs_claim (status, priority, available_at, id),
    KEY idx_background_jobs_type (job_type, status),
    KEY idx_background_jobs_finished (finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
