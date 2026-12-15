<?php
/**
 * The conversation list inside the inbox (also returned as HTML by
 * AdminChatController::inbox() so the page can refresh it in place).
 *
 * Expects: $conversations, $total, $page, $pages, $filterQ, $filterMode,
 * $filterQueue, $selectedId.
 */
$filterQueue = (string) (($filterQueue ?? 'unread') === 'unread' ? 'unread' : 'all');
$filterQ     = (string) ($filterQ ?? '');
$filterMode  = (string) ($filterMode ?? '');
$selectedId  = (int) ($selectedId ?? 0);
$page        = max(1, (int) ($page ?? 1));
$pages       = max(1, (int) ($pages ?? 1));

$listQuery = ['queue' => $filterQueue];
if ($filterQ !== '') { $listQuery['q'] = $filterQ; }
if ($filterMode !== '') { $listQuery['mode'] = $filterMode; }
if ($page > 1) { $listQuery['page'] = $page; }

if (empty($conversations)): ?>
    <div class="ci-empty">
        <?php if ($filterQueue === 'unread' && $filterQ === '' && $filterMode === ''): ?>
            <p><strong>Nothing is waiting for a reply.</strong></p>
            <p class="muted">New member messages appear here automatically.
                <a href="<?= e(url('/admin/chat?queue=all')) ?>">See all conversations</a>.</p>
        <?php else: ?>
            <p><strong>No conversations match these filters.</strong></p>
            <p class="muted"><a href="<?= e(url('/admin/chat')) ?>">Back to the waiting queue</a></p>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="ci-list">
        <?php foreach ($conversations as $c): ?>
            <?php
            $cid    = (int) $c['id'];
            $unread = (int) ($c['unread_count'] ?? 0);
            $email  = (string) $c['user_email'];
            $preview = trim(preg_replace('/\s+/', ' ', (string) ($c['last_message'] ?? '')) ?? '');
            if ($preview === '') { $preview = 'No messages yet'; }
            if (mb_strlen($preview) > 90) { $preview = mb_substr($preview, 0, 90) . '…'; }
            $who = (($c['last_sender'] ?? '') === 'user') ? 'Member' : 'You';
            $isActive = $cid === $selectedId;
            $rowQuery = $listQuery;
            $rowQuery['c'] = $cid;
            ?>
            <a class="ci-row<?= $isActive ? ' is-active' : '' ?><?= $unread > 0 ? ' is-waiting' : '' ?>"
               href="<?= e(url('/admin/chat?' . http_build_query($rowQuery))) ?>"
               data-chat-open="<?= $cid ?>" data-chat-email="<?= e($email) ?>">
                <span class="ci-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($email, 0, 1))) ?></span>
                <span class="ci-body">
                    <span class="ci-top">
                        <span class="ci-email"><?= e($email) ?></span>
                        <span class="ci-id">#<?= $cid ?></span>
                        <?php if ($unread > 0): ?>
                            <span class="pill pill-warn ci-wait"><?= $unread ?> waiting</span>
                        <?php endif; ?>
                    </span>
                    <span class="ci-preview"><span class="ci-who"><?= e($who) ?>:</span> <?= e($preview) ?></span>
                    <span class="ci-meta">
                        <?php if (!empty($c['last_message_at'])): ?>
                            <span><?= e(tzdate('M j, g:i A', (string) $c['last_message_at'])) ?></span>
                        <?php endif; ?>
                        <?php if ($unread > 0 && !empty($c['oldest_unread_at'])): ?>
                            <span class="ci-since">waiting since <?= e(tzdate('M j, g:i A', (string) $c['oldest_unread_at'])) ?></span>
                        <?php endif; ?>
                    </span>
                </span>
            </a>
        <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
        <div class="ci-pages">
            <?php for ($p = 1; $p <= $pages; $p++): ?>
                <?php
                $pageQuery = $listQuery;
                unset($pageQuery['page']);
                if ($p > 1) { $pageQuery['page'] = $p; }
                ?>
                <a class="btn btn-sm <?= $p === $page ? '' : 'btn-outline' ?>"
                   href="<?= e(url('/admin/chat?' . http_build_query($pageQuery))) ?>"><?= $p ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
