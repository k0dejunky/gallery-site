<?php

namespace App\Models;

use App\Core\Database;
use DateTime;
use DateTimeZone;

/**
 * Data access for galleries, including their photo counts, category links,
 * search/pagination and photo ordering.
 */
class Gallery
{
    /**
     * The SQL condition restricting a query to galleries that are live on the
     * public site: not soft-deleted and either never scheduled or already
     * past its scheduled publish time. Admin-only queries deliberately do
     * not apply this so scheduled galleries stay manageable.
     */
    public static function publishedVisibleSql(string $alias = 'g'): string
    {
        return "($alias.deleted_at IS NULL AND ($alias.published_at IS NULL OR $alias.published_at <= CURRENT_TIMESTAMP))";
    }

    /** SQL visibility condition for the current user on the user-facing site. */
    public static function userVisibleSql(int $userId, string $alias = 'g'): array
    {
        return [
            "($alias.is_secret = 0 OR EXISTS (SELECT 1 FROM gallery_user_access gua WHERE gua.gallery_id = $alias.id AND gua.user_id = ?))",
            [$userId],
        ];
    }

    public static function userCanView(int $galleryId, int $userId): bool
    {
        if ($userId <= 0) return false;

        return (bool) Database::run(
            'SELECT 1 FROM galleries g
             WHERE g.id = ? AND ' . self::publishedVisibleSql('g') . '
               AND (g.is_secret = 0 OR EXISTS (
                   SELECT 1 FROM gallery_user_access gua
                   WHERE gua.gallery_id = g.id AND gua.user_id = ?
               )) LIMIT 1',
            [$galleryId, $userId]
        )->fetchColumn();
    }

    /**
     * Whether a datetime-local value (site timezone) is a valid publish
     * schedule that lies strictly in the future. Blank/invalid/past times
     * are rejected so a gallery cannot be accidentally scheduled for a
     * moment that has already passed.
     */
    public static function validPublishSchedule(?string $value): bool
    {
        return is_future_local_datetime($value, site_timezone());
    }

    /**
     * Normalize a datetime-local publish moment (site timezone) to its UTC
     * storage string, or null when the value is blank/unparseable.
     */
    public static function normalizePublishAt(?string $value): ?string
    {
        return normalize_local_datetime($value, site_timezone());
    }

    /**
     * The next default publish moment (datetime-local, site timezone) for the
     * admin's schedule picker: one hour ahead of now.
     */
    public static function defaultPublishAt(?int $from = null): string
    {
        $from = $from ?? time();
        $dt   = new DateTime('@' . $from);
        $dt->setTimezone(new DateTimeZone(site_timezone()));
        $dt->modify('+1 hour');

        return $dt->format('Y-m-d\TH:i');
    }

    /**
     * Fetch a gallery for the public site: only live galleries that are not
     * still awaiting a scheduled future publication. Admin flows keep using
     * find()/findIncludingDeleted() so scheduled galleries stay manageable.
     */
    public static function findPublic(int $id, ?int $userId = null): ?array
    {
        $access = ' AND galleries.is_secret = 0';
        $params = [$id];
        if ($userId !== null) {
            // Super admins bypass the secret-gallery allow-list so they can
            // open (and review) any gallery from the user-facing pages.
            if (\App\Core\Auth::isSuperAdmin()) {
                $access = '';
            } else {
                [$condition, $conditionParams] = self::userVisibleSql($userId, 'galleries');
                $access = ' AND ' . $condition;
                $params = array_merge($params, $conditionParams);
            }
        }
        $gallery = Database::run(
            'SELECT * FROM galleries WHERE id = ? AND ' . self::publishedVisibleSql('galleries') . $access,
            $params
        )->fetch();

        return $gallery ?: null;
    }

    /**
     * Force a scheduled gallery to publish immediately (clear its schedule).
     */
    public static function publishNow(int $id): void
    {
        Database::run(
            'UPDATE galleries SET published_at = NULL WHERE id = ?',
            [$id]
        );
        \App\Core\Cache::bump('gallery');
        self::enqueueSampleSyncForGallery($id);
        self::notifyNewGalleryIfUnsent($id);
    }

    /**
     * A gallery's public visibility changed (published, scheduled, hidden,
     * deleted, restored): queue a sample-clip sync for its videos. The job is
     * deduped per gallery, so calling this on every edit costs one row at most.
     */
    private static function enqueueSampleSyncForGallery(int $galleryId, ?string $availableAt = null): void
    {
        try {
            if ($availableAt !== null) {
                // Only a non-secret gallery that is still scheduled for the
                // future may defer its sample sync. A secret/deleted gallery
                // or one already live must prune/create clips immediately.
                $state = Database::run(
                    'SELECT is_secret, deleted_at,
                            (published_at IS NOT NULL AND published_at > CURRENT_TIMESTAMP) AS is_future
                     FROM galleries WHERE id = ?',
                    [$galleryId]
                )->fetch();
                if ($state === false || !empty($state['is_secret']) || !empty($state['deleted_at']) || empty($state['is_future'])) {
                    $availableAt = null;
                }
            }
            \App\Models\BackgroundJob::enqueueGallerySampleSync($galleryId, $availableAt);
        } catch (\Throwable $e) {
            error_log('[gallery] could not queue sample sync for gallery ' . $galleryId . ': ' . $e->getMessage());
        }
    }

    /**
     * Email members who enabled notify_new_gallery that a gallery has gone
     * live: ONE email for the day, never one per gallery. Safe to call from
     * publishNow and the housekeeping sweep.
     *
     * The order matters. This used to claim galleries.notified_at first and only
     * then discover the recipients' daily allowance was spent, so a second
     * gallery published the same day consumed its marker without an email ever
     * being queued - it was silently swallowed for good. Checking first means a
     * gallery that is not the day's email stays un-emailed but also unmarked,
     * and still gets its in-app announcement below.
     *
     * A gallery that must not be announced - a TEST gallery, or a SECRET one,
     * whose title would leak - returns before anything is claimed. It is
     * deliberately left unmarked, so clearing the flag later still lets it be
     * announced, and it never consumes the day's single email slot.
     */
    public static function notifyNewGalleryIfUnsent(int $galleryId): void
    {
        $gallery = Database::run(
            'SELECT id, title, description, is_secret, is_test, notified_at FROM galleries WHERE id = ?',
            [$galleryId]
        )->fetch();

        if ($gallery === false || $gallery['notified_at'] !== null) {
            return; // gone, or this gallery was already announced
        }

        // Never announce a test gallery (no email, no bell, no auto-post) and
        // never announce a secret one: the title would leak to every member.
        if (is_test_gallery($gallery) || !empty($gallery['is_secret'])) {
            return;
        }

        // One gallery email a day: if the day's slot is already taken, do not
        // burn this gallery's marker on an email that will not be sent.
        if (\App\Models\EmailQueue::broadcastSentToday('gallery')) {
            return;
        }

        $claimed = Database::run(
            'UPDATE galleries SET notified_at = CURRENT_TIMESTAMP
             WHERE id = ? AND notified_at IS NULL',
            [$galleryId]
        );

        if ((int) $claimed->rowCount() !== 1) {
            return; // a concurrent run won the race
        }

        $subject = 'New gallery: ' . mb_substr((string) $gallery['title'], 0, 120);
        $html    = render_email('new_gallery', ['gallery' => $gallery]);
        $text    = render_email('new_gallery.text', ['gallery' => $gallery]);

        \App\Models\EmailQueue::enqueueNotification('notify_new_gallery', $subject, $html, $text);

        // In-app fan-out for public galleries so the bell icon is meaningful.
        // Secret galleries are never broadcast (the title would leak). Every
        // gallery gets this, whether or not it won the day's email slot.
        \App\Models\Notification::broadcastToMembers(
            'gallery',
            'New gallery: ' . mb_substr((string) $gallery['title'], 0, 80),
            mb_substr((string) ($gallery['description'] ?: 'A new set is live.'), 0, 120),
            '/galleries/' . (int) $gallery['id']
        );
    }

    /**
     * Galleries queued for a future publication, soonest schedule first.
     * Admin-only (used to render the collapsible "gallery queue" section).
     */
    public static function queuedForPublishing(bool $includeSecret = false): array
    {
        $secretCondition = $includeSecret ? '' : ' AND is_secret = 0';
        return Database::run(
            'SELECT id, title, type, min_level, published_at, created_at
             FROM galleries
             WHERE deleted_at IS NULL
               AND published_at IS NOT NULL
               AND published_at > CURRENT_TIMESTAMP' . $secretCondition . '
             ORDER BY published_at ASC, id ASC'
        )->fetchAll();
    }

    /**
     * The latest scheduled publish moment among the upcoming queue (used by the
     * import API to compute the next 24h slot), or null when nothing is queued.
     */
    public static function lastScheduledAt(): ?string
    {
        $value = Database::run(
            'SELECT MAX(published_at) FROM galleries
             WHERE deleted_at IS NULL
               AND published_at IS NOT NULL
               AND published_at > CURRENT_TIMESTAMP'
        )->fetchColumn();

        return ($value === false || $value === null) ? null : (string) $value;
    }

    /**
     * Find a gallery with an exact title/type/scheduled-publish triple. Used by
     * the import API's idempotency guard so a re-run after a partial failure
     * never duplicates a scheduled gallery.
     */
    public static function findBySchedule(string $title, string $type, string $publishedAt): ?array
    {
        $row = Database::run(
            'SELECT id, title, type, published_at FROM galleries
             WHERE title = ? AND type = ? AND published_at = ? AND deleted_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$title, $type, $publishedAt]
        )->fetch();

