#!/usr/bin/env node
/**
 * Approve the posts a job just made, in the account-wide unmoderated queue.
 *
 * The per-subreddit queue (`/r/<sub>/about/modqueue/`) that the poster used to
 * open after every target is empty for these subreddits - the owner is the
 * moderator, so nothing sits there. The posts that DO get held by AutoMod (or
 * by Reddit's own filters) land in the account's unmoderated queue, which is
 * one page for every subreddit the account moderates:
 *
 *   https://www.reddit.com/mod/queue?queueType=unmoderated&contentType=posts
 *     &sort=sort_date&page=1&first=25&cursorLedger=
 *
 * This script opens that page and clicks Approve on the rows whose
 * `/comments/<id>` is one of the ids the job just created, so it can never
 * approve somebody else's held post or a spam item AutoMod caught.
 *
 * It runs from bin/browser/reddit-homeworker.mjs AFTER the job has been
 * reported, never inside the post flow: a slow approval must not delay (or
 * fail) a post that already succeeded.
 *
 * Usage: node bin/browser/reddit-approve.mjs <payload.json | '{"urls":[...]}'>
 *   payload { urls: ["https://www.reddit.com/r/<sub>/comments/<id>/<slug>/"] }
 * Output (stdout, JSON): {ok, dry, seen, matched, approved, missing?, error?}
 *
 * Environment:
 *   REDDIT_APPROVE_DRY=1    report what would be clicked, click nothing
 *   REDDIT_HEADFUL=1        run headful (Reddit blocks headless signatures)
 *   REDDIT_BROWSER_CHANNEL  chrome
 */
import { createRequire } from 'node:module';
import { existsSync, readFileSync, appendFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const root = resolve(__dirname, '..', '..');
const sessionFile = resolve(root, 'storage', 'reddit-browser', 'session.json');
const sessionDir = resolve(root, 'storage', 'reddit-browser');
const logFile = resolve(sessionDir, 'posts.log');
process.env.PLAYWRIGHT_BROWSERS_PATH = resolve(sessionDir, 'ms-playwright');
const require = createRequire(resolve(sessionDir, '.noop.js'));
const { chromium } = require('playwright');

const sleepy = (ms) => new Promise((r) => setTimeout(r, ms));

const QUEUE_URL = 'https://www.reddit.com/mod/queue?queueType=unmoderated&contentType=posts&sort=sort_date&page=1&first=25&cursorLedger=';
const MAX_PASSES = 3;

const arg = process.argv[2];
let payload = {};
if (arg && existsSync(arg)) payload = JSON.parse(readFileSync(arg, 'utf8'));
else if (arg) payload = JSON.parse(arg);
if (!Object.keys(payload).length && !process.stdin.isTTY) {
  const raw = await new Promise((ok) => {
    let buf = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (c) => (buf += c));
    process.stdin.on('end', () => ok(buf));
  });
  if (raw.trim()) payload = JSON.parse(raw.trim());
}

const idOf = (u) => {
  const m = String(u || '').match(/\/comments\/([a-z0-9]+)/i);
  return m ? m[1].toLowerCase() : '';
};

const urls = Array.isArray(payload.urls) ? payload.urls : (payload.url ? [payload.url] : []);
const wanted = [...new Set(urls.map(idOf).filter(Boolean))];
const dry = process.env.REDDIT_APPROVE_DRY === '1';

const out = (obj) => {
  try {
    appendFileSync(logFile, new Date().toISOString() + ' approve ' + JSON.stringify(obj).slice(0, 400) + '\n');
  } catch (_) {}
  process.stdout.write(JSON.stringify(obj));
  process.exit(obj.ok ? 0 : 1);
};

const scanPayload = {
  wanted,
  dry,
  debugAll: process.env.REDDIT_APPROVE_DEBUG === '1',
};

