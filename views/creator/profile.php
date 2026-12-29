<?php
// The title must NOT carry the site name: the layout appends it.
$title = ($profile['display_name'] ?: 'About the creator');
$canonicalUrl = absolute_url('/creator');
$metaDescription = trim((string) ($profile['tagline'] ?? '')) !== ''
    ? (string) $profile['tagline'] . ' — ' . config('app.site_name')
    : (string) config('app.site_name') . ' — curated galleries of original photos and videos.';
$ogType = 'profile';

$displayName   = trim((string) ($profile['display_name'] ?? '')) ?: 'Amethyst';
$tagline       = trim((string) ($profile['tagline'] ?? ''));
$bio           = trim((string) ($profile['bio'] ?? ''));
$profileLinks  = is_array($profile['links'] ?? null) ? $profile['links'] : [];
$avatarUrl     = \App\Models\SiteProfile::avatarUrl($profile);
$ogImage       = $avatarUrl !== ''
    ? (preg_match('#^https://#i', $avatarUrl) === 1 ? $avatarUrl : absolute_url($avatarUrl))
    : ($ogImage ?? '');

$latestGalleries = is_array($latestGalleries ?? null) ? $latestGalleries : [];
$latestVideos    = is_array($latestVideos ?? null) ? $latestVideos : [];
$cardCovers      = is_array($cardCovers ?? null) ? $cardCovers : ['covers' => [], 'categories' => []];
$galleryCount    = (int) ($galleryCount ?? 0);
$mediaCounts     = is_array($mediaCounts ?? null) ? $mediaCounts : ['images' => 0, 'videos' => 0];

$viewedIds          = $viewedIds ?? [];
$favoriteGalleryIds = $favoriteGalleryIds ?? [];
$currentUser        = $currentUser ?? null;
$hasActive          = $hasActive ?? false;
$listingReturnTo    = $listingReturnTo ?? url('/creator');

$heroCovers = [];
foreach (array_merge($latestGalleries, $latestVideos) as $heroGallery) {
    $heroCover = $cardCovers['covers'][(int) ($heroGallery['id'] ?? 0)] ?? null;
    if (is_array($heroCover) && !empty($heroCover['filename'])) {
        $heroCovers[] = $heroCover;
    }
    if (count($heroCovers) >= 3) {
        break;
    }
}

$initial = mb_strtoupper(mb_substr($displayName, 0, 1));
$stats = [
    ['label' => 'Galleries', 'value' => number_format($galleryCount)],
    ['label' => 'Photos', 'value' => number_format((int) ($mediaCounts['images'] ?? 0))],
    ['label' => 'Videos', 'value' => number_format((int) ($mediaCounts['videos'] ?? 0))],
];
?>

