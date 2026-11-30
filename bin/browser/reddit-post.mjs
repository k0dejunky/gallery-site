#!/usr/bin/env node
/**
 * Headless-browser Reddit auto poster ("share-button method").
 *
 * Uses a saved session (storage/reddit-browser/session.json) to open the real
 * `reddit.com/r/<sub>/submit` page — exactly what the on-site "Share on
 * Reddit" button does — fill the title + URL (a gallery link, so Reddit shows
 * the gallery's og:image thumbnail), click "Post", and return the new
 * permalink. One job fans out to EVERY subreddit on the site-configured list
 * (`payload.subreddits`) and, when enabled, to the operator's own profile
 * page (`u_<username>`, posted via the submit page's `?sr=u_<name>` target).
 *
 * NOTE on images: Reddit's web image editor does not accept synthesised file
 * uploads and /api/* is WAF-blocked for browser sessions, so native image
 * uploads are not reliable without the OAuth API (RedditClient::uploadImage,
 * already built). Gallery rows post as a LINK, which Reddit renders with the
 * gallery's thumbnail media card.
 *
 * Usage: node bin/browser/reddit-post.mjs <payload.json>
 *   payload { mode, subreddit, subreddits?, profile?, title, url?, username?, password? }
 * Output (stdout, JSON): {ok, url?, urls?, error?}
 *
 * Approving the new posts is NOT done here: bin/browser/reddit-approve.mjs
 * opens the account-wide unmoderated queue after the job has been reported.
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

const mode       = payload.mode === 'image' ? 'image' : 'link';
const title      = String(payload.title || '').trim();
const url        = String(payload.url || '').trim();
const username   = String(payload.username || '');
const password   = String(payload.password || '');

const clean     = (s) => String(s || '').replace(/^r\//i, '').replace(/[^A-Za-z0-9_]/g, '');
const subList   = Array.isArray(payload.subreddits)
  ? payload.subreddits.map(clean).filter((s) => s)
  : (payload.subreddit ? [clean(payload.subreddit)] : []);
const profileOn = payload.profile === true || payload.profile === '1' || payload.profile === 1;
const profileUser = clean(String(username || '').replace(/^u\//i, ''));

const submitUrlForSub = (sub) =>
  'https://www.reddit.com/r/' + sub + '/submit?url=' + encodeURIComponent(url) + '&title=' + encodeURIComponent(title);
// Profile posts are NOT supported by Reddit's web composer: both ?sr=u_<name>
// and the bare /submit route return "Page not found" (the web UI requires a
// subreddit destination). Profile posting requires the OAuth API where the
// destination is sr = u_<username> (RedditClient::submit) - blocked today by
// the pending OAuth authorization, so the browser worker skips profile targets
// cleanly instead of burning a minute on a 404.
const PROFILE_BROWSER_UNAVAILABLE = 'Profile posts require the OAuth API (sr=u_<name>); Reddit\'s web composer has no profile destination.';

const out = (obj) => {
  try { appendFileSync(logFile, new Date().toISOString() + ' ' + JSON.stringify(obj).slice(0, 400) + '\n'); } catch (_) {}
  process.stdout.write(JSON.stringify(obj));
  process.exit(obj.ok ? 0 : 1);
};

if (!existsSync(sessionFile)) out({ ok: false, error: 'SESSION_MISSING: no reddit-browser session yet — run node bin/browser/reddit-login.mjs once.' });
if (subList.length === 0 && !(profileOn && profileUser)) out({ ok: false, error: 'No subreddit given.' });
if (!title) out({ ok: false, error: 'No title given.' });
if (!url) out({ ok: false, error: 'No url given for a link post.' });

/**
 * Submit one post on an already-warmed page: navigate to the submit URL,
 * re-login if the session expired, fill title/URL, click Post, and return the
 * new permalink. Approval happens later, once for the whole job.
 */
