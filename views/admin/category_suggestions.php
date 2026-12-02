<?php $title = 'AI category suggestions'; ?>
<?php $sectionHub = 'ai'; require __DIR__ . '/partials/section_tabs.php'; ?>

<p class="muted">
    The AI reviews a gallery's media and proposes categories here. Nothing is applied automatically —
    accept a proposal to merge it into the gallery's categories, or dismiss it. Driver:
    <strong><?= e($driver) ?></strong><?= $driver === 'off' ? ' (analysis disabled in .env)' : '' ?>.
    <a href="<?= url('/admin/category-suggestions/learned') ?>">What the AI has learned &rarr;</a>
</p>

<section class="cs-toolbar">
    <div class="cs-tile">
        <strong><?= (int) $stats['galleries'] ?></strong> galler<?= (int) $stats['galleries'] === 1 ? 'y' : 'ies' ?> with suggestions
        <span class="muted">(<?= (int) $stats['pending'] ?> proposals)</span>
    </div>
    <div class="cs-tile">
        <strong><?= (int) $stats['queued'] ?></strong> queued / running
    </div>
    <div class="cs-tile<?= $stats['errors'] > 0 ? ' cs-tile-err' : '' ?>">
        <strong><?= (int) $stats['errors'] ?></strong> error<?= $stats['errors'] === 1 ? '' : 's' ?>
    </div>
    <div class="cs-tile">
        <strong><?= (int) $stats['uncategorized'] ?></strong> uncategorized galler<?= (int) $stats['uncategorized'] === 1 ? 'y' : 'ies' ?>
    </div>
</section>

<?php if ($stats['uncategorized'] > 0): ?>
<p class="cs-my">
    <form class="inline" method="post" action="<?= url('/admin/category-suggestions/backfill') ?>">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-sm">Analyze uncategorized galleries (<?= (int) $stats['uncategorized'] ?>)</button>
    </form>
    <span class="muted">Queues up to 200 per click; the worker picks them up within a minute.</span>
</p>
<?php endif; ?>

<?php if (empty($listing['rows'])): ?>
    <p class="muted u-mt-15">No pending suggestions. Galleries are analyzed automatically after upload (or use the backfill above).</p>
<?php else: ?>
    <?php foreach ($listing['rows'] as $row): $g = $row['gallery']; ?>
        <section class="cs-card" style="padding:1rem;">
            <?php if (!empty($row['cover'])): ?>
                <img src="<?= e(file_url($row['cover'], 'thumb')) ?>" alt="" width="120" height="90" class="cs-thumb" loading="lazy">
            <?php endif; ?>
            <div class="cs-flex">
                <strong><a href="<?= url('/admin/galleries/' . (int) $g['id']) ?>"><?= e($g['title']) ?></a></strong>
                <div class="muted cs-85" >Gallery #<?= (int) $g['id'] ?><?= !empty($row['analyzed_at']) ? ' · analyzed ' . e((string) $row['analyzed_at']) : '' ?></div>
                <div class="chips cs-mt-6" >
                    <?php foreach ($row['suggestions'] as $s): ?>
                        <span class="chip cs-inline-flex" >
                            <?= e($s['category_name']) ?>
                            <?php if ($s['confidence'] !== null): ?>
                                <span class="muted cs-80" ><?= (int) round((float) $s['confidence'] * 100) ?>%</span>
                            <?php endif; ?>
                            <?php if (($s['source'] ?? 'model') === 'retrieved'): ?>
                                <span class="muted u-fs-085" title="Not proposed by the model: it comes from the editor's own tags on similar galleries.">from similar galleries</span>
                            <?php endif; ?>
                            <?php if (!empty($s['the_usually_removed'])): ?>
                                <span class="muted u-fs-085" title="The editor has removed this category before.">the editor removes this</span>
                            <?php endif; ?>
                            <form class="inline cs-inline" method="post" action="<?= url('/admin/category-suggestions/accept') ?>" >
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                <button type="submit" class="btn btn-sm" title="Accept">✓</button>
                            </form>
                            <form class="inline cs-inline" method="post" action="<?= url('/admin/category-suggestions/dismiss') ?>" >
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                <button type="submit" class="btn btn-sm" title="Dismiss">✕</button>
                            </form>
                        </span>
                    <?php endforeach; ?>
                </div>
                <div class="cs-actions">
                    <form class="inline" method="post" action="<?= url('/admin/category-suggestions/accept-all') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="gallery_id" value="<?= (int) $g['id'] ?>">
                        <button type="submit" class="btn btn-sm">Accept all</button>
                    </form>
                    <form class="inline" method="post" action="<?= url('/admin/category-suggestions/reanalyze') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="gallery_id" value="<?= (int) $g['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline">Re-analyze</button>
                    </form>
                    <a class="btn btn-sm btn-outline" href="<?= url('/admin/galleries/' . (int) $g['id']) ?>">Manage</a>
                </div>
            </div>
        </section>
    <?php endforeach; ?>

    <?php if ($listing['pages'] > 1): ?>
        <nav class="cs-foot" aria-label="Suggestions pages">
            <?php if ($listing['page'] > 1): ?>
                <a class="btn btn-sm btn-outline" href="?page=<?= $listing['page'] - 1 ?>">&larr; Prev</a>
            <?php endif; ?>
            <span class="muted">Page <?= $listing['page'] ?> of <?= $listing['pages'] ?> (<?= (int) $listing['total'] ?> galleries)</span>
            <?php if ($listing['page'] < $listing['pages']): ?>
                <a class="btn btn-sm btn-outline" href="?page=<?= $listing['page'] + 1 ?>">Next &rarr;</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
