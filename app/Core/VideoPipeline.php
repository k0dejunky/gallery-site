<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\BackgroundJob;
use App\Models\Photo;
use App\Models\VideoChapter;

/**
 * Derived-media pipeline for videos (and the missing-variant repair).
 *
 * Before this class four cron workers ran on a timer and walked the whole
 * library: video_rendition_worker probed every source and every existing rung
 * with ffprobe every 10 minutes (502 files = ~133 s per tick) even when every
 * derivative was already current, generate_video_samples scanned every video
 * every 5 minutes, chapters only ever looked at the first two photo ids, and
 * dimensions ran hourly. Each video is now processed once when it is created
 * (upload, live recording import, video editor export, watermark re-encode) by
 * the event-driven job queue; this class holds the one implementation the
 * jobs (and manual CLI tools) call.
 */
final class VideoPipeline
{
    /** Hard cap on one encode. */
    public const ENCODE_TIMEOUT = 2400;

    private static function uploadsDir(): string
    {
        return rtrim((string) config('app.uploads.dir'), '/');
    }

    private static function log(string $channel, string $line, ?callable $log = null): void
    {
        if ($log !== null) {
            $log($line);
        }
        $dir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents(
            $dir . '/' . $channel . '.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n",
            FILE_APPEND | LOCK_EX
        );
    }

    /** Source path for a filename: uploads root first, then uploads/exports. */
    public static function sourcePath(string $filename): ?string
    {
        $uploads = self::uploadsDir();
        if (is_file($uploads . '/' . $filename)) {
            return $uploads . '/' . $filename;
        }
        if (is_file($uploads . '/exports/' . $filename)) {
            return $uploads . '/exports/' . $filename;
        }

        return null;
    }

