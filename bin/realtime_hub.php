<?php

declare(strict_types=1);

use App\Controllers\LiveController;
use App\Core\ChatSettings;
use App\Core\Database;
use App\Core\Heartbeat;
use App\Core\Realtime;
use App\Models\ChatMessage;
use App\Models\LiveSession;
use App\Models\LiveShow;

/**
 * Realtime SSE hub.
 *
 * One long-running PHP CLI process pushes chat, admin-chat and live-page
 * updates over Server-Sent Events to many concurrent browser connections.
 * It exists so the web pages never pin a PHP-FPM worker per viewer for a
 * long-lived SSE response: Apache reverse-proxies /gallery/realtime/stream to
 * this process (config/gallery-alias.conf), and browsers authenticate with a
 * short-lived signed token (App\Core\Realtime, GET /realtime/token).
 *
 * Transport: a single stream_select loop. Sockets are non-blocking with a
 * per-client output buffer; slow or broken clients are dropped. With no
 * clients connected the loop blocks in stream_select and performs NO database
 * queries. While clients are connected, updates are pushed roughly every
 * 200 ms, with queries batched per conversation / scope per tick.
 *
 * Run as www-data via config/gallery-realtime.service. A file lock prevents
 * two instances; the realtime heartbeat keeps the watchdog informed.
 */

require __DIR__ . '/../app/bootstrap.php';

final class RealtimeHub
{
    private const MAX_HEADER_BYTES = 8192;
    private const MAX_CLIENTS = 2000;
    private const MAX_OUT_BUFFER = 262144;
    private const TICK_INTERVAL = 0.2;

    /** @var array<int, array<string, mixed>> keyed by (int) stream resource id */
    private array $clients = [];
    /** @var resource|null */
    private $server = null;
    private bool $running = true;
    private float $lastTick = 0.0;
    private float $lastHeartbeat = 0.0;
    private float $lastOperatorOnline = 0.0;
    private float $lastNextShowAt = 0.0;
    /** @var array<string, mixed>|null */
    private ?array $nextShowCache = null;
    /** @var array<string, float> */
    private array $errorLogAt = [];
    private string $logFile = '';
    private int $port = 8765;
    /** @var resource|null */
    private $lockHandle = null;

    public function __construct(int $port)
    {
        $this->port = $port;
        $logDir = dirname(__DIR__) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $this->logFile = $logDir . '/realtime.log';
    }

    public function run(): int
    {
        $logDir = dirname($this->logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $lock = @fopen($logDir . '/realtime.lock', 'c');
        if ($lock === false) {
            fwrite(STDERR, "realtime_hub: cannot open lock file\n");
            return 1;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            // Another hub is already running (systemd restart overlap or a
            // manual duplicate). Exit 0 so the service manager does not loop.
            fclose($lock);
            return 0;
        }
        $this->lockHandle = $lock;

        $context = stream_context_create(['socket' => ['backlog' => 511]]);
        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server(
            'tcp://127.0.0.1:' . $this->port,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context
        );
        if ($server === false) {
            $this->log('ERROR cannot listen on 127.0.0.1:' . $this->port . ': ' . $errstr . ' (' . $errno . ')');
            $this->releaseLock();
            return 1;
        }
        stream_set_blocking($server, false);
        $this->server = $server;

        $this->installSignals();
        Heartbeat::touch('realtime');
        $this->lastHeartbeat = microtime(true);
        $this->lastTick = microtime(true);
        $this->log('started on 127.0.0.1:' . $this->port . ' pid=' . getmypid());

        $this->loop();

        foreach (array_keys($this->clients) as $rid) {
            $this->closeClient((int) $rid);
        }
        @fclose($server);
        $this->server = null;
        $this->log('stopped');
        $this->releaseLock();

        return 0;
    }

    private function installSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
        $self = $this;
        $stop = static function () use ($self): void {
            $self->running = false;
        };
        @pcntl_signal(SIGTERM, $stop);
        @pcntl_signal(SIGINT, $stop);
    }

