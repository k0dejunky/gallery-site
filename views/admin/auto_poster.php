<?php
use App\Core\Platforms;
$platform      = (string) ($platform ?? 'x');
$platformName  = (string) ($platformName ?? 'Auto Poster');
$platformMeta  = is_array($platformMeta ?? null) ? $platformMeta : Platforms::get($platform);
$enabledCh    = is_array($enabledChannels ?? null) ? $enabledChannels : [];
$channel       = is_array($channel ?? null) ? $channel : [];
$apMaxLength   = (int) ($apTemplate['max_length'] ?? Platforms::maxLength($platform));
$apMinLength   = (int) ($platformMeta['max_length_min'] ?? 50);
$apLenCeil     = (int) ($platformMeta['max_length_max'] ?? $apMaxLength);
$apMediaMax    = (int) ($platformMeta['media_max'] ?? 4);
$apMedia       = (bool) ($platformMeta['media'] ?? false);
$apSensitive   = (string) ($platformMeta['sensitive'] ?? 'none');
$apInstances   = (bool) ($platformMeta['instances'] ?? false);
$apOAuth       = is_array($platformMeta['oauth'] ?? null) ? $platformMeta['oauth'] : null;
$apFields      = (array) ($platformMeta['fields'] ?? []);
$apTargetNames = Platforms::targetFieldNames($platform);
$apIsTitleBody = Platforms::isTitleBody($platform);
$title         = 'Auto Poster — ' . $platformName;
// url() adds the install's base path. A raw '/admin/auto-poster' 404s on a
// site installed in a subdirectory (the prod site lives in /gallery), which
// is what broke the recent-posts pager: every page link went nowhere.
$platformPath  = $platform === 'x' ? url('/admin/auto-poster') : url('/admin/auto-poster/' . $platform);
?>

<?php // ----- Platform switch: one tab per enabled posting option ----- ?>
<div class="stats-panel u-mb-1">
    <div class="ap-bar">
        <h2>Auto Poster</h2>
        <?php // 23 channels wrapped into ragged rows as inline-flex. An auto-fill
              // grid of equal cells keeps them aligned however many exist. ?>
        <div role="tablist" aria-label="Platform" id="ap-platform-switch" class="ap-tabs">
            <?php foreach ($enabledCh as $ch): ?>
                <?php $chKey = (string) $ch['key']; $chLabel = (string) $ch['label']; $active = $chKey === $platform; ?>
                <a role="tab" id="ap-tab-<?= e($chKey) ?>" class="ap-tab<?= $active ? ' active' : '' ?>"
                   aria-selected="<?= $active ? 'true' : 'false' ?>"
                   href="<?= e($chKey === 'x' ? url('/admin/auto-poster') : url('/admin/auto-poster/' . $chKey)) ?>"
                   title="<?= e($chLabel) ?>"><?= e($chLabel) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <p class="muted ap-85-m0">
        Everything here belongs to <?= e($platformName) ?>: its post template, credentials, recommended posts, the posting queue and the posting log.
        Each tab formats its posts automatically for that channel.
        Schedule times use the site timezone set on Settings.
    </p>
    <form method="post" action="<?= url('/admin/auto-poster/channels/enable') ?>" class="ap-channels-form">
        <?= csrf_field() ?>
        <input type="hidden" name="platform" value="<?= e($platform) ?>">
        <span class="ap-channels-label">Channels enabled for the auto-queue</span>
        <div class="ap-channels">
        <?php foreach (Platforms::enabled() as $ch): ?>
            <?php $chKey = (string) $ch['key']; ?>
            <label class="ap-chip"><input type="checkbox" name="channels[]" value="<?= e($chKey) ?>" <?= in_array($chKey, (array) ($config['enabled_channels'] ?? Platforms::enabledKeys()), true) ? 'checked' : '' ?>> <?= e((string) $ch['label']) ?></label>
        <?php endforeach; ?>
        </div>
        <button type="submit" class="btn btn-sm ap-channels-save">Save channels</button>
    </form>
</div>

