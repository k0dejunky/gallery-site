# Capacity notes — streaming and chat concurrency

Measured 2026-11-14 on production (23 GB RAM, Apache `mpm_event`, PHP-FPM 8.3).

## Realtime: one SSE hub daemon, no FPM worker per viewer

An `EventSource` served by PHP stays open for its whole duration and pins one
PHP-FPM worker per viewer. The web realtime channels (member chat, admin chat
conversation, live page) therefore do **not** go through FPM. They share one
long-running PHP CLI daemon, `bin/realtime_hub.php` (systemd unit
`config/gallery-realtime.service`, runs as `www-data`, `Restart=always`).

- The hub listens on `tcp://127.0.0.1:8765` (override with `REALTIME_PORT`) and
  serves a single `stream_select` loop with non-blocking sockets and per-client
  output buffers. Slow or broken clients are dropped, memory is bounded.
- Apache reverse-proxies `/gallery/realtime/stream` to the hub
  (`config/gallery-alias.conf`: `ProxyPass ... flushpackets=on retry=0`), and
  marks the path `no-gzip` alongside the legacy SSE endpoints so events flush
  immediately.
- Browsers first call the short-lived token endpoint `GET /realtime/token`
  (HMAC-signed with `REALTIME_SECRET`, falling back to `GALLERY_MEDIA_KEY`;
  scope + uid + optional conversation id + expiry). They then open an
  `EventSource` to the hub with that token. The hub verifies the token itself
  (`App\Core\Realtime::verifyToken`), so it needs no PHP session.
- **Idle cost is zero database work**: with no connected clients the hub just
  blocks in `stream_select` and touches its heartbeat. While clients are
  connected it ticks ~200 ms and queries once per conversation / scope per tick
  (member chat, admin chat conversation, or one live status probe shared by
  all viewers).
- Scopes:
  - `chat`: member conversation messages, typing and operator read-through;
    delivering messages advances the member's read receipt.
  - `admin_chat`: one conversation for an admin (messages, member typing,
    member read-through) and refreshes operator presence every ~10s.
  - `live`: stream state (`live`, viewers, paused, stream key, per-user
    playback token, next show, server time) plus incremental live-chat rows.
    State is pushed at least once a second while live (so the player's stall
    watchdog and viewer count stay current) and immediately on change.

The web clients are **realtime-first with polling as a safe fallback**. If the
token fetch or EventSource fails, the page falls back to short JSON polls every
**1.5 s** and retries the hub after ~10 s:

- member chat: `GET /chat/poll?since=N` (also aliased as `/chat/messages`)
- admin chat: `GET /admin/chat/poll?conversation=ID&since=N`
- live page: `GET /live/state?chat_since=N` (incremental chat rows)

Each poll finishes in milliseconds, so even if the hub is down the site stays
correct without pinning workers. The legacy PHP SSE endpoints (`/chat/stream`,
`/webhooks/chat/stream`, `/live/chat/stream`) remain for the Android operator
app/bridge; the web pages no longer call them.

## Production tuning applied

`/etc/php/8.3/fpm/pool.d/www.conf`:

| setting | before | after |
|---|---|---|
| `pm.max_children` | 30 | 120 |
| `pm.start_servers` | 8 | 12 |
| `pm.min_spare_servers` | 4 | 6 |
| `pm.max_spare_servers` | 12 | 30 |

Average FPM worker RSS is ~32 MB, so 120 workers is ~4 GB worst case on a 23 GB
box.

`/etc/apache2/mods-enabled/mpm_event.conf`:

| setting | before | after |
|---|---|---|
| `StartServers` | 2 | 4 |
| `MinSpareThreads` | 25 | 50 |
| `MaxSpareThreads` | 75 | 150 |
| `MaxRequestWorkers` | 150 | 400 |

`/etc/apache2/apache2.conf`: `KeepAliveTimeout 5 → 3`, `MaxKeepAliveRequests
100 → 500` (HLS segment requests reuse the connection).

`gallery-alias.conf`: the HLS proxy is
`ProxyPass /gallery/live/hls http://127.0.0.1:8888 flushpackets=on retry=0`,
so playlists are not buffered by the proxy.

The dev box has 2 GB RAM and keeps the conservative defaults (FPM 15). The
installer's defaults are deliberately small; production sizing is a per-box
decision.

## Measured on production (localhost, no TLS)

| test | before | after |
|---|---|---|
| `ab -n 2000 -c 100` static CSS | 982 req/s, 0 failed | 1127 req/s, 0 failed |
| `ab -n … -c 60/120` PHP `/health` | 535 req/s, 0 failed | 561 req/s, 0 failed |

The PHP number is flat because `/health` is tiny; the important change is that
the pool can now serve 120 concurrent requests (and that chat no longer parks
workers).

## The real ceiling: bandwidth

The operator app streams at **2.5 Mbps** (`BroadcastSession.kt`). At a 1 Gbps
uplink that is roughly **350–400 simultaneous live viewers**, and VOD is the
same arithmetic per active stream. Above that, reduce the broadcast bitrate or
add a CDN; CPU is not the limit.

## Verify / roll back

Config backups from the tuning run are in `/tmp/` on the box
(`php-pool.bak-*`, `mpm-event.bak-*`, `apache2-conf.bak-*`,
`gallery-alias.bak-*`). `apache2ctl configtest` and `php-fpm8.3 -t` must pass
before a reload.