    private function releaseLock(): void
    {
        if ($this->lockHandle !== null) {
            @flock($this->lockHandle, LOCK_UN);
            @fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    private function loop(): void
    {
        while ($this->running) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            $now = microtime(true);

            if ($now - $this->lastHeartbeat >= 1.0) {
                Heartbeat::touch('realtime');
                $this->lastHeartbeat = $now;
            }

            if ($this->clients !== [] && ($now - $this->lastTick) >= self::TICK_INTERVAL) {
                $this->lastTick = $now;
                $this->tick($now);
            }

            $read = [];
            $write = [];
            $hasStream = false;
            foreach ($this->clients as $client) {
                if ($client['state'] !== 'closing') {
                    $read[] = $client['sock'];
                    if ($client['state'] === 'stream') {
                        $hasStream = true;
                    }
                }
                if ($client['out'] !== '') {
                    $write[] = $client['sock'];
                }
            }
            $read[] = $this->server;

            if ($hasStream) {
                $timeout = self::TICK_INTERVAL - (microtime(true) - $this->lastTick);
                if ($timeout < 0.01) {
                    $timeout = 0.01;
                } elseif ($timeout > self::TICK_INTERVAL) {
                    $timeout = self::TICK_INTERVAL;
                }
            } elseif ($this->clients !== []) {
                $timeout = 0.1;
            } else {
                // Idle: sleep until a connection arrives (heartbeat is touched
                // at least once per second).
                $timeout = 1.0;
            }

            $except = [];
            $sec = (int) floor($timeout);
            $usec = (int) round(($timeout - $sec) * 1000000);
            if ($usec >= 1000000) {
                $sec++;
                $usec -= 1000000;
            }

            $changed = @stream_select($read, $write, $except, $sec, $usec);
            if ($changed === false) {
                if (!$this->running) {
                    break;
                }
                // Interrupted by a signal or a transient select failure: never
                // spin hot.
                usleep(10000);
                continue;
            }
            if ($changed === 0) {
                continue;
            }

            foreach ($read as $sock) {
                if ((int) $sock === (int) $this->server) {
                    $this->acceptClients();
                    continue;
                }
                $rid = (int) $sock;
                if (isset($this->clients[$rid]) && $this->clients[$rid]['state'] !== 'closing') {
                    $this->readClient($rid);
                }
            }

            foreach ($write as $sock) {
                $rid = (int) $sock;
                if (isset($this->clients[$rid])) {
                    $this->flushClient($rid);
                }
            }
        }
    }

    private function acceptClients(): void
    {
        while (true) {
            $peer = '';
            $sock = @stream_socket_accept($this->server, 0, $peer);
            if ($sock === false) {
                break;
            }
            stream_set_blocking($sock, false);
            @stream_set_read_buffer($sock, 0);
            @stream_set_write_buffer($sock, 0);

            $rid = (int) $sock;
            if (isset($this->clients[$rid]) || count($this->clients) >= self::MAX_CLIENTS) {
                @fwrite($sock, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                @fclose($sock);
                continue;
            }

            $now = microtime(true);
            $this->clients[$rid] = [
                'sock'          => $sock,
                'in'            => '',
                'out'           => '',
                'state'         => 'headers',
                'closing'       => false,
                'connectedAt'   => $now,
                'lastOutAt'     => $now,
                'scope'         => '',
                'uid'           => 0,
                'cid'           => 0,
                'cursor'        => 0,
                'chatSince'     => null,
                'initialized'   => false,
                'lastTyping'    => null,
                'lastRead'      => null,
                'lastMode'      => null,
                'lastSessionId' => null,
                'token'         => '',
                'tokenKey'      => null,
                'lastLiveState' => null,
                'lastEmitAt'    => 0.0,
            ];
        }
    }

    private function readClient(int $rid): void
    {
        if (!isset($this->clients[$rid])) {
            return;
        }
        $sock = $this->clients[$rid]['sock'];
        $data = @fread($sock, 8192);
        if ($data === false) {
            $this->closeClient($rid);
            return;
        }
        if ($data === '') {
            $meta = @stream_get_meta_data($sock);
            if ((!empty($meta['eof'])) || feof($sock)) {
                $this->closeClient($rid);
            }
            return;
        }

        if ($this->clients[$rid]['state'] !== 'headers') {
            // Stream clients have nothing more to send; ignore bodies/frames.
            return;
        }

        $this->clients[$rid]['in'] .= $data;
        $buffer = $this->clients[$rid]['in'];
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false) {
            $end = strpos($buffer, "\n\n");
        }
        if ($end === false) {
            if (strlen($buffer) > self::MAX_HEADER_BYTES) {
                $this->clients[$rid]['in'] = '';
                $this->respond($rid, 431, 'Request Header Fields Too Large', '{"ok":false,"error":"Request headers too large."}');
            }
            return;
        }

        $head = substr($buffer, 0, $end);
        $this->clients[$rid]['in'] = ''; // request bodies are ignored
        if (strlen($head) > self::MAX_HEADER_BYTES) {
            $this->respond($rid, 431, 'Request Header Fields Too Large', '{"ok":false,"error":"Request headers too large."}');
            return;
        }
        $this->handleRequest($rid, $head);
    }

    private function handleRequest(int $rid, string $head): void
    {
        $lines = preg_split('/\r?\n/', $head);
        if ($lines === false || $lines === []) {
            $this->respond($rid, 400, 'Bad Request', '{"ok":false}');
            return;
        }
        $requestLine = (string) array_shift($lines);
        $parts = explode(' ', $requestLine);
        if (count($parts) < 2) {
            $this->respond($rid, 400, 'Bad Request', '{"ok":false}');
            return;
        }

        $method = strtoupper($parts[0]);
        $target = $parts[1];
        $path = (string) (parse_url($target, PHP_URL_PATH) ?? '/');
        $query = [];
        $queryString = parse_url($target, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $query);
        }

        if ($path === '/health') {
            if ($method !== 'GET') {
                $this->respond($rid, 405, 'Method Not Allowed', '{"ok":false}');
                return;
            }
            $this->respond($rid, 200, 'OK', '{"ok":true}');
            return;
        }

        if ($path === '/stream') {
            if ($method !== 'GET') {
                $this->respond($rid, 405, 'Method Not Allowed', '{"ok":false,"error":"Method not allowed."}');
                return;
            }
            $token = isset($query['token']) && is_string($query['token']) ? $query['token'] : '';
            $claims = $token !== '' ? Realtime::verifyToken($token) : null;
            if ($claims === null) {
                $this->respond($rid, 401, 'Unauthorized', '{"ok":false,"error":"Invalid or expired realtime token."}');
                return;
            }
            $this->openStream($rid, $claims, $query);
            return;
        }

        $this->respond($rid, 404, 'Not Found', '{"ok":false,"error":"Not found."}');
    }

