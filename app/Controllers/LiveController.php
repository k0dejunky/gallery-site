<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\RateLimiter;
use App\Core\Database;
use App\Models\AuditLog;
use App\Core\MediaQuery;
use App\Models\LiveSession;
use App\Models\LiveShow;
use App\Models\OperatorToken;

/**
 * Live video streaming.
 *
 *  - POST /webhooks/live/auth   MediaMTX auth webhook (publish = stream key,
 *                               read = signed playback token). CSRF-exempt.
 *  - POST /live/start           operator app issues a one-time RTMP stream key.
 *  - POST /live/stop            operator ends the broadcast.
 *  - GET  /live                 member player page (login + subscription).
 *  - GET  /live/status          JSON live/offline for badges.
 */
class LiveController extends Controller
{
    private const MEDIAMTX_API = 'http://127.0.0.1:9997';

    /** MediaMTX auth webhook: validate publish (stream key) or read (token). */
    public function auth(): void
    {
        $data   = json_decode($this->rawBody(), true);
        $action = (string) ($data['action'] ?? '');
        $path   = (string) ($data['path'] ?? '');
        $query  = (string) ($data['query'] ?? '');

        if ($action === 'publish') {
            // The stream key alone is NOT enough. The key is the HLS
            // playback path, so it is in every member's hands - a member
            // could otherwise push their own video into the operator's
            // path, and the recording is imported into a paid gallery and
            // auto-posted to social media. Publishing needs a second
            // secret that only the operator app ever sees.
            $streamKey = strtok($path, '/') ?: '';
            $publishSecret = MediaQuery::value($query, 'publish');

            if ($streamKey !== '' && LiveSession::validPublishSecret($streamKey, $publishSecret)) {
                LiveSession::markLive($streamKey);
                http_response_code(200);
                echo 'ok';
                return;
            }
            http_response_code(401);
            echo 'denied';
            return;
        }

        if ($action === 'read') {
            // The server's own recorder (loopback) authenticates as the
            // internal 'rec' reader (RTSP) or via ?rec=1&recpass= (HLS) so it
            // can capture the stream; member reads use a signed playback token.
            if ($this->validRecorder($data)) {
                http_response_code(200);
                echo 'ok';
                return;
            }

            $streamKey = strtok($path, '/') ?: '';
            if (MediaQuery::value($query, 'rec') === '1'
                && MediaQuery::value($query, 'recpass') !== ''
                && hash_equals(
                    hash('sha256', (string) env_value('GALLERY_MEDIA_KEY', '')),
                    MediaQuery::value($query, 'recpass')
                )) {
                http_response_code(200);
                echo 'ok';
                return;
            }

            $token = MediaQuery::value($query, 't');
            if ($streamKey !== '' && $token !== '' && LiveSession::validPlaybackToken($streamKey, $token)) {
                http_response_code(200);
                echo 'ok';
                return;
            }
            http_response_code(401);
            echo 'denied';
            return;
        }

        http_response_code(401);
        echo 'denied';
    }

    /**
     * Operator app: open a broadcast session. Returns the RTMP URL + one-time
     * stream key. Only one broadcast can be active at a time.
     */
    public function start(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }

        $active = LiveSession::active();
        if ($active !== null) {
            // The previous session may be stale: 'pending' (created but never
            // published), or the operator's own earlier broadcast whose RTMP
            // connection is still lingering in MediaMTX (app backgrounded /
            // killed without /live/stop). Either way, when it is the same
            // operator we close the old path and start fresh. Only a
            // genuinely-live stream from a *different* account is blocked.
            $sameOperator = (int) $active['created_by'] === (int) $operator['created_by'];
            if (!$sameOperator) {
                $status        = LiveSession::status();
                $genuinelyLive = $status['live'] && $status['session_id'] === (int) $active['id'];
                if ($genuinelyLive) {
                    $this->json(['ok' => false, 'error' => 'A live stream is already active. Stop it first.']);
                    return;
                }
            }

            LiveSession::closeAllPaths();
            LiveSession::markEnded((int) $active['id']);
        }