    /**
     * Process one video photo: dimensions + duration, poster, ladder rungs,
     * public sample clip, and scene-detected chapters. Idempotent: derivatives
     * that are already current are left alone, so a retry after a single failed
     * rung only does the remaining work.
     *
     * @return array<string, mixed>
     */
    public static function processPhoto(int $photoId, ?callable $log = null): array
    {
        $photo = Photo::find($photoId);
        if ($photo === null) {
            return ['ok' => true, 'photo_id' => $photoId, 'skipped' => 'photo row is gone'];
        }
        if ((int) ($photo['is_video'] ?? 0) !== 1) {
            return ['ok' => true, 'photo_id' => $photoId, 'skipped' => 'not a video'];
        }

        $filename = (string) $photo['filename'];
        $src = self::sourcePath($filename);
        if ($src === null) {
            throw new \RuntimeException('source file is missing for video photo ' . $photoId . ' (' . $filename . ')');
        }

        $uploads = self::uploadsDir();
        $config  = (array) config('app.uploads');
        $ladder  = video_ladder();
        if ($ladder === []) {
            throw new \RuntimeException('no video_ladder configured');
        }

        // The chunked-import path used to remux faststart in a detached child
        // (which under FPM was PHP_BINARY = php-fpm and silently did nothing).
        // Doing it here makes the stored original streamable for every path;
        // the helper is a no-op when the moov atom is already at the front.
        faststart_video_if_needed($src);
        clearstatcache(true, $src);
        $srcMtime = (int) @filemtime($src);

        // Every video photo should have a grid thumbnail; live recordings and
        // editor exports already create one, but a restored/migrated library
        // row may not.
        $thumb = $uploads . '/thumb_' . $filename;
        if (!is_file($thumb)) {
            create_video_thumbnail($src, $thumb, (int) $config['thumb_width'], (int) $config['thumb_height']);
        }

        $dims = video_display_dimensions($src);
        if ($dims === null) {
            throw new \RuntimeException('ffprobe could not read ' . $filename);
        }
        $srcW = (int) $dims['w'];
        $srcH = (int) $dims['h'];

        // Keep the row used by the player to size its box before metadata arrives.
        $rotation = (int) ($dims['rotation'] ?? 0);
        if ((int) ($photo['width'] ?? 0) !== $srcW
            || (int) ($photo['height'] ?? 0) !== $srcH
            || (int) ($photo['rotation'] ?? 0) !== $rotation) {
            Photo::setDimensions($photoId, $srcW, $srcH, $rotation);
        }
        if ((int) ($photo['duration_seconds'] ?? 0) <= 0) {
            Photo::setDuration($photoId, video_duration_seconds($src));
        }

        $built   = 0;
        $failed  = 0;
        $posterBuilt = false;

        // --- poster frame ---------------------------------------------------
        $poster = $uploads . '/poster_' . $filename;
        $posterStale = !is_file($poster) || (int) @filemtime($poster) < $srcMtime;
        if (!$posterStale && self::posterNeedsRebuild($poster, $srcW, $srcH)) {
            $posterStale = true;
        }
        if ($posterStale) {
            if (create_video_poster_frame($src, $poster)) {
                @chmod($poster, 0644);
                self::log('rendition', 'poster ' . $filename . ' ' . $srcW . 'x' . $srcH, $log);
                $built++;
                $posterBuilt = true;
            } else {
                @unlink($poster);
                $failed++;
                self::log('rendition', 'FAILED poster ' . $filename, $log);
            }
        }

        // --- ladder rungs ----------------------------------------------------
        foreach (self::orderPlan(video_ladder_plan($srcW, $srcH), $ladder) as $rung) {
            $dest = $uploads . '/' . $rung['prefix'] . $filename;

            $exists  = is_file($dest);
            $current = $exists && (int) @filemtime($dest) >= $srcMtime;
            if ($current && !self::rungIsMismatched($dest, $rung, $srcW, $srcH)) {
                continue;
            }

            // Encode to a temp name and move into place, so a killed worker
            // never leaves a half-written file that filemtime calls "current".
            $tmp = $dest . '.part' . getmypid();
            $ok  = create_video_rendition($src, $tmp, $rung, self::ENCODE_TIMEOUT);
            if ($ok && is_file($tmp)) {
                @chmod($tmp, 0644);
                if (@rename($tmp, $dest)) {
                    clearstatcache(true, $dest);
                    self::log(
                        'rendition',
                        $rung['key'] . ' ' . ($rung['label'] ?? '') . ' ' . $filename . ' '
                        . $srcW . 'x' . $srcH . ' ' . (int) filesize($dest) . ' bytes',
                        $log
                    );
                    $built++;
                } else {
                    @unlink($tmp);
                    $failed++;
                    self::log('rendition', 'FAILED rename ' . $rung['key'] . ' ' . $filename, $log);
                }
            } else {
                @unlink($tmp);
                $failed++;
                self::log('rendition', 'FAILED ' . $rung['key'] . ' ' . $filename, $log);
            }
        }

        // --- public SEO sample clip (created or pruned by visibility) --------
        $sample = self::syncSampleClip($photoId, $filename, $log);
        if (($sample['status'] ?? '') === 'failed') {
            $failed++;
        }

        // Chapters are a full decode (minutes for a long video): they are a
        // separate video_chapters job on their own worker so this pipeline
        // never holds the media queue behind one long scene detect.
        self::log(
            'rendition',
            'processed photo ' . $photoId . ' ' . $filename . ': built=' . $built
            . ' failed=' . $failed . ' sample=' . ($sample['status'] ?? '?')
            . ' chapters=deferred',
            $log
        );

        if ($failed > 0) {
            throw new \RuntimeException('video processing had ' . $failed . ' failed step(s) for photo ' . $photoId);
        }

        return [
            'ok'           => true,
            'photo_id'     => $photoId,
            'filename'     => $filename,
            'width'        => $srcW,
            'height'       => $srcH,
            'built'        => $built,
            'poster_built' => $posterBuilt,
            'sample'       => $sample['status'] ?? '',
        ];
    }

    /** Does this poster need rebuilding because a non-16:9 source was cropped? */
    private static function posterNeedsRebuild(string $poster, int $srcW, int $srcH): bool
    {
        if ($srcW <= 0 || $srcH <= 0) {
            return false;
        }
        $ar = $srcW / $srcH;
        if (abs($ar - (16 / 9)) / (16 / 9) <= 0.01) {
            return false;
        }

        return !video_poster_is_padded($poster, $srcW, $srcH);
    }