<?php // ----- Platform post template ----- ?>
<div class="stats-panel u-mb-1">
    <div class="ap-bar">
        <h2><?= e($platformName) ?> post template</h2>
        <span class="muted u-fs-085">The blueprint every <?= e($platformName) ?> post is generated from. Auto-loaded defaults are fine as-is; edit the wording, link and hashtag count &mdash; new posts pick it up immediately.</span>
    </div>
    <form method="post" action="<?= url('/admin/auto-poster/template/save') ?>" data-ap-template>
        <?= csrf_field() ?>
        <input type="hidden" name="platform" value="<?= e($platform) ?>">
        <div class="ap-grid-2-1">
            <div>
                <label for="ap-pattern"><strong>Post pattern</strong> <span class="muted ap-regular">(everything outside the tokens is posted verbatim)</span></label>
                <textarea name="pattern" id="ap-pattern" rows="4" maxlength="2048"
                          class="ap-textarea"><?= e((string) $apTemplate['pattern']) ?></textarea>
                <p class="muted ap-hint">
                    Tokens: <code>{title}</code> &middot; <code>{sep}</code> (a &ldquo;&mdash;&rdquo; only when both title and description exist) &middot; <code>{description}</code> &middot; <code>{hashtags}</code>. Put any link/URL you want in the pattern text itself (e.g. <code>amethyst2213.com</code>).
                </p>
                <div class="ap-row-wrap">
                    <label class="u-fs-085"><span class="muted">Hashtags per post:</span><br>
                        <input type="number" name="max_tags" min="0" max="60" value="<?= (int) $apTemplate['max_tags'] ?>" class="ap-num-5"></label>
                    <label class="u-fs-085"><span class="muted">Max characters:</span><br>
                        <input type="number" name="max_length" min="<?= $apMinLength ?>" max="<?= $apLenCeil ?>" value="<?= (int) $apTemplate['max_length'] ?>" class="ap-num-6"></label>
                    <label class="u-fs-085"><span class="muted">Default schedule (min):</span><br>
                        <input type="number" name="schedule_minutes" min="1" max="10080" value="<?= (int) $apTemplate['schedule_minutes'] ?>" class="ap-num-7"></label>
                    <label class="u-fs-085"><span class="muted">Recent window (days):</span><br>
                        <input type="number" name="recent_days" min="1" max="90" value="<?= (int) $apTemplate['recent_days'] ?>" class="ap-num-6"></label>
                    <?php if ($apMedia): ?>
                    <label class="u-fs-085"><span class="muted">Media per post:</span><br>
                        <input type="number" name="max_media" min="0" max="<?= $apMediaMax ?>" value="<?= (int) $apTemplate['max_media'] ?>" class="ap-num-5"></label>
                    <?php endif; ?>
                    <?php if (($apTemplate['video'] ?? 'none') === 'screenshots'): ?>
                    <label class="u-fs-085"><span class="muted">Video screenshots:</span><br>
                        <input type="number" name="screenshots" min="1" max="4" value="<?= (int) $apTemplate['screenshots'] ?>" class="ap-num-5"></label>
                    <?php endif; ?>
                    <label class="u-fs-085"><span class="muted">Preview blur %:</span><br>
                        <input type="number" name="blur_percent" min="0" max="100" value="<?= (int) $apTemplate['blur_percent'] ?>" class="ap-num-5"></label>
                </div>
                <p class="u-mt-075">
                    <label class="muted ap-85-block">Banned words <span class="ap-regular">(never appear in a post; comma-separated, optional)</span><br>
                        <input type="text" name="banned_words" value="<?= e(implode(', ', $apTemplate['banned_words'] ?? [])) ?>" placeholder="nipple, nipples" class="ap-input-85">
                    </label>
                </p>
            </div>
            <div>
                <div class="ap-dashed">
                    <div class="ap-between">
                        <span class="muted ap-label">Live preview</span>
                        <span id="ap-preview-count" class="muted ap-75-tnum">0/<?= $apMaxLength ?></span>
                    </div>
                    <p id="ap-preview" class="ap-preview">&mdash;</p>
                </div>
                <p class="muted ap-xs-mt-sm">The exact text is baked at queue time from each gallery&rsquo;s real title, description and categories.</p>
            </div>
        </div>
        <div class="u-mt-075">
            <button type="submit" class="btn">Save template</button>
            <?php if (!empty($templatePreview)): ?><span class="muted ap-hint-inline">Current saved result: &ldquo;<?= e((string) $templatePreview) ?>&rdquo;</span><?php endif; ?>
        </div>
    </form>
</div>

<?php // ----- Recommended posts: generated from recent uploads (per platform) ----- ?>
<div class="stats-panel u-mb-1">
    <div class="ap-bar">
        <h2>Recommended posts</h2>
        <span class="muted u-fs-085">One post per <?= e($platformName) ?> gallery with uploads in the last <?= (int) ($apTemplate['recent_days'] ?? 14) ?> days, carrying up to <?= (int) ($apTemplate['max_media'] ?? 0) ?> of its newest media. A gallery already handled here&mdash;queued, posted, or dismissed&mdash;isn&rsquo;t offered again. Ordered by post time, next to process first.</span>
    </div>
    <div class="u-mt-075" id="ap-rec-body">
        <?php require __DIR__ . '/partials/recommendations.php'; ?>
    </div>
</div>