async function submitOne(page, targetLabel, submitUrl, username, password) {
  await page.goto(submitUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await sleepy(2000);

  if (/\/login/.test(page.url())) {
    if (username && password) {
      const relog = await autoLogin(page, username, password);
      if (!relog.ok) return { ok: false, label: targetLabel, error: relog.error };
      await page.goto(submitUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
      await sleepy(2000);
    } else {
      return { ok: false, label: targetLabel, error: 'SESSION_EXPIRED: reddit login expired — re-run node bin/browser/reddit-login.mjs.' };
    }
    if (/\/login/.test(page.url())) return { ok: false, label: targetLabel, error: 'SESSION_EXPIRED: still on /login after re-login.' };
  }

  // Title (prefilled from ?title= — verify it landed).
  const tf = await firstVisible(page, ['textarea[name="title"]', '[data-testid="post-title"] textarea', 'div[role="textbox"][aria-label*="Title"]']);
  if (tf) {
    const val = (await tf.inputValue().catch(() => '')) || (await tf.innerText().catch(() => ''));
    if (!String(val).trim()) await tf.fill(title).catch(() => {});
  }

  // URL field (prefilled from ?url= — fill if empty).
  const uf = await firstVisible(page, ['input[placeholder*="Url" i]', 'input[name="url"]', 'textarea[placeholder*="Url" i]']);
  if (uf) {
    const val = await uf.inputValue().catch(() => '');
    if (!String(val).trim()) await uf.fill(url).catch(() => {});
  }

  // Post button (waits to become enabled once the challenge resolves).
  const postBtn = page.locator('button').filter({ hasText: 'Post' }).last();
  let ready = false;
  for (let i = 0; i < 20; i++) {
    if ((await postBtn.count()) && await postBtn.isEnabled().catch(() => false)) { ready = true; break; }
    await sleepy(1000);
  }
  if (!ready) {
    const body = (await page.evaluate(() => document.body.innerText).catch(() => '')).replace(/\s+/g, ' ').slice(0, 200);
    return { ok: false, label: targetLabel, error: (/blocked by network security/i.test(body) ? 'MANUAL_VERIFICATION: ' : 'Reddit rejected the post: ') + body };
  }
  await postBtn.click({ timeout: 15000 }).catch(() => {});
  await sleepy(1200);

  // Accept any duplicate/repost confirm dialog.
  const confirmB = await firstVisible(page, ['button:has-text("OK")', 'button:has-text("Post now")'], 2500);
  if (confirmB) await confirmB.click().catch(() => {});

  // Wait for navigation away from /submit.
  let finalUrl = '';
  for (let i = 0; i < 30; i++) {
    await sleepy(1000);
    const u = page.url();
    if (!/\/submit($|\?)/.test(u) && u.includes('www.reddit.com')) { finalUrl = u; break; }
  }

  if (finalUrl) {
    let permalink = finalUrl.split('?')[0];
    if (!/\/comments\//.test(permalink)) {
      try {
        const found = await page.evaluate((t) => {
          const tt = t.toLowerCase().slice(0, 120);
          const links = Array.from(document.querySelectorAll('a[href*="/comments/"]'));
          for (const a of links) {
            const box = (a.closest('article') || a.parentElement || a).innerText || '';
            if (box.toLowerCase().includes(tt)) return a.href;
          }
          return links[0] ? links[0].href : null;
        }, title);
        if (found && /\/comments\//.test(found)) permalink = found.split('?')[0];
      } catch (_) {}
    }
    return { ok: true, label: targetLabel, url: permalink };
  }

  const body = (await page.evaluate(() => document.body.innerText).catch(() => '')).replace(/\s+/g, ' ').slice(0, 240);
  return { ok: false, label: targetLabel, error: /blocked|verify|captcha|something went wrong/i.test(body) ? 'MANUAL_VERIFICATION: ' + body : 'Reddit rejected the post: ' + body };
}

let browser = null;
try {
  const session = JSON.parse(readFileSync(sessionFile, 'utf8'));
  const launchOpts = { headless: process.env.REDDIT_HEADFUL !== '1' };
  if (process.env.REDDIT_BROWSER_CHANNEL) launchOpts.channel = process.env.REDDIT_BROWSER_CHANNEL;
  browser = await chromium.launch(launchOpts);
  const context = await browser.newContext({ storageState: session, viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  page.setDefaultTimeout(20000);

  // Warm up on the homepage so Reddit's js_challenge resolves.
  await page.goto('https://www.reddit.com/', { waitUntil: 'domcontentloaded', timeout: 60000 });
  await sleepy(4000);

  const targets = [];
  for (const sub of subList) targets.push({ kind: 'sub', label: 'r/' + sub, url: submitUrlForSub(sub) });
  if (profileOn && profileUser) targets.push({ kind: 'profile', label: 'u/' + profileUser, navigate: false });

  // Image rows post as links (Reddit shows the gallery og:image thumbnail).
  const results = [];
  for (const t of targets) {
    // Profile posts can't be produced by Reddit's web composer (see
    // PROFILE_BROWSER_UNAVAILABLE) - skip them without costing a page load.
    if (t.kind === 'profile') {
      results.push({ ok: false, label: t.label, error: PROFILE_BROWSER_UNAVAILABLE });
      continue;
    }
    try {
      const r = await submitOne(page, t.label, t.url, username, password);
      results.push(r);
      if (r.ok) {
        try { appendFileSync(logFile, new Date().toISOString() + ' posted ' + r.label + ' => ' + r.url + '\n'); } catch (_) {}
      }
    } catch (err) {
      // A crashing target (e.g. an invalid profile / nonexistent community)
      // must never abort the whole job - record it and report what succeeded.
      results.push({ ok: false, label: t.label, error: 'BROWSER_ERROR: ' + (err && err.message ? err.message : String(err)).slice(0, 200) });
    }
  }

  const okResults = results.filter((r) => r.ok);
  if (okResults[0]) {
    out({
      ok: true,
      url: okResults[0].url,
      urls: okResults.map((r) => r.url),
      targets: okResults.map((r) => r.label),
    });
  }

  out({ ok: false, error: 'Reddit posted to none of ' + targets.map((t) => t.label).join(', ') + ': ' + results.map((r) => r.label + ': ' + (r.error || 'failed')).join('; ') });
} catch (e) {
  out({ ok: false, error: 'BROWSER_ERROR: ' + (e && e.message ? e.message : String(e)).slice(0, 300) });
} finally {
  if (browser) await browser.close().catch(() => {});
}

async function firstVisible(page, selectors, timeout = 8000) {
  for (const sel of selectors) {
    try {
      const locator = page.locator(sel).first();
      await locator.waitFor({ state: 'visible', timeout });
      return locator;
    } catch (_) {}
  }
  return null;
}

async function autoLogin(page, username, password) {
  try {
    await page.goto('https://www.reddit.com/', { waitUntil: 'domcontentloaded', timeout: 60000 });
    await sleepy(4000);
    await page.goto('https://www.reddit.com/login', { waitUntil: 'domcontentloaded', timeout: 60000 });
    await sleepy(2000);
    const userField = await firstVisible(page, ['input#loginUsername', 'input[name="username"]', 'input[autocomplete="username"]', 'input[type="text"]']);
    if (!userField) return { ok: false, error: 'SESSION_EXPIRED: could not reach the reddit login form to re-login.' };
    await userField.fill(username);
    await sleepy(400);
    let passField = await firstVisible(page, ['input[type="password"]', 'input#loginPassword', 'input[name="password"]'], 3000);
    if (!passField) {
      const cont = await firstVisible(page, ['button[type="submit"]', 'button:has-text("Continue")'], 2500);
      if (cont) await cont.click().catch(() => {});
      await sleepy(900);
      passField = await firstVisible(page, ['input[type="password"]', 'input#loginPassword'], 5000);
    }
    if (!passField) return { ok: false, error: 'SESSION_EXPIRED: no password field to re-login.' };
    await passField.fill(password);
    await sleepy(400);
    const loginBtn = page.locator('button').filter({ hasText: 'Log In' }).first();
    let readyEl = false;
    for (let i = 0; i < 20; i++) {
      if (await loginBtn.isEnabled().catch(() => false)) { readyEl = true; break; }
      await sleepy(1000);
    }
    if (!readyEl) return { ok: false, error: 'SESSION_EXPIRED: Log In button never enabled.' };
    await loginBtn.click().catch(() => {});
    await sleepy(6000);
    const names = (await page.context().cookies('https://www.reddit.com')).map((c) => c.name);
    if (!names.includes('reddit_session')) return { ok: false, error: 'SESSION_EXPIRED: re-login did not produce a session.' };
    await page.context().storageState({ path: sessionFile });
    return { ok: true };
  } catch (e) {
    return { ok: false, error: 'SESSION_EXPIRED: auto re-login error: ' + (e && e.message ? e.message : String(e)).slice(0, 200) };
  }
}