<?php $title = 'Manage Galleries'; ?>

<?php
// Aggregate totals for the summary cards.
$totalImages = 0;
$totalVideos = 0;
$totalViews  = 0;
foreach ($galleries as $gallery) {
    $totalImages += (int) ($gallery['photo_count'] ?? 0);
    $totalVideos += (int) ($gallery['video_count'] ?? 0);
    $totalViews  += (int) ($gallery['views'] ?? 0);
}
$levelNames = [0 => 'Free', 1 => 'Silver', 2 => 'Gold', 3 => 'Platinum'];
$levelPill  = [1 => 'pill-info', 2 => 'pill-warn', 3 => 'pill'];

$filterType       = $filterType ?? 'all';
$filterLevel      = $filterLevel ?? null;
$filterCategories = $filterCategories ?? 'all';
$filterContent    = $filterContent ?? 'all';
$hasFilter        = $filterType !== 'all' || $filterLevel !== null || $filterCategories !== 'all' || $filterContent !== 'all';

// Every chip carries the other filters, so narrowing by one does not silently
// drop the rest.
$filterUrl = static function (string $type, string $level, string $categories = 'all', string $content = 'all'): string {
    $q = [];
    if ($type !== 'all') {
        $q[] = 'type=' . rawurlencode($type);
    }
    if ($level !== 'all') {
        $q[] = 'level=' . rawurlencode($level);
    }
    if ($categories !== 'all') {
        $q[] = 'categories=' . rawurlencode($categories);
    }
    if ($content !== 'all') {
        $q[] = 'content=' . rawurlencode($content);
    }

    return url('/admin/galleries' . ($q ? '?' . implode('&', $q) : ''));
};

$filterLevelKey = $filterLevel === null ? 'all' : (string) $filterLevel;
?>

<?php if (empty($galleries) && !$hasFilter): ?>
    <div class="mg-empty">
        <p>No galleries yet.</p>
        <a class="btn btn-sm" href="<?= url('/admin/galleries/create') ?>">Create your first gallery</a>
    </div>
