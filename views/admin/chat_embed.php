<?php
/**
 * The conversation thread rendered for the inbox's right-hand iframe
 * (/admin/chat/{id}?embed=1). No admin chrome: just the chat client, its
 * styles and chat.js, filling the frame.
 */
$embedTitle = 'Chat #' . (int) $conversation['id'];
$embedFlash = \App\Core\Flash::all();
\App\Core\Flash::clear();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(\App\Core\Csrf::token()) ?>">
    <title><?= e($embedTitle) ?></title>
    <link rel="stylesheet" href="<?= e(asset_url('/assets/css/fonts.css')) ?>">
    <style nonce="<?= csp_nonce() ?>">
    <?= \App\Models\Theme::css(\App\Models\Theme::SCOPE_ADMIN) ?>
    <?= \App\Models\Theme::cssLayout(\App\Models\Theme::SCOPE_ADMIN) ?>
    </style>
    <link rel="stylesheet" href="<?= e(asset_url('/assets/css/admin.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('/assets/css/chat.css')) ?>">
</head>
<body class="admin-theme site-compact chat-embed" data-base="<?= e(config('app.base_path')) ?>">
<div class="chat-embed-wrap">
    <?php if (!empty($embedFlash)): ?>
        <div class="chat-embed-flash" role="status">
            <?php foreach ($embedFlash as $type => $messages): ?>
                <?php foreach ((array) $messages as $message): ?>
                    <p class="flash flash-<?= e((string) $type) ?>"><?= e((string) $message) ?></p>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php require __DIR__ . '/chat_show.php'; ?>
</div>
<script nonce="<?= csp_nonce() ?>" src="<?= e(asset_url('/assets/js/chat.js')) ?>" defer></script>
<script nonce="<?= csp_nonce() ?>">
(function () {
    // Tell the inbox when a reply was sent so the waiting badge clears at
    // once; focus the composer on wide screens (not on phones, where that
    // would pop the keyboard the moment a chat is opened).
    document.addEventListener('chat:sent', function () {
        if (window.parent && window.parent !== window) {
            window.parent.postMessage({ type: 'chat:sent' }, window.location.origin);
        }
    });
    document.addEventListener('DOMContentLoaded', function () {
        if (window.innerWidth > 700) {
            var input = document.getElementById('reply-text');
            if (input) { input.focus(); }
        }
    });
})();
</script>
</body>
</html>