    /** Is an existing rung mis-shaped (wrong aspect or larger than its box)? */
    private static function rungIsMismatched(string $dest, array $rung, int $srcW, int $srcH): bool
    {
        if (!is_file($dest)) {
            return false;
        }
        $have = video_display_dimensions($dest);
        if ($have === null) {
            return true;
        }
        $haveW = (int) $have['w'];
        $haveH = (int) $have['h'];
        if ($haveW <= 0 || $haveH <= 0) {
            return true;
        }

        [$boxW, $boxH] = video_ladder_box($rung, $srcW, $srcH);
        if ($boxW > 0 && $haveW > $boxW + 2) {
            return true;
        }
        if ($boxH > 0 && $haveH > $boxH + 2) {
            return true;
        }

        $srcAr  = $srcW / $srcH;
        $haveAr = $haveW / $haveH;

        return $srcAr > 0 && abs($haveAr - $srcAr) / $srcAr > 0.01;
    }

    /** Rungs to build: mid first (player fallback), then ascending resolution. */
    private static function orderPlan(array $plan, array $ladder): array
    {
        $order = array_flip(array_column($ladder, 'key'));
        usort($plan, static function ($a, $b) use ($order): int {
            $aMid = ($a['key'] ?? '') === 'mid' ? 0 : 1;
            $bMid = ($b['key'] ?? '') === 'mid' ? 0 : 1;
            if ($aMid !== $bMid) {
                return $aMid <=> $bMid;
            }

            return ($order[$a['key']] ?? 0) <=> ($order[$b['key']] ?? 0);
        });

        return $plan;
    }

    /**
     * Create or prune the public sample clip for one video. Clips exist only
     * for videos in published, non-secret galleries.
     *
     * @return array{status:string,photo_id:int}
     */
    public static function syncSampleClip(int $photoId, string $filename = '', ?callable $log = null): array
    {
        $photo = $photoId > 0 ? Photo::find($photoId) : null;
        if ($filename === '' && $photo !== null) {
            $filename = (string) $photo['filename'];
        }
        if ($filename === '') {
            return ['status' => 'missing', 'photo_id' => $photoId];
        }

        $dest   = video_sample_path($filename);
        $public = $photo !== null && Photo::hasPublicGallery($photoId);
        if (!$public) {
            if ($dest !== '' && is_file($dest)) {
                @unlink($dest);
                self::log('video-samples', 'pruned clip for video ' . $photoId, $log);

                return ['status' => 'pruned', 'photo_id' => $photoId];
            }

            return ['status' => 'not_public', 'photo_id' => $photoId];
        }

        if ($dest !== '' && is_file($dest)) {
            return ['status' => 'present', 'photo_id' => $photoId];
        }

        $uploads = self::uploadsDir();
        $src = self::sourcePath($filename);
        if ($src === null) {
            $web = $uploads . '/web_' . $filename;
            if (is_file($web)) {
                $src = $web;
            }
        }
        if ($src === null) {
            self::log('video-samples', 'no source for video ' . $photoId . ' (' . $filename . ')', $log);

            return ['status' => 'no_source', 'photo_id' => $photoId];
        }

        if (create_video_sample_clip($src, $dest)) {
            self::log('video-samples', 'created clip for video ' . $photoId, $log);

            return ['status' => 'created', 'photo_id' => $photoId];
        }

        self::log('video-samples', 'failed to create clip for video ' . $photoId . ' (' . $filename . ')', $log);

        return ['status' => 'failed', 'photo_id' => $photoId];
    }

    /**
     * Sync every video's sample clip in a gallery (called when the gallery's
     * visibility, schedule, secret flag or deletion state changes).
     *
     * @return array{checked:int,created:int,pruned:int}
     */
    public static function syncGallerySamples(int $galleryId, ?callable $log = null): array
    {
        $rows = Database::run(
            'SELECT p.id, p.filename FROM gallery_photo gp
             INNER JOIN photos p ON p.id = gp.photo_id
             WHERE gp.gallery_id = ? AND p.is_video = 1',
            [$galleryId]
        )->fetchAll();

        $out = ['checked' => 0, 'created' => 0, 'pruned' => 0];
        foreach ($rows as $row) {
            $res = self::syncSampleClip((int) $row['id'], (string) $row['filename'], $log);
            $out['checked']++;
            if (($res['status'] ?? '') === 'created') {
                $out['created']++;
            } elseif (($res['status'] ?? '') === 'pruned') {
                $out['pruned']++;
            }
        }

        return $out;
    }