<?php // ----- Pending queue (scoped to this platform) ----- ?>
<div class="stats-panel u-mb-1">
    <div class="ap-bar">
        <div class="ap-inline">
            <h2>Posting queue</h2>
            <button type="button" class="btn btn-sm ap-queue-toggle" data-target="ap-queue-body" aria-expanded="true">Collapse</button>
        </div>
        <div class="ap-inline-wrap">
            <span class="muted u-fs-085">
                <?= number_format((int) $queueCounts['queued']) ?> queued &middot;
                <?= number_format((int) $queueCounts['posted']) ?> posted &middot;
                <?= number_format((int) $queueCounts['failed']) ?> failed &middot;
                <?= number_format((int) $queueCounts['skipped']) ?> skipped
            </span>
            <?php if (!empty($queue) && count($queue) > 0): ?>
                <form class="inline" method="post" action="<?= url('/admin/auto-poster/queue/post-all') ?>"
                      data-confirm="Post all <?= number_format(count($queue)) ?> queued item(s) to <?= e($platformName) ?> now?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="platform" value="<?= e($platform) ?>">
                    <button type="submit" class="btn btn-sm">Post all queued</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php $apPause = is_array($config['platform_pauses'] ?? null) ? ($config['platform_pauses'][$platform] ?? null) : null; ?>
    <?php if (is_array($apPause)): ?>
        <p class="ap-pill-failed ap-chip-box">
            Auto-paused after <?= (int) ($apPause['streak'] ?? 0) ?> consecutive failures<?= !empty($apPause['reason']) ? ' — ' . e((string) $apPause['reason']) : '' ?>.
            Fix the connection, then click Resume posting (or Retry a failed post). Saving this channel&rsquo;s credentials also resumes it.
        </p>
        <form method="post" action="<?= url('/admin/auto-poster/channel/resume') ?>" class="inline ap-mb-md">
            <?= csrf_field() ?>
            <input type="hidden" name="platform" value="<?= e($platform) ?>">
            <button type="submit" class="btn btn-sm">Resume posting</button>
        </form>
    <?php endif; ?>
    <div id="ap-queue-body">
    <?php if (empty($queue)): ?>
        <p class="muted">The queue is empty — add a recommended post above.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Media</th>
                    <th>Text</th>
                    <th>Scheduled</th>
                    <th class="u-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($queue as $item): ?>
                    <?php $media = \App\Models\AutoPostQueue::mediaFiles($item); ?>
                    <tr>
                        <td><?= (int) $item['id'] ?></td>
                        <td class="ap-nowrap">
                            <?php if (!empty($media)): ?>
                                <?php foreach ($media as $mf): ?>
                                    <img src="<?= e(file_url((string) $mf['filename'], 'thumb')) ?>" alt="" width="40" height="30" class="ap-thumb">
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="muted">no media</span>
                            <?php endif; ?>
                        </td>
                        <td class="ap-400"><?= e((string) $item['text']) ?></td>
                        <td>
                            <form method="post" action="<?= url('/admin/auto-poster/queue/schedule') ?>" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="queue_id" value="<?= (int) $item['id'] ?>">
                                <input type="datetime-local" name="scheduled_at" value="<?= e(\App\Models\AutoPostQueue::displaySchedule($item['scheduled_at'] ?? null, $platform)) ?>" class="ap-input-xs">
                                <button type="submit" class="btn btn-sm">Set</button>
                            </form>
                            <div class="muted ap-xs-mt-01">
                                <?php if (!empty($item['scheduled_at'])): ?>
                                    <?php $apUntil = (int) strtotime($item['scheduled_at'] . ' UTC'); ?>
                                    <span class="ap-countdown ap-tnum" data-until="<?= $apUntil ?>" data-synced="<?= time() ?>" data-past-label="publishing now on next worker run">calculating&hellip;</span>
                                <?php else: ?>
                                    no schedule
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="adm-cell-right">
                            <button type="button" class="btn btn-sm btn-outline" data-edit-queue="<?= (int) $item['id'] ?>" aria-expanded="false">Edit</button>
                            <form class="inline" method="post" action="<?= url('/admin/auto-poster/queue/post') ?>" data-confirm="Post this now to <?= e($platformName) ?>?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="queue_id" value="<?= (int) $item['id'] ?>">
                                <button type="submit" class="btn btn-sm">Post now</button>
                            </form>
                            <form class="inline" method="post" action="<?= url('/admin/auto-poster/queue/dismiss') ?>"
                                  data-confirm="Dismiss this queued post?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="queue_id" value="<?= (int) $item['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Dismiss</button>
                            </form>
                        </td>
                    </tr>
                    <?php // Inline editor for a queued post: change the text and/or schedule. ?>
                    <tr class="ap-queue-edit-row ap-hidden" id="ap-queue-edit-<?= (int) $item['id'] ?>">
                        <td colspan="5" class="ap-notice">
                            <form method="post" action="<?= url('/admin/auto-poster/queue/edit') ?>" class="ap-col">
                                <?= csrf_field() ?>
                                <input type="hidden" name="queue_id" value="<?= (int) $item['id'] ?>">
                                <div>
                                    <label class="muted ap-label-block">Post text</label>
                                    <textarea name="text" rows="3" maxlength="<?= $apMaxLength ?>" data-char-count data-char-count-id="qedit-<?= (int) $item['id'] ?>"
                                              class="ap-input-full"
                                              aria-label="Editable text for queued post #<?= (int) $item['id'] ?>"><?= e((string) $item['text']) ?></textarea>
                                <div class="muted ap-xs-right"><span data-char-count-out="qedit-<?= (int) $item['id'] ?>">0</span>/<?= $apMaxLength ?></div>
                                </div>
                                <div class="ap-inline-wrap">
                                    <label class="muted u-fs-08">Schedule:</label>
                                    <input type="datetime-local" name="scheduled_at" value="<?= e(\App\Models\AutoPostQueue::displaySchedule($item['scheduled_at'] ?? null, $platform)) ?>" class="ap-input-xs">
                                    <span class="muted ap-xs">leave blank to clear the schedule (publish on next worker run)</span>
                                    <span class="ap-flex-1"></span>
                                    <button type="submit" class="btn btn-sm">Save changes</button>
                                    <button type="button" class="btn btn-sm btn-outline" data-cancel-edit="<?= (int) $item['id'] ?>">Cancel</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
</div>

<?php // ----- Recent posts (scoped to this platform): repost or reschedule ----- ?>
<div class="stats-panel u-mb-1">
    <div class="ap-bar">
        <h2>Recent <?= e($platformName) ?> posts</h2>
        <span class="muted u-fs-085">Re-publish a past <?= e($platformName) ?> post now, or schedule it to go out again later.</span>
    </div>
    <?php if (empty($recentPosts)): ?>
        <p class="muted">No <?= e($platformName) ?> posts recorded yet — posted, failed and skipped items will appear here.</p>
    <?php else: ?>
        <div class="users-table-wrap">
            <table class="ap-table">
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Gallery</th>
                        <th>Text</th>
                        <th>Posted</th>
                        <th class="act">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recentPosts as $rp): ?>
                    <?php
                    $rpStatus = (string) ($rp['status'] ?? 'posted');
                    $rpPill   = $rpStatus === 'posted' ? 'success' : ($rpStatus === 'failed' ? 'failed' : 'pending');
                    $rpTs     = strtotime((string) ($rp['posted_at'] ?? $rp['created_at'] ?? ''));
                    $rpMax    = \App\Core\Platforms::maxLength((string) ($rp['platform'] ?? ''));
                    ?>
                    <?php $rpEditable = $rpStatus === 'failed'; ?>
                    <tr>
                        <td><span class="ap-pill ap-pill-<?= e($rpPill) ?>"><span class="ap-dot"></span><?= e(ucfirst($rpStatus)) ?></span></td>
                        <td class="muted u-fs-08"><?= e((string) $rp['gallery_title']) ?></td>
                        <?php if ($rpEditable): ?>
                            <?php // Failed posts: editable text so the wording can be fixed, then reposted/scheduled. ?>
                            <td class="rp-edit ap-340">
                                <textarea name="text" form="ap-edit-<?= (int) $rp['id'] ?>" maxlength="<?= $rpMax ?>" rows="2" data-char-count data-char-count-id="rp-<?= (int) $rp['id'] ?>"
                                          class="ap-input-full-sm"
                                          aria-label="Editable text for post #<?= (int) $rp['id'] ?>"><?= e((string) $rp['text']) ?></textarea>
                                <div class="muted ap-xs-mt-right"><span data-char-count-out="rp-<?= (int) $rp['id'] ?>">0</span>/<?= $rpMax ?> &middot; Edit the wording, then click Repost now or Reschedule.</div>
                            </td>
                        <?php else: ?>
                            <td class="ap-trunc-320" title="<?= e((string) $rp['text']) ?>">
                                <?php if ($rpStatus === 'posted' && !empty($rp['post_url'])): ?>
                                    <a href="<?= e((string) $rp['post_url']) ?>" target="_blank" rel="noopener" class="ap-link"><?= e((string) $rp['text']) ?></a>
                                <?php else: ?>
                                    <?= e((string) $rp['text']) ?>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="ap-time"><span class="muted"><?= $rpTs ? e(tzdate('Y-m-d H:i', $rpTs)) : '&mdash;' ?></span></td>
                        <td class="act">
                            <?php if ($rpEditable): ?>
                                <?php // One shared form; the schedule picker and both buttons link to it
                                      // via the HTML5 "form" attribute. ?>
                                <form id="ap-edit-<?= (int) $rp['id'] ?>" method="post" action="<?= url('/admin/auto-poster/history/edit') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="post_id" value="<?= (int) $rp['id'] ?>">
                                </form>
                                <input type="datetime-local" name="scheduled_at" class="ap-when" form="ap-edit-<?= (int) $rp['id'] ?>"
                                       value="<?= e(\App\Models\AutoPostQueue::rescheduleDefault($platform)) ?>"
                                       aria-label="Schedule repost time for post #<?= (int) $rp['id'] ?>">
                                <div class="adm-actions">
                                    <button type="submit" name="action" value="repost" form="ap-edit-<?= (int) $rp['id'] ?>"
                                            class="btn btn-sm" title="Publish the edited text now">Repost now</button>
                                    <button type="submit" name="action" value="reschedule" form="ap-edit-<?= (int) $rp['id'] ?>"
                                            class="btn btn-sm" title="Queue the edited text to publish at the chosen time">Reschedule</button>
                                </div>
                            <?php else: ?>
                                <div class="adm-actions ap-actions-stack">
                                    <form class="inline" method="post" action="<?= url('/admin/auto-poster/history/repost') ?>"
                                          data-confirm="Repost #<?= (int) $rp['id'] ?> to <?= e($platformName) ?> now?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="post_id" value="<?= (int) $rp['id'] ?>">
                                        <button type="submit" class="btn btn-sm" title="Post the same content again right away">Repost</button>
                                    </form>
                                    <form class="inline" method="post" action="<?= url('/admin/auto-poster/history/reschedule') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="post_id" value="<?= (int) $rp['id'] ?>">
                                        <input type="datetime-local" name="scheduled_at" class="ap-when"
                                               value="<?= e(\App\Models\AutoPostQueue::rescheduleDefault($platform)) ?>"
                                               aria-label="Schedule repost time for post #<?= (int) $rp['id'] ?>">
                                        <button type="submit" class="btn btn-sm" title="Queue to publish again at the chosen time">Reschedule</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php // Pagination for the recent-posts list (25 per page). ?>
        <?php if (($recentPages ?? 1) > 1): ?>
            <div class="ap-bar-mt">
                <span class="muted u-fs-08">Page <?= (int) ($recentPage ?? 1) ?> of <?= (int) $recentPages ?> &middot; <?= number_format((int) ($recentTotal ?? 0)) ?> recorded post<?= ((int) ($recentTotal ?? 0)) === 1 ? '' : 's' ?></span>
                <span class="ap-tags">
                    <?php
                    $recentBase = $platformPath;
                    $recentCur  = (int) ($recentPage ?? 1);
                    $recentMax  = (int) $recentPages;
                    $window     = 5;
                    $recentLo   = max(1, $recentCur - $window);
                    $recentHi   = min($recentMax, $recentCur + $window);
                    ?>
                    <?php if ($recentCur > 1): ?>
                        <a class="btn btn-sm btn-outline" href="<?= e($recentBase . '?page=' . ($recentCur - 1)) ?>">&laquo; Newer</a>
                    <?php endif; ?>
                    <?php for ($rp = $recentLo; $rp <= $recentHi; $rp++): ?>
                        <a class="btn btn-sm <?= $rp === $recentCur ? 'btn' : 'btn-outline' ?>"
                           href="<?= e($recentBase . '?page=' . $rp) ?>"><?= $rp ?></a>
                    <?php endfor; ?>
                    <?php if ($recentCur < $recentMax): ?>
                        <a class="btn btn-sm btn-outline" href="<?= e($recentBase . '?page=' . ($recentCur + 1)) ?>">Older &raquo;</a>
                    <?php endif; ?>
                </span>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="stats-grid">
    <?php // ----- Platform credentials (registry-driven) ----- ?>
    <div class="stats-panel">
        <h2><?= e($platformName) ?> credentials</h2>
        <form method="post" action="<?= url('/admin/auto-poster/channel/save') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="platform" value="<?= e($platform) ?>">
            <?php foreach ($apFields as $field): ?>
                <?php
                [$fName, $fLabel, $fType, $fPlaceholder] = array_pad($field, 4, '');
                $fSecret = count($field) >= 5 ? (bool) $field[4] : false;
                $fValue  = $channel[$fName] ?? '';
                if (is_array($fValue)) {
                    $fValue = implode("\n", $fValue);
                }
                $fValue = (string) $fValue;
                ?>
                <p>
                    <label for="apf-<?= e($fName) ?>"><?= e($fLabel) ?></label><br>
                    <?php if ($fType === 'textarea'): ?>
                        <textarea name="<?= e($fName) ?>" id="apf-<?= e($fName) ?>" rows="3" placeholder="<?= e((string) $fPlaceholder) ?>" class="ap-field"><?= e($fValue) ?></textarea>
                    <?php elseif ($fType === 'checkbox'): ?>
                        <label class="ap-normal-inline">
                            <input type="checkbox" name="<?= e($fName) ?>" id="apf-<?= e($fName) ?>" value="1" <?= $fValue === '1' ? 'checked' : '' ?>>
                            <span class="ap-block-mt"><?= e((string) $fPlaceholder) ?></span>
                        </label>
                    <?php else: ?>
                        <input type="<?= e($fType) ?>" name="<?= e($fName) ?>" id="apf-<?= e($fName) ?>" value="<?= $fType === 'password' ? '' : e($fValue) ?>" placeholder="<?= $fSecret && $fValue !== '' ? 'Leave blank to keep the saved value' : e((string) $fPlaceholder) ?>" class="ap-field">
                    <?php endif; ?>
                </p>
            <?php endforeach; ?>
            <button type="submit" class="btn">Save <?= e($platformName) ?> Settings</button>
        </form>

        <?php if ($apInstances): ?>
            <?php // Multi-instance accounts (Mastodon family): per-instance tokens. ?>
            <hr class="ap-hr">
            <p class="ap-85-my"><strong>Instances</strong> — one bot account + token per instance.</p>
            <?php if (!empty($channel['instances']) && is_array($channel['instances'])): ?>
                <ul class="ap-list">
                    <?php foreach ($channel['instances'] as $instHost => $instToken): ?>
                        <li class="ap-mb-sm">
                            <?= e((string) $instHost) ?>
                            <form class="inline ap-display-inline" method="post" action="<?= url('/admin/auto-poster/channel/instance/remove') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="platform" value="<?= e($platform) ?>">
                                <input type="hidden" name="instance_host" value="<?= e((string) $instHost) ?>">
                                <button type="submit" class="btn btn-sm btn-outline ap-xs">Remove</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="muted u-fs-08">No instances configured yet.</p>
            <?php endif; ?>
            <form method="post" action="<?= url('/admin/auto-poster/channel/instance') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="platform" value="<?= e($platform) ?>">
                <p><label class="u-fs-085">Instance host</label><br><input type="text" name="instance_host" placeholder="mastodon.social" class="ap-field"></p>
                <p><label class="u-fs-085">Access token</label><br><input type="password" name="instance_token" class="ap-field"></p>
                <button type="submit" class="btn btn-sm">Add instance</button>
            </form>
        <?php endif; ?>

        <?php if ($apOAuth): ?>
            <p class="u-mt-075">
                <?php if (!empty($authHealth) && $authHealth['ok']): ?>
                    <span class="ap-ok-bold">&#10003; Authorized — <?= e((string) ($authHealth['note'] ?? 'connected')) ?></span>
                <?php elseif (!empty($authHealth)): ?>
                    <span class="ap-err-bold">&#9888; Token invalid — <?= e((string) ($authHealth['error'] ?? 'token invalid')) ?></span><br>
                    <a class="btn ap-mt-sm" href="<?= url('/admin/auto-poster/' . $platform . '/authorize') ?>">Re-authorize <?= e($platformName) ?></a>
                <?php elseif (!empty($channel['refresh_token'])): ?>
                    <span class="muted ap-block-mb">Authorization state unknown — could not verify the token.</span>
                    <a class="btn" href="<?= url('/admin/auto-poster/' . $platform . '/authorize') ?>">Re-authorize <?= e($platformName) ?></a>
                <?php else: ?>
                    <span class="muted ap-block-mb">Not authorized yet. Complete the flow below to enable posting.</span>
                    <a class="btn" href="<?= url('/admin/auto-poster/' . $platform . '/authorize') ?>">Authorize <?= e($platformName) ?></a>
                <?php endif; ?>
            </p>
        <?php elseif (!empty($authHealth)): ?>
            <p class="u-mt-075">
                <?php if ($authHealth['ok']): ?>
                    <span class="ap-ok-bold">&#10003; Connected — <?= e((string) ($authHealth['note'] ?? 'connected')) ?></span>
                <?php else: ?>
                    <span class="ap-err-bold">&#9888; <?= e((string) ($authHealth['error'] ?? 'token invalid')) ?></span>
                <?php endif; ?>
            </p>
        <?php else: ?>
            <p class="muted ap-mt-md-82">Not authorized yet. Save the credentials above to connect this channel.</p>
        <?php endif; ?>

        <p class="muted ap-80-mt-sm">
            <strong>Setup:</strong> <?= e((string) ($platformMeta['requires'] ?? '')) ?>
        </p>
        <?php if (strtolower((string) $platform) === 'reddit'): ?>
            <?php
            $browserDir  = dirname(__DIR__, 2) . '/storage/reddit-browser';
            $nodeOut     = [];
            $nodeRc      = 1;
            $nodeVer     = '';
            try {
                @exec('node --version 2>/dev/null', $nodeOut, $nodeRc);
                $nodeVer = $nodeRc === 0 ? trim((string) ($nodeOut[0] ?? '')) : '';
            } catch (\Throwable $e) {}
            $nodeOk      = trim($nodeVer) !== '';
            $playwrightOk = is_dir($browserDir . '/node_modules/playwright');
            $sessionFile = $browserDir . '/session.json';
            $sessionOk   = is_file($sessionFile);
            $sessionAge  = $sessionOk ? (int) ((time() - (int) filemtime($sessionFile)) / 86400) : null;
            $btOn        = ($channel['browser_enabled'] ?? '') === '1';
            ?>
            <p class="ap-footer">
                <strong>Browser worker (share-button method):</strong><br>
                node: <?= $nodeOk ? e(trim($nodeVer)) : '<span class="is-err">missing</span>' ?> &middot;
                playwright: <?= $playwrightOk ? 'installed' : '<span class="is-err">not installed</span>' ?> &middot;
                session: <?= $sessionOk ? ('saved ' . (int) $sessionAge . ' day(s) ago') : '<span class="is-err">none yet</span>' ?> &middot;
                enabled: <?= $btOn ? 'yes' : 'no' ?>
                <?php if (!$btOn || !$sessionOk || !$playwrightOk): ?>
                    <br><span class="muted">On the home-worker machine (a residential IP, not this cloud server) run
                    <code>bash bin/browser/setup_reddit_browser.sh</code>, log in once with
                    <code>node bin/browser/reddit-login.mjs</code>, then start
                    <code>node bin/browser/reddit-homeworker.mjs</code>. This server&rsquo;s
                    <code>storage/reddit-browser</code> copy is only used if the browser runs here; the home worker keeps its own
                    session and polls this site for queued posts.</span>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>

    <?php // ----- Compose a post on this platform (auto-formatted) ----- ?>
    <div class="stats-panel">
        <h2>Post to <?= e($platformName) ?></h2>
        <form method="post" action="<?= url('/admin/auto-poster/channel/post') ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="platform" value="<?= e($platform) ?>">
            <?php if ($apIsTitleBody): ?>
                <p>
                    <label for="ap-post-title">Title</label><br>
                    <input type="text" name="title" id="ap-post-title" maxlength="300" class="ap-field">
                </p>
            <?php endif; ?>
            <p>
                <label for="ap-post-text">Text</label><br>
                <textarea name="text" id="ap-post-text" rows="5" maxlength="<?= $apMaxLength ?>" data-char-count data-char-count-id="compose" placeholder="Post content (max <?= $apMaxLength ?> characters)..." class="ap-field"></textarea>
                <span class="muted ap-80"><span data-char-count-out="compose">0</span>/<?= $apMaxLength ?></span>
            </p>
            <?php if ($apMedia): ?>
            <p>
                <label for="ap-post-media">Images / video (optional)</label><br>
                <input type="file" name="media[]" id="ap-post-media" accept="image/*,video/*" multiple class="ap-field">
                <span class="muted ap-80">Up to <?= $apMediaMax ?> media items.</span>
            </p>
            <?php endif; ?>
            <?php foreach ($apTargetNames as $tField): ?>
                <?php $tLabel = ucwords(str_replace('_', ' ', $tField)); ?>
                <p>
                    <label for="ap-post-<?= e($tField) ?>"><?= e($tLabel) ?> <span class="muted">(optional — defaults to the saved value)</span></label><br>
                    <input type="text" name="<?= e($tField) ?>" id="ap-post-<?= e($tField) ?>" value="<?= e((string) ($channel[$tField] ?? '')) ?>" class="ap-field">
                </p>
            <?php endforeach; ?>
            <?php if ($apSensitive === 'boolean'): ?>
                <p>
                    <label class="chip"><input type="checkbox" name="sensitive" value="1" checked> Mark as sensitive / NSFW</label>
                </p>
            <?php endif; ?>
            <button type="submit" class="btn">Post to <?= e($platformName) ?></button>
        </form>
    </div>