<?php else: ?>

    <?php // Summary cards. ?>
    <div class="stat-cards">
        <div class="stat-card">
            <b><?= number_format(count($galleries)) ?></b>
            <small>Galleries</small>
        </div>
        <div class="stat-card">
            <b><?= number_format($totalImages) ?></b>
            <small>Images</small>
        </div>
        <div class="stat-card">
            <b><?= number_format($totalVideos) ?></b>
            <small>Videos</small>
        </div>
        <div class="stat-card">
            <b><?= number_format($totalViews) ?></b>
            <small>Total views</small>
        </div>
    </div>

    <div class="mg-toolbar">
        <div class="mg-filters">
            <div class="mg-filter-group">
                <span class="mg-filter-label">Type</span>
                <?php foreach (['all' => 'All', 'images' => 'Images', 'videos' => 'Videos'] as $t => $tLabel): ?>
                    <a class="btn btn-sm mg-filter-btn<?= $filterType === $t ? ' mg-filter-active' : '' ?>"
                       href="<?= e($filterUrl($t, $filterLevelKey, $filterCategories, $filterContent)) ?>"><?= e($tLabel) ?></a>
                <?php endforeach; ?>
            </div>
            <div class="mg-filter-group">
                <span class="mg-filter-label">Level</span>
                <?php foreach (['all' => 'All', '0' => 'Free', '1' => 'Silver', '2' => 'Gold', '3' => 'Platinum'] as $l => $lLabel): ?>
                    <a class="btn btn-sm mg-filter-btn<?= $filterLevelKey === (string) $l ? ' mg-filter-active' : '' ?>"
                       href="<?= e($filterUrl($filterType, $l, $filterCategories, $filterContent)) ?>"><?= e($lLabel) ?></a>
                <?php endforeach; ?>
            </div>
            <div class="mg-filter-group">
                <span class="mg-filter-label">Content</span>
                <?php foreach (['all' => 'All', 'sfw' => 'SFW', 'nsfw' => 'NSFW'] as $cn => $cnLabel): ?>
                    <a class="btn btn-sm mg-filter-btn<?= $filterContent === $cn ? ' mg-filter-active' : '' ?>"
                       href="<?= e($filterUrl($filterType, $filterLevelKey, $filterCategories, $cn)) ?>"><?= e($cnLabel) ?></a>
                <?php endforeach; ?>
            </div>
            <div class="mg-filter-group">
                <span class="mg-filter-label">Categories</span>
                <?php foreach (['all' => 'All', 'uncategorized' => 'Uncategorized'] as $c => $cLabel): ?>
                    <a class="btn btn-sm mg-filter-btn<?= $filterCategories === $c ? ' mg-filter-active' : '' ?>"
                       href="<?= e($filterUrl($filterType, $filterLevelKey, $c, $filterContent)) ?>"><?= e($cLabel) ?></a>
                <?php endforeach; ?>
            </div>
            <?php if ($hasFilter): ?>
                <a class="mg-filter-clear" href="<?= url('/admin/galleries') ?>">Clear filters</a>
            <?php endif; ?>
        </div>
        <a class="btn btn-sm" href="<?= url('/admin/galleries/create') ?>">New Gallery</a>
        <a class="btn btn-sm btn-outline" href="<?= url('/admin/galleries/import') ?>">Import CSV</a>
        <a class="btn btn-sm btn-outline" href="<?= url('/admin/galleries/export') ?>">Export CSV</a>
    </div>

    <?php // Folder-import app settings (pulled by the Windows app / Ubuntu importer). ?>
    <?php $importS = is_array($importSettings ?? null) ? $importSettings : []; ?>
    <details class="mg-import-settings" style="border:1px solid var(--pink-300);border-radius:var(--card-radius,8px);padding:1rem 1.25rem;background:var(--pink-100);margin-bottom:1rem;">
        <summary style="cursor:pointer;font-weight:600;">
            Folder import app settings
            <span class="muted" style="font-weight:400;font-size:.82rem;">— the Windows app / Ubuntu importer pulls these on each run</span>
        </summary>
        <form method="post" action="<?= url('/admin/galleries/import-settings') ?>" style="margin-top:.75rem;">
            <?= csrf_field() ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:.75rem 1rem;">
                <div>
                    <label class="muted u-label">Machine name (host/posted below apply to this machine)</label>
                    <input type="text" name="import_machine" value="<?= e((string) ($importS['machine_name'] ?? '')) ?>" placeholder="win-box / linux" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                    <span class="muted" style="font-size:.72rem;">Each machine keeps its own host/posted folders; blank = shared default.</span>
                </div>
                <div>
                    <label class="muted u-label">Enabled</label>
                    <label class="chip"><input type="checkbox" name="import_enabled" value="1" <?= !empty($importS['enabled']) ? 'checked' : '' ?>> Run the importer on schedule</label>
                </div>
                <div>
                    <label class="muted u-label">Daily schedule (HH:MM, blank = interval only)</label>
                    <input type="text" name="import_schedule" value="<?= e((string) ($importS['schedule'] ?? '')) ?>" placeholder="06:00" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Interval (minutes, 0 = off)</label>
                    <input type="number" name="import_interval_minutes" min="0" value="<?= (int) ($importS['interval_minutes'] ?? 0) ?>" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Host folder (on the Windows box / Ubuntu)</label>
                    <input type="text" name="import_host_folder" value="<?= e((string) ($importS['host_folder'] ?? '')) ?>" placeholder="C:\work\incoming" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Posted folder (defaults to &lt;host&gt;/posted)</label>
                    <input type="text" name="import_posted_folder" value="<?= e((string) ($importS['posted_folder'] ?? '')) ?>" placeholder="C:\work\incoming\posted" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Import token (GALLERY_IMPORT_KEY)</label>
                    <input type="password" name="import_token" value="" placeholder="<?= empty($importS['import_token']) ? 'set the key' : 'Leave blank to keep the saved key' ?>" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Spacing (hours between galleries)</label>
                    <input type="number" name="import_spacing_hours" min="1" max="168" value="<?= (int) ($importS['spacing_hours'] ?? 24) ?>" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Min membership level</label>
                    <input type="number" name="import_min_level" min="0" max="3" value="<?= (int) ($importS['min_level'] ?? 0) ?>" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Gallery description</label>
                    <input type="text" name="import_description" value="<?= e((string) ($importS['description'] ?? '')) ?>" style="width:100%;box-sizing:border-box;font-size:.85rem;padding:.3rem .4rem;border:1px solid var(--adm-border-strong);border-radius:4px;">
                </div>
                <div>
                    <label class="muted u-label">Secret gallery</label>
                    <label class="chip"><input type="checkbox" name="import_is_secret" value="1" <?= !empty($importS['is_secret']) ? 'checked' : '' ?>> Imported galleries are secret</label>
                </div>
            </div>
            <div style="margin-top:.75rem;">
                <button type="submit" class="btn btn-sm">Save import settings</button>
                <span class="muted" style="font-size:.78rem;margin-left:.5rem;">
                    Used by <code>gallery_import.py</code> on the training PC (192.168.1.250) and the Ubuntu cron.
                </span>
            </div>
        </form>
    </details>

    <?php // Collapsible duplicate-gallery scan: identical media in multiple
        // galleries. The admin picks which gallery to remove (soft-delete —
        // photos are shared, so removing a copy never touches the media). ?>
    <details style="border:1px solid var(--pink-300);border-radius:var(--card-radius,8px);padding:1rem 1.25rem;background:var(--pink-100);margin-bottom:1rem;">
        <summary style="cursor:pointer;font-weight:600;" id="dup-galleries-summary">Duplicate galleries (<?= count($duplicateReport['exact'] ?? []) ?> group<?= count($duplicateReport['exact'] ?? []) === 1 ? '' : 's' ?>)</summary>
        <div style="margin-top:.75rem;">
            <p class="muted u-fs-085">
                Galleries that reference the same media, sometimes under different names (re-imports).
                Scanned <?= e((string) ($duplicateReport['scanned_at'] ?? 'never')) ?> —
                <?= (int) ($duplicateReport['total_galleries'] ?? 0) ?> galleries. Removing a copy soft-deletes
                the gallery only; the media stays in the kept gallery.
            </p>
            <form class="inline" method="post" action="<?= url('/admin/galleries/duplicates/scan') ?>" style="margin-bottom:.75rem;">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm">Scan now</button>
            </form>

            <?php $exact = $duplicateReport['exact'] ?? []; ?>
            <?php $near  = $duplicateReport['near'] ?? []; ?>
            <?php $contained = $duplicateReport['contained'] ?? []; ?>
            <?php if ($exact === [] && $near === [] && $contained === []): ?>
                <p class="muted" style="margin:.5rem 0 0;">No duplicate galleries found.</p>
            <?php else: ?>
                <?php foreach ($exact as $group): ?>
                    <div class="dup-group" style="border:1px solid var(--pink-300);border-radius:6px;padding:.75rem 1rem;margin-bottom:.75rem;background:var(--adm-surface);">
                        <h4 style="margin:0 0 .4rem;font-size:.95rem;">
                            <?= count($group['galleries']) ?> galleries share the same <?= (int) $group['photos'] ?> photos
                        </h4>
                        <table style="width:100%;border-collapse:collapse;">
                            <tbody>
                                <?php foreach ($group['galleries'] as $dup): ?>
                                    <?php $dupId = (int) $dup['id']; ?>
                                    <tr data-gallery-id="<?= $dupId ?>">
                                        <td style="padding:.3rem .5rem;">
                                            <a href="<?= url('/admin/galleries/' . $dupId) ?>"><?= e((string) $dup['title']) ?></a>
                                            <?php if (!empty($dup['is_secret'])): ?><span class="pill pill-warn">Secret</span><?php endif; ?>
                                            <?php if (!empty($dup['published_at']) && $dup['published_at'] > gmdate('Y-m-d H:i:s')): ?><span class="pill pill-warn">Scheduled</span><?php endif; ?>
                                        </td>
                                        <td style="padding:.3rem .5rem;" class="muted"><?= (int) $dup['photo_count'] ?> photos</td>
                                        <td style="padding:.3rem .5rem;" class="muted">#<?= $dupId ?></td>
                                        <td style="padding:.3rem .5rem;text-align:right;">
                                            <form class="inline dup-remove-form" method="post" data-no-progress
                                                  action="<?= url('/admin/galleries/' . $dupId . '/delete') ?>"
                                                  data-title="<?= e((string) $dup['title']) ?>" data-id="<?= $dupId ?>">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-sm btn-danger">Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>

                <?php if ($near !== []): ?>
                    <h4 style="margin:.9rem 0 .4rem;font-size:.9rem;">Near-duplicates (share most photos)</h4>
                    <table style="width:100%;border-collapse:collapse;">
                        <tbody>
                            <?php foreach (array_slice($near, 0, 8) as $pair): ?>
                                <tr>
                                    <td style="padding:.3rem .5rem;">
                                        <a href="<?= url('/admin/galleries/' . (int) $pair['a']['id']) ?>"><?= e((string) $pair['a']['title']) ?></a>
                                        <span class="muted">vs</span>
                                        <a href="<?= url('/admin/galleries/' . (int) $pair['b']['id']) ?>"><?= e((string) $pair['b']['title']) ?></a>
                                    </td>
                                    <td style="padding:.3rem .5rem;text-align:right;" class="muted"><?= (int) round($pair['similarity'] * 100) ?>% shared</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <?php if ($contained !== []): ?>
                    <h4 style="margin:.9rem 0 .4rem;font-size:.9rem;">Contained (one gallery inside another)</h4>
                    <ul style="margin:0;padding-left:1.2rem;">
                        <?php foreach (array_slice($contained, 0, 8) as $pair): ?>
                            <li class="muted u-fs-085">
                                <a href="<?= url('/admin/galleries/' . (int) $pair['a']['id']) ?>"><?= e((string) $pair['a']['title']) ?></a>
                                fully inside
                                <a href="<?= url('/admin/galleries/' . (int) $pair['b']['id']) ?>"><?= e((string) $pair['b']['title']) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </details>

    <?php if (empty($galleries)): ?>
        <div class="mg-empty">
            <?php if ($filterCategories === 'uncategorized' && $filterType === 'all' && $filterLevel === null && $filterContent === 'all'): ?>
                <p>Every gallery has at least one category.</p>
            <?php else: ?>
                <p>No galleries match the selected filters.</p>
            <?php endif; ?>
            <a class="btn btn-sm" href="<?= url('/admin/galleries') ?>">Clear filters</a>
        </div>
    <?php else: ?>
    <?php // The bulk bar: delete the selected galleries or assign them a
          // category. The backend (POST /admin/galleries/bulk) existed with
          // no way to reach it, so this is that UI. ?>
    <form class="adm-bulk-form" id="mg-bulk-form" method="post" action="<?= url('/admin/galleries/bulk') ?>"
          data-confirm="Apply this action to the selected galleries?">
        <?= csrf_field() ?>
        <div class="adm-bulk">
            <strong>With selected:</strong>
            <div class="adm-bulk-controls">
                <label for="mg-bulk-action" class="adm-sr-only">Bulk action</label>
                <select name="action" id="mg-bulk-action">
                    <option value="category">Set category</option>
                    <option value="mark_sfw">Mark SFW (safe for work)</option>
                    <option value="mark_nsfw">Mark NSFW (adult)</option>
                    <option value="set_ppv">Set pay-per-view price</option>
                    <option value="clear_ppv">Clear pay-per-view price</option>
                    <option value="delete">Delete</option>
                </select>
                <label for="mg-bulk-category" class="adm-sr-only">Category to assign</label>
                <select name="category_id" id="mg-bulk-category">
                    <option value="">Choose a category…</option>
                    <?php // A category with nothing filed under it is red, so the bulk
                          // action does not keep assigning a dead one. The "(N)" is
                          // spelled out because an <option> cannot be styled
                          // everywhere (Safari ignores its colour entirely). ?>
                    <?php foreach (($categories ?? []) as $cat):
                        $catCount = (int) ($cat['gallery_count'] ?? 0);
                        $catEmpty = $catCount === 0; ?>
                        <option value="<?= (int) $cat['id'] ?>"<?= $catEmpty ? ' class="cat-empty" style="color:var(--adm-err)"' : '' ?>><?= e((string) $cat['name']) ?> (<?= number_format($catCount) ?>)</option>
                    <?php endforeach; ?>
                </select>
                <?php // Only used by "Set pay-per-view price": a one-off unlock
                      // sits between the free tier and a subscription. ?>
                <label for="mg-bulk-ppv" class="muted" style="font-size:var(--font-size-sm);">PPV price ($)</label>
                <input type="number" step="0.01" min="0.01" max="500" name="ppv_price" id="mg-bulk-ppv"
                       placeholder="4.99" style="width:6.5rem;">
                <button type="submit" class="btn btn-sm">Apply</button>
            </div>
        </div>
    <div class="mg-table-wrap">
        <table id="mg-table">
            <thead>
                <tr>
                    <th><input type="checkbox" id="mg-check-all" title="Select all" aria-label="Select all galleries"></th>
                    <th>Cover</th>
                    <th>Gallery</th>
                    <th>Type</th>
                    <th>Categories</th>
                    <th>Media</th>
                    <th>Level</th>
                    <th>Scheduled</th>
                    <th>Created</th>
                    <th class="act">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($galleries as $gallery): ?>
                    <?php $gid   = (int) $gallery['id']; ?>
                    <?php $cover = $covers[$gid] ?? null; ?>
                    <?php $level = (int) ($gallery['min_level'] ?? 0); ?>
                    <tr data-gallery-id="<?= $gid ?>">
                        <td><input type="checkbox" name="ids[]" value="<?= $gid ?>" class="mg-check" aria-label="Select gallery <?= e((string) ($gallery['title'] ?? $gid)) ?>"></td>
                        <td>
                            <?php if ($cover !== null): ?>
                                <img class="mg-cover" src="<?= e(file_url((string) $cover['filename'], 'thumb')) ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <div class="mg-cover-empty">No&nbsp;media</div>
                            <?php endif; ?>
                        </td>
                        <td class="mg-title-cell">
                            <?php /* One row per gallery: the title is truncated
                                and the description rides along in the tooltip
                                instead of a second line. */ ?>
                            <a class="mg-title" href="<?= url('/admin/galleries/' . $gid) ?>"
                               title="<?= e(trim((string) $gallery['title'] . (trim((string) ($gallery['description'] ?? '')) !== '' ? "
