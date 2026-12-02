<?php $title = 'AI gallery descriptions'; ?>
<?php $sectionHub = 'ai'; require __DIR__ . '/partials/section_tabs.php'; ?>

<p class="muted">
    The AI reads a gallery's media and writes a short description for galleries that have none.
    Nothing is applied automatically — edit the text if you like, then Accept to save it onto the
    gallery, or dismiss it with ✕. Driver: <strong><?= e($driver) ?></strong><?= $driver === 'off' ? ' (analysis disabled in .env)' : '' ?>.
</p>

<section class="ds-toolbar">
    <div class="ds-tile">
        <strong><?= (int) $stats['pending'] ?></strong> pending proposal<?= (int) $stats['pending'] === 1 ? '' : 's' ?>
    </div>
    <div class="ds-tile">
        <strong><?= (int) $stats['queued'] ?></strong> queued / running
    </div>
    <div class="ds-tile<?= $stats['errors'] > 0 ? ' ds-tile-err' : '' ?>">
        <strong><?= (int) $stats['errors'] ?></strong> error<?= $stats['errors'] === 1 ? '' : 's' ?>
    </div>
    <div class="ds-tile">
        <strong><?= (int) $stats['missing'] ?></strong> gallery/ies without a description
    </div>
</section>

<?php if ($stats['missing'] > 0): ?>
<p class="ds-my">
    <form class="inline" method="post" action="<?= url('/admin/description-suggestions/backfill') ?>">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-sm">Describe galleries without a description (<?= (int) $stats['missing'] ?>)</button>
    </form>
    <span class="muted">Queues up to 200 per click; the worker picks them up within a minute.</span>
</p>
<?php endif; ?>

<?php if (empty($listing['rows'])): ?>
    <p class="muted u-mt-15">No pending descriptions. Galleries without a description are analyzed automatically after upload (or use the backfill above).</p>
<?php else: ?>
    <?php foreach ($listing['rows'] as $row): $g = $row['gallery']; $s = $row['suggestion']; ?>
        <section class="ds-card" style="padding:1rem;">
            <?php if (!empty($row['cover'])): ?>
                <img src="<?= e(file_url($row['cover'], 'thumb')) ?>" alt="" width="120" height="90" class="ds-thumb" loading="lazy">
            <?php endif; ?>
            <div class="ds-flex">
                <strong><a href="<?= url('/admin/galleries/' . (int) $g['id']) ?>"><?= e($g['title']) ?></a></strong>
                <div class="muted ds-85" >Gallery #<?= (int) $g['id'] ?><?= !empty($row['analyzed_at']) ? ' · analyzed ' . e((string) $row['analyzed_at']) : '' ?></div>
                <?php if ($s !== null): ?>
                    <form method="post" action="<?= url('/admin/description-suggestions/accept') ?>" class="ds-mt-6">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                        <textarea class="u-w-full" name="text" rows="2" maxlength="600" aria-label="Proposed description"><?= e((string) $s['description']) ?></textarea>
                        <div class="ds-actions-center">
                            <button type="submit" class="btn btn-sm">Accept<?= trim((string) ($g['description'] ?? '')) !== '' ? ' (replace current)' : '' ?></button>
                            <span class="muted ds-85" >Edit freely — the textarea is saved as-is.</span>
                        </div>
                    </form>
                    <div class="ds-actions">
                        <form class="inline" method="post" action="<?= url('/admin/description-suggestions/dismiss') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline">Dismiss ✕</button>
                        </form>
                        <form class="inline" method="post" action="<?= url('/admin/description-suggestions/reanalyze') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="gallery_id" value="<?= (int) $g['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline">Regenerate</button>
                        </form>
                        <a class="btn btn-sm btn-outline" href="<?= url('/admin/galleries/' . (int) $g['id']) ?>">Manage</a>
                    </div>
                    <?php if (trim((string) ($g['description'] ?? '')) !== ''): ?>
                        <p class="muted ds-note" >Current: <?= e((string) $g['description']) ?></p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <?php if ($listing['pages'] > 1): ?>
        <nav class="ds-foot" aria-label="Description pages">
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