let browser = null;
try {
  if (wanted.length === 0) out({ ok: true, dry, seen: 0, matched: 0, approved: 0, note: 'no post ids in the payload' });
  if (!existsSync(sessionFile)) out({ ok: false, error: 'SESSION_MISSING: no reddit-browser session yet - run node bin/browser/reddit-login.mjs once.' });

  const session = JSON.parse(readFileSync(sessionFile, 'utf8'));
  const launchOpts = { headless: process.env.REDDIT_HEADFUL !== '1' };
  if (process.env.REDDIT_BROWSER_CHANNEL) launchOpts.channel = process.env.REDDIT_BROWSER_CHANNEL;
  browser = await chromium.launch(launchOpts);
  const context = await browser.newContext({ storageState: session, viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  page.setDefaultTimeout(20000);

  await page.goto(QUEUE_URL, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await sleepy(3000);

  if (/\/login/.test(page.url())) {
    out({ ok: false, error: 'SESSION_EXPIRED: reddit login expired - re-run node bin/browser/reddit-login.mjs.' });
  }

  const seen = new Set();
  const clicked = new Set();
  const withButton = new Set();
  let debug = [];
  let seenCount = 0;

  for (let pass = 0; pass < MAX_PASSES; pass++) {
    const res = await page.evaluate((scan) => {
      const idOf = (u) => {
        const m = String(u || '').match(/\/comments\/([a-z0-9]+)/i);
        return m ? m[1].toLowerCase() : '';
      };
      // Reddit's mod queue renders pieces of a row inside shadow roots, so a
      // plain querySelector can miss the action bar entirely.
      const rootsOf = (box) => {
        const roots = [box];
        const visit = (node, depth) => {
          if (!node || depth > 4 || !node.querySelectorAll) return;
          for (const el of node.querySelectorAll('*')) {
            if (el.shadowRoot) {
              roots.push(el.shadowRoot);
              visit(el.shadowRoot, depth + 1);
            }
          }
        };
        visit(box, 0);
        return roots;
      };
      const findApprove = (box) => {
        const sels = [
          'button[aria-label*="pprove" i]',
          '[role="button"][aria-label*="pprove" i]',
          'button[title*="pprove" i]',
          '[data-testid*="pprove" i]',
          'button[aria-label*="ccept" i]',
          '[role="button"][aria-label*="ccept" i]',
          'faceplate-button[aria-label*="pprove" i]',
        ];
        const roots = rootsOf(box);
        for (const root of roots) {
          for (const sel of sels) {
            const el = root.querySelector(sel);
            if (el) return el;
          }
        }
        // Text-only controls (some builds render an icon plus the word).
        for (const root of roots) {
          for (const b of root.querySelectorAll('button, [role="button"]')) {
            const t = (b.textContent || '').trim();
            if (/^(approve|accept)$/i.test(t)) return b;
          }
        }
        return null;
      };
      // Walk up from the title link to the smallest ancestor that holds exactly
      // ONE post. A container with two ids also holds the queue's bulk action
      // bar - clicking there could approve somebody else's item.
      const rowFor = (a) => {
        let el = a;
        for (let i = 0; i < 10 && el; i++) {
          const ids = new Set(Array.from(el.querySelectorAll('a[href*="/comments/"]'))
            .map((x) => idOf(x.getAttribute('href'))).filter(Boolean));
          if (ids.size <= 1) {
            const btn = findApprove(el);
            if (btn) return btn;
          }
          el = el.parentElement;
        }
        return null;
      };
      const debugRow = (a) => {
        const box = a.closest('shreddit-post, article, li') || a.parentElement;
        const info = { row: box ? box.tagName.toLowerCase() : null, shadowHosts: 0, buttons: [] };
        if (!box) return info;
        for (const root of rootsOf(box)) {
          for (const b of root.querySelectorAll('button, [role="button"], a[role="button"]')) {
            const label = (b.getAttribute('aria-label') || b.getAttribute('title') || (b.textContent || '').trim()).slice(0, 40);
            if (label && !info.buttons.includes(label)) info.buttons.push(label);
            if (info.buttons.length >= 12) break;
          }
          if (root !== box) info.shadowHosts++;
        }
        return info;
      };

      const res = { seenCount: 0, seen: [], withButton: [], clicked: [], samples: [], debug: [] };
      const wantedSet = new Set(scan.wanted);
      const got = new Set();
      for (const a of Array.from(document.querySelectorAll('a[href*="/comments/"]'))) {
        const id = idOf(a.getAttribute('href'));
        if (!id) continue;
        res.seenCount++;
        if (!res.seen.includes(id)) res.seen.push(id);
        if (!wantedSet.has(id) || got.has(id)) continue;
        const btn = rowFor(a);
        if (!btn) {
          if (res.debug.length < 2) res.debug.push(Object.assign({ id }, debugRow(a)));
          continue;
        }
        if (scan.debugAll && res.debug.length < 2) {
          res.debug.push(Object.assign({ id, approve: true }, debugRow(a)));
        }
        got.add(id);
        res.withButton.push(id);
        if (!scan.dry) {
          btn.click();
          res.clicked.push(id);
        }
      }
      return res;
    }, scanPayload);

    for (const id of res.seen || []) seen.add(id);
    for (const id of res.clicked || []) clicked.add(id);
    for (const id of res.withButton || []) withButton.add(id);
    seenCount = res.seenCount || seenCount;
    if (res.debug && res.debug.length && debug.length === 0) debug = res.debug;

    if (dry) break;
    if (wanted.every((id) => clicked.has(id))) break;
    // A post made seconds ago can take a moment to reach the queue.
    await sleepy(pass === 0 ? 3000 : 1500);
  }

  const matched = wanted.filter((id) => seen.has(id));
  const missing = wanted.filter((id) => !seen.has(id));
  const approved = dry ? withButton.size : clicked.size;
  const result = {
    ok: true,
    dry,
    seen: seen.size,
    matched: matched.length,
    approved,
  };
  if (missing.length) result.missing = missing;
  // What the rows actually expose, so a selector drift is diagnosable without
  // guessing (kept in the output, truncated to two rows).
  if (debug.length) result.debug = debug;
  out(result);
} catch (e) {
  out({ ok: false, error: 'BROWSER_ERROR: ' + (e && e.message ? e.message : String(e)).slice(0, 300) });
} finally {
  if (browser) await browser.close().catch(() => {});
}