</div>

<?php // ----- Posting log (scoped to this platform) ----- ?>
<div class="stats-panel ap-log">
    <details class="ap-log-card" open>
        <summary class="ap-log-head">
            <div class="ap-inline-wrap-g6">
                <h2><?= e($platformName) ?> posting log</h2>
                <?php $logCount  = count($log); ?>
                <?php $logOk     = count(array_filter($log, fn($l) => ($l['status'] ?? '') === 'success')); ?>
                <span class="ap-log-summary"><?= (int) $logCount ?> entries &middot; <?= (int) $logOk ?> succeeded &middot; <?= (int) ($logCount - $logOk) ?> failed</span>
            </div>
        </summary>
        <div class="ap-log-body">
        <?php if (empty($log)): ?>
            <div class="ap-log-empty">No <?= e($platformName) ?> posts have been made yet.</div>
        <?php else: ?>
            <div class="users-table-wrap">
                <table class="ap-table">
                    <thead>
                        <tr>
                            <th>Time</th>
                            <th>Platform</th>
                            <th>Target</th>
                            <th>Status</th>
                            <th>Message / URL</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($log as $entry): ?>
                            <?php
                            $apStatus  = strtolower((string) ($entry['status'] ?? ''));
                            $apMsg     = (string) ($entry['message'] ?? '');
                            $apIsUrl   = stripos($apMsg, 'http') === 0;
                            $apPillCls = in_array($apStatus, ['success', 'failed', 'error', 'pending'], true) ? $apStatus : 'pending';
                            $apTs      = strtotime((string) ($entry['created_at'] ?? ''));
                            ?>
                            <tr class="ap-row">
                                <td class="ap-time">
                                    <span class="ap-time-relative" data-uts="<?= $apTs ?: 0 ?>">&mdash;</span>
                                    <span class="ap-time-absolute"><?= $apTs ? e(tzdate('Y-m-d H:i', $apTs)) : '&mdash;' ?></span>
                                </td>
                                <td><?= e(\App\Core\Platforms::label((string) ($entry['platform'] ?? ''))) ?></td>
                                <td class="ap-target"><?= e((string) ($entry['target'] ?? '')) ?></td>
                                <td>
                                    <span class="ap-pill ap-pill-<?= e($apPillCls) ?>">
                                        <span class="ap-dot"></span><?= e(ucfirst($apStatus ?: 'Pending')) ?>
                                    </span>
                                </td>
                                <td class="ap-msg">
                                    <?php if ($apIsUrl): ?>
                                        <a class="ap-link" href="<?= e($apMsg) ?>" target="_blank" rel="noopener"><?= e($apMsg) ?></a>
                                    <?php else: ?>
                                        <span<?= ($apStatus === 'failed' || $apStatus === 'error') ? ' class="ap-err"' : '' ?>><?= $apMsg !== '' ? e($apMsg) : '&mdash;' ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
            <div class="ap-table-foot">
                <form method="post" action="<?= url('/admin/auto-poster/clear-log') ?>" data-confirm="Clear the <?= e($platformName) ?> posting log?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="platform" value="<?= e($platform) ?>">
                    <button type="submit" class="btn btn-sm btn-danger">Clear <?= e($platformName) ?> Log</button>
                </form>
            </div>
        </div>
    </details>
