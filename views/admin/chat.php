<?php
/**
 * Admin chat inbox.
 *
 * The chat tools (AI switch, training corpus, member messages,
 * questionnaires, mutes) live on /admin/chat/settings, so this page is only
 * conversations: the waiting queue first and the selected thread beside the
 * list so the operator can reply without leaving the page.
 */
$title = 'Conversations';
$sectionHub = 'chat'; require __DIR__ . '/partials/section_tabs.php';

$waitingCount = (int) ($waitingCount ?? 0);
$totalAll     = (int) ($totalAll ?? $total ?? 0);
$selectedId   = (int) ($selectedId ?? 0);
$selected     = $selected ?? null;
$queue        = (string) (($filterQueue ?? 'unread') === 'unread' ? 'unread' : 'all');

$baseKeep = [];
if ($filterQ !== '') { $baseKeep['q'] = $filterQ; }
if ($filterMode !== '') { $baseKeep['mode'] = $filterMode; }
$waitingUrl = url('/admin/chat?' . http_build_query(['queue' => 'unread'] + $baseKeep));
$allUrl     = url('/admin/chat?' . http_build_query(['queue' => 'all'] + $baseKeep));
?>

<section class="adm-section">
    <div class="adm-section-head">
        <h2>Conversations</h2>
        <p>
            <?php if ($waitingCount > 0): ?>
                <strong><?= $waitingCount ?></strong> waiting for a reply. Pick a conversation and answer it on the right.
            <?php else: ?>
                Nothing is waiting for a reply. Pick a conversation to read it and reply on the right.
            <?php endif; ?>
        </p>
        <div class="adm-section-aside ci-head-links">
            <a class="btn btn-sm btn-outline" href="<?= url('/admin/operator-tokens') ?>">Operator app &amp; devices</a>
        </div>
    </div>

    <div class="ci-toolbar">
        <nav class="ci-tabs" aria-label="Conversation filters">
            <a class="ci-tab<?= $queue === 'unread' ? ' active' : '' ?>" href="<?= e($waitingUrl) ?>"<?= $queue === 'unread' ? ' aria-current="page"' : '' ?>>
                Waiting for reply <span class="ci-count" id="ci-waiting-count"><?= $waitingCount ?></span>
            </a>
            <a class="ci-tab<?= $queue === 'all' ? ' active' : '' ?>" href="<?= e($allUrl) ?>"<?= $queue === 'all' ? ' aria-current="page"' : '' ?>>
                All conversations <span class="ci-count" id="ci-all-count"><?= $totalAll ?></span>
            </a>
        </nav>

        <form class="ci-search" method="get" action="<?= url('/admin/chat') ?>">
            <input type="hidden" name="queue" value="<?= e($queue) ?>">
            <?php if ($filterMode !== ''): ?><input type="hidden" name="mode" value="<?= e($filterMode) ?>"><?php endif; ?>
            <label class="ci-sr" for="ci-q">Search conversations</label>
            <input type="search" id="ci-q" name="q" value="<?= e($filterQ) ?>" placeholder="Search email or #id">
            <button type="submit" class="btn btn-sm">Search</button>
            <?php if ($filterQ !== '' || $filterMode !== ''): ?>
                <a class="btn btn-sm btn-outline" href="<?= e(url('/admin/chat?queue=' . $queue)) ?>">Clear</a>
            <?php endif; ?>
        </form>

        <details class="ci-new">
            <summary class="btn btn-sm btn-outline">+ New conversation</summary>
            <form class="ci-new-form" method="post" action="<?= url('/admin/chat/new') ?>">
                <?= csrf_field() ?>
                <label class="adm-field">
                    <span>Send to this user</span>
                    <input type="email" name="user_email" placeholder="user@example.com" required>
                </label>
                <label class="adm-field">
                    <span>Message</span>
                    <textarea name="message" rows="2" maxlength="2000" placeholder="Message to send…" required></textarea>
                </label>
                <div class="adm-field-actions">
                    <button type="submit" class="btn btn-sm">Send to this user</button>
                    <span class="muted">Starts the conversation if it does not exist yet.</span>
                </div>
            </form>
        </details>
    </div>

    <div class="ci-layout<?= $selectedId > 0 ? ' is-thread-open' : '' ?>" id="chat-inbox"
         data-selected="<?= $selectedId ?>"
         data-poll-base="<?= e(url('/admin/chat/inbox')) ?>"
         data-filter-q="<?= e($filterQ) ?>"
         data-filter-mode="<?= e($filterMode) ?>"
         data-queue="<?= e($queue) ?>"
         data-page="<?= (int) $page ?>">

        <aside class="ci-list-pane" aria-label="Conversations">
            <div id="ci-results">
                <?php require __DIR__ . '/partials/chat_inbox_results.php'; ?>
            </div>
        </aside>

        <section class="ci-thread-pane" aria-label="Selected conversation">
            <div class="ci-thread-bar">
                <button type="button" class="btn btn-sm btn-outline ci-back" id="ci-back">&larr; All chats</button>
                <span class="ci-thread-title" id="ci-thread-title"><?= $selected ? e((string) $selected['email']) . ' &middot; Chat #' . (int) $selected['id'] : '' ?></span>
            </div>
            <div class="ci-thread-empty" id="ci-thread-empty"<?= $selectedId > 0 ? ' hidden' : '' ?>>
                <p><strong>Select a conversation</strong></p>
                <p class="muted">Pick a chat on the left to read it and reply. Waiting chats are listed first.</p>
            </div>
            <iframe id="ci-frame" class="ci-frame" title="Conversation"
                    src="<?= $selectedId > 0 ? e(url('/admin/chat/' . $selectedId . '?embed=1')) : 'about:blank' ?>"<?= $selectedId > 0 ? '' : ' hidden' ?>></iframe>
        </section>
    </div>