    private function openStream(int $rid, array $claims, array $query): void
    {
        if (!isset($this->clients[$rid])) {
            return;
        }
        $scope = (string) $claims['scope'];
        $since = (isset($query['since']) && is_scalar($query['since']))
            ? max(0, (int) $query['since'])
            : 0;
        $chatSince = null;
        if (array_key_exists('chat_since', $query) && is_scalar($query['chat_since']) && $query['chat_since'] !== '') {
            $chatSince = max(0, (int) $query['chat_since']);
        }

        $this->clients[$rid]['state'] = 'stream';
        $this->clients[$rid]['in'] = '';
        $this->clients[$rid]['scope'] = $scope;
        $this->clients[$rid]['uid'] = (int) $claims['uid'];
        $this->clients[$rid]['cid'] = (int) ($claims['cid'] ?? 0);
        $this->clients[$rid]['cursor'] = $since;
        $this->clients[$rid]['chatSince'] = $chatSince;

        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: text/event-stream\r\n"
            . "Cache-Control: no-cache\r\n"
            . "Connection: keep-alive\r\n"
            . "X-Accel-Buffering: no\r\n"
            . "\r\n"
            . "retry: 2000\n\n";
        $this->queue($rid, $headers);

        if ($scope === 'admin_chat' && isset($this->clients[$rid])) {
            try {
                ChatSettings::markOperatorOnline();
                $this->lastOperatorOnline = microtime(true);
            } catch (\Throwable $e) {
                $this->logError('operator online on connect: ' . $e->getMessage());
            }
        }
    }