    /**
     * Scene-detect chapters for one video photo when missing or stale.
     *
     * @return array{status:string,chapters?:int}
     */
    public static function analyseChapters(int $photoId, ?callable $log = null): array
    {
        $photo = Photo::find($photoId);
        if ($photo === null || (int) ($photo['is_video'] ?? 0) !== 1) {
            return ['status' => 'skipped'];
        }
        $filename = (string) $photo['filename'];
        $src = self::sourcePath($filename);
        if ($src === null) {
            return ['status' => 'skipped'];
        }

        if (!VideoChapter::needsAnalysis($photoId, (int) @filemtime($src))) {
            return ['status' => 'skipped'];
        }

        $duration = (int) ($photo['duration_seconds'] ?? 0);
        if ($duration <= 0) {
            $duration = video_duration_seconds($src);
        }
        if ($duration < VideoChapter::MIN_DURATION) {
            return ['status' => 'too_short'];
        }

        $threshold = (float) config('app.video_chapters.scene_threshold', 0.35);
        $minGap    = (float) config('app.video_chapters.min_gap_seconds', 10.0);
        $maxChap   = (int) config('app.video_chapters.max_chapters', VideoChapter::MAX_CHAPTERS);

        $times = self::sceneTimes($src, $threshold);
        if ($times === null) {
            self::log('chapters', 'scene detection failed for photo ' . $photoId . ' (' . $filename . ')', $log);

            return ['status' => 'failed'];
        }

        $chapters = VideoChapter::parseSceneTimes($times, (float) $duration, $minGap, $maxChap);
        if ($chapters === []) {
            return ['status' => 'no_cuts'];
        }

        $titles = self::askChapterTitles($src, (float) $duration, $chapters, $log);
        if ($titles !== null) {
            foreach ($chapters as $i => $c) {
                $chapters[$i]['title'] = $titles[$i];
            }
        }

        $stored = VideoChapter::replaceForPhoto($photoId, $chapters);
        self::log(
            'chapters',
            'photo ' . $photoId . ' ' . $filename . ': ' . $stored . ' chapters from ' . count($times)
            . ' scene cuts' . ($titles !== null ? ' (AI titles)' : ''),
            $log
        );

        return ['status' => 'analysed', 'chapters' => $stored];
    }

    /** Scene-boundary timestamps from ffmpeg's scene filter (null on failure). */
    private static function sceneTimes(string $src, float $threshold): ?array
    {
        $ffmpeg = @is_executable('/usr/bin/ffmpeg') ? '/usr/bin/ffmpeg' : 'ffmpeg';
        $filter = "select='gt(scene," . rtrim(rtrim(number_format($threshold, 4, '.', ''), '0'), '.') . ")',showinfo";

        $cmd = 'timeout 900 ' . escapeshellarg($ffmpeg) . ' -nostdin -i ' . escapeshellarg($src)
            . ' -an -sn -vf ' . escapeshellarg($filter) . ' -f null - 2>&1';

        $output = [];
        @exec($cmd, $output, $rc);
        if ($rc !== 0) {
            return null;
        }

        $times = [];
        foreach ($output as $line) {
            if (!str_contains($line, 'showinfo') || !str_contains($line, 'pts_time:')) {
                continue;
            }
            if (preg_match('/pts_time:([0-9]+(?:\.[0-9]+)?)/', $line, $m)) {
                $times[] = (float) $m[1];
            }
        }

        return $times;
    }

    /** Ask the AI backend for short chapter titles (null when disabled/failed). */
    private static function askChapterTitles(string $src, float $duration, array $chapters, ?callable $log = null): ?array
    {
        $aiTitles = (bool) config('app.video_chapters.ai_titles', false);
        $driver   = (string) env_value('CATEGORIZER_DRIVER', 'ollama');
        if (!$aiTitles || count($chapters) < 2 || ($driver !== 'ollama' && $driver !== 'api')) {
            return null;
        }

        $images = [];
        $step   = (int) floor(count($chapters) / 3);
        $picks  = $step > 0 ? [0, $step, 2 * $step] : [0];
        foreach ($picks as $i) {
            $at  = (int) ($chapters[$i]['start'] + 5);
            $tmp = sys_get_temp_dir() . '/chapter_' . bin2hex(random_bytes(6)) . '.jpg';
            if (create_video_frame($src, $tmp, 640, 360, $at) && is_file($tmp)) {
                $data = @file_get_contents($tmp);
                if (is_string($data) && $data !== '') {
                    $images[] = base64_encode($data);
                }
            }
            @unlink($tmp);
        }
        if ($images === []) {
            return null;
        }

        $prompt = 'These are frames sampled from a ' . (int) round($duration)
            . ' second video, in order. Give one short title (2-5 words, no punctuation at the end) for EACH of the '
            . count($chapters) . ' chapters of this video, as a JSON array of strings in the same order.' . "\n"
            . 'Example: ["Opening", "Main set", "Closing"]';

        try {
            $raw = $driver === 'ollama'
                ? CategoryAdvisor::callOllama($prompt, $images)
                : CategoryAdvisor::callApi($prompt, $images);
        } catch (\Throwable $e) {
            self::log('chapters', 'title call failed: ' . $e->getMessage(), $log);

            return null;
        }

        if (preg_match('/\[.*\]/s', $raw, $m)) {
            $decoded = json_decode($m[0], true);
        } else {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded)) {
            return null;
        }