        return $row ?: null;
    }

    /**
     * Find the newest non-deleted gallery for a title/type. Used by the import
     * API's idempotency guard so a re-run after a partial failure resumes the
     * existing scheduled gallery instead of creating a duplicate.
     */
    public static function findByTitleType(string $title, string $type): ?array
    {
        $row = Database::run(
            'SELECT id, title, type, published_at FROM galleries
             WHERE title = ? AND type = ? AND deleted_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$title, $type]
        )->fetch();

        return $row ?: null;
    }

    /**
     * Every gallery newest first, each with its image and video counts.
     */
    public static function all(array $filters = []): array
    {
        $where  = ['g.deleted_at IS NULL'];
        $params = [];

        if (empty($filters['include_secret'])) {
            $where[] = 'g.is_secret = 0';
        }

        // "New this week": a window on the publish date, for the landing
        // rails. created_at is the upload date, which is what a member means
        // by "new".
        if (!empty($filters['since_days'])) {
            $where[]  = 'g.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)';
            $params[] = max(1, min(365, (int) $filters['since_days']));
        }

        if (!empty($filters['type']) && in_array($filters['type'], ['images', 'videos'], true)) {
            $where[] = 'g.type = ?';
            $params[] = $filters['type'];
        }

        if (isset($filters['min_level']) && $filters['min_level'] !== '' && $filters['min_level'] !== null) {
            $minLevel = (int) $filters['min_level'];
            if ($minLevel >= 0 && $minLevel <= 3) {
                $where[] = 'g.min_level = ?';
                $params[] = $minLevel;
            }
        }

        // Galleries with nothing filed under them. The admin works through the
        // ones the categorizer could not name, so this has to be a filter and
        // not a hand-compiled list. NOT EXISTS (rather than a LEFT JOIN with
        // IS NULL) keeps the primary key of gallery_category usable.
        if (!empty($filters['uncategorized'])) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM gallery_category gc WHERE gc.gallery_id = g.id)';
        }

        // Safe (SFW) / adult (NSFW): the admin list filter and the public
        // browse switch share this one condition.
        if (isset($filters['content']) && in_array($filters['content'], ['sfw', 'nsfw'], true)) {
            $where[] = $filters['content'] === 'sfw' ? 'g.is_nsfw = 0' : 'g.is_nsfw = 1';
        }

        // A correlated subquery instead of a LEFT JOIN ... GROUP BY: the
        // join materialised a temporary table and sorted the whole table.
        return Database::run(
            'SELECT g.*, (SELECT COUNT(*) FROM gallery_photo gp WHERE gp.gallery_id = g.id) AS photo_count, '
            . self::videoCountSql() . '
             FROM galleries g
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY g.created_at DESC, g.id DESC',
            $params
        )->fetchAll();
    }

    /**
     * Paginated, filterable gallery list. Supports fulltext search across
     * titles/descriptions/category names, a category filter, a
     * multiple-category restriction (<code>category_ids</code>, used on the
     * home page to keep results inside the user's favourite categories) and
     * an images/videos type filter. Returns items plus paging metadata.
     */
    public static function paginate(int $page, int $perPage = 6, array $filters = []): array
    {
        $page    = max(1, $page);
        $where   = [];
        $params  = [];

        if (isset($filters['user_id'])) {
            [$condition, $conditionParams] = self::userVisibleSql((int) $filters['user_id'], 'g');
            $where[] = $condition;
            $params = array_merge($params, $conditionParams);
        } else {
            $where[] = 'g.is_secret = 0';
        }

        if (!empty($filters['q'])) {
            $like       = '%' . $filters['q'] . '%';
            $likePrefix = $filters['q'] . '%';
            $ft         = self::fulltextQuery((string) $filters['q']);

            if ($ft !== '') {
                // The caption is the descriptive text of an image, so it is
                // searched too - a member looking for a word in a caption
                // used to find nothing.
                $where[] = '(MATCH(g.title, g.description) AGAINST (? IN BOOLEAN MODE) OR EXISTS (
                    SELECT 1 FROM gallery_category gc
                    INNER JOIN categories c ON c.id = gc.category_id
                    WHERE gc.gallery_id = g.id AND MATCH(c.name) AGAINST (? IN BOOLEAN MODE)
                ) OR EXISTS (
                    SELECT 1 FROM gallery_photo gp
                    INNER JOIN photos p2 ON p2.id = gp.photo_id
                    WHERE gp.gallery_id = g.id AND MATCH(p2.caption) AGAINST (? IN BOOLEAN MODE)
                ))';
                $params[] = $ft;
                $params[] = $ft;
                $params[] = $ft;
            } else {
                // A term under three characters cannot use the fulltext
                // index, so it used to fall back to a '%term%' scan over
                // three columns plus a correlated EXISTS per row - the most
                // expensive query on the site, for a search that matched
                // almost everything. A PREFIX match on the title uses the
                // index instead.
                $where[] = 'g.title LIKE ?';
                $params[] = $likePrefix;
            }
        }

        if (!empty($filters['category'])) {
            $where[] = 'EXISTS (SELECT 1 FROM gallery_category gc
                WHERE gc.gallery_id = g.id AND gc.category_id = ?)';
            $params[] = (int) $filters['category'];
        }

        if (!empty($filters['category_ids']) && is_array($filters['category_ids'])) {
            $ids = array_values(array_filter(
                array_map('intval', $filters['category_ids']),
                static fn (int $id): bool => $id > 0
            ));

            if ($ids) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $where[] = 'EXISTS (SELECT 1 FROM gallery_category gc
                    WHERE gc.gallery_id = g.id
                    AND gc.category_id IN (' . $placeholders . '))';
                foreach ($ids as $id) {
                    $params[] = $id;
                }
            }
        }

        if (!empty($filters['type']) && in_array($filters['type'], ['images', 'videos'], true)) {
            $where[] = self::mediaTypeCondition($filters['type']);
        }

        // The level filter. include_gated turns it OFF: the SEARCH then
        // reaches every category, whatever level the galleries in it need,
        // and the card renders the gated ones blurred with their lock. The
        // membership gate itself is untouched - the gallery page, the photos
        // pager and the files route all still check the level.
        //
        // The secret handling above is NOT affected by this: a secret
        // gallery still needs its allow-list.
        if (array_key_exists('max_level', $filters) && empty($filters['include_gated'])) {
            $maxLevel = (int) $filters['max_level'];
            if ($maxLevel < PHP_INT_MAX) {
                $where[]  = '(g.is_secret = 1 OR ' . self::accessLevelSql('g') . ' <= ?)';
                $params[] = $maxLevel;
            }
        }

        // Public browse switch (?content=sfw|nsfw). Independent of the level
        // gate: a safe gallery is public no matter its min_level.
        if (isset($filters['content']) && in_array($filters['content'], ['sfw', 'nsfw'], true)) {
            $where[] = $filters['content'] === 'sfw' ? 'g.is_nsfw = 0' : 'g.is_nsfw = 1';
        }

        // The Fan Art section: only the sets the owner flagged as fan art.
        if (!empty($filters['fanart'])) {
            $where[] = 'g.is_fanart = 1';
        }

        $orderBy     = 'g.created_at DESC';
        $orderParams = [];

        if (!empty($filters['sort'])) {
            // An explicit sort wins over relevance: the visitor asked for it.
            match ($filters['sort']) {
                'views' => $orderBy = 'g.unique_views DESC, g.views DESC',
                'title' => $orderBy = 'g.title ASC',
                default => $orderBy = 'g.created_at DESC',
            };
            // A unique tiebreak, or a CSV import (many galleries with the
            // same created_at second) makes rows skip between pages.
        } elseif (!empty($filters['q'])) {
            // A search ranks by HOW WELL the gallery matches, not by when it
            // was created: an exact title, then a title that starts with the
            // term, then a title that contains it, then a description or
            // category match. Without this the newest gallery that mentioned
            // the word anywhere outranked the one named after it.
            $q          = (string) $filters['q'];
            $like       = '%' . $q . '%';
            $likePrefix = $q . '%';
            $ft         = self::fulltextQuery($q);

            $orderBy = 'CASE
                WHEN g.title = ? THEN 0
                WHEN g.title LIKE ? THEN 1
                WHEN g.title LIKE ? THEN 2
                ELSE 3
            END';
            $orderParams = [$q, $likePrefix, $like];

            if ($ft !== '') {
                $orderBy .= ', MATCH(g.title, g.description) AGAINST (? IN BOOLEAN MODE) DESC';
                $orderParams[] = $ft;
            }

            $orderBy .= ', g.created_at DESC';
        }

        $where[] = self::publishedVisibleSql('g');
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $key = 'page:' . md5(json_encode([$page, $perPage, $filters], JSON_UNESCAPED_SLASHES));

        $cached = \App\Core\Cache::rememberGen(
            'gallery',
            $key,
            \App\Models\ServerOptimizations::cacheTtl('listing'),
            static function () use ($whereSql, $params, $orderBy, $orderParams, $page, $perPage): string {
                $total = (int) Database::run(
                    'SELECT COUNT(*) FROM galleries g' . $whereSql,
                    $params
                )->fetchColumn();

                $pages  = max(1, (int) ceil($total / $perPage));
                $offset = ($page - 1) * $perPage;

                // A correlated subquery instead of a LEFT JOIN ... GROUP BY:
                // the join materialised a temporary table and sorted the
                // whole galleries table, so the listing could not use its
                // own index. This is the shape inCategories() already uses.
                $items = Database::run(
                    'SELECT g.*
                     FROM galleries g'
                    . $whereSql . '
                     ORDER BY ' . $orderBy . ', g.id DESC
                     LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset,
                    array_merge($params, $orderParams)
                )->fetchAll();

                $items = self::attachCounts($items);

                return json_encode(compact('items', 'total', 'page', 'pages', 'perPage'));
            }
        );

        $decoded = json_decode($cached, true);

        return is_array($decoded) ? $decoded : compact('items', 'total', 'page', 'pages', 'perPage');
    }

    /**
     * The fulltext query for a search term (the public face of
     * fulltextQuery(), so the feedback model can look for similar
     * galleries with the same rules the search uses).
     */
    public static function searchQuery(string $term): string
    {
        return self::fulltextQuery($term);
    }

    /**
     * Galleries belonging to any of the given categories, returned as a map
     * of [category_id => [gallery, ...]]. A gallery appears under every
     * category it belongs to; callers deduplicate across categories. This
     * avoids the N+1 pattern of one query per category.
     */
    public static function inCategories(array $categoryIds, string $type = '', int $maxLevel = PHP_INT_MAX, ?int $userId = null, string $content = ''): array
    {
        $result = [];

        $ids = array_values(array_filter(
            array_map('intval', $categoryIds),
            static fn (int $id): bool => $id > 0
        ));

        if (!$ids) {
            return $result;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $typeCondition = '';
        if (in_array($type, ['images', 'videos'], true)) {
            $typeCondition = ' AND ' . self::mediaTypeCondition($type);
        }

        $levelCondition = $maxLevel < PHP_INT_MAX
            ? ' AND (g.is_secret = 1 OR ' . self::accessLevelSql('g') . ' <= ' . (int) $maxLevel . ')'
            : '';
        $contentCondition = in_array($content, ['sfw', 'nsfw'], true)
            ? ' AND g.is_nsfw = ' . ($content === 'sfw' ? '0' : '1')
            : '';
        $accessCondition = ' AND g.is_secret = 0';
        $accessParams = [];
        if ($userId !== null) {
            [$condition, $accessParams] = self::userVisibleSql($userId, 'g');
            $accessCondition = ' AND ' . $condition;
        }

        // The counts used to be two correlated subqueries on every row. A
        // gallery filed under six categories is six rows, so the same count
        // was computed six times - 2,024 subquery pairs for the 111-category
        // listing, ~0.20s of a 0.21s query. The rows themselves cost 0.007s;
        // the counts are attached afterwards in two grouped queries.
        $rows = Database::run(
            'SELECT g.*, gc.category_id
             FROM galleries g
             INNER JOIN gallery_category gc ON gc.gallery_id = g.id
             WHERE gc.category_id IN (' . $placeholders . ') AND ' . self::publishedVisibleSql('g') . $accessCondition . $typeCondition . $levelCondition . $contentCondition . '
             ORDER BY g.created_at DESC, g.id DESC',
            array_merge($ids, $accessParams)
        )->fetchAll();

        $rows = self::attachCounts($rows);

        foreach ($rows as $row) {
            $result[(int) $row['category_id']][] = $row;
        }

        return $result;
    }

    /**
     * Galleries tagged with no category at all (shown in the catch-all
     * "Uncategorized" section of the full listing).
     */
    public static function withoutCategory(string $type = '', int $maxLevel = PHP_INT_MAX, ?int $userId = null, string $content = ''): array
    {
        $typeCondition = '';
        if (in_array($type, ['images', 'videos'], true)) {
            $typeCondition = ' AND ' . self::mediaTypeCondition($type);
        }

        $levelCondition = $maxLevel < PHP_INT_MAX
            ? ' AND (g.is_secret = 1 OR ' . self::accessLevelSql('g') . ' <= ' . (int) $maxLevel . ')'
            : '';
        $contentCondition = in_array($content, ['sfw', 'nsfw'], true)
            ? ' AND g.is_nsfw = ' . ($content === 'sfw' ? '0' : '1')
            : '';
        $accessCondition = ' AND g.is_secret = 0';
        $accessParams = [];
        if ($userId !== null) {
            [$condition, $accessParams] = self::userVisibleSql($userId, 'g');
            $accessCondition = ' AND ' . $condition;
        }

        $rows = Database::run(
            'SELECT g.*, NULL AS category_id
             FROM galleries g
             WHERE ' . self::publishedVisibleSql('g') . $accessCondition . '
               AND NOT EXISTS (SELECT 1 FROM gallery_category gc WHERE gc.gallery_id = g.id)' . $typeCondition . $levelCondition . $contentCondition . '
             ORDER BY g.created_at DESC, g.id DESC',
            $accessParams
        )->fetchAll();

        return self::attachCounts($rows);
    }

    /**
     * Categories a gallery is tagged with.
     */
    public static function categories(int $galleryId): array
    {
        return Database::run(
            'SELECT c.id, c.name, c.slug
             FROM categories c
             INNER JOIN gallery_category gc ON gc.category_id = c.id
             WHERE gc.gallery_id = ?
             ORDER BY c.name ASC',
            [$galleryId]
        )->fetchAll();
    }

    /**
     * Replace a gallery's category assignment with the given list.
     */
    public static function setCategories(int $galleryId, array $categoryIds): void
    {
        Database::run('DELETE FROM gallery_category WHERE gallery_id = ?', [$galleryId]);

        foreach (array_filter($categoryIds, 'is_numeric') as $categoryId) {
            Database::run(
                'INSERT INTO gallery_category (gallery_id, category_id) VALUES (?, ?)',
                [$galleryId, (int) $categoryId]
            );
        }

        \App\Core\Cache::bump('gallery');
        \App\Core\Cache::bump('category');
    }

    /**
     * Turn a search phrase into a boolean-mode fulltext query string. Keeps
     * only words of 3+ characters, strips MySQL boolean operators and adds a
     * wildcard so partial words still match. Returns '' when nothing is
     * usable, which signals the caller to fall back to LIKE.
     */
    public static function fulltextQuery(string $term): string
    {
        $clean = (string) preg_replace('/[+\-<>~*"@()]/u', ' ', $term);
        $words = array_values(array_filter(
            preg_split('/\s+/u', $clean),
            static fn (string $word): bool => mb_strlen($word) >= 3
        ));

        if (!$words) {
            return '';
        }

        return implode(' ', array_map(
            static fn (string $word): string => $word . '*',
            $words
        ));
    }

    /**
     * EXISTS clause classifying a gallery by its content for type filters on
     * listings: an "image gallery" contains images only, a "video gallery"
     * contains videos only. Galleries that mix both types appear only under
     * "All Galleries", so the two filtered buckets never overlap. Media type
     * comes from the indexed <code>photos.is_video</code> column.
     */
    private static function mediaTypeCondition(string $type): string
    {
        $isVideo = 'p2.is_video = 1';
        $isImage = 'p2.is_video = 0';

        if ($type === 'videos') {
            return "EXISTS (SELECT 1 FROM photos p2
                INNER JOIN gallery_photo gp2 ON gp2.photo_id = p2.id
                WHERE gp2.gallery_id = g.id AND $isVideo)
                AND NOT EXISTS (SELECT 1 FROM photos p2
                INNER JOIN gallery_photo gp2 ON gp2.photo_id = p2.id
                WHERE gp2.gallery_id = g.id AND $isImage)";
        }

        return "EXISTS (SELECT 1 FROM photos p2
            INNER JOIN gallery_photo gp2 ON gp2.photo_id = p2.id
            WHERE gp2.gallery_id = g.id AND $isImage)
            AND NOT EXISTS (SELECT 1 FROM photos p2
            INNER JOIN gallery_photo gp2 ON gp2.photo_id = p2.id
            WHERE gp2.gallery_id = g.id AND $isVideo)";
    }

    /**
     * Correlated subquery counting videos per gallery, joined into list
     * queries as the video_count column.
     */
    /**
     * Attach photo_count / video_count to a set of gallery rows in bulk.
     *
     * Two grouped queries for the whole set instead of two correlated
     * subqueries per row. When the same gallery appears several times (one
     * row per category) the count is computed once, not once per row.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function attachCounts(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return $rows;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $photoCounts = Database::run(
            "SELECT gallery_id, COUNT(*) FROM gallery_photo
             WHERE gallery_id IN ($placeholders) GROUP BY gallery_id",
            $ids
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        $videoCounts = Database::run(
            "SELECT gp.gallery_id, COUNT(*) FROM gallery_photo gp
             INNER JOIN photos p ON p.id = gp.photo_id
             WHERE gp.gallery_id IN ($placeholders) AND p.is_video = 1
             GROUP BY gp.gallery_id",
            $ids
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        foreach ($rows as &$row) {
            $gid = (int) ($row['id'] ?? 0);
            $row['photo_count'] = (int) ($photoCounts[$gid] ?? 0);
            $row['video_count'] = (int) ($videoCounts[$gid] ?? 0);
        }
        unset($row);

        return $rows;
    }

    public static function videoCountSql(): string
    {
        return '(SELECT COUNT(*) FROM photos p2
            INNER JOIN gallery_photo gp2 ON gp2.photo_id = p2.id
            WHERE gp2.gallery_id = g.id AND p2.is_video = 1) AS video_count';
    }

    /**
     * Fetch a single gallery by id, or null when it does not exist.
     * Soft-deleted galleries are hidden from normal lookups.
     */
    public static function find(int $id): ?array
    {
        $gallery = Database::run(
            'SELECT * FROM galleries WHERE id = ? AND deleted_at IS NULL',
            [$id]
        )->fetch();

        return $gallery ?: null;
    }

    /**
     * Fetch a gallery by id including soft-deleted ones, or null when it
     * does not exist at all (used by the permanent-purge flow).
     */
    public static function findIncludingDeleted(int $id): ?array
    {
        $gallery = Database::run(
            'SELECT * FROM galleries WHERE id = ?',
            [$id]
        )->fetch();

        return $gallery ?: null;
    }

    /**
     * Soft-delete a gallery: it disappears from the site but its row, photo
     * links, categories and view counts stay intact so it can be restored.
     */
    public static function softDelete(int $id): void
    {
        Database::run(
            'UPDATE galleries SET deleted_at = CURRENT_TIMESTAMP WHERE id = ? AND deleted_at IS NULL',
            [$id]
        );
        \App\Core\Cache::bump('gallery');
        // The RENDERED listings (the guest page and the card fragments) live
        // in the 'listings' bucket with a 120s TTL. Without this a deleted
        // gallery stayed on the guest page for two minutes - and so did a
        // restored one.
        \App\Core\PageCache::invalidate();
        \App\Core\DuplicateGalleries::invalidate();
        self::enqueueSampleSyncForGallery($id);
    }

    /**
     * Restore a soft-deleted gallery, bringing it back exactly as it was.
     */
    public static function restore(int $id): void
    {
        Database::run(
            'UPDATE galleries SET deleted_at = NULL WHERE id = ?',
            [$id]
        );
        \App\Core\Cache::bump('gallery');
        // The RENDERED listings (the guest page and the card fragments) live
        // in the 'listings' bucket with a 120s TTL. Without this a deleted
        // gallery stayed on the guest page for two minutes - and so did a
        // restored one.
        \App\Core\PageCache::invalidate();
        \App\Core\DuplicateGalleries::invalidate();
        $publishedAt = Database::run('SELECT published_at FROM galleries WHERE id = ?', [$id])->fetchColumn();
        self::enqueueSampleSyncForGallery($id, is_string($publishedAt) && $publishedAt !== '' ? $publishedAt : null);
    }

    /**
     * Record a gallery view for the given user: bump the total counter and,
     * when this user has never viewed the gallery before, the unique counter.
     */
    public static function recordView(int $galleryId, int $userId, ?string $galleryName = null, ?string $ip = null): void
    {
        if ($userId <= 0) {
            return;
        }

        // The writes of a view (the daily counter, the viewer's row, the
        // gallery counters and the activity log) are ONE transaction: they
        // were five round trips on the hottest page of the site.
        $pdo = Database::connection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }

        try {
            \App\Models\Stats::recordContentView('gallery', $galleryId);

            // Race-safe view counting: try the repeat-view update first; a
            // row match means the user has seen it before (views +1 only).
            // Otherwise insert; a duplicate-key exception means a concurrent
            // request won the race and this is a repeat view (views +1),
            // never a 500.
            $updated = (int) Database::run(
                'UPDATE gallery_viewers SET viewed_at = CURRENT_TIMESTAMP WHERE user_id = ? AND gallery_id = ?',
                [$userId, $galleryId]
            )->rowCount();

            if ($updated > 0) {
                Database::run('UPDATE galleries SET views = views + 1 WHERE id = ?', [$galleryId]);
            } else {
                try {
                    Database::run(
                        'INSERT INTO gallery_viewers (user_id, gallery_id, viewed_at) VALUES (?, ?, CURRENT_TIMESTAMP)',
                        [$userId, $galleryId]
                    );
                    Database::run(
                        'UPDATE galleries SET views = views + 1, unique_views = unique_views + 1 WHERE id = ?',
                        [$galleryId]
                    );
                } catch (\PDOException $e) {
                    Database::run('UPDATE galleries SET views = views + 1 WHERE id = ?', [$galleryId]);
                }
            }

            \App\Models\UserActivity::record(
                $userId,
                \App\Models\UserActivity::ACTION_VIEW,
                $galleryId,
                $galleryName,
                $ip
            );

            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // A view that cannot be counted must never break the page.
            error_log('[gallery] the view could not be recorded: ' . $e->getMessage());
        }
    }

    /**
     * Insert a new gallery (image or video gallery) and return its id.
     *
     * $isTest marks a gallery that must never be announced to members (no
     * email, no bell, no auto-post). A gallery whose title looks like a test
     * gallery is flagged automatically, so a script or an import cannot
     * accidentally mail every member the title of a throwaway set.
     *
     * $isNsfw defaults to TRUE: a caller that does not know (an import, a
     * script, the video editor) must never publish adult-unvetted content as
     * safe. The owner flips it on the gallery form.
     *
     * $isFanart / $isXxx are content labels the owner sets by hand. They default
     * to FALSE so an import or a script creates an unflagged gallery rather
     * than guessing. An explicit set is always adult: is_xxx is a stricter
     * label than is_nsfw, so setting it forces is_nsfw on and the two can
     * never disagree.
     */
    public static function create(string $title, string $description, string $type = 'images', int $minLevel = 0, ?string $publishedAt = null, bool $isSecret = false, bool $isTest = false, bool $isNsfw = true, bool $isFanart = false, bool $isXxx = false): int
    {
        $type = $type === 'videos' ? 'videos' : 'images';

        $isTest = $isTest || is_test_gallery(['title' => $title]);
        if ($isXxx) {
            $isNsfw = true;
        }

        Database::run(
            'INSERT INTO galleries (title, description, type, min_level, is_nsfw, is_fanart, is_xxx, is_secret, is_test, published_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
            [$title, $description, $type, $minLevel, $isNsfw ? 1 : 0, $isFanart ? 1 : 0, $isXxx ? 1 : 0, $isSecret ? 1 : 0, $isTest ? 1 : 0, $publishedAt]
        );

        \App\Core\Cache::bump('gallery');
        \App\Core\DuplicateGalleries::invalidate();
        \App\Core\PageCache::invalidate();

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Update a gallery's title, description and type.
     *
     * $isSecret, $isTest, $isNsfw, $isFanart and $isXxx are applied only when
     * given; passing null leaves that flag alone, so a form that only posts
     * one of them cannot wipe the other.
     *
     * An explicit set is always adult: when $isXxx is true, is_nsfw is forced
     * on in the same statement so the two flags can never disagree.
     */
    public static function update(int $id, string $title, string $description, string $type = 'images', int $minLevel = 0, ?string $publishedAt = null, ?bool $isSecret = null, ?bool $isTest = null, ?bool $isNsfw = null, ?bool $isFanart = null, ?bool $isXxx = null): void
    {
        $type = $type === 'videos' ? 'videos' : 'images';

        if ($isXxx === true) {
            $isNsfw = true;
        }

        $sets   = ['title = ?', 'description = ?', 'type = ?', 'min_level = ?', 'published_at = ?'];
        $values = [$title, $description, $type, $minLevel, $publishedAt];

        if ($isSecret !== null) {
            $sets[]   = 'is_secret = ?';
            $values[] = $isSecret ? 1 : 0;
        }
        if ($isTest !== null) {
            $sets[]   = 'is_test = ?';
            $values[] = $isTest ? 1 : 0;
        }
        if ($isNsfw !== null) {
            $sets[]   = 'is_nsfw = ?';
            $values[] = $isNsfw ? 1 : 0;
        }
        if ($isFanart !== null) {
            $sets[]   = 'is_fanart = ?';
            $values[] = $isFanart ? 1 : 0;
        }
        if ($isXxx !== null) {
            $sets[]   = 'is_xxx = ?';
            $values[] = $isXxx ? 1 : 0;
        }

        $values[] = $id;
        Database::run(
            'UPDATE galleries SET ' . implode(', ', $sets) . ' WHERE id = ?',
            $values
        );
        \App\Core\Cache::bump('gallery');
        \App\Core\PageCache::invalidate();
        // A scheduled gallery is not public yet: defer its sample sync until
        // published_at so the clip appears when the gallery actually goes live.
        self::enqueueSampleSyncForGallery($id, $publishedAt);
    }

    /**
     * Flip the SFW/NSFW flag alone (the admin bulk action). Publishes or
     * re-gates the gallery, so every cached listing has to go.
     */
    public static function setNsfw(int $id, bool $isNsfw): void
    {
        Database::run('UPDATE galleries SET is_nsfw = ? WHERE id = ?', [$isNsfw ? 1 : 0, $id]);
        \App\Core\Cache::bump('gallery');
        \App\Core\PageCache::invalidate();
    }

    /**
     * Set (or clear, with null/0) the one-off unlock price for a gallery. The
     * bulk action uses this; the manage form still posts everything through
     * update(). A price of 0 or null means "subscription only".
     */
    public static function setPpvPrice(int $id, ?float $price): void
    {
        $value = ($price === null || $price <= 0) ? null : round($price, 2);
        Database::run('UPDATE galleries SET ppv_price = ? WHERE id = ?', [$value, $id]);
        \App\Core\Cache::bump('gallery');
        \App\Core\PageCache::invalidate();
    }

    /**
     * Replace only the description (the AI description accept path - the
     * manage form still posts everything through update()).
     */
    public static function updateDescription(int $id, string $description): void
    {
        Database::run(
            'UPDATE galleries SET description = ? WHERE id = ?',
            [mb_substr(trim($description), 0, 600), $id]
        );
        \App\Core\Cache::bump('gallery');
        \App\Core\PageCache::invalidate();
    }

    public static function allowedUsers(int $galleryId): array
    {
        return Database::run(
            'SELECT u.id, u.email FROM users u
             INNER JOIN gallery_user_access gua ON gua.user_id = u.id
             WHERE gua.gallery_id = ? ORDER BY u.email',
            [$galleryId]
        )->fetchAll();
    }

    public static function setAllowedUsers(int $galleryId, array $userIds): void
    {
        Database::run('DELETE FROM gallery_user_access WHERE gallery_id = ?', [$galleryId]);
        foreach (array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)) as $userId) {
            Database::run(
                "INSERT INTO gallery_user_access (gallery_id, user_id)
                 SELECT ?, id FROM users WHERE id = ? AND status = 'active' AND role = 'user'",
                [$galleryId, $userId]
            );
        }

        \App\Core\Cache::bump('gallery');
        \App\Core\PageCache::invalidate();
    }

    /**
     * Permanently delete a gallery and its photo links, then remove any
     * photos that are no longer referenced by any gallery (garbage
     * collection). This is the permanent purge: the gallery and any orphaned
     * files cannot be recovered afterwards.
     */
    public static function delete(int $id): void
    {
        $photoIds = array_column(Database::run(
            'SELECT photo_id FROM gallery_photo WHERE gallery_id = ?',
            [$id]
        )->fetchAll(), 'photo_id');

        // Remember the video files before the links/rows go away: photos that
        // stay attached to another gallery keep their row, and only this queue
        // can prune a sample clip if the deleted gallery was their only public
        // home.
        $videoRows = Database::run(
            'SELECT p.id, p.filename FROM gallery_photo gp
             INNER JOIN photos p ON p.id = gp.photo_id
             WHERE gp.gallery_id = ? AND p.is_video = 1',
            [$id]
        )->fetchAll();

        Database::run('DELETE FROM gallery_photo WHERE gallery_id = ?', [$id]);
        // The comments of a deleted gallery go with it (the reference is
        // polymorphic, so nothing would clean them up).
        \App\Models\Comment::deleteForEntity(\App\Models\Comment::TYPE_GALLERY, $id);
        Database::run('DELETE FROM galleries WHERE id = ?', [$id]);

        foreach ($photoIds as $photoId) {
            Photo::deleteIfOrphan((int) $photoId);
        }

        \App\Core\Cache::bump('gallery');
        \App\Core\Cache::bump('media');
        \App\Core\DuplicateGalleries::invalidate();
        \App\Core\PageCache::invalidate();

        foreach ($videoRows as $video) {
            try {
                \App\Models\BackgroundJob::enqueueSampleSync((int) $video['id'], (string) $video['filename']);
            } catch (\Throwable $e) {
                error_log('[gallery] could not queue sample prune for photo ' . (int) $video['id'] . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * A page of photos inside a gallery (display order, limited to a window).
     * Used by the gallery viewer's "load more" pagination so large galleries
     * do not ship every item's markup in the initial page response.
     */
    /**
     * The ONE expression that says what level a gallery really needs.
     *
     * A safe-for-work gallery (is_nsfw = 0) is public: it needs no level at
     * all, so the stored min_level is ignored. Everything else keeps its
     * min_level, which means applying this expression to existing data is a
     * no-op: the 090 migration marks every existing gallery adult, so the
     * CASE returns min_level for all of them.
     *
     * Used by every SQL gate that used to compare g.min_level directly, and
     * by accessLevel()/effectiveLevel() below. A row selected without the
     * column (an old query, a fixture) is treated as ADULT - fail closed.
     */
    public static function accessLevelSql(string $alias = 'g'): string
    {
        return 'CASE WHEN ' . $alias . '.is_nsfw = 0 THEN 0 ELSE ' . $alias . '.min_level END';
    }

    /**
     * SQL: a gallery a logged-out visitor may open (after the 18+ gate).
     *
     * Safe galleries are public regardless of level; an adult gallery is
     * public only in the free tier (min_level 0) - the paid tiers stay behind
     * the membership gate (and the preview blur).
     */
    public static function guestViewableSql(string $alias = 'g'): string
    {
        return '(' . $alias . '.is_nsfw = 0 OR ' . $alias . '.min_level = 0)';
    }

    /**
     * The effective level of a gallery row: 0 when safe, else min_level.
     * Rows without the column count as adult (fail closed).
     */
    public static function effectiveLevel(array $gallery): int
    {
        return (int) ($gallery['is_nsfw'] ?? 1) === 0 ? 0 : (int) ($gallery['min_level'] ?? 0);
    }

    /** Whether a logged-out visitor may open this gallery in full. */
    public static function guestViewable(array $gallery): bool
    {
        return (int) ($gallery['is_nsfw'] ?? 1) === 0
            || (int) ($gallery['min_level'] ?? 0) <= 0;
    }

    /**
     * The level a member needs to open this gallery - the effective one, so
     * a safe gallery never demands Silver/Gold. The photos inside it have
     * their own rule (Photo::accessLevel, the strictest across every gallery
     * that holds them), and the gallery's grid is filtered by the member's
     * level so the two never disagree: a member is never shown a photo whose
     * bytes they could not fetch.
     */
    public static function accessLevel(int $galleryId): int
    {
        $row = Database::run(
            'SELECT min_level, is_nsfw FROM galleries WHERE id = ? LIMIT 1',
            [$galleryId]
        )->fetch();

        return $row ? self::effectiveLevel($row) : 0;
    }

    /**
     * A slice of a gallery's photos.
     *
     * $maxLevel filters the grid by the member's level. A photo's bytes are
     * served at the STRICTEST level across every gallery that holds it
     * (Photo::accessLevel), so a member must not be shown a photo whose
     * bytes they could not fetch - the grid and the files have to agree.
     *
     * Pass PHP_INT_MAX (the admin, and anyone who may see everything) to
     * get the whole grid.
     */
    public static function photosSlice(int $galleryId, int $limit, int $offset, int $maxLevel = PHP_INT_MAX): array
    {
        $limit  = max(1, (int) $limit);
        $offset = max(0, (int) $offset);

        $levelSql = '';
        $params   = [$galleryId];
        if ($maxLevel < PHP_INT_MAX) {
            // The strictest level across every gallery that holds the
            // photo - and the level of a SAFE gallery is 0, so a photo in a
            // safe gallery is never held back by a paid gallery next to it.
            $levelSql = ' AND (SELECT MAX(' . self::accessLevelSql('g') . ') FROM gallery_photo x
                                  INNER JOIN galleries g ON g.id = x.gallery_id
                                  WHERE x.photo_id = p.id) <= ?';
            $params[] = (int) $maxLevel;
        }

        return Database::run(
            'SELECT p.*, gp.position
             FROM photos p
             INNER JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ?' . $levelSql . '
             ORDER BY gp.position ASC, p.id ASC
             LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset,
            $params
        )->fetchAll();
    }

    /**
     * Total number of photos inside a gallery, with the same level filter as
     * photosSlice() so the pager and the grid agree.
     */
    public static function photoCount(int $galleryId, int $maxLevel = PHP_INT_MAX): int
    {
        $levelSql = '';
        $params   = [$galleryId];
        if ($maxLevel < PHP_INT_MAX) {
            // The strictest level across every gallery that holds the
            // photo - and the level of a SAFE gallery is 0, so a photo in a
            // safe gallery is never held back by a paid gallery next to it.
            $levelSql = ' AND (SELECT MAX(' . self::accessLevelSql('g') . ') FROM gallery_photo x
                                  INNER JOIN galleries g ON g.id = x.gallery_id
                                  WHERE x.photo_id = p.id) <= ?';
            $params[] = (int) $maxLevel;
        }

        return (int) Database::run(
            'SELECT COUNT(*) FROM photos p
             INNER JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ?' . $levelSql,
            $params
        )->fetchColumn();
    }

    /**
     * Cheap neighbour + position query for the in-page image/video viewers:
     * returns [currentIndex, total, prev, next] without loading every photo in
     * the gallery (large galleries made each image page very slow). Ties on
     * equal positions are broken by photo id, matching Gallery::photos order.
     */
    public static function neighborsAndIndex(int $galleryId, int $photoId): array
    {
        $total = self::photoCount($galleryId);
        $pos   = (int) Database::run(
            'SELECT position FROM gallery_photo WHERE gallery_id = ? AND photo_id = ? LIMIT 1',
            [$galleryId, $photoId]
        )->fetchColumn();

        $index = (int) Database::run(
            'SELECT COUNT(*) FROM gallery_photo
             WHERE gallery_id = ? AND (position < ? OR (position = ? AND photo_id < ?))',
            [$galleryId, $pos, $pos, $photoId]
        )->fetchColumn();

        $prev = Database::run(
            'SELECT p.* FROM photos p JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ? AND (gp.position < ? OR (gp.position = ? AND gp.photo_id < ?))
             ORDER BY gp.position DESC, gp.photo_id DESC LIMIT 1',
            [$galleryId, $pos, $pos, $photoId]
        )->fetch();

        $next = Database::run(
            'SELECT p.* FROM photos p JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ? AND (gp.position > ? OR (gp.position = ? AND gp.photo_id > ?))
             ORDER BY gp.position ASC, gp.photo_id ASC LIMIT 1',
            [$galleryId, $pos, $pos, $photoId]
        )->fetch();

        return [
            $index,
            $total,
            $prev !== false ? $prev : null,
            $next !== false ? $next : null,
        ];
    }

    /**
     * The next (newer) or previous (older) visible gallery relative to
     * $galleryId, ordered by id so the media viewers can offer a "next
     * gallery" step when a gallery runs out of items. Only galleries the user
     * can actually view (non-secret, published, within their level) count.
     */
    public static function neighborVisible(int $galleryId, string $direction, int $maxLevel): ?array
    {
        $op    = $direction === 'next' ? '<' : '>';
        $order = $direction === 'next' ? 'DESC' : 'ASC';
        $levelClause = $maxLevel >= PHP_INT_MAX ? '' : ' AND ' . self::accessLevelSql('g') . ' <= ' . (int) $maxLevel;

        $row = Database::run(
            "SELECT g.id, g.title FROM galleries g
             WHERE g.is_secret = 0 AND g.id $op ? AND " . self::publishedVisibleSql('g') . $levelClause . "
             ORDER BY g.id $order LIMIT 1",
            [$galleryId]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Photos inside a gallery in display order.
     */
    public static function photos(int $galleryId): array
    {
        return Database::run(
            'SELECT p.*, gp.position
             FROM photos p
             INNER JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ?
             ORDER BY gp.position ASC, p.id ASC',
            [$galleryId]
        )->fetchAll();
    }

    /**
     * Bulk-load the first photo for multiple galleries in one query.
     * Returns [gallery_id => photo_row] map. Each gallery's cover is its
     * lowest-position photo (ties broken by lowest photo id, matching the
     * per-gallery display order), fetched with a MIN(position) subquery so a
     * listing of N galleries scans only N cover rows instead of every photo.
     */
    /**
     * The cover photo and the categories of a set of galleries, in two
     * queries instead of two per gallery.
     *
     * The card partial used to fall back to a query per card when the
     * caller did not hand it the data, which made the guest home page run
     * 24 queries for 12 cards.
     *
     * @return array{covers: array<int, array>, categories: array<int, array>}
     */
    public static function preloadCards(array $galleries): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($g): int => is_array($g) ? (int) ($g['id'] ?? 0) : (int) $g, $galleries),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return ['covers' => [], 'categories' => []];
        }

        return [
            'covers'     => self::firstPhotos($ids),
            'categories' => self::categoriesBulk($ids),
        ];
    }

    public static function firstPhotos(array $galleryIds): array
    {
        $galleryIds = array_values($galleryIds);
        if (empty($galleryIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($galleryIds), '?'));

        // The first photo of each gallery, via a window function.
        //
        // The previous shape asked, per candidate row, for the MIN position
        // of that gallery: MySQL answered that correlated subquery for every
        // photo in the table, so the plan started with a FULL SCAN of photos
        // (9,591 rows) plus a temporary table and a filesort. With 229
        // galleries on the listing that measured 0.41s on production.
        // ROW_NUMBER() over the `(gallery_id, position)` index reads only the
        // galleries asked for and joins 229 primary-key rows: 0.010s, with
        // byte-identical covers.
        $rows = Database::run(
            "SELECT gp.gallery_id, p.*, gp.position
             FROM (
                 SELECT gallery_id, photo_id, position,
                        ROW_NUMBER() OVER (PARTITION BY gallery_id ORDER BY position ASC, photo_id ASC) AS rn
                 FROM gallery_photo
                 WHERE gallery_id IN ($placeholders)
             ) gp
             INNER JOIN photos p ON p.id = gp.photo_id
             WHERE gp.rn = 1
             ORDER BY gp.gallery_id ASC, p.id ASC",
            $galleryIds
        )->fetchAll();

        $result = [];

        foreach ($rows as $row) {
            $gid = (int) $row['gallery_id'];
            if (!isset($result[$gid])) {
                $result[$gid] = $row;
            }
        }

        return $result;
    }

    /**
     * Bulk-load categories for multiple galleries in one query.
     * Returns [gallery_id => [category, ...]] map.
     */
    public static function categoriesBulk(array $galleryIds): array
    {
        $galleryIds = array_values($galleryIds);
        if (empty($galleryIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($galleryIds), '?'));

        $rows = Database::run(
            "SELECT gc.gallery_id, c.id, c.name, c.slug
             FROM categories c
             INNER JOIN gallery_category gc ON gc.category_id = c.id
             WHERE gc.gallery_id IN ($placeholders)
             ORDER BY c.name ASC",
            $galleryIds
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $gid = (int) $row['gallery_id'];
            $result[$gid][] = $row;
        }

        return $result;
    }

    /**
     * The first photo of a gallery, used as its cover on gallery cards.
     */
    public static function firstPhoto(int $galleryId): ?array
    {
        $photo = Database::run(
            'SELECT p.*, gp.position
             FROM photos p
             INNER JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ?
             ORDER BY gp.position ASC, p.id ASC
             LIMIT 1',
            [$galleryId]
        )->fetch();

        return $photo ?: null;
    }

    /**
     * Bulk-load galleries by id (soft-deleted ones excluded), preserving the
     * requested order. Used to enrich wall notifications with a gallery post
     * preview without a per-notification query.
     */
    public static function findMany(array $galleryIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $galleryIds))));
        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = Database::run(
            "SELECT * FROM galleries
             WHERE id IN ($placeholders) AND deleted_at IS NULL",
            $ids
        )->fetchAll();

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        // Reorder to match the input id order for predictable preview layout.
        $result = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $result[$id] = $byId[$id];
            }
        }

        return $result;
    }

    /**
     * Bulk-load the first N photos of several galleries in one query.
     * Returns [gallery_id => [photo, ...]] preserving their in-gallery order.
     * Used by the wall's per-notification gallery previews.
     */
    public static function previewsBulk(array $galleryIds, int $limit = 3): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $galleryIds))));
        if (empty($ids)) {
            return [];
        }

        $limit  = max(1, min(8, (int) $limit));
        $ph     = implode(',', array_fill(0, count($ids), '?'));

        $rows = Database::run(
            "SELECT gp.gallery_id, p.*, gp.position
             FROM photos p
             INNER JOIN gallery_photo gp ON gp.photo_id = p.id
             INNER JOIN (
                 SELECT gallery_id, photo_id,
                        ROW_NUMBER() OVER (PARTITION BY gallery_id ORDER BY position ASC, photo_id ASC) AS rn
                 FROM gallery_photo
                 WHERE gallery_id IN ($ph)
             ) ranked ON ranked.gallery_id = gp.gallery_id AND ranked.photo_id = gp.photo_id
             WHERE ranked.rn <= $limit
             ORDER BY gp.gallery_id ASC, gp.position ASC, p.id ASC",
            $ids
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $gid = (int) $row['gallery_id'];
            $result[$gid][] = $row;
        }

        return $result;
    }

    /**
     * Bulk photo counts for a set of galleries: [gallery_id => count].
     */
    public static function photoCountsBulk(array $galleryIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $galleryIds))));
        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = Database::run(
            "SELECT gallery_id, COUNT(*) AS n
             FROM gallery_photo
             WHERE gallery_id IN ($placeholders)
             GROUP BY gallery_id",
            $ids
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['gallery_id']] = (int) $row['n'];
        }

        return $result;
    }

    /**
     * Add a photo to a gallery at the end, skipping duplicates. The position
     * column preserves a manual display order.
     */
    public static function attachPhoto(int $galleryId, int $photoId): void
    {
        $exists = Database::run(
            'SELECT COUNT(*) FROM gallery_photo WHERE gallery_id = ? AND photo_id = ?',
            [$galleryId, $photoId]
        )->fetchColumn();

        if ((int) $exists > 0) {
            return;
        }

        $position = (int) Database::run(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM gallery_photo WHERE gallery_id = ?',
            [$galleryId]
        )->fetchColumn();

        // INSERT IGNORE: a folder-import worker uploads the files of an
        // album side by side, and two of them can attach the same photo at
        // the same time. The primary key says it is attached already.
        Database::run(
            'INSERT IGNORE INTO gallery_photo (gallery_id, photo_id, position) VALUES (?, ?, ?)',
            [$galleryId, $photoId, $position]
        );

        \App\Core\Cache::bump('gallery');
        \App\Core\Cache::bump('media');
    }

    /**
     * Put the gallery's photos in the given order.
     *
     * The folder-import worker uploads the files of an album in parallel, so
     * they arrive in any order, and a photo's position is the order it was
     * attached in. This puts them back where the folder listed them.
     *
     * The positions are not unique, so every row is parked far out of the
     * way first and the named ones are then given their place one by one.
     * A photo the caller did not name keeps its parked position and shows
     * after the ones that were named.
     */
    public static function setPhotoOrder(int $galleryId, array $photoIds): int
    {
        $ordered = [];
        foreach ($photoIds as $photoId) {
            $photoId = (int) $photoId;
            if ($photoId > 0) {
                $ordered[] = $photoId;
            }
        }
        $ordered = array_values(array_unique($ordered));
        if (empty($ordered)) {
            return 0;
        }

        $pdo = Database::connection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            Database::run(
                'UPDATE gallery_photo SET position = position + 1000000 WHERE gallery_id = ?',
                [$galleryId]
            );
            $position = 1;
            foreach ($ordered as $photoId) {
                Database::run(
                    'UPDATE gallery_photo SET position = ? WHERE gallery_id = ? AND photo_id = ?',
                    [$position, $galleryId, $photoId]
                );
                $position++;
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $pdo->rollBack();
            }
            throw $e;
        }

        \App\Core\Cache::bump('gallery');
        \App\Core\Cache::bump('media');

        return count($ordered);
    }

    /**
     * Swap a photo's position with its neighbor (up or down) to reorder the
     * gallery display.
     */
    public static function movePhoto(int $galleryId, int $photoId, string $direction): void
    {
        $current = Database::run(
            'SELECT position FROM gallery_photo WHERE gallery_id = ? AND photo_id = ?',
            [$galleryId, $photoId]
        )->fetchColumn();

        if ($current === false) {
            return;
        }

        $current = (int) $current;

        if ($direction === 'up') {
            $neighbor = Database::run(
                'SELECT photo_id, position FROM gallery_photo
                 WHERE gallery_id = ? AND position < ?
                 ORDER BY position DESC LIMIT 1',
                [$galleryId, $current]
            )->fetch();
        } elseif ($direction === 'down') {
            $neighbor = Database::run(
                'SELECT photo_id, position FROM gallery_photo
                 WHERE gallery_id = ? AND position > ?
                 ORDER BY position ASC LIMIT 1',
                [$galleryId, $current]
            )->fetch();
        } else {
            $neighbor = null;
        }

        if ($neighbor === null) {
            return;
        }

        // One transaction, and both rows are parked on a sentinel first:
        // positions are not unique, so a plain UPDATE swap can transiently
        // collide with a third row's value and leave two photos sharing a
        // position (the order then falls back to the id).
        $pdo = Database::connection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }

        try {
            $sentinel = (int) Database::run(
                'SELECT COALESCE(MAX(position), 0) + 1000 FROM gallery_photo WHERE gallery_id = ?',
                [$galleryId]
            )->fetchColumn();

            Database::run(
                'UPDATE gallery_photo SET position = ? WHERE gallery_id = ? AND photo_id = ?',
                [$sentinel, $galleryId, $photoId]
            );
            Database::run(
                'UPDATE gallery_photo SET position = ? WHERE gallery_id = ? AND photo_id = ?',
                [$sentinel + 1, $galleryId, (int) $neighbor['photo_id']]
            );
            Database::run(
                'UPDATE gallery_photo SET position = ? WHERE gallery_id = ? AND photo_id = ?',
                [(int) $neighbor['position'], $galleryId, $photoId]
            );
            Database::run(
                'UPDATE gallery_photo SET position = ? WHERE gallery_id = ? AND photo_id = ?',
                [$current, $galleryId, (int) $neighbor['photo_id']]
            );

            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[gallery] the photo could not be moved: ' . $e->getMessage());
        }
    }

    /**
     * Return the subset of gallery IDs the user has already viewed.
     */
    public static function viewedByIds(int $userId, array $galleryIds): array
    {
        $galleryIds = array_values($galleryIds);
        if (empty($galleryIds) || $userId <= 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($galleryIds), '?'));

        $rows = Database::run(
            "SELECT gallery_id FROM gallery_viewers
             WHERE user_id = ? AND gallery_id IN ($placeholders)",
            array_merge([$userId], $galleryIds)
        )->fetchAll();

        return array_map('intval', array_column($rows, 'gallery_id'));
    }

    /**
     * Return the user's most recently viewed galleries (newest first).
     */
    public static function recentlyViewed(int $userId, int $limit = 10): array
    {
        if ($userId <= 0) {
            return [];
        }

        [$accessCondition, $accessParams] = self::userVisibleSql($userId, 'g');

        return Database::run(
            'SELECT g.*, (SELECT COUNT(*) FROM gallery_photo gp WHERE gp.gallery_id = g.id) AS photo_count, '
            . self::videoCountSql() . '
             FROM gallery_viewers gv
             INNER JOIN galleries g ON g.id = gv.gallery_id
             WHERE gv.user_id = ? AND ' . self::publishedVisibleSql('g') . ' AND ' . $accessCondition . '
             ORDER BY gv.viewed_at DESC, gv.gallery_id DESC
             LIMIT ' . (int) $limit,
            array_merge([$userId], $accessParams)
        )->fetchAll();
    }

    /**
     * Return the subset of gallery IDs the user has favourited.
     */
    public static function favoriteIds(int $userId, array $galleryIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $galleryIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($userId <= 0 || $ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::run(
            "SELECT gallery_id FROM gallery_favorites
             WHERE user_id = ? AND gallery_id IN ($placeholders)",
            array_merge([$userId], $ids)
        )->fetchAll();

        return array_map('intval', array_column($rows, 'gallery_id'));
    }

    /**
     * Toggle a gallery favourite and return its new state.
     */
    public static function toggleFavorite(int $userId, int $galleryId): bool
    {
        $deleted = Database::run(
            'DELETE FROM gallery_favorites WHERE user_id = ? AND gallery_id = ?',
            [$userId, $galleryId]
        );

        if ($deleted->rowCount() > 0) {
            return false;
        }

        Database::run(
            'INSERT INTO gallery_favorites (user_id, gallery_id, created_at)
             VALUES (?, ?, CURRENT_TIMESTAMP)',
            [$userId, $galleryId]
        );

        return true;
    }

    /**
     * Fetch a user's newest favourite galleries with media counts and covers.
     * Covers are bulk-loaded to avoid one query per sidebar item.
     */
    public static function favoriteGalleries(int $userId, int $limit = 8): array
    {
        if ($userId <= 0) {
            return [];
        }

        [$accessCondition, $accessParams] = self::userVisibleSql($userId, 'g');

        $galleries = Database::run(
            'SELECT g.*, (SELECT COUNT(*) FROM gallery_photo gp WHERE gp.gallery_id = g.id) AS photo_count, '
            . self::videoCountSql() . '
             FROM gallery_favorites gf
             INNER JOIN galleries g ON g.id = gf.gallery_id
             WHERE gf.user_id = ? AND ' . self::publishedVisibleSql('g') . ' AND ' . $accessCondition . '
             ORDER BY gf.created_at DESC, gf.gallery_id DESC
             LIMIT ' . max(1, (int) $limit),
            array_merge([$userId], $accessParams)
        )->fetchAll();

        $covers = self::firstPhotos(array_map('intval', array_column($galleries, 'id')));
        foreach ($galleries as &$gallery) {
            $gallery['first_photo'] = $covers[(int) $gallery['id']] ?? null;
        }
        unset($gallery);

        return $galleries;
    }

    /**
     * Personalized "you might like" recommendations: galleries that share a
     * category with the user's favourite categories or their recently-viewed
     * galleries, excluding anything they have already viewed, favourited, or
     * that is already on the current page. Returns up to $limit with covers.
     */
    public static function recommended(int $userId, array $excludeIds = [], int $limit = 6, int $maxLevel = PHP_INT_MAX, string $content = ''): array
    {
        if ($userId <= 0 || $limit <= 0) {
            return [];
        }

        // Categories from favourites + recently-viewed galleries.
        $favCats = array_map('intval', array_column(FavoriteCategory::forUser($userId), 'id'));
        // ONE query for all of them: this used to call categories() once
        // per recently-viewed gallery, so the listing spent 8 queries
        // collecting the same information categoriesBulk() already returns.
        $recentCatIds = [];
        $recentIds   = array_map(static fn (array $g): int => (int) $g['id'], self::recentlyViewed($userId, 8));
        foreach (self::categoriesBulk($recentIds) as $forGallery) {
            foreach ($forGallery as $category) {
                $recentCatIds[] = (int) $category['id'];
            }
        }
        $catIds = array_values(array_unique(array_filter(array_merge($favCats, $recentCatIds))));
        if ($catIds === []) {
            return [];
        }

        // The member's own level: recommending a gallery they cannot open
        // is an upsell that ends in a wall. The content filter follows the
        // page: a visitor who asked for safe-for-work must not get an adult
        // set in the recommendation row above the catalogue.
        $byCat = self::inCategories($catIds, '', $maxLevel, $userId, $content);
        $cand = [];
        foreach ($byCat as $galleries) {
            foreach ($galleries as $g) {
                $cand[(int) $g['id']] = $g;
            }
        }
        if ($cand === []) {
            return [];
        }

        $candIds = array_keys($cand);
        $viewed  = array_flip(self::viewedByIds($userId, $candIds));
        $faved   = array_flip(self::favoriteIds($userId, $candIds));
        $exclude = array_flip(array_map('intval', $excludeIds));

        $keep = array_values(array_filter(
            $candIds,
            static fn (int $id): bool => !isset($viewed[$id]) && !isset($faved[$id]) && !isset($exclude[$id])
        ));
        if ($keep === []) {
            return [];
        }

        shuffle($keep);
        $pick = array_slice($keep, 0, $limit);

        $out = [];
        foreach ($pick as $id) {
            $out[] = $cand[$id];
        }

        $covers = self::firstPhotos(array_column($out, 'id'));
        foreach ($out as &$gallery) {
            $gallery['first_photo'] = $covers[(int) $gallery['id']] ?? null;
        }
        unset($gallery);

        return $out;
    }

    /**
     * Featured galleries: creator-chosen showcase picks (admin flag on the
     * manage form). Public, non-secret, published; newest first.
     */
    public static function featured(int $limit = 6, ?int $userId = null): array
    {
        $accessCondition = ' AND g.is_secret = 0';
        $accessParams = [];
        if ($userId !== null) {
            [$condition, $accessParams] = self::userVisibleSql($userId, 'g');
            $accessCondition = ' AND ' . $condition;
        }

        return Database::run(
            'SELECT g.*,
                    (SELECT COUNT(*) FROM gallery_photo gp WHERE gp.gallery_id = g.id) AS photo_count,
                    ' . self::videoCountSql() . '
             FROM galleries g
             WHERE g.featured = 1 AND ' . self::publishedVisibleSql('g') . $accessCondition . '
             ORDER BY g.created_at DESC, g.id DESC
             LIMIT ' . max(1, (int) $limit),
            $accessParams
        )->fetchAll();
    }

    /**
     * Trending galleries: most-viewed (by content_views) over the trailing
     * window. Excludes secret galleries so the strip is guest-safe.
     */
    public static function trending(int $days = 7, int $limit = 6, int $maxLevel = PHP_INT_MAX, string $content = ''): array
    {
        // The level filter, so the trending strip does not advertise a
        // gallery the member cannot open.
        $levelClause = $maxLevel < PHP_INT_MAX ? ' AND ' . self::accessLevelSql('g') . ' <= ' . (int) $maxLevel : '';
        // The content filter follows the strip: a visitor who asked for the
        // safe-for-work half of the catalogue must not get adult galleries
        // in the "trending" row above it.
        $contentClause = in_array($content, ['sfw', 'nsfw'], true)
            ? ' AND g.is_nsfw = ' . ($content === 'sfw' ? '0' : '1')
            : '';

        return Database::run(
            'SELECT g.*,
                    (SELECT COUNT(*) FROM gallery_photo gp WHERE gp.gallery_id = g.id) AS photo_count,
                    ' . self::videoCountSql() . ',
                    IFNULL(ts.n, 0) AS trend_n
             FROM galleries g
             LEFT JOIN (
                 SELECT entity_id AS gid, SUM(count) AS n
                 FROM content_views
                 WHERE entity_type = \'gallery\' AND view_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                 GROUP BY entity_id
             ) ts ON ts.gid = g.id
             WHERE g.is_secret = 0 AND ' . self::publishedVisibleSql('g') . $levelClause . $contentClause . '
             ORDER BY trend_n DESC, g.views DESC, g.id DESC
             LIMIT ' . max(1, (int) $limit),
            [max(1, (int) $days)]
        )->fetchAll();
    }

    /**
     * Related galleries sharing at least one category, newest/views first.
     */
    public static function related(int $galleryId, int $limit = 6, int $maxLevel = PHP_INT_MAX): array
    {
        // The level filter matters: without it the "related galleries" rail
        // advertised galleries the member cannot open, and every click ended
        // at the paywall.
        //
        // But it must ALSO follow the gallery being viewed, not only the
        // viewer's level. A guest (level 0) looking at a Gold gallery's
        // preview was shown the EIGHT free-tier galleries and nothing else,
        // so the 51 paid galleries were never linked to each other - not for
        // a crawler and not for a member who later upgraded.
        $viewed = Database::run(
            'SELECT min_level, is_nsfw FROM galleries WHERE id = ? LIMIT 1',
            [$galleryId]
        )->fetch();

        $galleryLevel = $viewed ? self::effectiveLevel($viewed) : 0;
        $level = max((int) $maxLevel, $galleryLevel);
        $levelClause = $level < PHP_INT_MAX ? ' AND ' . self::accessLevelSql('g') . ' <= ' . (int) $level : '';

        // EXISTS, not a join on gallery_category twice: the join produced one
        // row per (gallery x shared category), which forced DISTINCT and a
        // temporary table over ~1,250 rows for a 6-row answer. Measured on
        // production (gallery 169): 280 ms warm / 1.0-1.3 s under load, and
        // 2.4 ms this way.
        //
        // The counts are NOT correlated subqueries here any more either: they
        // ran once per candidate row (1,258 times, 69,890 photo lookups for a
        // 6-row answer). attachCounts() does two grouped queries for the rows
        // that actually survive the LIMIT.
        $rows = Database::run(
            'SELECT g.*
             FROM galleries g
             WHERE g.id <> ? AND g.is_secret = 0 AND ' . self::publishedVisibleSql('g') . $levelClause . '
               AND EXISTS (
                   SELECT 1 FROM gallery_category gc
                   WHERE gc.gallery_id = g.id
                     AND gc.category_id IN (
                         SELECT category_id FROM gallery_category WHERE gallery_id = ?
                     )
               )
             ORDER BY g.views DESC, g.created_at DESC, g.id DESC
             LIMIT ' . max(1, (int) $limit),
            [$galleryId, $galleryId]
        )->fetchAll();

        return self::attachCounts($rows);
    }

    /**
     * The videos of a gallery, in the shape the player's queue panel uses
     * (id, thumb, caption, duration, url).
     */
    public static function videosOf(int $galleryId, int $limit = 24): array
    {
        $rows = Database::run(
            'SELECT p.* FROM photos p
             INNER JOIN gallery_photo gp ON gp.photo_id = p.id
             WHERE gp.gallery_id = ? AND p.is_video = 1
             ORDER BY gp.position ASC, p.id ASC
             LIMIT ' . max(1, (int) $limit),
            [$galleryId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $row['thumb'] = file_url((string) $row['filename'], 'thumb');
            $row['web']   = file_url((string) $row['filename'], 'web');
            $row['url']   = url('/videos/' . (int) $row['id']);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Total number of public (non-secret, published, not-deleted) galleries.
     * Shown as a public count on the creator profile.
     */
    public static function publicCount(): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM galleries g
             WHERE g.is_secret = 0 AND ' . self::publishedVisibleSql('g')
        )->fetchColumn();
    }

    /**
     * How many published galleries each membership level opens.
     *
     * The membership page says what a tier actually unlocks ("Silver opens
     * 42 galleries"), which is the honest answer to "why should I pay?".
     *
     * @return array<int, int> level => count
     */
    public static function countByLevel(): array
    {
        $rows = Database::run(
            'SELECT g.min_level, COUNT(*) AS c
             FROM galleries g
             WHERE g.deleted_at IS NULL AND g.is_secret = 0 AND ' . self::publishedVisibleSql('g') . '
             GROUP BY g.min_level'
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['min_level']] = (int) $row['c'];
        }
        ksort($out);

        return $out;
    }

    /**
     * How many galleries a member at $maxLevel CANNOT open - in the whole
     * catalogue, or in one category.
     *
     * The category page used to say "no galleries in this category" when
     * the truth was "they are all above your level".
     */
    public static function countLocked(int $maxLevel, ?int $categoryId = null): int
    {
        if ($maxLevel >= PHP_INT_MAX) {
            return 0;
        }

        $where = 'g.deleted_at IS NULL AND g.is_secret = 0 AND ' . self::publishedVisibleSql('g')
            . ' AND ' . self::accessLevelSql('g') . ' > ' . (int) $maxLevel;
        $params = [];

        if ($categoryId !== null && $categoryId > 0) {
            $where .= ' AND EXISTS (SELECT 1 FROM gallery_category gc WHERE gc.gallery_id = g.id AND gc.category_id = ?)';
            $params[] = (int) $categoryId;
        }

        return (int) Database::run(
            'SELECT COUNT(*) FROM galleries g WHERE ' . $where,
            $params
        )->fetchColumn();
    }

    /**
     * Persist the featured flag and PPV price (called after update() so the
     * existing hot path is untouched).
     */
    public static function setFlags(int $galleryId, bool $featured, ?float $ppvPrice): void
    {
        Database::run(
            'UPDATE galleries SET featured = ?, ppv_price = ? WHERE id = ?',
            [$featured ? 1 : 0, $ppvPrice, $galleryId]
        );
        \App\Core\Cache::bump('gallery');
    }

    /**
     * Galleries carrying a tag (public visibility only), newest first.
     */
    public static function byTag(string $slug, int $limit = 24, int $offset = 0, array $filters = []): array
    {
        $where  = [];
        $params = [$slug];

        // The tag page carries the same Type / Content / Sort filters as the
        // catalogue. Without them it was the one browse surface where a
        // member could not narrow anything down.
        if (!empty($filters['type']) && in_array($filters['type'], ['images', 'videos'], true)) {
            $where[] = self::mediaTypeCondition($filters['type']);
        }
        if (isset($filters['content']) && in_array($filters['content'], ['sfw', 'nsfw'], true)) {
            $where[] = $filters['content'] === 'sfw' ? 'g.is_nsfw = 0' : 'g.is_nsfw = 1';
        }
        if (array_key_exists('max_level', $filters)) {
            $maxLevel = (int) $filters['max_level'];
            if ($maxLevel < PHP_INT_MAX) {
                $where[]  = '(g.is_secret = 1 OR ' . self::accessLevelSql('g') . ' <= ?)';
                $params[] = $maxLevel;
            }
        }

        $orderBy = match ($filters['sort'] ?? '') {
            'views' => 'g.unique_views DESC, g.views DESC',
            'title' => 'g.title ASC',
            default => 'g.created_at DESC',
        };

        $extra = $where === [] ? '' : ' AND ' . implode(' AND ', $where);

        return Database::run(
            'SELECT g.*,
                    (SELECT COUNT(*) FROM gallery_photo gp WHERE gp.gallery_id = g.id) AS photo_count,
                    ' . self::videoCountSql() . '
             FROM galleries g
             INNER JOIN tag_gallery tg ON tg.gallery_id = g.id
             INNER JOIN tags t ON t.id = tg.tag_id
             WHERE t.slug = ? AND g.is_secret = 0 AND ' . self::publishedVisibleSql('g') . $extra . '
             ORDER BY ' . $orderBy . ', g.id DESC
             LIMIT ' . max(1, (int) $limit) . ' OFFSET ' . max(0, (int) $offset),
            $params
        )->fetchAll();
    }
}
