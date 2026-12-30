<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;
use App\Core\DiskUsage;
use App\Models\Category;
use App\Models\FunnelEvent;
use App\Models\Gallery;
use App\Models\PageVisit;
use App\Models\OrphanedUploads;
use App\Models\Photo;
use App\Models\Stats;
use App\Models\Subscription;

class AdminController extends Controller
{
    public function dashboard(): void
    {
        if (!Auth::isAdmin()) {
            // A signed-in member has no business on the admin login form: it
            // is a second login surface they can never use, and it used to be
            // shown to anyone with an account. Impersonation is the exception
            // - the operator needs a way back to the console.
            if (Auth::check() && empty($_SESSION['impersonator_id'])) {
                $this->redirect('/wall');
                return;
            }

            $this->viewStandalone('admin/login');
            return;
        }

        // Operational alerts: failed background backup, silent cron, brute-
        // force spikes. Email versions go out throttled via Mailer.
        $backupFailure = \App\Core\Housekeeping::consumeBackupFailure();
        $security      = \App\Models\Stats::security();

        if ($security['fails_hour'] >= 25) {
            \App\Core\Mailer::adminAlert(
                'login-spike',
                'Login failure spike',
                sprintf("%d failed logins in the last hour. Review /admin/system for offending IPs.", $security['fails_hour']),
                21600
            );
        } else {
            \App\Core\Mailer::clearAlert('login-spike');
        }

        $root = dirname(__DIR__, 2);
        $cronAge = null;

        if (is_file($root . '/storage/logs/cron.log')) {
            $cronAge = (int) round((time() - filemtime($root . '/storage/logs/cron.log')) / 60);
        }

        if ($cronAge !== null && $cronAge > 45) {
            \App\Core\Mailer::adminAlert(
                'cron-stale',
                'Housekeeping cron may be down',
                "Last housekeeping run was {$cronAge} minutes ago (expected every ~15).\nCheck /etc/cron.d/gallery-housekeeping on the server.",
                86400
            );
        } else {
            \App\Core\Mailer::clearAlert('cron-stale');
        }

        // The breakdown is computed in the BACKGROUND (the housekeeping
        // refreshes it every 15 minutes) and cached. The dashboard used
        // to walk the whole storage tree on every load - 280,000 stat()
        // calls, 3.4 to 4.0 seconds, all of it FPM CPU.
        $disk = DiskUsage::cached()['breakdown'] ?? DiskUsage::quick();

        $storagePeriod = (string) ($_GET['period'] ?? 'week');
        if (!in_array($storagePeriod, ['day', 'week', 'month', 'year', 'all'], true)) {
            $storagePeriod = 'week';
        }

        $viewPeriod = (string) ($_GET['vt'] ?? 'month');
        if (!in_array($viewPeriod, ['day', 'week', 'month', 'year', 'all'], true)) {
            $viewPeriod = 'month';
        }

        // Chat statistics: AI master switch, the training queue (pairs waiting
        // vs actually trained by the training PC) and whether the base model
        // is online.
        $trainerSince = \App\Core\ChatSettings::trainerSinceId();
        $chatStats = [
            'aiEnabled'    => \App\Core\ChatSettings::aiEnabled(),
            'pairsWaiting' => (int) Database::run(
                'SELECT COUNT(*) FROM chat_training_pairs WHERE cleaned = 1 AND id > ?',
                [$trainerSince]
            )->fetchColumn(),
            'pairsTrained' => \App\Core\ChatSettings::trainerTrainedPairs(),
            'baseOnline'   => (bool) (\App\Core\ChatAi::ping()['hasBase'] ?? false),
        ];

        $this->viewAdmin('dashboard', [
            'summary'   => Stats::summary(),
            'growth'    => Stats::growth(),
            'finance'   => \App\Models\Stats::finance(),
            'feed'      => \App\Models\Stats::feed(),
            'galleryLevels' => Stats::galleryLevels(),
            'storageTrend' => \App\Models\Stats::storageTrend($storagePeriod),
            'storagePeriod' => $storagePeriod,
            'security'  => $security,
            'backupFailure' => $backupFailure,
            'cronAgeMin' => $cronAge,
            'disk'       => $disk,

            // Additional statistics.
            'viewPeriod' => $viewPeriod,
            'viewTrends' => \App\Models\Stats::contentViewTrends($viewPeriod),
            'pageVisits' => \App\Models\PageVisit::uniqueTrends($viewPeriod),
            'growthSeries' => \App\Models\Stats::growthSeries(6),
            'topContentStats' => \App\Models\Stats::topContent(5),
            'planDistribution' => \App\Models\Stats::planDistribution(),
            'supportStats' => \App\Models\Stats::supportStats(),
            'autopostFailed' => \App\Models\AutoPostQueue::failed(6),
            'autopostCounts' => \App\Models\AutoPostQueue::statusCounts(),
            // One strip with the things that need a human, each linking to
            // the page that fixes it. Only rendered when something is wrong.
            'attention'      => $this->attentionItems(),
            'chatStats'  => $chatStats,
            'liveStatus' => \App\Models\LiveSession::status(),
        ]);
    }