        $rawKey        = bin2hex(random_bytes(24));
        $rawPublishKey = bin2hex(random_bytes(24));
        LiveSession::create($rawKey, (int) $operator['created_by'], $rawPublishKey);

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            $host = parse_url((string) env_value('APP_URL', ''), PHP_URL_HOST) ?: '127.0.0.1';
        }

        $this->json([
            'ok'         => true,
            // The publish secret travels in the URL, because MediaMTX passes
            // the publish query string to the auth webhook. The url is built
            // by LiveSession::rtmpUrl(), which percent-encodes the query so
            // it survives the app's URL parser as a QUERY and not as part of
            // the play path.
            'rtmp_url'   => LiveSession::rtmpUrl($host, $rawKey, $rawPublishKey),
            'stream_key' => $rawKey,
        ]);
    }

    /** Operator app: end the broadcast (saving the recording into a gallery). */
    public function stop(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }

        // Import the recording first (the .ts file is finalized once it exists).
        // The app derives the key from the RTMP url it was given, so it
        // arrives url-encoded with the publish secret attached.
        $streamKey = LiveSession::rawKeyFromUrl((string) $this->request->post('stream_key', ''));
        if ($streamKey !== '') {
            $galleryId = \App\Models\LiveRecording::finalize($streamKey);
            if ($galleryId !== null) {
                error_log('[live] recording saved to gallery #' . $galleryId);
            }
        }

        $active = LiveSession::active();
        if ($active !== null) {
            LiveSession::markEnded((int) $active['id']);
        }

        // Force-disconnect the publisher so MediaMTX drops the path (a phone
        // whose RTMP connection survives the app's stop can otherwise keep the
        // stream 'live' and block the next broadcast).
        LiveSession::closeAllPaths();

        $this->json(['ok' => true]);
    }

    /** Member player page (login + subscription) with the live group chat. */
    public function page(): void
    {
        Auth::requireLogin();
        Auth::requireSubscription();

        $this->view('live', $this->liveState() + ['title' => 'Live', 'noindex' => true]);
    }

    /** JSON live state (player URL + token + chat) polled by the /live page so
     *  the player/chat appear the moment a broadcast starts. */
    public function state(): void
    {
        Auth::requireLogin();
        Auth::requireSubscription();

        // ?chat_since=N asks only for live-chat rows newer than N (the polling
        // fallback hands us the latest id it already rendered); without it the
        // initial page load still gets the last up-to-200 messages.
        $rawSince = $this->request->query('chat_since', null);
        $chatSince = ($rawSince === null || $rawSince === '' || !is_scalar($rawSince))
            ? -1
            : max(0, (int) $rawSince);

        $this->json(['ok' => true] + $this->liveState($chatSince));
    }

    /**
     * Live state for the member page: player URL/token + recent chat rows.
     * $chatSince < 0 returns the initial up-to-200 messages; >= 0 returns only
     * rows newer than that id (used by the incremental polling fallback).
     */
    private function liveState(int $chatSince = -1): array
    {
        $status = LiveSession::status();

        $chatMessages = [];
        $chatLatest   = 0;
        if ($status['live'] && $status['session_id'] !== null) {
            $sid = (int) $status['session_id'];
            $chatLatest = (int) Database::run(
                'SELECT COALESCE(MAX(id), 0) FROM live_chat_messages WHERE session_id = ?',
                [$sid]
            )->fetchColumn();
            $chatMessages = $chatSince >= 0
                ? self::chatRows($sid, $chatSince)
                : self::chatRows($sid, max(0, $chatLatest - 200));
        }

        return [
            'live'         => $status['live'],
            'since'        => $status['since'],
            'viewers'      => $status['viewers'],
            'paused'       => (bool) ($status['paused'] ?? false),
            'streamKey'    => $status['stream_key'],
            'token'        => $status['live'] && $status['stream_key'] !== null
                ? LiveSession::playbackToken((string) $status['stream_key'], (int) Auth::user()['id'])
                : '',
            'chatLatest'   => $chatLatest,
            'chatMessages' => $chatMessages,
            // The show the countdown banner counts down to. The start time
            // is absolute and in UTC, so every device - in any timezone -
            // counts down to the same instant.
            'nextShow'     => LiveShow::toApi(LiveShow::next()),
            'serverTime'   => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** Live/offline status JSON (drives badges on the dashboard + chat). */
    public function status(): void
    {
        $status = LiveSession::status();
        $this->json([
            'ok'      => true,
            'live'    => $status['live'],
            'since'   => $status['since'],
            'viewers' => $status['viewers'],
            'paused'  => (bool) ($status['paused'] ?? false),
        ]);
    }

    /** Operator pauses the broadcast without ending it (viewers see a message). */
    public function pause(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }
        $active = LiveSession::active();
        if ($active !== null) {
            Database::run(
                'UPDATE live_sessions SET paused_at = COALESCE(paused_at, CURRENT_TIMESTAMP) WHERE id = ?',
                [(int) $active['id']]
            );
        }
        $this->json(['ok' => true]);
    }

    /** Operator resumes a paused broadcast. */
    public function resume(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }
        $active = LiveSession::active();
        if ($active !== null) {
            Database::run(
                'UPDATE live_sessions SET paused_at = NULL WHERE id = ?',
                [(int) $active['id']]
            );
        }
        $this->json(['ok' => true]);
    }

    /**
     * Operator: the shows that are still ahead.
     *
     * The app shows this list in its schedule screen. The start times come
     * back as UTC so the operator's device and the member page agree on
     * when the show is.
     */
    public function shows(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }

        LiveShow::closeFinished();

        $shows = [];
        foreach (LiveShow::upcoming(20) as $show) {
            $api = LiveShow::toApi($show);
            if ($api !== null) {
                $shows[] = $api;
            }
        }

        $this->json([
            'ok'     => true,
            'shows'  => $shows,
            'next'   => LiveShow::toApi(LiveShow::next()),
            'server' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /**
     * Operator: schedule a show.
     *
     * The start time is typed in the site's display timezone and stored in
     * UTC, so the countdown on every device counts down to the same
     * instant. The operator still presses Go Live themselves when the
     * show is actually starting.
     */
    public function scheduleShow(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }

        $title = trim((string) $this->request->post('title', ''));
        if ($title === '') {
            $this->json(['ok' => false, 'error' => 'Give the show a title.']);
            return;
        }
        if (mb_strlen($title) > LiveShow::MAX_TITLE) {
            $this->json(['ok' => false, 'error' => 'The title is too long.']);
            return;
        }

        $description = trim((string) $this->request->post('description', ''));
        if (mb_strlen($description) > LiveShow::MAX_DESCRIPTION) {
            $description = mb_substr($description, 0, LiveShow::MAX_DESCRIPTION);
        }

        $duration = (int) $this->request->post('duration', LiveShow::DEFAULT_DURATION);
        $duration = max(1, min(LiveShow::MAX_DURATION, $duration));

        // The time the operator typed, in the site's timezone. The model
        // converts it to UTC, so the countdown is the same on every device.
        $startsAt = (string) $this->request->post('starts_at', '');
        if (LiveShow::normaliseStart($startsAt, site_timezone()) === null) {
            $this->json(['ok' => false, 'error' => 'Pick a start time in the future.']);
            return;
        }

        $id = LiveShow::create(
            $title,
            $startsAt,
            (int) $operator['created_by'],
            $description !== '' ? $description : null,
            $duration
        );

        AuditLog::record((int) $operator['created_by'], 'create', 'live_show', $id, 'Scheduled a live show', null, [
            'title'     => $title,
            'starts_at' => $startsAt,
        ]);

        $this->json(['ok' => true, 'show' => LiveShow::toApi(LiveShow::find($id))]);
    }

    /** Operator: cancel a scheduled show. */
    public function cancelShow(): void
    {
        $operator = $this->operator();
        if ($operator === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'A valid operator token is required.']);
            return;
        }

        $id      = (int) $this->request->post('id', 0);
        $show    = $id > 0 ? LiveShow::find($id) : null;
        if ($show === null) {
            $this->json(['ok' => false, 'error' => 'That show was not found.']);
            return;
        }
        if (!LiveShow::cancel($id)) {
            $this->json(['ok' => false, 'error' => 'That show has already started.']);
            return;
        }

        AuditLog::record((int) $operator['created_by'], 'update', 'live_show', $id, 'Cancelled a live show', null, [
            'title' => (string) ($show['title'] ?? ''),
        ]);

        $this->json(['ok' => true]);
    }

    /** Member sends a message to the live group chat. */
    public function chatSend(): void
    {
        $user = $this->liveChatUser();
        if ($user === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'Not authorised to send live chat.']);
            return;
        }
        $userId = (int) $user['id'];

        // The live chat had NO rate limit at all: a member could post
        // unlimited messages, and there is no moderation queue for them
        // either - live_chat_messages has no admin screen.
        if (!RateLimiter::allow(['live_chat_send:' . $userId], 30, 60)) {
            http_response_code(429);
            $this->json(['ok' => false, 'error' => 'Slow down a moment.']);
            return;
        }

        $status = LiveSession::status();
        if (!$status['live'] || $status['session_id'] === null) {
            $this->json(['ok' => false, 'error' => 'No live stream is active right now.']);
            return;
        }

        $message = trim((string) $this->request->post('message', ''));
        if ($message === '' || mb_strlen($message) > 500) {
            $this->json(['ok' => false, 'error' => 'Message must be 1–500 characters.']);
            return;
        }

        $senderRole = \App\Core\Auth::isAdminRole($user) ? 'operator' : 'user';

        // Moderation applies to members only: mutes and the site-wide word
        // filter never block the operator's own replies.
        if ($senderRole === 'user') {
            $mutedUntil = (string) ($user['chat_muted_until'] ?? '');
            if ($mutedUntil !== '' && $mutedUntil > gmdate('Y-m-d H:i:s')) {
                $this->json([
                    'ok'    => false,
                    'error' => 'You are muted from live chat until ' . tzdate('Y-m-d H:i', $mutedUntil) . ' (site time).',
                ]);
                return;
            }

            $lower = mb_strtolower($message);
            foreach (\App\Core\ChatSettings::liveChatFilters() as $word) {
                if (mb_strpos($lower, $word) !== false) {
                    $this->json(['ok' => false, 'error' => 'Your message was blocked by the live-chat word filter.']);
                    return;
                }
            }
        }

        Database::run(
            'INSERT INTO live_chat_messages (session_id, user_id, sender_role, message, created_at) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)',
            [
                (int) $status['session_id'],
                $userId,
                $senderRole,
                $message,
            ]
        );
        $id = (int) Database::connection()->lastInsertId();

        \App\Core\Cache::bump('chat');

        // Return the stored row in the same shape the hub and poll broadcast,
        // so the sender can append its own bubble immediately instead of
        // waiting for the next realtime tick.
        $row = Database::run(
            'SELECT m.id, m.user_id, m.sender_role, m.message, m.created_at, u.email
             FROM live_chat_messages m
             JOIN users u ON u.id = m.user_id
             WHERE m.id = ? LIMIT 1',
            [$id]
        )->fetch();

        $this->json([
            'ok'      => true,
            'id'      => $id,
            'message' => $row !== false ? self::mapChatRow($row) : null,
        ]);
    }

    /** The current chat participant: a logged-in member, or the operator app
     *  (Bearer shared key / operator token), attributed to the admin account. */
    private function liveChatUser(): ?array
    {
        $member = Auth::user();
        if ($member !== null) {
            return $member;
        }

        $operator = $this->operator();
        if ($operator !== null) {
            $admin = Database::run(
                'SELECT id, role, chat_muted_until FROM users WHERE id = ? LIMIT 1',
                [(int) $operator['created_by']]
            )->fetch();
            if ($admin !== false) {
                return $admin;
            }
        }

        return null;
    }

    /** SSE long-poll of the live group chat. */
    public function chatStream(): void
    {
        if ($this->liveChatUser() === null) {
            http_response_code(403);
            return;
        }

        $since  = max(0, (int) $this->request->query('since', 0));
        $status = LiveSession::status();

        start_sse();
        session_write_close();

        if (!$status['live'] || $status['session_id'] === null) {
            echo "data: {\"ok\":true,\"messages\":[],\"latestId\":0}\n\n";
            echo "retry: 3000\n\n";
            flush();
            exit;
        }

        $sid      = (int) $status['session_id'];
        $latestId = (int) Database::run(
            'SELECT COALESCE(MAX(id), 0) FROM live_chat_messages WHERE session_id = ?',
            [$sid]
        )->fetchColumn();

        $rows = self::chatRows($sid, $since);
        if ($rows !== []) {
            $this->sse($rows, $latestId);
            flush();
            $since = $latestId;
        }

        $start = time();
        // Short window: Apache/mod_proxy_fcgi buffers SSE and flushes on
        // completion, so a ~5s loop delivers chat messages in quick bursts
        // instead of the 30s the member chat uses.
        while (time() - $start < 5) {
            $headId = (int) Database::run(
                'SELECT COALESCE(MAX(id), 0) FROM live_chat_messages WHERE session_id = ?',
                [$sid]
            )->fetchColumn();
            if ($headId > $since) {
                $rows = self::chatRows($sid, $since);
                if ($rows !== []) {
                    $this->sse($rows, $headId);
                    flush();
                    $since = $headId;
                    continue;
                }
            }

            // Heartbeat so proxies don't kill the connection.
            echo ": ping\n\n";
            flush();
            sleep(1);
        }
    }

    /** Chat rows for a session newer than $since, with the sender's name. */
    /**
     * A cheap, immediate read of the live chat since an id.
     *
     * The SSE endpoint above holds a worker for ~5 seconds; on the operator
     * side that made a member message take up to ~9 seconds to appear (5 s
     * window + the 4 s pause between windows). This endpoint answers at once
     * and is polled once a second by the operator app. The member page keeps
     * its state/SSE path.
     */
    public function chatPoll(): void
    {
        $user = $this->liveChatUser();
        if ($user === null) {
            http_response_code(403);
            $this->json(['ok' => false, 'error' => 'Not authorised to read live chat.']);
            return;
        }

        if (!RateLimiter::allow(['live_chat_poll:' . (int) $user['id']], 120, 60)) {
            http_response_code(429);
            $this->json(['ok' => false, 'error' => 'Slow down a moment.']);
            return;
        }

        $since  = max(0, (int) $this->request->query('since', 0));
        $status = LiveSession::status();
        if (!$status['live'] || $status['session_id'] === null) {
            $this->json(['ok' => true, 'messages' => [], 'latestId' => 0]);
            return;
        }

        $sid      = (int) $status['session_id'];
        $latestId = (int) Database::run(
            'SELECT COALESCE(MAX(id), 0) FROM live_chat_messages WHERE session_id = ?',
            [$sid]
        )->fetchColumn();

        $this->json([
            'ok'       => true,
            'messages' => self::chatRows($sid, $since),
            'latestId' => $latestId,
        ]);
    }

    /**
     * Chat rows for a session newer than $since, with the sender's display
     * name. Public static so the realtime hub reuses the exact query and
     * mapping the HTTP endpoints use (same columns, same name rule).
     */
    public static function chatRows(int $sessionId, int $since): array
    {
        $rows = Database::run(
            'SELECT m.id, m.user_id, m.sender_role, m.message, m.created_at, u.email
             FROM live_chat_messages m
             JOIN users u ON u.id = m.user_id
             WHERE m.session_id = ? AND m.id > ?
             ORDER BY m.id ASC LIMIT 200',
            [$sessionId, $since]
        )->fetchAll();

        foreach ($rows as &$r) {
            $r = self::mapChatRow($r);
        }
        unset($r);

        return $rows;
    }

    /** Add the public display name to one live-chat row (shared with the hub). */
    public static function mapChatRow(array $r): array
    {
        $name = (string) ($r['email'] ?? 'member');
        $r['name'] = ($r['sender_role'] ?? '') === 'operator'
            ? 'Operator'
            : (strpos($name, '@') !== false ? substr($name, 0, (int) strpos($name, '@')) : $name);

        return $r;
    }

    private function sse(array $rows, int $latestId): void
    {
        echo 'data: ' . json_encode(['ok' => true, 'messages' => $rows, 'latestId' => $latestId], JSON_UNESCAPED_SLASHES) . "\n\n";
    }

    /** Resolve the current operator from a Bearer token: a per-device operator
     *  token, or (for migration) the legacy shared GALLERY_CHAT_KEY, in which
     *  case the session is attributed to the first admin account. */
    private function operator(): ?array
    {
        $given = trim((string) $this->request->header('Authorization', ''));
        if (stripos($given, 'bearer ') === 0) {
            $given = trim(substr($given, 7));
        }
        if ($given === '') {
            return null;
        }

        $token = OperatorToken::authenticate($given);
        if ($token !== null) {
            return ['created_by' => (int) $token['created_by']];
        }

        // The legacy shared key (GALLERY_CHAT_KEY) is for the CHAT only. It
        // used to be accepted here too, which meant a key that is
        // distributed to every operator's phone could start and stop the
        // broadcast - and the recording of that broadcast is imported into a
        // paid gallery and auto-posted to social media. Live control needs a
        // DEVICE token, so a leaked shared key cannot take the stream.

        return null;
    }

    /** Read the raw request body (JSON). */

    /**
     * Whether the auth webhook call is from the server's own ffmpeg recorder
     * (user 'rec' + password = sha256 of GALLERY_MEDIA_KEY). Only allowed for
     * reads; the recorder runs on this box and captures the live stream.
     */
    private function validRecorder(array $data): bool
    {
        if ((string) ($data['user'] ?? '') !== 'rec') {
            return false;
        }
        $secret = (string) env_value('GALLERY_MEDIA_KEY', '');
        if ($secret === '') {
            return false;
        }

        return hash_equals(hash('sha256', $secret), (string) ($data['password'] ?? ''));
    }
}