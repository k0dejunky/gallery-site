<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Models\AuditLog;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\SiteProfile;

/**
 * Creator profile: a public /creator page plus the admin editor for it.
 * Values persist to storage/site_profile.json (no DB tables involved).
 */
class CreatorProfileController extends Controller
{
    public function show(): void
    {
        $profile = SiteProfile::all();

        // The two shelves are the latest public image and video galleries.
        // Gated galleries are intentionally included: the shared card partial
        // renders them as blurred teasers with their membership lock for
        // visitors who cannot open them yet.
        $latestGalleries = Gallery::paginate(1, 6, ['type' => 'images'])['items'];
        $latestVideos    = Gallery::paginate(1, 4, ['type' => 'videos'])['items'];
        $cardCovers      = Gallery::preloadCards(array_merge($latestGalleries, $latestVideos));

        $user = Auth::user();
        $allIds = array_map('intval', array_column(array_merge($latestGalleries, $latestVideos), 'id'));

        $this->view('creator/profile', [
            'profile'            => $profile,
            'latestGalleries'    => $latestGalleries,
            'latestVideos'       => $latestVideos,
            'cardCovers'         => $cardCovers,
            'galleryCount'       => Gallery::publicCount(),
            'mediaCounts'        => Photo::siteCounts(),
            'currentUser'        => $user,
            'hasActive'          => $user !== null ? Auth::hasActiveSubscription() : false,
            'viewedIds'          => $user !== null ? Gallery::viewedByIds((int) $user['id'], $allIds) : [],
            'favoriteGalleryIds' => ($user !== null && Auth::hasActiveSubscription())
                ? Gallery::favoriteIds((int) $user['id'], $allIds) : [],
            'listingReturnTo'    => url('/creator'),
        ]);
    }

    public function edit(): void
    {
        // The creator profile is public site content (a name, a bio, an
        // avatar and links on a page every visitor sees). It used to need
        // 'dashboard', which every admin role holds - a viewer could
        // rewrite the page.
        Auth::requirePermission('site_editor');

        $this->viewAdmin('creator_profile', [
            'profile' => SiteProfile::all(),
        ]);
    }

    public function save(): void
    {
        Auth::requirePermission('site_editor');
        $user = Auth::user();

        $labelUrls = $this->request->post('link_label', []);
        $labelUrls = is_array($labelUrls) ? $labelUrls : [];

        $linkUrls = $this->request->post('link_url', []);
        $linkUrls = is_array($linkUrls) ? $linkUrls : [];

        $links = [];
        foreach ($labelUrls as $i => $label) {
            $label = trim((string) $label);
            $url   = trim((string) ($linkUrls[$i] ?? ''));
            if ($label !== '' && $url !== '') {
                $links[] = ['label' => $label, 'url' => $url];
            }
        }

        // The avatar has three inputs: an uploaded file (preferred), an
        // existing avatar kept as-is, or a pasted URL / media filename / link
        // to one of the site's image pages (copied into a public avatar file).
        $current = SiteProfile::all();
        $avatar  = trim((string) $this->request->input('avatar'));

        $upload    = $_FILES['avatar_file'] ?? null;
        $hasUpload = is_array($upload)
            && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        if ($hasUpload) {
            $result = SiteProfile::storeAvatarUpload($upload);
        } elseif ((string) $this->request->post('remove_avatar', '') === '1') {
            $result = ['value' => '', 'error' => null];
        } else {
            $result = SiteProfile::resolveAvatarInput($avatar);
        }

        if ($result['error'] !== null) {
            $this->flash('error', $result['error']);
            $this->redirect('/admin/profile');
        }

        $avatar = $result['value'];

        SiteProfile::update(
            $this->request->input('display_name', 'Amethyst'),
            $this->request->input('tagline'),
            $this->request->input('bio'),
            $avatar,
            $links
        );

        $previousAvatar = (string) ($current['avatar'] ?? '');
        if ($previousAvatar !== $avatar) {
            SiteProfile::deleteStoredAvatar($previousAvatar);
        }

        AuditLog::record(
            (int) $user['id'],
            'update',
            'site_profile',
            0,
            'Updated public creator profile'
        );

        $this->flash('success', 'Creator profile saved.');
        $this->redirect('/admin/profile');
    }
}