</div>

<script nonce="<?= csp_nonce() ?>">
(function () {
    // Real-time character counters for every post-text field.
    (function () {
        function update(ta) {
            var id = ta.getAttribute('data-char-count-id');
            var out = document.querySelector('[data-char-count-out="' + id + '"]');
            if (out) { out.textContent = ta.value.length; }
        }
        window.initApCharCounts = function () {
            document.querySelectorAll('textarea[data-char-count]').forEach(function (ta) {
                update(ta);
                ta.removeEventListener('input', update);
                ta.addEventListener('input', function () { update(ta); });
            });
        };
        window.initApCharCounts();
    })();

    // Live countdown to each queued post's publish time.
    (function () {
        var load = Date.now() / 1000;
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };

        function breakdown(remainingSec) {
            var target = new Date(Date.now() + remainingSec * 1000);
            var now = new Date();
            var months = (target.getFullYear() - now.getFullYear()) * 12 + (target.getMonth() - now.getMonth());
            var monthAnchor = new Date(now);
            monthAnchor.setMonth(now.getMonth() + months);
            if (monthAnchor > target) {
                months--;
                monthAnchor = new Date(now);
                monthAnchor.setMonth(now.getMonth() + months);
            }
            var days = Math.floor((target - monthAnchor) / 86400000);
            var hours = Math.floor(((target - monthAnchor) % 86400000) / 3600000);
            var minutes = Math.floor((((target - monthAnchor) % 86400000) % 3600000) / 60000);
            var seconds = Math.round(((((target - monthAnchor) % 86400000) % 3600000) % 60000) / 1000);
            if (seconds === 60) { seconds = 0; minutes++; }
            if (minutes === 60) { minutes = 0; hours++; }
            if (hours === 24) { hours = 0; days++; }
            return { mo: months, d: days, h: hours, m: minutes, s: seconds };
        }

        function tick() {
            document.querySelectorAll('.ap-countdown').forEach(function (span) {
                var until = parseInt(span.getAttribute('data-until'), 10) || 0;
                var synced = parseInt(span.getAttribute('data-synced'), 10) || 0;
                var remaining = (until - synced) - ((Date.now() / 1000) - load);
                if (remaining <= 0) {
                    span.textContent = span.getAttribute('data-past-label') || 'publishing now';
                    return;
                }
                var p = breakdown(remaining);
                span.textContent = 'in ' + p.mo + 'mo ' + p.d + 'd '
                    + pad(p.h) + 'h ' + pad(p.m) + 'm ' + pad(p.s) + 's';
            });
        }

        tick();
        setInterval(tick, 1000);
    })();

    // Relative timestamps for the posting log.
    (function () {
        var UNITS = [
            [31536000, 'y'], [2592000, 'mo'], [86400, 'd'], [3600, 'h'], [60, 'm'], [1, 's']
        ];
        function fmt(sec) {
            if (sec < 45) { return 'just now'; }
            for (var i = 0; i < UNITS.length; i++) {
                if (sec >= UNITS[i][0]) {
                    return Math.round(sec / UNITS[i][0]) + UNITS[i][1] + ' ago';
                }
            }
            return 'just now';
        }
        function render() {
            var now = Date.now() / 1000;
            document.querySelectorAll('.ap-time-relative').forEach(function (el) {
                var uts = parseInt(el.getAttribute('data-uts'), 10) || 0;
                el.textContent = uts ? fmt(now - uts) : '\u2014';
            });
        }
        render();
        setInterval(render, 30000);
    })();

    // Collapse/expand the Posting queue section.
    (function () {
        document.querySelectorAll('.ap-queue-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var body = document.getElementById(btn.getAttribute('data-target'));
                if (!body) { return; }
                var collapsed = body.style.display === 'none';
                body.style.display = collapsed ? '' : 'none';
                btn.textContent = collapsed ? 'Collapse' : 'Show queue';
                btn.setAttribute('aria-expanded', collapsed ? 'true' : 'false');
            });
        });
    })();

    // Show/hide the inline editor for a queued post.
    (function () {
        function rowFor(id) { return document.getElementById('ap-queue-edit-' + id); }
        function btnFor(id) { return document.querySelector('[data-edit-queue="' + id + '"]'); }

        document.querySelectorAll('[data-edit-queue]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var id = btn.getAttribute('data-edit-queue');
                var row = rowFor(id);
                if (!row) { return; }
                var hidden = row.style.display === 'none';
                row.style.display = hidden ? '' : 'none';
                btn.setAttribute('aria-expanded', hidden ? 'true' : 'false');
                btn.textContent = hidden ? 'Hide edit' : 'Edit';
                if (hidden) {
                    var ta = row.querySelector('textarea[name="text"]');
                    if (ta) { ta.focus(); ta.scrollIntoView({ block: 'center' }); }
                }
            });
        });

        document.querySelectorAll('[data-cancel-edit]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var id = btn.getAttribute('data-cancel-edit');
                var row = rowFor(id);
                if (row) { row.style.display = 'none'; }
                var ebtn = btnFor(id);
                if (ebtn) { ebtn.textContent = 'Edit'; ebtn.setAttribute('aria-expanded', 'false'); }
            });
        });
    })();

    // Live preview of the current platform's post template.
    (function () {
        var form = document.querySelector('form[data-ap-template]');
        if (!form) { return; }
        var patternEl = form.querySelector('#ap-pattern');
        var previewEl = document.getElementById('ap-preview');
        var countEl = document.getElementById('ap-preview-count');
        var tagsEl = form.querySelector('input[name="max_tags"]');
        var lengthEl = form.querySelector('input[name="max_length"]');

        function blockTags() {
            var n = parseInt(tagsEl.value, 10) || 0;
            var out = [];
            for (var i = 1; i <= n; i++) { out.push(' #tag' + i); }
            return out.join('');
        }

        function render() {
            var title = 'Example gallery';
            var desc = 'Fresh uploads';
            var text = patternEl.value
                .replace('{title}', title)
                .replace('{sep}', desc ? ' — ' : '')
                .replace('{description}', desc)
                .replace(/\{hashtags\}/g, blockTags());
            text = text.replace(/\s+/g, ' ').trim();

            var max = parseInt(lengthEl.value, 10) || 280;
            var shown = text.length > max ? text.slice(0, Math.max(1, max - 1)) + '…' : text;
            previewEl.textContent = shown || '—';
            countEl.textContent = shown.length + '/' + max;
        }

        patternEl.addEventListener('input', render);
        tagsEl.addEventListener('input', render);
        lengthEl.addEventListener('input', render);
        render();
    })();