    private function respond(int $rid, int $status, string $reason, string $body, string $contentType = 'application/json'): void
    {
        if (!isset($this->clients[$rid])) {
            return;
        }
        $response = 'HTTP/1.1 ' . $status . ' ' . $reason . "\r\n"
            . 'Content-Type: ' . $contentType . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . 'Cache-Control: no-store' . "\r\n"
            . 'Connection: close' . "\r\n\r\n"
            . $body;
        $this->clients[$rid]['state'] = 'closing';
        $this->clients[$rid]['closing'] = true;
        $this->clients[$rid]['in'] = '';
        $this->queue($rid, $response);
    }

    private function queue(int $rid, string $bytes): void
    {
        if (!isset($this->clients[$rid])) {
            return;
        }
        $this->clients[$rid]['out'] .= $bytes;
        $this->clients[$rid]['lastOutAt'] = microtime(true);
        if (strlen($this->clients[$rid]['out']) > self::MAX_OUT_BUFFER) {
            // Slow/stuck consumer: drop it rather than let memory grow.
            $this->closeClient($rid);
            return;
        }
        $this->flushClient($rid);
    }

    private function flushClient(int $rid): void
    {
        if (!isset($this->clients[$rid])) {
            return;
        }
        $sock = $this->clients[$rid]['sock'];
        while ($this->clients[$rid]['out'] !== '') {
            $written = @fwrite($sock, $this->clients[$rid]['out']);
            if ($written === false) {
                $this->closeClient($rid);
                return;
            }
            if ($written <= 0) {
                break; // would block; stream_select will wake us when writable
            }
            $this->clients[$rid]['out'] = substr($this->clients[$rid]['out'], $written);
            $this->clients[$rid]['lastOutAt'] = microtime(true);
        }
        if (isset($this->clients[$rid])
            && $this->clients[$rid]['out'] === ''
            && !empty($this->clients[$rid]['closing'])) {
            $this->closeClient($rid);
        }
    }

    private function closeClient(int $rid): void
    {
        if (!isset($this->clients[$rid])) {
            return;
        }
        $sock = $this->clients[$rid]['sock'];
        unset($this->clients[$rid]);
        if (is_resource($sock)) {
            @fclose($sock);
        }
    }

