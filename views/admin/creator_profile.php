<?php $title = 'Creator profile'; ?>
<?php $sectionHub = 'design'; require __DIR__ . '/partials/section_tabs.php'; ?>
<?php $avatarUrl = \App\Models\SiteProfile::avatarUrl(is_array($profile ?? null) ? $profile : []); ?>

<p class="muted">This is the public creator profile shown at <a href="<?= url('/creator') ?>" target="_blank" rel="noopener">/creator</a>.</p>

<div>
<form class="cp-form" method="post" action="<?= url('/admin/profile') ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <p class="cp-field">
        <label for="profile-name">Display name</label>
        <input class="cp-input" type="text" id="profile-name" name="display_name" value="<?= e((string) $profile['display_name']) ?>" maxlength="120">
    </p>

    <p class="cp-field">
        <label for="profile-tagline">Tagline</label>
        <input class="cp-input" type="text" id="profile-tagline" name="tagline" value="<?= e((string) $profile['tagline']) ?>" maxlength="200" placeholder="A short line under your name">
    </p>

    <p class="cp-field">
        <label for="profile-bio">Bio</label>
        <textarea class="cp-input" id="profile-bio" name="bio" rows="8" placeholder="Tell members about yourself and your work…"><?= e((string) $profile['bio']) ?></textarea>
    </p>

    <div class="cp-field">
        <label for="profile-avatar-file">Avatar image</label>
        <div class="cp-avatar-row">
            <?php if ($avatarUrl !== ''): ?>
                <img class="cp-avatar-preview" src="<?= e($avatarUrl) ?>" alt="Current avatar" width="120" height="120">
            <?php else: ?>
                <span class="cp-avatar-empty">No avatar yet</span>
            <?php endif; ?>
            <div class="cp-avatar-fields">
                <input type="file" id="profile-avatar-file" name="avatar_file" accept="image/png,image/jpeg,image/gif,image/webp">
                <p class="cp-hint muted">Upload a JPG, PNG, GIF or WebP image (max 8 MB). It is resized to 512 pixels and stored with your profile.</p>
                <label class="cp-check" for="profile-remove-avatar">
                    <input type="checkbox" id="profile-remove-avatar" name="remove_avatar" value="1"> Remove current avatar
                </label>
            </div>
        </div>
    </div>

    <p class="cp-field">
        <label for="profile-avatar">Or use an image link / media filename</label>
        <input class="cp-input" type="text" id="profile-avatar" name="avatar" value="<?= e((string) $profile['avatar']) ?>" placeholder="https://…, /images/123, or a media filename">
        <span class="cp-hint muted">Paste a link to one of your site image pages (for example /images/123), a filename from your media library, or a full https:// image URL. A site image is copied to your profile avatar so it loads for everyone.</span>
    </p>

    <h2>Links</h2>
    <p class="muted">Social/profile links shown as chips on your profile.</p>
    <div class="cp-links" id="link-rows">
        <?php $links = !empty($profile['links']) ? $profile['links'] : [['label' => '', 'url' => '']]; ?>
        <?php foreach ($links as $link): ?>
            <div class="cp-link-row">
                <input class="cp-link-label" type="text" name="link_label[]" value="<?= e((string) ($link['label'] ?? '')) ?>" placeholder="Label (e.g. Twitter)">
                <input class="cp-link-url" type="url" name="link_url[]" value="<?= e((string) ($link['url'] ?? '')) ?>" placeholder="https://…">
            </div>
        <?php endforeach; ?>
    </div>
    <button type="button" class="btn btn-sm btn-outline" data-action="addLinkRow">Add another link</button>

    <p class="cp-actions">
        <button type="submit" class="btn">Save profile</button>
    </p>
</form>
</div>