    /**
     * Admin: list every gallery in one place with per-row Manage / Edit /
     * Delete actions. This is the landing page for the dashboard's
     * "Manage Galleries" quick action and the admin sidebar's
     * "Gallery Management" item.
     */
    public function galleries(): void
    {
        Auth::requirePermission('galleries');

        $type      = (string) ($_GET['type'] ?? 'all');
        $levelKey  = (string) ($_GET['level'] ?? 'all');
        $categoryKey = (string) ($_GET['categories'] ?? 'all');
        $contentKey  = (string) ($_GET['content'] ?? 'all');
        $filters   = [];

        if (in_array($type, ['images', 'videos'], true)) {
            $filters['type'] = $type;
        } else {
            $type = 'all';
        }

        $level = ($levelKey === 'all' || !ctype_digit($levelKey)) ? null : (int) $levelKey;
        if ($level !== null && $level >= 0 && $level <= 3) {
            $filters['min_level'] = $level;
        } else {
            $level = null;
        }

        // The galleries with nothing filed under them. The list itself shows
        // which ones those are, but an admin working through the backlog
        // needs to see only them.
        if (!in_array($categoryKey, ['all', 'uncategorized'], true)) {
            $categoryKey = 'all';
        }
        if ($categoryKey === 'uncategorized') {
            $filters['uncategorized'] = true;
        }

        // SFW / NSFW switch. Prod already holds 228 galleries created before
        // the flag existed, so "mark NSFW" is the bulk action that lets the
        // owner classify the archive instead of editing 228 forms.
        if (!in_array($contentKey, ['all', 'sfw', 'nsfw'], true)) {
            $contentKey = 'all';
        }
        if ($contentKey !== 'all') {
            $filters['content'] = $contentKey;
        }

        if (Auth::isSuperAdmin()) {
            $filters['include_secret'] = true;
        }
        $galleries = Gallery::all($filters);

        $galleryIds = array_map('intval', array_column($galleries, 'id'));

        $this->viewAdmin('galleries', [
            'galleries'   => $galleries,
            'covers'      => Gallery::firstPhotos($galleryIds),
            'galleryCategories' => \App\Models\Gallery::categoriesBulk($galleryIds),
            'filterType'  => $type,
            'filterLevel' => $level,
            'filterCategories' => $categoryKey,
            'filterContent' => $contentKey,
            'queuedGalleries' => Gallery::queuedForPublishing(Auth::isSuperAdmin()),
            'importSettings'  => \App\Models\ImportSettings::all(),
            'duplicateReport' => \App\Core\DuplicateGalleries::report(),
            // The bulk bar can assign a category, so it needs the list.
            'categories'  => \App\Models\Category::all(),
        ]);
    }

    /**
     * Re-run the duplicate-gallery scan on demand and refresh the persisted
     * report used by the gallery management page and the system tab.
     */
    public function duplicateScan(): void
    {
        Auth::requirePermission('galleries');

        $report = \App\Core\DuplicateGalleries::scan();
        \App\Core\DuplicateGalleries::persist($report);

        $groups = count($report['exact'] ?? []);
        $redundant = \App\Core\DuplicateGalleries::redundantCount($report);
        \App\Models\AuditLog::record((int) (Auth::user()['id'] ?? 0), 'read', 'duplicate_scan', null,
            "Duplicate-gallery scan: {$groups} identical groups, {$redundant} redundant galleries");

        $this->flash('success', "Duplicate scan done — {$groups} identical group(s), {$redundant} redundant gallery(s).");
        $this->redirect('/admin/galleries');
    }

    /**
     * Save the folder-import app settings from the gallery management page.
     * The settings are stored on the site; each machine's folder-import worker
     * pulls the settings for its own machine name on every import run. When a
     * machine name is supplied, the host/posted folders are stored under that
     * machine so multiple boxes each keep their own local paths.
     */
    public function saveImportSettings(): void
    {
        Auth::requirePermission('galleries');

        $post    = fn (string $key, string $default = ''): string => trim((string) $this->request->post($key, $default));
        $machine = $post('import_machine');

        $current = \App\Models\ImportSettings::all();
        $token   = $post('import_token');
        if ($token === '' || $token === '********') {
            $token = (string) $current['import_token'];
        }

        \App\Models\ImportSettings::save([
            'enabled'          => !empty($this->request->post('import_enabled', '0')),
            'schedule'         => $post('import_schedule'),
            'interval_minutes' => $post('import_interval_minutes', '0'),
            'import_token'     => $token,
            'spacing_hours'    => $post('import_spacing_hours', '24'),
            'min_level'        => $post('import_min_level', '0'),
            'description'      => $post('import_description'),
            'is_secret'        => !empty($this->request->post('import_is_secret', '0')),
            'host_folder'      => $post('import_host_folder'),
            'posted_folder'    => $post('import_posted_folder'),
        ], $machine);

        $this->flash('success', 'Import app settings saved — the ' . ($machine !== '' ? $machine . ' ' : '') . 'folder-import app picks them up on its next run.');
        $this->redirect('/admin/galleries');
    }