    private function emit(int $rid, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $this->logError('json encode failed: ' . json_last_error_msg());
            return;
        }
        $this->queue($rid, 'data: ' . $json . "\n\n");
    }

    private function tick(float $now): void
    {
        $hasClients = false;
        $hasStream = false;
        foreach ($this->clients as $client) {
            $hasClients = true;
            if ($client['state'] === 'stream') {
                $hasStream = true;
                break;
            }
        }
        if (!$hasClients) {
            return;
        }

        if ($hasStream) {
            // Each scope is independent: a database error in one must never
            // take down the hub or the other scopes.
            $this->tickChat($now);
            $this->tickAdminChat($now);
            $this->tickLive($now);
        }

        foreach (array_keys($this->clients) as $rid) {
            $rid = (int) $rid;
            if (!isset($this->clients[$rid])) {
                continue;
            }
            $c = $this->clients[$rid];
            if ($c['state'] === 'headers' && ($now - (float) $c['connectedAt']) > 10.0) {
                $this->respond($rid, 408, 'Request Timeout', '{"ok":false,"error":"Request timeout."}');
                continue;
            }
            if ($c['state'] === 'stream' && ($now - (float) $c['lastOutAt']) >= 15.0) {
                $this->queue($rid, ": keepalive\n\n");
                continue;
            }
            if (!empty($c['closing']) && ($now - (float) $c['connectedAt']) > 10.0 && $c['out'] !== '') {
                $this->closeClient($rid);
            }
        }
    }

    private function tickChat(float $now): void
    {
        $byUser = [];
        foreach ($this->clients as $rid => $client) {
            if ($client['state'] === 'stream' && $client['scope'] === 'chat') {
                $byUser[(int) $client['uid']][] = (int) $rid;
            }
        }

        foreach ($byUser as $uid => $rids) {
            try {
                $conv = ChatMessage::forUser((int) $uid);
                if ($conv === null) {
                    continue;
                }

                $cid = (int) $conv['id'];
                $mode = (string) ($conv['ai_mode'] ?? 'retrieval');
                $readThrough = (int) ($conv['operator_read_through_id'] ?? 0);
                $typing = ChatMessage::operatorTyping($cid);
                $latestId = ChatMessage::latestId($cid);

                // Fetch new rows once for the whole conversation (from the
                // lowest cursor among its connected clients).
                $minCursor = null;
                foreach ($rids as $rid) {
                    if (!isset($this->clients[$rid])) {
                        continue;
                    }
                    $cur = (int) $this->clients[$rid]['cursor'];
                    if ($latestId > $cur && ($minCursor === null || $cur < $minCursor)) {
                        $minCursor = $cur;
                    }
                }

                $batch = [];
                if ($minCursor !== null) {
                    $batch = ChatMessage::decorateMessages(ChatMessage::messages($cid, $minCursor), '/chat/attachment');
                }

                $deliveredAny = false;
                $deliveredMax = $latestId;
                foreach ($rids as $rid) {
                    if (!isset($this->clients[$rid])) {
                        continue;
                    }
                    $c = $this->clients[$rid];
                    $cur = (int) $c['cursor'];
                    $messages = [];
                    foreach ($batch as $m) {
                        if ((int) $m['id'] > $cur) {
                            $messages[] = $m;
                        }
                    }

                    $changed = !$c['initialized']
                        || $typing !== $c['lastTyping']
                        || $readThrough !== $c['lastRead']
                        || $mode !== $c['lastMode'];
                    if (!$changed && $messages === []) {
                        continue;
                    }

                    $this->emit($rid, [
                        'ok'           => true,
                        'messages'     => $messages,
                        'latestId'     => $latestId,
                        'mode'         => $mode,
                        'typing'       => $typing,
                        'read_through' => $readThrough,
                    ]);
                    if (!isset($this->clients[$rid])) {
                        continue;
                    }

                    $this->clients[$rid]['initialized'] = true;
                    $this->clients[$rid]['lastTyping'] = $typing;
                    $this->clients[$rid]['lastRead'] = $readThrough;
                    $this->clients[$rid]['lastMode'] = $mode;
                    if ($messages !== []) {
                        $maxId = $cur;
                        foreach ($messages as $m) {
                            $maxId = max($maxId, (int) $m['id']);
                        }
                        $this->clients[$rid]['cursor'] = max($cur, $maxId);
                        $deliveredAny = true;
                        $deliveredMax = max($deliveredMax, $maxId);
                    }
                }

                // Delivering messages to the member is a read: only bump when
                // the pointer actually moves (markRead bumps the chat cache).
                if ($deliveredAny && $deliveredMax > (int) ($conv['last_read_message_id'] ?? 0)) {
                    ChatMessage::markRead($cid, $deliveredMax);
                }
            } catch (\Throwable $e) {
                $this->logError('chat uid ' . $uid . ': ' . $e->getMessage());
            }
        }
    }

    private function tickAdminChat(float $now): void
    {
        $byCid = [];
        foreach ($this->clients as $rid => $client) {
            if ($client['state'] === 'stream' && $client['scope'] === 'admin_chat') {
                $byCid[(int) $client['cid']][] = (int) $rid;
            }
        }
        if ($byCid === []) {
            return;
        }

        // Operator presence: on connect (openStream) and at most once per
        // ~10 seconds while any admin conversation stream is connected.
        if ($this->lastOperatorOnline <= 0.0 || ($now - $this->lastOperatorOnline) >= 10.0) {
            try {
                ChatSettings::markOperatorOnline();
                $this->lastOperatorOnline = $now;
            } catch (\Throwable $e) {
                $this->logError('operator online: ' . $e->getMessage());
            }
        }

        foreach ($byCid as $cid => $rids) {
            try {
                $conv = ChatMessage::find((int) $cid);
                $typing = $conv !== null ? ChatMessage::memberTyping((int) $cid) : false;
                $readThrough = (int) ($conv['last_read_message_id'] ?? 0);
                $latestId = $conv !== null ? ChatMessage::latestId((int) $cid) : 0;

                $minCursor = null;
                foreach ($rids as $rid) {
                    if (!isset($this->clients[$rid])) {
                        continue;
                    }
                    $cur = (int) $this->clients[$rid]['cursor'];
                    if ($latestId > $cur && ($minCursor === null || $cur < $minCursor)) {
                        $minCursor = $cur;
                    }
                }

                $batch = [];
                if ($minCursor !== null) {
                    $batch = ChatMessage::decorateMessages(ChatMessage::messages((int) $cid, $minCursor), '/admin/chat/attachment');
                }

                foreach ($rids as $rid) {
                    if (!isset($this->clients[$rid])) {
                        continue;
                    }
                    $c = $this->clients[$rid];
                    $cur = (int) $c['cursor'];
                    $messages = [];
                    foreach ($batch as $m) {
                        if ((int) $m['id'] > $cur) {
                            $messages[] = $m;
                        }
                    }

                    $changed = !$c['initialized']
                        || $typing !== $c['lastTyping']
                        || $readThrough !== $c['lastRead'];
                    if (!$changed && $messages === []) {
                        continue;
                    }

                    $this->emit($rid, [
                        'ok'           => true,
                        'messages'     => $messages,
                        'latestId'     => $latestId,
                        'typing'       => $typing,
                        'read_through' => $readThrough,
                    ]);
                    if (!isset($this->clients[$rid])) {
                        continue;
                    }

                    $this->clients[$rid]['initialized'] = true;
                    $this->clients[$rid]['lastTyping'] = $typing;
                    $this->clients[$rid]['lastRead'] = $readThrough;
                    if ($messages !== []) {
                        $maxId = $cur;
                        foreach ($messages as $m) {
                            $maxId = max($maxId, (int) $m['id']);
                        }
                        $this->clients[$rid]['cursor'] = max($cur, $maxId);
                    }
                }
            } catch (\Throwable $e) {
                $this->logError('admin_chat cid ' . $cid . ': ' . $e->getMessage());
            }
        }
    }

    private function tickLive(float $now): void
    {
        $rids = [];
        foreach ($this->clients as $rid => $client) {
            if ($client['state'] === 'stream' && $client['scope'] === 'live') {
                $rids[] = (int) $rid;
            }
        }
        if ($rids === []) {
            return;
        }

        try {
            $status = LiveSession::status();
        } catch (\Throwable $e) {
            $this->logError('live status: ' . $e->getMessage());
            return;
        }

        $live = (bool) ($status['live'] ?? false);
        $sid = ($live && isset($status['session_id'])) ? (int) $status['session_id'] : null;
        $streamKey = $status['stream_key'] ?? null;

        $chatLatest = 0;
        if ($live && $sid !== null) {
            try {
                $chatLatest = (int) Database::run(
                    'SELECT COALESCE(MAX(id), 0) FROM live_chat_messages WHERE session_id = ?',
                    [$sid]
                )->fetchColumn();
            } catch (\Throwable $e) {
                $this->logError('live chat latest: ' . $e->getMessage());
            }
        }

        $stateNow = [
            'live'      => $live,
            'paused'    => (bool) ($status['paused'] ?? false),
            'streamKey' => $streamKey,
            'viewers'   => (int) ($status['viewers'] ?? 0),
            'since'     => $status['since'] ?? null,
        ];

        // nextShow is fetched on connect, on a state change, and otherwise
        // at most every 10s - it changes rarely and must not hit the DB on
        // every 200ms tick.
        $refreshShow = ($now - $this->lastNextShowAt) >= 10.0;
        if (!$refreshShow) {
            foreach ($rids as $rid) {
                if (!isset($this->clients[$rid])) {
                    continue;
                }
                $c = $this->clients[$rid];
                if (!$c['initialized'] || $c['lastLiveState'] !== $stateNow) {
                    $refreshShow = true;
                    break;
                }
            }
        }
        if ($refreshShow) {
            try {
                $this->nextShowCache = LiveShow::toApi(LiveShow::next());
                $this->lastNextShowAt = $now;
            } catch (\Throwable $e) {
                $this->logError('live next show: ' . $e->getMessage());
            }
        }

        // Plan what chat rows each client needs, then fetch each window once
        // for every client that shares it.
        $plans = [];
        $needInitial = false;
        $initialStart = null;
        $incrementalMin = null;
        foreach ($rids as $rid) {
            if (!isset($this->clients[$rid])) {
                continue;
            }
            $c = $this->clients[$rid];
            if (!$live || $sid === null) {
                $plans[$rid] = ['mode' => 'offline'];
                continue;
            }
            $fresh = !$c['initialized'] || $c['lastSessionId'] !== $sid;
            if ($fresh) {
                $firstConnect = !$c['initialized'] && $c['lastSessionId'] === null;
                $chatSince = $c['chatSince'];
                if ($firstConnect && $chatSince !== null && (int) $chatSince > 0) {
                    // The page already rendered up to chat_since: send only
                    // rows it does not have yet.
                    $start = (int) $chatSince;
                    $plans[$rid] = ['mode' => 'fresh_cursor', 'start' => $start];
                    if ($incrementalMin === null || $start < $incrementalMin) {
                        $incrementalMin = $start;
                    }
                } else {
                    // New session (or fresh connect with no cursor): the same
                    // latest up-to-200 snapshot the page's initial render uses.
                    $start = max(0, $chatLatest - 200);
                    $plans[$rid] = ['mode' => 'fresh_snapshot', 'start' => $start];
                    $needInitial = true;
                    if ($initialStart === null || $start < $initialStart) {
                        $initialStart = $start;
                    }
                }
            } else {
                $cur = (int) $c['cursor'];
                $plans[$rid] = ['mode' => 'incremental', 'cursor' => $cur];
                if ($chatLatest > $cur && ($incrementalMin === null || $cur < $incrementalMin)) {
                    $incrementalMin = $cur;
                }
            }
        }

        $initialRows = null;
        if ($needInitial && $initialStart !== null && $sid !== null) {
            try {
                $initialRows = LiveController::chatRows($sid, $initialStart);
            } catch (\Throwable $e) {
                $this->logError('live chat initial: ' . $e->getMessage());
                $initialRows = [];
            }
        }
        $incrementalRows = null;
        if ($incrementalMin !== null && $sid !== null) {
            try {
                $incrementalRows = LiveController::chatRows($sid, $incrementalMin);
            } catch (\Throwable $e) {
                $this->logError('live chat rows: ' . $e->getMessage());
                $incrementalRows = [];
            }
        }

        foreach ($rids as $rid) {
            if (!isset($this->clients[$rid])) {
                continue;
            }
            $c = $this->clients[$rid];
            $plan = $plans[$rid] ?? null;
            if ($plan === null) {
                continue;
            }

            $messages = [];
            $cursor = (int) $c['cursor'];
            if ($live && $sid !== null) {
                if ($plan['mode'] === 'fresh_cursor') {
                    $start = (int) $plan['start'];
                    foreach (($incrementalRows ?? []) as $m) {
                        if ((int) $m['id'] > $start) {
                            $messages[] = $m;
                        }
                    }
                    $cursor = $start;
                    foreach ($messages as $m) {
                        $cursor = max($cursor, (int) $m['id']);
                    }
                    if ($messages === []) {
                        $cursor = max($cursor, $chatLatest);
                    }
                } elseif ($plan['mode'] === 'fresh_snapshot') {
                    $messages = $initialRows ?? [];
                    $cursor = $chatLatest;
                    foreach ($messages as $m) {
                        $cursor = max($cursor, (int) $m['id']);
                    }
                } else {
                    $cur = (int) $plan['cursor'];
                    foreach (($incrementalRows ?? []) as $m) {
                        if ((int) $m['id'] > $cur) {
                            $messages[] = $m;
                        }
                    }
                    $cursor = $cur;
                    foreach ($messages as $m) {
                        $cursor = max($cursor, (int) $m['id']);
                    }
                }
            }

            // Playback token: bound to the user, but cache it per stream key
            // so it is only minted when the broadcast changes or is missing.
            $token = (string) $c['token'];
            $tokenKey = $c['tokenKey'];
            if ($live && $streamKey !== null && $streamKey !== '') {
                if ($token === '' || $tokenKey !== $streamKey) {
                    try {
                        $token = LiveSession::playbackToken((string) $streamKey, (int) $c['uid']);
                        $tokenKey = $streamKey;
                    } catch (\Throwable $e) {
                        $this->logError('live playback token: ' . $e->getMessage());
                    }
                }
            } else {
                $token = '';
                $tokenKey = null;
            }

            $stateChanged = $c['lastLiveState'] !== $stateNow;
            $mustEmit = !$c['initialized'] || $stateChanged || $messages !== [];
            if (!$mustEmit) {
                $elapsed = $now - (float) $c['lastEmitAt'];
                $mustEmit = $live ? ($elapsed >= 1.0) : ($elapsed >= 5.0);
            }
            if (!$mustEmit) {
                continue;
            }

            $this->emit($rid, [
                'ok'           => true,
                'live'         => $live,
                'since'        => $status['since'] ?? null,
                'viewers'      => (int) ($status['viewers'] ?? 0),
                'paused'       => (bool) ($status['paused'] ?? false),
                'streamKey'    => $streamKey,
                'token'        => $token,
                'chatLatest'   => ($live && $sid !== null) ? $chatLatest : 0,
                'chatMessages' => $messages,
                'nextShow'     => $this->nextShowCache,
                'serverTime'   => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            if (!isset($this->clients[$rid])) {
                continue;
            }

            $this->clients[$rid]['initialized'] = true;
            $this->clients[$rid]['lastEmitAt'] = $now;
            $this->clients[$rid]['lastLiveState'] = $stateNow;
            $this->clients[$rid]['token'] = $token;
            $this->clients[$rid]['tokenKey'] = $tokenKey;
            $this->clients[$rid]['lastSessionId'] = ($live && $sid !== null) ? $sid : null;
            $this->clients[$rid]['cursor'] = $cursor;
        }
    }

    private function log(string $message): void
    {
        if ($this->logFile === '') {
            return;
        }
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n";
        @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Log an error at most once per 10s per message prefix so a database
     * outage cannot fill the disk on a 200ms tick.
     */
    private function logError(string $message): void
    {
        $key = substr($message, 0, 80);
        $now = microtime(true);
        if (isset($this->errorLogAt[$key]) && ($now - $this->errorLogAt[$key]) < 10.0) {
            return;
        }
        $this->errorLogAt[$key] = $now;
        if (count($this->errorLogAt) > 100) {
            $this->errorLogAt = array_slice($this->errorLogAt, -50, null, true);
        }
        $this->log('ERROR ' . $message);
    }
}

$port = (int) env_value('REALTIME_PORT', '8765');
if ($port < 1 || $port > 65535) {
    $port = 8765;
}
$hub = new RealtimeHub($port);
exit($hub->run());