// AJAX pagination for Recommended posts: reloads only this section with the
    // next/previous 14 posts (2 rows of 7) without a full page refresh.
    (function () {
        var body = document.getElementById('ap-rec-body');
        if (!body) { return; }
        var base = '<?= e(url('/admin/auto-poster/' . $platform . '/recommendations')) ?>';

        function bind() {
            body.querySelectorAll('[data-rec-page]').forEach(function (btn) {
                if (btn.dataset.recBound) { return; }
                btn.dataset.recBound = '1';
                btn.addEventListener('click', function () {
                    var page = parseInt(btn.getAttribute('data-rec-page'), 10) || 1;
                    body.classList.add('ap-rec-loading');
                    fetch(base + '?page=' + page, { headers: { 'Accept': 'text/html' } })
                        .then(function (r) {
                            if (!r.ok) { throw new Error('HTTP ' + r.status); }
                            return r.text();
                        })
                        .then(function (html) {
                            body.innerHTML = html;
                            bind();
                            if (window.initApCharCounts) { window.initApCharCounts(); }
                            body.classList.remove('ap-rec-loading');
                        })
                        .catch(function () {
                            body.classList.remove('ap-rec-loading');
                            alert('Could not load that page of recommendations.');
                        });
                });
            });
        }
        bind();
    })();
})();
</script>