    public function login(): void
    {
        $email    = $this->request->input('email');
        $password = (string) $this->request->post('password', '');
        $remember = $this->request->post('remember_me', null) !== null;
        $result   = Auth::attempt($email, $password, $this->request->ip(), $remember);

        if ($result === '2fa') {
            $_SESSION['2fa_remember'] = $remember ? 1 : 0;
            $this->redirect('/login/2fa');
        }

        if ($result !== true) {
            $this->flash('error', is_string($result) ? $result : 'Invalid email or password.');
            $this->redirect('/admin');
        }

        if (!Auth::isAdmin()) {
            $this->flash('error', 'This account does not have admin access.');
            $this->redirect('/galleries');
        }

        $this->flash('success', 'Welcome back, admin!');
        $this->redirect('/admin');
    }

    public function manageGallery(int $id): void
    {
        Auth::requirePermission('dashboard');
        $gallery = Gallery::find($id);

        if ($gallery === null) {
            $this->notFound();
            return;
        }

        if (!empty($gallery['is_secret']) && !Auth::isSuperAdmin()) {
            $this->notFound();
            return;
        }

        $tags     = \App\Models\Tag::forGallery($id);
        $tagValue = implode(', ', array_map(static fn (array $t): string => (string) $t['name'], $tags));

        $this->viewAdmin('manage', [
            'gallery'   => $gallery,
            'photos'    => Gallery::photos($id),
            'categories' => Category::all(),
            'assigned'  => array_map(
                static fn (array $category): int => (int) $category['id'],
                Gallery::categories($id)
            ),
            'suggestions' => \App\Models\CategorySuggestion::pendingFor($id),
            'suggestionJob' => \App\Models\CategorySuggestion::jobFor($id),
            'descriptionSuggestion' => \App\Models\DescriptionSuggestion::pendingFor($id),
            'descriptionJob' => \App\Models\DescriptionSuggestion::jobFor($id),
            'tagValue'  => $tagValue,
            'activeEditJob' => \App\Models\PhotoJob::latestForGallery($id),
            'queuedGalleries' => Gallery::queuedForPublishing(Auth::isSuperAdmin()),
            'allowedUsers' => !empty($gallery['is_secret']) ? Gallery::allowedUsers($id) : [],
            'accessUsers' => Auth::isSuperAdmin() ? \App\Models\User::allForGalleryAccess() : [],
            // Staged drag-and-drop uploads (same pending area the create page
            // uses), so the manage page resumes tiles on a revisit.
            'pendingFiles' => (new \App\Controllers\GalleryController($this->request))->pendingListMeta(),
        ]);
    }

    /**
     * Admin: show staged uploads that were abandoned before their gallery
     * was created. These are files still sitting in session staging dirs.
     */
    public function abandonedUploads(): void
    {
        Auth::requirePermission('dashboard');

        // Everything that lives under storage/uploads and needs a human:
        // staged files that never became a gallery, whole staging folders,
        // and files nothing refers to any more (root, SEO clips, chat).
        $orphans     = OrphanedUploads::scan();
        $orphanTotal = count($orphans);
        $perPage     = 12;
        $pages       = max(1, (int) ceil($orphanTotal / $perPage));
        $page        = min(max(1, (int) $this->request->query('page', 1)), $pages);

        $this->viewAdmin('abandoned', [
            'uploads'     => Photo::abandonedPending(),
            'galleries'   => Gallery::all(['include_secret' => Auth::isSuperAdmin()]),
            'pendingDirs' => $this->pendingDirs(),
            'orphans'     => array_slice($orphans, ($page - 1) * $perPage, $perPage),
            'orphanTotal' => $orphanTotal,
            'orphanBytes' => (int) array_sum(array_column($orphans, 'size')),
            'orphanPage'  => $page,
            'orphanPages' => $pages,
        ]);
    }