        $titles = [];
        foreach ($decoded as $t) {
            if (!is_string($t)) {
                continue;
            }
            $t = trim(preg_replace('/^[\s"\']+|[\s"\']+$/u', '', $t) ?? '');
            if ($t !== '') {
                $titles[] = mb_substr($t, 0, 60);
            }
        }

        return count($titles) === count($chapters) ? $titles : null;
    }

    /**
     * Does this video row need the full pipeline? Cheap stat/DB checks only -
     * no ffprobe; shape mismatches are handled by processPhoto when it runs.
     */
    public static function videoNeedsWork(array $photo): bool
    {
        $photoId  = (int) $photo['id'];
        $filename = (string) $photo['filename'];
        $src = self::sourcePath($filename);
        if ($src === null) {
            return false;
        }
        $srcMtime = (int) @filemtime($src);
        $uploads  = self::uploadsDir();

        $srcW = (int) ($photo['width'] ?? 0);
        $srcH = (int) ($photo['height'] ?? 0);
        if ($srcW <= 0 || $srcH <= 0) {
            return true;
        }

        $poster = $uploads . '/poster_' . $filename;
        if (!is_file($poster) || (int) @filemtime($poster) < $srcMtime) {
            return true;
        }

        // Only the rungs the plan wants for this source: a small clip is not
        // supposed to have an upscaled 1080p rung, so a missing unwanted rung
        // must never look like outstanding work.
        foreach (video_ladder_plan($srcW, $srcH) as $rung) {
            $dest = $uploads . '/' . ($rung['prefix'] ?? '') . $filename;
            if (!is_file($dest) || (int) @filemtime($dest) < $srcMtime) {
                return true;
            }
        }

        if (!is_file($uploads . '/thumb_' . $filename)) {
            return true;
        }

        return false;
    }

    /** Is chapter detection missing/stale for this video (and long enough)? */
    public static function chaptersNeedWork(array $photo): bool
    {
        if ((bool) config('app.video_chapters.enabled', true) !== true) {
            return false;
        }
        $photoId = (int) $photo['id'];
        $src = self::sourcePath((string) $photo['filename']);
        if ($src === null) {
            return false;
        }
        if (!VideoChapter::needsAnalysis($photoId, (int) @filemtime($src))) {
            return false;
        }
        $duration = (int) ($photo['duration_seconds'] ?? 0);
        if ($duration <= 0) {
            $duration = video_duration_seconds($src);
        }

        return $duration >= VideoChapter::MIN_DURATION;
    }

    /** Does this video's public sample clip disagree with its current visibility? */
    public static function sampleNeedsSync(array $photo): bool
    {
        $photoId = (int) $photo['id'];
        $filename = (string) $photo['filename'];
        $dest = video_sample_path($filename);
        if ($dest === '') {
            return false;
        }
        $public = Photo::hasPublicGallery($photoId);

        return ($public && !is_file($dest)) || (!$public && is_file($dest));
    }

    /**
     * Admin "Regenerate missing" / manual backfill: regenerate missing image
     * variants immediately, repair missing video thumbs and queue the videos
     * that need the rest of the pipeline (or a sample sync). Returns counts.
     *
     * @return array<string, int>
     */
    public static function regenerateMissing(?callable $log = null): array
    {
        $uploads = self::uploadsDir();
        $config  = (array) config('app.uploads');
        $rows = Database::run('SELECT id, filename, is_video, width, height, duration_seconds FROM photos ORDER BY id')->fetchAll();

        $out = [
            'total' => count($rows), 'image_fixed' => 0, 'thumbs_fixed' => 0,
            'videos_queued' => 0, 'chapters_queued' => 0, 'samples_queued' => 0, 'broken' => 0,
        ];

        foreach ($rows as $row) {
            $photoId  = (int) $row['id'];
            $filename = (string) $row['filename'];
            $src = self::sourcePath($filename);
            if ($src === null) {
                $out['broken']++;
                continue;
            }

            if ((int) $row['is_video'] === 1) {
                $thumb = $uploads . '/thumb_' . $filename;
                if (!is_file($thumb) && create_video_thumbnail($src, $thumb, $config['thumb_width'], $config['thumb_height'])) {
                    $out['thumbs_fixed']++;
                    self::log('rendition', 'thumb regenerated for video ' . $photoId, $log);
                }

                if (self::videoNeedsWork($row)) {
                    try {
                        BackgroundJob::enqueueVideoProcess($photoId);
                        $out['videos_queued']++;
                    } catch (\Throwable $e) {
                        error_log('[variants] could not queue video ' . $photoId . ': ' . $e->getMessage());
                    }
                    continue;
                }

                if (self::chaptersNeedWork($row)) {
                    try {
                        BackgroundJob::enqueueChapters($photoId);
                        $out['chapters_queued']++;
                    } catch (\Throwable $e) {
                        error_log('[variants] could not queue chapters for ' . $photoId . ': ' . $e->getMessage());
                    }
                }

                if (self::sampleNeedsSync($row)) {
                    try {
                        BackgroundJob::enqueueSampleSync($photoId, $filename);
                        $out['samples_queued']++;
                    } catch (\Throwable $e) {
                        error_log('[variants] could not queue sample sync for ' . $photoId . ': ' . $e->getMessage());
                    }
                }
                continue;
            }

            $thumb = $uploads . '/thumb_' . $filename;
            $web   = $uploads . '/web_' . $filename;
            $webpWeb   = preg_replace('/\.[^.]+$/', '.webp', $web);
            $webpThumb = preg_replace('/\.[^.]+$/', '.webp', $thumb);
            $need = !is_file($web) || !is_file($thumb)
                || ($webpWeb !== null && !is_file($webpWeb))
                || ($webpThumb !== null && !is_file($webpThumb));
            if ($need) {
                if (create_image_variants($src, $web, $thumb, $config['web_max_width'], $config['thumb_width'], $config['thumb_height'])) {
                    $out['image_fixed']++;
                } else {
                    $out['broken']++;
                }
            }
        }

        self::log(
            'rendition',
            'regenerate missing done: image_fixed=' . $out['image_fixed']
            . ' thumbs_fixed=' . $out['thumbs_fixed']
            . ' videos_queued=' . $out['videos_queued']
            . ' chapters_queued=' . $out['chapters_queued']
            . ' samples_queued=' . $out['samples_queued']
            . ' broken=' . $out['broken'],
            $log
        );

        return $out;
    }

    /**
     * List video photos needing work (for the manual backfill CLI). Checks
     * missing/stale derivative files; with $deep also probes existing rungs for
     * wrong shape (the old --mismatched repair).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function videosNeedingWork(bool $deep = false, int $limit = 0): array
    {
        $rows = Database::run(
            'SELECT id, filename, is_video, width, height, duration_seconds FROM photos WHERE is_video = 1 ORDER BY id ASC'
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            if (self::videoNeedsWork($row) || ($deep && self::videoHasMismatchedRung($row))) {
                $out[] = $row;
                if ($limit > 0 && count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    private static function videoHasMismatchedRung(array $photo): bool
    {
        $filename = (string) $photo['filename'];
        $src = self::sourcePath($filename);
        if ($src === null) {
            return false;
        }
        $dims = video_display_dimensions($src);
        if ($dims === null) {
            return false;
        }
        $uploads = self::uploadsDir();
        foreach (video_ladder() as $rung) {
            $dest = $uploads . '/' . ($rung['prefix'] ?? '') . $filename;
            if (is_file($dest) && self::rungIsMismatched($dest, $rung, (int) $dims['w'], (int) $dims['h'])) {
                return true;
            }
        }

        return false;
    }
}
