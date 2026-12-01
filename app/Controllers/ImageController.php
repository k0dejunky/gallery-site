<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Models\Gallery;
use App\Models\Photo;

class ImageController extends Controller
{
    /**
     * Full-size image page rendered inside the site template.
     */
    public function show(int $id): void
    {
        $this->showMedia($id, false);
    }

    /**
     * Shared media viewer for both images and videos: verifies the media type
     * matches, records the view, loads neighbours and renders the appropriate
     * view template.
     */
    protected function showMedia(int $id, bool $requireVideo): void
    {
        $photo = Photo::find($id);

        if ($photo === null || is_video($photo['filename']) !== $requireVideo) {
            $this->notFound();
            return;
        }

        $galleryId = Photo::firstGalleryId($id);
        $gallery   = $galleryId !== null ? Gallery::find($galleryId) : null;
        $user      = Auth::user();

        // Media sitting in a published, non-secret gallery is indexable. A
        // guest may view the full media of a safe gallery (or an adult one in
        // the free tier); anything else renders the blurred preview and the
        // membership gate. Photo::guestViewable() applies the strictest rule
        // across every gallery holding the file, so a shared file cannot leak.
        $isPublic = Photo::hasPublicGallery($id);

        if ($user === null) {
            if (!$isPublic) {
                $this->notFound();
                return;
            }
            $canViewFull = Photo::guestViewable($id);
        } else {
            if (!Photo::userCanView($id, (int) $user['id'])) {
                $this->notFound();
                return;
            }
            if (\App\Core\Auth::isSuperAdmin()) {
                $canViewFull = true;
            } elseif (!$isPublic) {
                // Secret / allow-listed gallery: access is by the allow-list,
                // the level gate does not apply.
                $canViewFull = true;
            } else {
                $canViewFull = Auth::effectiveLevel() >= Photo::accessLevel($id);
            }
        }

        if ($user !== null && $canViewFull) {
            Photo::recordView($id, (int) $user['id']);
        }

        // The funnel: was the wall shown, and was a video started? A wall
        // records the TIER it asks for as well as the media type, so the
        // admin can see which level the offer is actually selling.
        if (!$canViewFull) {
            \App\Models\FunnelEvent::record(
                \App\Models\FunnelEvent::PAYWALL_SEEN,
                $user !== null ? (int) $user['id'] : null,
                \App\Models\FunnelEvent::paywallMeta($requireVideo ? 'video' : 'image', Photo::accessLevel($id))
            );
        } elseif ($requireVideo) {
            \App\Models\FunnelEvent::record(
                \App\Models\FunnelEvent::VIDEO_START,
                $user !== null ? (int) $user['id'] : null,
                (string) $id
            );
        }

        // The canonical URL of this page. It is the SAME for every visitor:
        //
        //  - a photo whose bytes are PUBLIC (safe for work, or an adult one
        //    in the free tier) has a page of its own - it is the full-size
        //    view of that photo, and it carries the ImageObject.
        //  - a GATED photo's page is only the paywall wall of its gallery,
        //    so the GALLERY page is the better canonical. That is what
        //    consolidates the thousands of viewer pages that were reported
        //    as "Duplicate" and "Google chose different canonical than user".
        //  - a photo in a SECRET gallery keeps its own page: its gallery is
        //    not crawlable, so pointing there would be a canonical to a 404.
        $canonicalPath = '/images/' . (int) $id;
        $publicBytes  = Photo::guestViewable($id);

        if (!$publicBytes && $gallery !== null && empty($gallery['is_secret'])) {
            $canonicalPath = '/galleries/' . (int) $gallery['id'];
        }
        $canonicalUrl = absolute_url($canonicalPath);

        $currentIndex = 0;
        $mediaCount   = 1;
        $prev = $next = $prevGallery = $nextGallery = null;

        // Neighbour navigation, playlists and collections only matter for the
        // full view; the guest preview is a single blurred frame.
        $playlist      = [];
        $playlistName  = null;
        $playlistQuery = '';
        $playlistId    = 0;
        $collections   = [];

        if ($canViewFull && $user !== null) {
            [$currentIndex, $mediaCount, $prev, $next] = $galleryId !== null
                ? Gallery::neighborsAndIndex($galleryId, $id)
                : [0, 1, null, null];

            if ($galleryId !== null) {
                $maxLevel    = Auth::effectiveLevel();
                $nextGallery = Gallery::neighborVisible((int) $galleryId, 'next', $maxLevel);
                $prevGallery = Gallery::neighborVisible((int) $galleryId, 'prev', $maxLevel);
            }

            $userId = (int) $user['id'];
            $collections = \App\Models\Collection::forUser($userId);

            $playlistId = (int) $this->request->query('playlist', 0);
            if ($playlistId > 0 && \App\Models\Collection::owns($playlistId, $userId)) {
                $collection   = \App\Models\Collection::find($playlistId);
                $playlistName = $collection !== false ? (string) $collection['name'] : 'Collection';
                $playlist     = \App\Models\Collection::media($playlistId, $userId);

                if ($playlist !== []) {
                    $playlistQuery = '&playlist=' . $playlistId;
                    $keys = array_column($playlist, 'id');
                    $pos  = array_search($id, array_map('intval', $keys), true);
                    $pos  = $pos === false ? 0 : $pos;
                    $prev = $pos > 0 ? $playlist[$pos - 1] : null;
                    $next = $pos < count($playlist) - 1 ? $playlist[$pos + 1] : null;
                    $currentIndex = $pos;
                    $mediaCount   = count($playlist);
                }
            }
        }

        $returnTo = $this->safeReturnTo($this->request->query('return_to', ''))
            ?? ($galleryId !== null ? url('/galleries/' . $galleryId) : url('/galleries'));

        // The "Up next" panel used to be empty when a video was opened on
        // its own: it only filled from a collection. The gallery's other
        // videos fill it now, so the panel is never a dead end.
        $upNext = [];
        if ($requireVideo && empty($playlist) && $galleryId !== null) {
            $upNext = \App\Models\Gallery::videosOf($galleryId, 24);
            // The video being played is not "up next".
            $upNext = array_values(array_filter(
                $upNext,
                static fn (array $item): bool => (int) $item['id'] !== (int) $id
            ));
        }

        // A "more like this" rail under the player: the galleries that share
        // a category with this one (and that the member can actually open).
        $relatedGalleries = [];
        $relatedCovers    = [];
        if ($galleryId !== null) {
            $relatedGalleries = \App\Models\Gallery::related($galleryId, 8, Auth::effectiveLevel());
            $relatedCovers    = \App\Models\Gallery::preloadCards($relatedGalleries);
        }

        $inPlaylist = $playlistId > 0 && $playlist !== [];
        $view = $inPlaylist ? 'video/player' : ($requireVideo ? 'video/player' : 'gallery/image_full');

        $this->view($view, [
            'photo'   => $photo,
            'gallery' => $gallery,
            'prev'    => $prev,
            'next'    => $next,
            'mediaCount' => $mediaCount,
            'currentIndex' => $currentIndex,
            'returnTo' => $returnTo,
            'prevGallery' => $prevGallery,
            'nextGallery' => $nextGallery,
            'collections'   => $collections,
            'playlist'      => $playlist,
            'playlistName'  => $playlistName,
            'playlistQuery' => $playlistQuery,
            'playlistId'    => $playlistId,
            'canViewFull'   => $canViewFull,
            // The ORIGINAL file is for account holders; a logged-out visitor
            // may read the public web rendition of guest-viewable media.
            'canDownloadFull' => $user !== null,
            'publicMedia'     => $user === null && $canViewFull,
            // The canonical and whether the photo's bytes are public. Both
            // are the same for every visitor (see above).
            'canonicalUrl'    => $canonicalUrl,
            'publicBytes'    => $publicBytes,
            // The level the wall names. The image page used to say "Members
            // content" whatever the gallery was, so a Gold photo asked for a
            // Silver membership.
            'gateLevel'      => Photo::accessLevel($id),
            // Scene-detected chapter markers for the player's chapter list
            // (empty until the chapters worker has analysed the video).
            'chapters'      => $requireVideo ? \App\Models\VideoChapter::forPhoto($id) : [],
            // Level the membership gate asks for, so the panel can say what is
            // actually required instead of always claiming "login only".
            'minimumLevel'  => Photo::accessLevel($id),
            'comments'      => \App\Models\Comment::forEntity(\App\Models\Comment::TYPE_PHOTO, $id),
            'commentCount'  => \App\Models\Comment::countFor(\App\Models\Comment::TYPE_PHOTO, $id),
            'upNext'        => $upNext,
            // Where the member stopped on ANOTHER device (the server-side
            // copy); the player offers to resume from the later of this and
            // the browser's own position.
            'savedPosition' => ($user !== null && $requireVideo)
                ? \App\Models\MediaProgress::position((int) $user['id'], (int) $id)
                : 0.0,
            'relatedGalleries' => $relatedGalleries,
            'relatedCovers' => $relatedCovers,
        ]);
    }

    /** Accept only relative URLs belonging to this installation. */
    private function safeReturnTo($value): ?string
    {
        if (!is_string($value) || $value === '' || strpos($value, '//') === 0) {
            return null;
        }

        $parts = parse_url($value);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || empty($parts['path'])) {
            return null;
        }

        $base = rtrim((string) config('app.base_path'), '/');
        if ($base !== '' && strpos($parts['path'], $base . '/') !== 0 && $parts['path'] !== $base) {
            return null;
        }

        return $value;
    }
}