    /**
     * Admin: remove an interrupted chunked upload (session .chunks/<uid> or
     * the folder-import staging set) that never produced a usable file.
     */
    public function deleteAbandonedChunks(): void
    {
        Auth::requirePermission('galleries');

        $session = (string) $this->request->post('session', '');
        $file    = (string) $this->request->post('file', '');

        if ($session === 'import') {
            // file = "<gallery>/<uid>"
            if (!preg_match('#^[A-Za-z0-9_-]+/[A-Za-z0-9_-]+$#', $file)) {
                $this->flash('error', 'Invalid upload reference.');
                $this->redirect('/admin/abandoned-uploads');
                return;
            }
            [$gallery, $uid] = explode('/', $file, 2);
            $target = config('app.uploads.dir') . '/pending/import/' . $gallery . '/' . $uid;
        } else {
            if (!preg_match('/^[A-Za-z0-9_,-]+$/', $session)
                || !preg_match('/^[A-Za-z0-9_-]+$/', $file)) {
                $this->flash('error', 'Invalid upload reference.');
                $this->redirect('/admin/abandoned-uploads');
                return;
            }
            $target = config('app.uploads.dir') . '/pending/' . $session . '/.chunks/' . $file;
        }

        $base   = realpath(config('app.uploads.dir') . '/pending');
        $target = realpath($target);

        if ($base === false || $target === false
            || strncmp($target, $base, strlen($base)) !== 0
            || !is_dir($target)) {
            $this->flash('error', 'That upload is no longer available.');
            $this->redirect('/admin/abandoned-uploads');
            return;
        }

        self::rrmdir($target);

        \App\Models\AuditLog::record((int) Auth::user()['id'], 'delete', 'abandoned_upload', null,
            'Deleted incomplete upload chunks "' . $file . '" (' . $session . ')');
        $this->flash('success', 'Incomplete upload removed.');
        $this->redirect('/admin/abandoned-uploads');
    }

    private static function rrmdir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Staging folders under uploads/pending (a session that never finished),
     * with their size and age, for the "Staging folders" section.
     */
    private function pendingDirs(): array
    {
        $base = config('app.uploads.dir') . '/pending';
        $out  = [];

        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $size  = 0;
            $count = 0;

            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                $size += $file->getSize();
                $count++;
            }

