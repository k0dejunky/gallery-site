# AGENTS.md — gallery site

Plain-PHP 8.3 (no framework) gallery/membership site.
- Repo / working copy: `/media/webdev/Media/gallery-full`
- Dev: `192.168.1.110`, install dir `/var/www/gallery`, URL `http://192.168.1.110/gallery`
- Prod: `amethyst2213.com`, install dir `/var/www/gallery`, URL `https://amethyst2213.com/gallery`

## Read these first
- `/root/.config/opencode/AGENTS.md` — the persistent memory: credentials, SSH/sudo
  commands, full change history, known traps. Always consult it before deploying or
  touching money/auth/live/backup code.
- `CODEBASE.md` — the inventory of models, controllers, helpers and routes. Reuse
  existing helpers instead of creating duplicates.
- `docs/ROUND-4-PLAN.md` — the open/done improvement programme.
- `docs/REDESIGN.md` — history only; the member-side redesign was rolled back.

## Working style
Delegate by default: split non-trivial work into sub-tasks and run as much as
possible through sub-agents (`subagent` tool — `explore` for codebase reading,
`general` for multi-step work), in parallel/background when independent, each
given full context. Keep planning, integration/review, ambiguous decisions and
strictly sequential shared steps (a deploy, DB cleanup) in the main session.

## Workflow (every change)
1. Verify locally:
   - `php -l` every edited PHP file
   - `php tests/smoke.php` (currently 1168 checks; must all pass — it is DB-free)
   - run the local app at `http://localhost/gallery` or focused tests where relevant
2. Deploy to **dev first** with `scripts/deploy.sh`:
   ```bash
   DEPLOY_HOST=k0dejunky@192.168.1.110 DEPLOY_PASS='<from memory>' \
     bash scripts/deploy.sh <relative files...>
   ```
   The script lints the tree, runs the smoke suite, snapshots, copies, verifies md5
   parity and reloads php-fpm, with automatic rollback on failure. It takes 2–6
   minutes: run it **detached** (`setsid bash -c '... > /tmp/...log 2>&1; echo $? > rc' &`)
   and poll the log — a foreground run hits the tool timeout and rolls back.
3. Run dev smoke as www-data after removing root-owned temp state:
   ```bash
   sudo rm -rf /tmp/gallery-analytics-rot
   sudo -u www-data php /var/www/gallery/tests/smoke.php
   ```
   Verify the feature on dev (headless Chrome CDP works well).
4. Deploy to **prod** only after dev passes: take a verified DB backup into
   `/var/backups/gallery/` first (extract DB vars from `.env` with
   `grep ... | cut -d= -f2-`; `.env` comments break `source`). Deploy with
   `DEPLOY_HOST=ubuntu@amethyst2213.com`.
   - **NEVER deploy the repo's `app/Core/SmokeChecks.php` or `TestSuite.php` to
     prod.** Prod runs older hand-patched copies; patch the specific hunks in place
     on the box (back it up to `/tmp/` first) and keep the patch minimal.
   - Apache configs are hand-copied to `/etc/apache2/conf-enabled/` and reloaded
     manually (`apache2ctl configtest` then `systemctl reload apache2`).
   - Wait ~75 s after deploy before verifying (prod opcache revalidate window), or
     reload php-fpm.
   - Prod deploy scripts time out if wrapped in `timeout` — run detached instead.
5. Run prod smoke (`sudo -u www-data php tests/smoke.php`) and verify the live page.
6. Commit and push **last**, staging only your own files (never `git add -A` — a
   concurrent agent has worked in this repo):
   - `git add <explicit file list>` → commit → push with the PAT URL from memory →
     `git remote set-url origin https://github.com/k0dejunky/gallery-site.git`.
   - If push is rejected, fetch/rebase (or use a separate worktree) — do not force.

## Database / housekeeping
- Migrations: `php scripts/migrate.php` (NOT `bin/`). Copy the migration file to the
  box first; apply to local → dev → prod **before** deploying code that needs the
  new tables/columns.
- Schema sources: `schema.sql`, `schema.sqlite.sql` (repo root) and
  `database/migrations/`; `php code` lives under `app/`.
- Dev's MySQL session timezone is hours behind the app: compare time in SQL
  (`NOW()`, `TIMESTAMPDIFF`) and use `UTC_TIMESTAMP()` where the code does.
- `seed` / scratch verification rows on any box must be removed afterwards
  (including `notifications`, `email_queue`, `funnel_events`, `admin_logs`).
- New mail goes through `Mailer`/`EmailQueue`; bounces are suppressed on permanent
  failures (`email_suppressions`).

## Code traps that have bitten before
- A `?>` inside a `//` PHP comment closes PHP mode and breaks the file.
- Views: no new inline `style=""` attributes or `<style>` blocks (ratchets in the
  smoke suite; use `public/assets/css/admin.css` with
  `.admin-theme .admin-main .class`), no bare hex colours in PHP views, inline
  `<script>` needs `nonce="<?= csp_nonce() ?>"`. Standalone pages are allow-listed.
- Admin tables/direct children of `.admin-main` are subject to a high-specificity
  gutter rule — check computed layout on a real page before/after.
- PHP `$_SESSION` on dev/prod is Redis-backed; login-with-redirect races can make a
  fresh Chrome session look logged out. For CDP checks, log in over HTTP (curl /
  Python) and inject `PHPSESSID` via CDP, or wait between the 2FA POST and next
  navigation.
- `User::updatePassword()` takes a hash, not plaintext. Never test on the owner's
  account — use a scratch user (super_admin with a known TOTP secret) and delete it
  (plus its rows/files) afterwards.
- `Route` literals must be registered above their `{id}` wildcard.
- List/query shapes often have smoke guards; change both code and guard together,
  and prove new guards bite by temporarily reverting the fix.

## Quick facts
- Admin panel is under `/admin`; sign in with a privileged account (2FA enforced on
  prod). Permissions are strings via `Auth::can()` / `AdminSections::hubs()`.
- Public routes mostly live under the `/gallery` base path (`APP_URL`); helpers
  `url()`, `asset_url()`, `public_file_url()` vs tokenised `file_url()`.
- Media: uploads in `storage/uploads/`, variants prefixed `web_`, `weblo_`,
  `webhi_`, poster `poster_`; `StorageController` serves with access checks.
- Live: MediaMTX + `LiveSession`; publish secret must reach MediaMTX via the
  percent-encoded RTMP URL query (`LiveSession::rtmpUrl()`), webhook reader is
  `App\Core\MediaQuery`.
- Payments: Braintree/PayPal gateways, `Purchase`, `Subscription`, refunds and
  disputes in the `purchase_events` ledger; revenue reads the
  `subscription_charges` ledger (renewals included).
- Backups: `storage/backups/` syncs to Google Drive via rclone; the restore drill
  must use its own copy of `rclone.conf` and stream `cat parts | tar -tzf -`.