</section>

<script nonce="<?= csp_nonce() ?>">
<?php // Inbox: load the selected thread in the right pane and keep the list fresh. ?>
(function () {
    var inbox = document.getElementById('chat-inbox');
    if (!inbox) { return; }
    var frame = document.getElementById('ci-frame');
    var empty = document.getElementById('ci-thread-empty');
    var results = document.getElementById('ci-results');
    var titleEl = document.getElementById('ci-thread-title');
    var pollBase = inbox.getAttribute('data-poll-base') || '';
    var baseUrl = <?= json_encode(url('/admin/chat')) ?>;
    var selected = parseInt(inbox.getAttribute('data-selected') || '0', 10) || 0;
    var q = inbox.getAttribute('data-filter-q') || '';
    var mode = inbox.getAttribute('data-filter-mode') || '';
    var queue = inbox.getAttribute('data-queue') || 'unread';
    var page = inbox.getAttribute('data-page') || '1';

    function queryParts(extra) {
        var parts = ['queue=' + encodeURIComponent(queue)];
        if (q) { parts.push('q=' + encodeURIComponent(q)); }
        if (mode) { parts.push('mode=' + encodeURIComponent(mode)); }
        if (page && page !== '1') { parts.push('page=' + encodeURIComponent(page)); }
        if (extra) {
            for (var k in extra) {
                if (Object.prototype.hasOwnProperty.call(extra, k)) {
                    parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(extra[k]));
                }
            }
        }
        return parts.join('&');
    }

    function setBadge(n) {
        var badge = document.getElementById('nav-chat-badge');
        if (badge) {
            badge.textContent = String(n);
            if (n > 0) { badge.removeAttribute('hidden'); } else { badge.setAttribute('hidden', ''); }
        }
        var wc = document.getElementById('ci-waiting-count');
        if (wc) { wc.textContent = String(n); }
    }

    function markActive() {
        var rows = results ? results.querySelectorAll('[data-chat-open]') : [];
        for (var i = 0; i < rows.length; i++) {
            var id = parseInt(rows[i].getAttribute('data-chat-open'), 10) || 0;
            rows[i].classList.toggle('is-active', id === selected && selected > 0);
        }
    }

    function applyTitle() {
        if (!titleEl) { return; }
        var row = results && selected > 0 ? results.querySelector('[data-chat-open="' + selected + '"]') : null;
        var email = row ? (row.getAttribute('data-chat-email') || '') : '';
        titleEl.textContent = selected > 0 ? (email ? email + ' \u2014 Chat #' + selected : 'Chat #' + selected) : '';
    }

    function refresh() {
        if (!pollBase || document.hidden) { return; }
        var url = pollBase + '?' + queryParts(selected > 0 ? { c: selected } : null);
        fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !d.ok) { return; }
                if (results && typeof d.html === 'string') { results.innerHTML = d.html; }
                setBadge(Number(d.waiting) || 0);
                var ac = document.getElementById('ci-all-count');
                if (ac) { ac.textContent = String(Number(d.total_all) || 0); }
                markActive();
                applyTitle();
            })
            .catch(function () {});
    }

    function openConversation(id) {
        selected = id;
        inbox.setAttribute('data-selected', String(id));
        inbox.classList.add('is-thread-open');
        if (frame) { frame.removeAttribute('hidden'); frame.src = baseUrl + '/' + id + '?embed=1'; }
        if (empty) { empty.setAttribute('hidden', ''); }
        markActive();
        applyTitle();
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', baseUrl + '?' + queryParts({ c: id }));
        }
    }

    if (results) {
        results.addEventListener('click', function (e) {
            var a = e.target && e.target.closest ? e.target.closest('[data-chat-open]') : null;
            if (!a) { return; }
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
            e.preventDefault();
            var id = parseInt(a.getAttribute('data-chat-open'), 10) || 0;
            if (id > 0) { openConversation(id); }
        });
    }

    var back = document.getElementById('ci-back');
    if (back) {
        back.addEventListener('click', function () {
            inbox.classList.remove('is-thread-open');
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', baseUrl + '?' + queryParts(null));
            }
        });
    }

    if (frame) {
        frame.addEventListener('load', function () {
            if (selected > 0 && frame.getAttribute('src') !== 'about:blank') { refresh(); }
        });
    }

    // The embedded thread tells us when a reply lands so the waiting badge
    // clears straight away instead of at the next poll.
    window.addEventListener('message', function (e) {
        if (e.origin !== window.location.origin) { return; }
        if (e.data && e.data.type === 'chat:sent') { refresh(); }
    });

    applyTitle();
    setInterval(refresh, 6000);
})();

<?php // Presence heartbeat: while this page is open the operator is marked online. ?>
(function () {
    var url = '<?= e(url('/admin/chat/heartbeat')) ?>';
    var csrf = document.querySelector('input[name="_token"]');
    function beat() {
        var body = new FormData();
        if (csrf) { body.append('_token', csrf.value); }
        fetch(url, { method: 'POST', body: body }).catch(function () {});
    }
    beat();
    setInterval(beat, 60000);
})();
</script>