            $out[] = [
                'name'  => basename($dir),
                'size'  => $size,
                'files' => $count,
                'age_h' => (int) ((time() - (int) filemtime($dir)) / 3600),
            ];
        }

        usort($out, fn (array $a, array $b): int => $b['age_h'] <=> $a['age_h']);

        return $out;
    }

    /**
     * Delete a whole staging folder (or every one) from uploads/pending.
     */
    public function deleteStaging(): void
    {
        Auth::requirePermission('system_ops');

        $base   = realpath(config('app.uploads.dir') . '/pending');
        $token  = (string) $this->request->post('dir', '');
        $removed = 0;

        if ($base !== false) {
            if ($token === 'all') {
                foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                    self::rrmdir($dir);
                    $removed++;
                }
            } elseif ($token !== '') {
                $target = realpath($base . '/' . basename($token));
                if ($target !== false && strncmp($target, $base, strlen($base)) === 0 && is_dir($target)) {
                    self::rrmdir($target);
                    $removed++;
                }
            }
        }

        \App\Models\AuditLog::record((int) Auth::user()['id'], 'delete', 'system_pending_uploads', null,
            'Removed ' . $removed . ' staging folder(s)', null, ['removed' => $removed]);
        $this->flash('success', 'Removed ' . $removed . ' staging folder(s).');
        $this->redirect('/admin/abandoned-uploads');
    }

    /**
     * Delete one orphaned file, or every one. Super admin only: it is a
     * permanent file delete.
     */
    public function deleteOrphans(): void
    {
        Auth::requirePermission('system_ops');

        $single = trim((string) $this->request->post('name', ''));
        $all    = (string) $this->request->post('all', '') === '1';

        if ($single !== '') {
            // Distinguish "not an orphan any more" from "could not be
            // removed" (a permissions problem on the uploads folder), so the
            // operator is not told the file is fine when it is not.
            $exists  = OrphanedUploads::viewPath($single) !== null;
            $removed = $exists ? OrphanedUploads::delete([$single]) : 0;

            if ($removed > 0) {
                \App\Models\AuditLog::record((int) Auth::user()['id'], 'delete', 'system_orphan_files', null,
                    'Removed orphaned upload "' . $single . '"', null, ['name' => $single]);
                $this->flash('success', 'Removed ' . $single . '.');
            } elseif ($exists) {
                $this->flash('error', $single . ' could not be removed. Check that the uploads folder is writable by the web server.');
            } else {
                $this->flash('error', 'That file is no longer an orphan.');
            }

            $this->redirect('/admin/abandoned-uploads');
            return;
        }

        if (!$all) {
            $this->flash('error', 'Nothing was selected.');
            $this->redirect('/admin/abandoned-uploads');
            return;
        }

        OrphanedUploads::forget();
        $names   = array_column(OrphanedUploads::scan(), 'name');
        $removed = OrphanedUploads::delete($names);

        \App\Models\AuditLog::record((int) Auth::user()['id'], 'delete', 'system_orphan_files', null,
            'Removed ' . $removed . ' orphaned upload file(s)', null, ['removed' => $removed]);
        $this->flash('success', 'Removed ' . $removed . ' orphaned file(s).');
        $this->redirect('/admin/abandoned-uploads');
    }

    /**
     * One page of the orphan grid, for the fragment pagination.
     */
    public function orphansPage(): void
    {
        $orphans   = OrphanedUploads::scan();
        $total     = count($orphans);
        $perPage   = 12;
        $pages     = max(1, (int) ceil($total / $perPage));
        $page      = min(max(1, (int) $this->request->query('page', 1)), $pages);

        extract([
            'orphans'     => array_slice($orphans, ($page - 1) * $perPage, $perPage),
            'orphanPage'  => $page,
            'orphanPages' => $pages,
        ]);

        require __DIR__ . '/../../views/admin/partials/orphans_grid.php';
        exit;
    }

    /**
     * Serve an orphaned file (or its thumbnail) for the grid. Only files the
     * current scan lists can be served, so this cannot read arbitrary uploads.
     */
    public function orphanView(): void
    {
        Auth::requirePermission('galleries');

        $name = (string) $this->request->query('file', '');
        $path = OrphanedUploads::viewPath($name);

        if ($path === null) {
            $this->notFound();
            return;
        }

        if ($this->request->query('thumb') === '1') {
            $this->serveOrphanThumbnail($name, $path);
            return;
        }

        $mime = \sniff_mime($path);
        if ($mime === '') {
            $mime = mime_for_extension($path);
        }

        $this->serveOrphanFile($path, basename($name), $mime);
    }

    /**
     * Stream an orphaned file with HTTP Range support so browsers can seek in
     * videos and <video preload="metadata"> fetches only the index instead of
     * the whole multi-GB file. Single range requests only.
     */
    private function serveOrphanFile(string $path, string $name, string $mime): void
    {
        $len   = (int) filesize($path);
        $start = 0;
        $end   = $len - 1;

        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . addcslashes($name, '"') . '"');
        header('Accept-Ranges: bytes');

        $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)/', $range, $m) === 1) {
            if ($m[1] === '' && $m[2] !== '') {
                $start = max(0, $len - (int) $m[2]);
                $end   = $len - 1;
            } elseif ($m[1] !== '') {
                $start = min($len - 1, max(0, (int) $m[1]));
                $end   = $m[2] !== '' ? min($len - 1, max($start, (int) $m[2])) : $len - 1;
            }

            header('HTTP/1.1 206 Partial Content');
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $len);
            header('Content-Length: ' . (string) max(0, $end - $start + 1));

            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                exit;
            }
            fseek($fh, $start);
            $left = max(0, $end - $start + 1);
            while ($left > 0 && !feof($fh)) {
                $chunk = fread($fh, (int) min(262144, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $left -= strlen($chunk);
                flush();
            }
            fclose($fh);
            exit;
        }

        header('Content-Length: ' . (string) $len);
        readfile($path);
        exit;
    }

    /** Cached 240x180 thumbnail for the orphan grid. */
    private function serveOrphanThumbnail(string $name, string $path): void
    {
        $dir = config('app.uploads.dir') . '/orphan-thumbs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $key = hash('sha1', $name . ':' . (string) filesize($path) . ':' . (string) filemtime($path));
        $out = $dir . '/' . $key . '.jpg';

        if (!is_file($out)) {
            $mime = \sniff_mime($path);
            if (str_starts_with($mime, 'video/')) {
                create_video_thumbnail($path, $out, 240, 180);
            } elseif (str_starts_with($mime, 'image/')) {
                create_thumbnail($path, $out, 240, 180);
            }

            if (!is_file($out)) {
                $this->serveOrphanThumbPlaceholder();
                return;
            }
        }

        header('Content-Type: ' . (\sniff_mime($out) ?: 'image/jpeg'));
        header('Content-Length: ' . (string) filesize($out));
        readfile($out);
        exit;
    }

    /** Tiny dark placeholder served when a thumbnail cannot be generated. */
    private function serveOrphanThumbPlaceholder(): void
    {
        header('Content-Type: image/png');
        $im = @imagecreatetruecolor(240, 180);
        if ($im === false) {
            exit;
        }
        $bg = imagecolorallocate($im, 45, 26, 60);
        imagefilledrectangle($im, 0, 0, 239, 179, $bg);
        imagepng($im);
        imagedestroy($im);
        exit;
    }

    /**
     * Admin: serve a staged file (original, web or thumb) from an abandoned
     * session's pending directory so admins can preview before assigning.
     */
    public function abandonedFile(string $session, string $file): void
    {
        Auth::requirePermission('dashboard');

        $session = basename($session);
        $file    = basename($file);
        $size    = (string) $this->request->query('size', '');

        if ($session === '' || !preg_match('/^[A-Za-z0-9_,-]+$/', $session)
            || !preg_match('/^pending_[A-Za-z0-9_.-]+\.[A-Za-z0-9]+$/', $file)) {
            $this->notFound();
            return;
        }

        $name = $file;
        if ($size === 'thumb') {
            $name = 'thumb_' . $file;
        } elseif ($size === 'web') {
            $name = 'web_' . $file;
        }

        $path = config('app.uploads.dir') . '/pending/' . $session . '/' . $name;

        if (!is_file($path)) {
            $this->notFound();
            return;
        }

        $mime = mime_for_extension($name);

        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=3600');

        // Serve Range requests so the pending preview behaves like the real
        // player: without Accept-Ranges a browser cannot seek, and it has to
        // download the whole file before it will start.
        $size  = (int) filesize($path);
        $start = 0;
        $end   = $size - 1;
        $range = (string) $this->request->header('Range');
        $partial = false;

        if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) === 1) {
            $hasStart = $m[1] !== '';
            $hasEnd   = $m[2] !== '';
            if ($hasStart) {
                $start = (int) $m[1];
                $end   = $hasEnd ? min((int) $m[2], $size - 1) : $size - 1;
            } elseif ($hasEnd) {
                // Suffix range: the last N bytes.
                $start = max(0, $size - (int) $m[2]);
                $end   = $size - 1;
            }
            if ($start > $end || $start >= $size) {
                header('Content-Range: bytes */' . $size);
                http_response_code(416);
                exit;
            }
            $partial = $start > 0 || $end < ($size - 1);
        }

        header('Accept-Ranges: bytes');
        if ($partial) {
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        header('Content-Length: ' . ($end - $start + 1));

        $fh = fopen($path, 'rb');
        if ($fh !== false) {
            fseek($fh, $start);
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($fh)) {
                $chunk = fread($fh, (int) min(262144, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
                flush();
            }
            fclose($fh);
        }
        exit;
    }

    /**
     * Admin: resume gallery creation from bulk-selected abandoned uploads.
     * The chosen staged files are moved into the current session's pending
     * staging area with their metadata restored, then the admin is sent to
     * the normal create-gallery page to finish as if nothing was abandoned.
     */
    public function resumeAbandoned(): void
    {
        Auth::requirePermission('galleries');

        $selected = $this->request->post('files', []);
        $selected = is_array($selected) ? $selected : [];

        if ($selected === []) {
            $this->flash('error', 'Select at least one upload to resume.');
            $this->redirect('/admin/abandoned-uploads');
        }

        $config = config('app.uploads');
        $dir    = $config['dir'] . '/pending/' . session_id();

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $list  = $_SESSION['pending_gallery_files'] ?? [];
        $added = 0;

        foreach ($selected as $key) {
            $key = (string) $key;
            [$session, $file] = array_pad(explode('|', $key, 2), 2, '');

            if ($session === '' || !preg_match('/^[A-Za-z0-9_,-]+$/', $session)
                || !preg_match('/^pending_[A-Za-z0-9_.-]+\.[A-Za-z0-9]+$/', $file)) {
                continue;
            }

            $source = $config['dir'] . '/pending/' . $session . '/' . $file;

            if (!is_file($source)) {
                continue;
            }

            $dest = $dir . '/' . $file;

            if (!rename($source, $dest)) {
                continue;
            }

            foreach (['thumb_', 'web_'] as $prefix) {
                $variant = $config['dir'] . '/pending/' . $session . '/' . $prefix . $file;

                if (is_file($variant)) {
                    rename($variant, $dir . '/' . $prefix . $file);
                }
            }

            $isImage = !is_video($file);

            $list[] = [
                'filename' => $file,
                'original' => $file,
                'hash'     => sha1_file($dest),
                'is_image' => $isImage,
            ];
            $added++;

            // Remove the abandoned session dir once it is empty.
            $sessionDir = $config['dir'] . '/pending/' . $session;
            if (is_dir($sessionDir) && count(glob($sessionDir . '/*') ?: []) === 0) {
                @rmdir($sessionDir);
            }
        }

        if ($added === 0) {
            $this->flash('error', 'None of the selected uploads could be resumed.');
            $this->redirect('/admin/abandoned-uploads');
        }

        $_SESSION['pending_gallery_files'] = $list;

        $this->flash('success', $added . ' upload(s) staged. Finish creating the gallery below.');
        $this->redirect('/admin/galleries/create?resume=1');
    }

    /**
     * Admin: assign one abandoned staged upload to a compatible gallery.
     * The file is moved out of the pending staging dir into the uploads dir,
     * deduplicated by content hash, and attached to the chosen gallery.
     */
    public function assignAbandoned(string $session, string $file): void
    {
        Auth::requirePermission('dashboard');

        $session   = basename($session);
        $file      = basename($file);
        $galleryId = (int) $this->request->post('gallery_id', 0);
        $gallery   = $galleryId > 0 ? Gallery::find($galleryId) : null;

        $source = config('app.uploads.dir') . '/pending/' . $session . '/' . $file;

        if ($gallery === null) {
            $this->flash('error', 'Select a valid gallery.');
            $this->redirect('/admin/abandoned-uploads');
        }

        if (!empty($gallery['is_secret']) && !Auth::isSuperAdmin()) {
            $this->notFound();
            return;
        }

        if ($session === '' || !preg_match('/^[A-Za-z0-9_,-]+$/', $session)
            || !preg_match('/^pending_[A-Za-z0-9_.-]+\.[A-Za-z0-9]+$/', $file)
            || !is_file($source)) {
            $this->flash('error', 'That upload is no longer available.');
            $this->redirect('/admin/abandoned-uploads');
        }

        $galleryIsVideo = ($gallery['type'] ?? 'images') === 'videos';

        if (is_video($file) !== $galleryIsVideo) {
            $this->flash('error', 'The upload type does not match that gallery.');
            $this->redirect('/admin/abandoned-uploads');
        }

        $config  = config('app.uploads');
        $hash    = sha1_file($source);
        $existing = Photo::findByHash($hash);

        if ($existing !== null) {
            Gallery::attachPhoto($galleryId, (int) $existing['id']);
            if (is_video((string) $existing['filename'])) {
                try {
                    \App\Models\BackgroundJob::enqueueVideoProcess((int) $existing['id']);
                } catch (\Throwable $e) {
                    error_log('[video] could not queue video processing for photo ' . (int) $existing['id'] . ': ' . $e->getMessage());
                }
            }
        } else {
            $dest = $config['dir'] . '/' . $file;

            if (!rename($source, $dest)) {
                $this->flash('error', 'Could not move the upload.');
                $this->redirect('/admin/abandoned-uploads');
            }

            foreach (['thumb_', 'web_'] as $prefix) {
                $variant = config('app.uploads.dir') . '/pending/' . $session . '/' . $prefix . $file;

                if (is_file($variant)) {
                    rename($variant, $config['dir'] . '/' . $prefix . $file);
                }
            }

            $photoId = Photo::create($file, $hash);
            Gallery::attachPhoto($galleryId, $photoId);

            if (is_video($file)) {
                try {
                    \App\Models\BackgroundJob::enqueueVideoProcess((int) $photoId);
                } catch (\Throwable $e) {
                    error_log('[video] could not queue video processing for photo ' . (int) $photoId . ': ' . $e->getMessage());
                }
            }
        }

        $dir = config('app.uploads.dir') . '/pending/' . $session;

        foreach (glob($dir . '/*') ?: [] as $leftover) {
            if (is_file($leftover)) {
                @unlink($leftover);
            }
        }

        @rmdir($dir);

        $this->flash('success', 'Upload assigned to "' . $gallery['title'] . '".');
        $this->redirect('/admin/abandoned-uploads');
    }

    /**
     * Disk space breakdown for the dashboard pie chart: total and free bytes
     * from the filesystem, image/video storage from the photos table, and the
     * MySQL database footprint from information_schema. The OS share is what
     * remains after those (server + app code, backing files, logs, etc.).
     */

    /**
     * The Ollama model library directory (defaults to the standard home used
     * by the install script; override with OLLAMA_HOME in .env).
     */

    /** Total bytes of a directory tree, or 0 when it does not exist/unreadable. */

    /**
     * Ollama model library size in bytes. Prefers summing the model dir; when
     * that is not readable (permissions), falls back to the sum of model sizes
     * reported by the Ollama /api/tags endpoint.
     */

    /**
     * The things that need a human, in one place.
     *
     * The dashboard already warned about a failed backup, a quiet cron and a
     * login spike. The rest of the operational state (AI queues, PHP fatals,
     * slow queries) lived on the System page, which nobody opens unless
     * something is already wrong.
     *
     * @return array<int, array{label:string, count:int, url:string, tone:string}>
     */
    private function attentionItems(): array
    {
        $root  = dirname(__DIR__, 2);
        $items = [];

        try {
            $catPending  = (int) Database::run("SELECT COUNT(*) FROM gallery_category_jobs WHERE status IN ('queued','running')")->fetchColumn();
            $descPending = (int) Database::run("SELECT COUNT(*) FROM gallery_description_jobs WHERE status IN ('queued','running')")->fetchColumn();
            if ($catPending > 0) {
                $items[] = ['label' => 'galleries waiting for categories', 'count' => $catPending, 'url' => url('/admin/category-suggestions'), 'tone' => 'info'];
            }
            if ($descPending > 0) {
                $items[] = ['label' => 'galleries waiting for descriptions', 'count' => $descPending, 'url' => url('/admin/description-suggestions'), 'tone' => 'info'];
            }
        } catch (\Throwable $e) {
            // An older install without the AI tables: nothing to report.
        }

        try {
            $errors = \App\Core\PhpErrorLog::summary(
                $root . '/storage/logs/php-error.log',
                $root . '/storage/logs/.php_errors_reviewed'
            );
            if ((int) $errors['since'] > 0) {
                $items[] = ['label' => 'new PHP error' . ((int) $errors['since'] === 1 ? '' : 's'), 'count' => (int) $errors['since'], 'url' => url('/admin/system') . '#php-errors', 'tone' => 'err'];
            }
        } catch (\Throwable $e) {
            // ignore
        }

        try {
            $slow = count(Database::recentSlowQueries());
            if ($slow > 0) {
                $items[] = ['label' => 'slow quer' . ($slow === 1 ? 'y' : 'ies') . ' logged', 'count' => $slow, 'url' => url('/admin/system') . '#slow-queries', 'tone' => 'warn'];
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return $items;
    }

    /**
     * The usability funnel: what people searched for, where the paywall was
     * seen, and what they did next. Seven and thirty day windows.
     */
    public function funnel(): void
    {
        Auth::requirePermission('dashboard');

        $week  = FunnelEvent::counts(7);
        $month = FunnelEvent::counts(30);
        // The seven days BEFORE the last seven, for the deltas on the cards.
        $prev  = FunnelEvent::counts(7, 7);

        // A rate the view can format honestly: null means the denominator was
        // zero in that window, which is not the same as zero per cent.
        $rate = static function (int $part, int $whole): ?float {
            return $whole > 0 ? round($part / $whole * 100, 1) : null;
        };
        $ratesFor = static function (array $counts) use ($rate): array {
            return [
                'search_empty'   => $rate((int) $counts['search_empty'], (int) $counts['search']),
                'search_success' => $rate((int) $counts['search'] - (int) $counts['search_empty'], (int) $counts['search']),
                'paywall_click'  => $rate((int) $counts['upgrade_click'], (int) $counts['paywall_seen']),
                'video_finish'   => $rate((int) $counts['video_finish'], (int) $counts['video_start']),
                'chat_reply'     => $rate((int) $counts['chat_reply'], (int) $counts['chat_send']),
            ];
        };

        $labels = [];
        foreach (FunnelEvent::ALL as $name) {
            $labels[$name] = FunnelEvent::label($name);
        }

        // Tier names come from Subscription::levelLabel(), the one place the
        // site names a level (prod stores 9/10 for hand-edited plans, and it
        // maps those to Platinum instead of printing "level 9").
        $paywall      = FunnelEvent::paywallBreakdown(7);
        $paywallTiers = [];
        foreach ($paywall['tiers'] as $level => $n) {
            $paywallTiers[] = [
                'level' => (int) $level,
                'label' => Subscription::levelLabel((int) $level),
                'n'     => (int) $n,
            ];
        }

        $tierSplit = [];
        foreach (FunnelEvent::byMeta(FunnelEvent::UPGRADE_CLICK, 7) as $row) {
            $raw   = trim($row['meta']);
            $level = ctype_digit($raw) ? (int) $raw : null;
            $tierSplit[] = [
                'level' => $level,
                'label' => $level === null ? 'No tier given' : Subscription::levelLabel($level),
                'n'     => (int) $row['n'],
            ];
        }

        $this->viewAdmin('funnel', [
            'week'         => $week,
            'month'        => $month,
            'prev'         => $prev,
            'labels'       => $labels,
            'rates'        => $ratesFor($week),
            'ratesMonth'   => $ratesFor($month),
            'audience'     => FunnelEvent::audience(7),
            'daily'        => FunnelEvent::daily(14),
            'topSearches'  => FunnelEvent::byMeta(FunnelEvent::SEARCH, 7, 8),
            'topEmpty'     => FunnelEvent::byMeta(FunnelEvent::SEARCH_EMPTY, 7, 8),
            'paywall'      => $paywall,
            'paywallTiers' => $paywallTiers,
            'tierSplit'    => $tierSplit,
            'topVideos'    => FunnelEvent::topVideos(7, 5),
            'freshness'    => FunnelEvent::freshness(),
            'totalAll'     => FunnelEvent::totalAll(),
        ]);
    }

}