" . (string) $gallery['description'] : ''))) ?>"><?= e((string) $gallery['title']) ?></a>
                            <?php if ((int) ($gallery['is_nsfw'] ?? 1) === 1): ?>
                                <span class="pill pill-err" title="Adult content">18+</span>
                            <?php else: ?>
                                <span class="pill pill-ok" title="Safe for work — visible to everyone">SFW</span>
                            <?php endif; ?>
                            <?php if ((int) ($gallery['is_fanart'] ?? 0) === 1): ?>
                                <span class="pill pill-info" title="Fan-art set">Fan art</span>
                            <?php endif; ?>
                            <?php if ((int) ($gallery['is_xxx'] ?? 0) === 1): ?>
                                <span class="pill pill-err" title="Explicit set (always adult)">XXX</span>
                            <?php endif; ?>
                            <?php if (!empty($gallery['is_secret'])): ?>
                                <span class="pill pill-warn">Secret</span>
                            <?php endif; ?>
                            <?php if (!empty($gallery['published_at']) && $gallery['published_at'] > gmdate('Y-m-d H:i:s')): ?>
                                <span class="pill pill-warn" title="Hidden from the public site until the scheduled time">Scheduled</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (($gallery['type'] ?? 'images') === 'videos'): ?>
                                <span class="pill pill-info">Videos</span>
                            <?php else: ?>
                                <span class="pill pill-muted">Images</span>
                            <?php endif; ?>
                        </td>
                        <td class="mg-categories">
                            <?php $cats = $galleryCategories[$gid] ?? []; ?>
                            <?php if ($cats === []): ?>
                                <span class="pill pill-err" title="This gallery has no categories">Uncategorized</span>
                            <?php else: ?>
                                <?php foreach (array_slice($cats, 0, 2) as $cat): ?>
                                    <span class="pill pill-muted"><?= e((string) $cat['name']) ?></span>
                                <?php endforeach; ?>
                                <?php if (count($cats) > 2): ?>
                                    <span class="pill pill-muted">+<?= count($cats) - 2 ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td class="mg-media">
                            <b><?= number_format((int) ($gallery['photo_count'] ?? 0)) ?></b> image<?= (int) ($gallery['photo_count'] ?? 0) === 1 ? '' : 's' ?>
                            &middot;
                            <b><?= number_format((int) ($gallery['video_count'] ?? 0)) ?></b> video<?= (int) ($gallery['video_count'] ?? 0) === 1 ? '' : 's' ?>
                        </td>
                        <td>
                            <?php if ((int) ($gallery['is_nsfw'] ?? 1) === 0): ?>
                                <span class="pill pill-ok" title="Safe for work: open to everyone, whatever the stored level (<?= e($levelNames[$level] ?? 'Level ' . $level) ?>)">Everyone</span>
                            <?php elseif ($level === 0): ?>
                                <span class="pill pill-muted" title="Adult, free tier: guests see it after the age gate">Free</span>
                            <?php else: ?>
                                <span class="pill <?= $levelPill[$level] ?? 'pill' ?>"><?= $levelNames[$level] ?? 'Level ' . $level ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="mg-date mg-scheduled">
                            <?php if (!empty($gallery['published_at']) && $gallery['published_at'] > gmdate('Y-m-d H:i:s')): ?>
                                <span style="color:var(--adm-err);" title="<?= e(tzdate('Y-m-d H:i', $gallery['published_at'])) ?>"><?= e(tzdate('M j, H:i', $gallery['published_at'])) ?></span>
                            <?php else: ?>
                                <span style="color:var(--adm-ok);" title="<?= e(tzdate('Y-m-d H:i', !empty($gallery['published_at']) ? $gallery['published_at'] : $gallery['created_at'])) ?>"><?= e(tzdate('M j, H:i', !empty($gallery['published_at']) ? $gallery['published_at'] : $gallery['created_at'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="mg-date" title="<?= !empty($gallery['created_at']) ? e(tzdate('Y-m-d H:i', $gallery['created_at'])) : '' ?>"><?= !empty($gallery['created_at']) ? e(tzdate('M j, H:i', $gallery['created_at'])) : '' ?></td>
                        <td class="act">
                            <div class="mg-actions">
                                <a class="btn btn-sm" href="<?= url('/admin/galleries/' . $gid) ?>">Manage</a>
                                <a class="btn btn-sm btn-outline" href="<?= url('/admin/galleries/' . $gid . '/edit') ?>">Edit</a>
                                <form class="inline" method="post" action="<?= url('/admin/galleries/' . $gid . '/recommend') ?>"
                                      title="Queue this gallery for a recommended auto-post on X and Reddit">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-sm">Recommend</button>
                                </form>
                                <form class="inline" method="post" action="<?= url('/admin/galleries/' . $gid . '/delete') ?>"
                                      data-confirm="Delete gallery &quot;<?= e((string) $gallery['title']) ?>&quot;?"
                                      data-undo-url="<?= url('/admin/galleries/' . $gid . '/restore') ?>"
                                      data-undo-label="&quot;<?= e((string) $gallery['title']) ?>&quot;"
                                      data-confirm-detail="Delete gallery &quot;<?= e((string) $gallery['title']) ?>&quot;? It can be undone straight afterwards.">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    </form>
    <?php endif; ?>
<?php endif; ?>
<script nonce="<?= csp_nonce() ?>">
// The bulk bar: select-all, and the category select only matters for the
// "set category" action.
(function () {
    var all = document.getElementById('mg-check-all');
    if (all) {
        all.addEventListener('change', function () {
            document.querySelectorAll('.mg-check').forEach(function (c) { c.checked = all.checked; });
        });
    }
    var action = document.getElementById('mg-bulk-action');
    var category = document.getElementById('mg-bulk-category');
    if (action && category) {
        var sync = function () {
            var isCategory = action.value === 'category';
            category.disabled = !isCategory;
            category.style.opacity = isCategory ? '' : '.5';
        };
        action.addEventListener('change', sync);
        sync();
    }
})();
</script>
<script nonce="<?= csp_nonce() ?>">
// Remove a duplicate gallery without reloading the page: the collapsible
// section stays open and the scroll position is preserved. On success the
// gallery row disappears from the duplicate list (and the main table) and,
// when a pair is broken, the whole group block + the summary count update.
(function () {
    document.addEventListener('submit', async function (e) {
        var form = e.target;
        if (!form.classList || !form.classList.contains('dup-remove-form')) { return; }
        e.preventDefault();

        var group = form.closest('.dup-group');
        var row   = form.closest('tr[data-gallery-id]');
        var gid   = row ? row.getAttribute('data-gallery-id') : null;
        var title = form.getAttribute('data-title') || 'this gallery';
        var btn   = form.querySelector('button[type=submit]');

        var confirmed = await window.adminAsk(
            'Soft-delete "' + title + '" (#' + (form.getAttribute('data-id') || '') + ')? Its photos are shared with the other copies and will not be deleted.',
            { danger: true, confirmLabel: 'Soft-delete' }
        );
        if (!confirmed) {
            return;
        }

        btn.disabled = true;
        fetch(form.action, { method: 'POST', body: new FormData(form) })
            .then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                if (row && row.parentNode) { row.parentNode.removeChild(row); }
                var mainRow = gid && document.querySelector('#mg-table tbody tr[data-gallery-id="' + gid + '"]');
                if (mainRow && mainRow.parentNode) { mainRow.parentNode.removeChild(mainRow); }
                if (group) {
                    var remaining = group.querySelectorAll('tr[data-gallery-id]');
                    if (remaining.length <= 1) {
                        if (group.parentNode) { group.parentNode.removeChild(group); }
                        updateCount();
                    }
                }
            })
            .catch(function () {
                alert('Could not delete the gallery. Please try again.');
            })
            .finally(function () {
                btn.disabled = false;
            });
    });

    function updateCount() {
        var summary = document.getElementById('dup-galleries-summary');
        if (!summary) { return; }
        var n = document.querySelectorAll('.dup-group').length;
        summary.textContent = 'Duplicate galleries (' + n + ' group' + (n === 1 ? '' : 's') + ')';
    }
})();
</script>