<div class="creator-page">
    <div class="page-shell">

        <section class="creator-hero" aria-labelledby="creator-name">
            <?php if ($heroCovers !== []): ?>
                <div class="creator-hero-art" aria-hidden="true">
                    <?php foreach ($heroCovers as $i => $heroCover): ?>
                        <img class="creator-hero-tile" src="<?= e(public_file_url((string) $heroCover['filename'], 'blur')) ?>" alt="" width="400" height="300" loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" decoding="async" draggable="false">
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="creator-hero-inner">
                <div class="creator-portrait">
                    <div class="creator-portrait-frame">
                        <?php if ($avatarUrl !== ''): ?>
                            <img class="creator-avatar" src="<?= e($avatarUrl) ?>" alt="<?= e($displayName . ' avatar') ?>" width="300" height="300" loading="eager" fetchpriority="high">
                        <?php else: ?>
                            <span class="creator-avatar creator-avatar-monogram" aria-hidden="true"><?= e($initial) ?></span>
                        <?php endif; ?>
                    </div>
                    <span class="creator-portrait-glow" aria-hidden="true"></span>
                </div>

                <div class="creator-intro">
                    <p class="creator-kicker">Meet the creator</p>
                    <h1 class="creator-name" id="creator-name"><?= e($displayName) ?></h1>
                    <?php if ($tagline !== ''): ?>
                        <p class="creator-tagline"><?= e($tagline) ?></p>
                    <?php endif; ?>
                    <?php if ($bio !== ''): ?>
                        <p class="creator-bio"><?= e($bio) ?></p>
                    <?php endif; ?>

                    <?php if ($profileLinks !== []): ?>
                        <div class="creator-links">
                            <?php foreach ($profileLinks as $link): ?>
                                <?php $linkUrl = \App\Models\SiteProfile::safeUrl((string) ($link['url'] ?? '')); ?>
                                <?php if ($linkUrl === '') { continue; } ?>
                                <a class="creator-link" href="<?= e($linkUrl) ?>" rel="noopener nofollow" target="_blank">
                                    <span><?= e((string) ($link['label'] ?? '')) ?></span>
                                    <?= \App\Core\Icon::svg('external', 'creator-link-ico') ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="creator-actions">
                        <a class="btn btn-grad btn-lg creator-btn" href="<?= e(url('/galleries')) ?>">
                            <?= \App\Core\Icon::svg('image', 'creator-btn-ico') ?>
                            Browse galleries
                        </a>
                        <a class="btn btn-lg creator-btn creator-btn-secondary" href="<?= e(url('/membership')) ?>">
                            <?= \App\Core\Icon::svg('card', 'creator-btn-ico') ?>
                            Explore membership
                        </a>
                    </div>
                </div>
            </div>

            <dl class="creator-stats" aria-label="Creator stats">
                <?php foreach ($stats as $stat): ?>
                    <div class="creator-stat">
                        <dt><?= e($stat['label']) ?></dt>
                        <dd><?= e($stat['value']) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>

        <?php if ($latestGalleries !== []): ?>
            <section class="creator-shelf" aria-labelledby="creator-galleries-title">
                <div class="section-head creator-shelf-head">
                    <div class="creator-shelf-title">
                        <h2 id="creator-galleries-title">Latest galleries</h2>
                        <p class="creator-shelf-note">Fresh sets from <?= e($displayName) ?>, newest first.</p>
                    </div>
                    <a class="section-link" href="<?= e(url('/galleries')) ?>">Browse all galleries</a>
                </div>
                <div class="creator-grid">
                    <?php foreach ($latestGalleries as $gallery): ?>
                        <?php
                        $cover = $cardCovers['covers'][(int) $gallery['id']] ?? null;
                        $galleryCategories = $cardCovers['categories'][(int) $gallery['id']] ?? [];
                        require __DIR__ . '/../partials/gallery_card.php';
                        ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($latestVideos !== []): ?>
            <section class="creator-shelf" aria-labelledby="creator-videos-title">
                <div class="section-head creator-shelf-head">
                    <div class="creator-shelf-title">
                        <h2 id="creator-videos-title">Latest videos</h2>
                        <p class="creator-shelf-note">Full-length videos, newest first.</p>
                    </div>
                    <a class="section-link" href="<?= e(url('/galleries?type=videos')) ?>">Browse all videos</a>
                </div>
                <div class="creator-grid creator-grid-videos">
                    <?php foreach ($latestVideos as $gallery): ?>
                        <?php
                        $cover = $cardCovers['covers'][(int) $gallery['id']] ?? null;
                        $galleryCategories = $cardCovers['categories'][(int) $gallery['id']] ?? [];
                        require __DIR__ . '/../partials/gallery_card.php';
                        ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="creator-cta" aria-labelledby="creator-cta-title">
            <p class="creator-cta-line">Inside the collection</p>
            <h2 id="creator-cta-title">See every side of <?= e($displayName) ?>.</h2>
            <p class="creator-cta-copy">Photo sets, videos and everything new — all in one place. Join the membership to unlock the full collection.</p>
            <div class="creator-cta-actions">
                <a class="btn btn-grad btn-lg creator-btn" href="<?= e(url('/membership')) ?>">
                    <?= \App\Core\Icon::svg('card', 'creator-btn-ico') ?>
                    See membership
                </a>
                <a class="btn btn-lg creator-btn creator-btn-secondary" href="<?= e(url('/galleries')) ?>">
                    <?= \App\Core\Icon::svg('image', 'creator-btn-ico') ?>
                    Explore galleries
                </a>
            </div>
        </section>

    </div>
</div>
