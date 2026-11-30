#!/usr/bin/env node
/**
 * Home-browser Reddit worker ("share-button method").
 *
 * Runs on a machine with a RESIDENTIAL IP (Reddit blocks this site's cloud
 * server IP for browsers). It polls the site for queued reddit auto-posts,
 * posts each one through the exact same flow as the on-site "Share on Reddit"
 * button (bin/browser/reddit-post.mjs), and reports the result back.
 *
 * Requirements on this machine:
 *   - node 18+, and bin/browser/setup_reddit_browser.sh run once
 *   - a saved session (node bin/browser/reddit-login.mjs, headed) in
 *     storage/reddit-browser/session.json
 *   - env vars: REDDIT_SITE (https://<host>/gallery), REDDIT_BROWSER_KEY,
 *     optional REDDIT_USER/REDDIT_PASS for auto re-login.
 *
 *   node bin/browser/reddit-homeworker.mjs
 */
import { createRequire } from 'node:module';
import { mkdirSync, writeFileSync, rmSync, appendFileSync } from 'node:fs';
import { resolve, join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const __dirname = dirname(fileURLToPath(import.meta.url));
const root = resolve(__dirname, '..', '..');
const sessionDir = resolve(root, 'storage', 'reddit-browser');
const logFile = resolve(sessionDir, 'homeworker.log');
const jobDir = resolve(sessionDir, 'jobs');
process.env.PLAYWRIGHT_BROWSERS_PATH = resolve(sessionDir, 'ms-playwright');
process.env.REDDIT_SESSION_FILE = resolve(sessionDir, 'session.json');
const require = createRequire(resolve(sessionDir, '.noop.js'));
require('playwright'); // ensure it resolves + browsers path is set before child spawn

const site   = (process.env.REDDIT_SITE || '').replace(/\/+$/, '');
const key    = process.env.REDDIT_BROWSER_KEY || '';
const user   = process.env.REDDIT_USER || '';
const pass   = process.env.REDDIT_PASS || '';
const pollMs = Math.max(10, parseInt(process.env.REDDIT_POLL_SECONDS || '30', 10)) * 1000;
const postScript = resolve(__dirname, 'reddit-post.mjs');
const approveScript = resolve(__dirname, 'reddit-approve.mjs');
// The child reddit-post.mjs uses system Chrome (channel) when configured, and
// runs headful on the desktop display (Reddit blocks headless signatures).
if (!process.env.REDDIT_BROWSER_CHANNEL) process.env.REDDIT_BROWSER_CHANNEL = 'chrome';
if (process.env.REDDIT_HEADFUL === undefined) process.env.REDDIT_HEADFUL = '1';

mkdirSync(jobDir, { recursive: true });

const log = (msg) => {
  const line = `${new Date().toISOString()} ${msg}`;
  console.log(line);
  try { appendFileSync(logFile, line + '\n'); } catch (_) {}
};

if (!site || !key) {
  log('FATAL: REDDIT_SITE and REDDIT_BROWSER_KEY env vars are required.');
  process.exit(1);
}

const headers = { Authorization: 'Bearer ' + key, 'Content-Type': 'application/json' };
// A job fans out to every subreddit (measured 156-183s for three) and each
// target may wait on Reddit's challenge; a killed child would report a post
// that already went live as failed, so the ceiling is generous.
const processTimeoutMs = parseInt(process.env.REDDIT_PROCESS_TIMEOUT_MS || '420000', 10);
const approveTimeoutMs = parseInt(process.env.REDDIT_APPROVE_TIMEOUT_MS || '180000', 10);

async function poll() {
  let res;
  try {
    res = await fetch(site + '/webhooks/reddit/browser-jobs', { headers });
  } catch (e) {
    log('poll error: ' + (e.message || e));
    return;
  }
  if (res.status !== 200) { log('poll HTTP ' + res.status); return; }
  const data = await res.json().catch(() => ({}));
  const job = data?.job;
  if (!job) return; // empty queue

  const id = job.job_id;
  const targets = Array.isArray(job.subreddits) && job.subreddits.length ? job.subreddits : (job.subreddit ? [job.subreddit] : []);
  log(`job #${id}: ${job.mode} "${(job.title || '').slice(0, 60)}" -> ${targets.join(', ')}${job.profile ? ' + profile' : ''}`);

  const payload = {
    mode: job.mode,
    subreddit: job.subreddit,
    subreddits: targets,
    profile: !!job.profile,
    title: job.title,
    body: job.body || '',
    username: user,
    password: pass,
  };

  if (job.mode === 'image' && job.image_base64) {
    const ext = (job.image_type || 'image/jpeg').split('/')[1] || 'jpg';
    const imgPath = join(jobDir, `job-${id}.${/^[a-z]+$/i.test(ext) ? ext : 'jpg'}`);
    try { writeFileSync(imgPath, Buffer.from(job.image_base64, 'base64')); }
    catch (e) { await report(id, false, null, 'Could not write the image locally: ' + (e.message || e)); return; }
    payload.imagePath = imgPath;
  } else {
    payload.url = job.url || '';
  }

  const payloadFile = join(jobDir, `payload-${id}.json`);
  writeFileSync(payloadFile, JSON.stringify(payload));

  let result = null;
  try {
    // Each job runs async-notify tolerance; a slow multi-target fan-out (several
    // subreddits + profile) can take ~2-3 minutes, well past the old 150s cap.
    const run = spawnSync(process.execPath, [postScript, payloadFile], { encoding: 'utf8', timeout: processTimeoutMs });
    try { result = JSON.parse((run.stdout || '').trim()); } catch (_) {}
    rmSync(payloadFile, { force: true });
    if (payload.imagePath) rmSync(payload.imagePath, { force: true });
  } catch (e) {
    log(`job #${id}: processing threw: ${(e && e.message) || e}`);
    result = null;
  }

  const ok = !!(result && result.ok);
  log(`post result #${id}: ${ok ? 'posted' : 'failed'} ${ok ? result.url || '' : (result.error || 'browser worker failed')}`);
  await report(id, ok, result?.url || '', result?.error || 'browser worker failed');

  // Approval is a SECOND browser pass, after the outcome is recorded: the
  // account-wide unmoderated queue can be slow, and a slow queue must never
  // turn a post that already went live into a reported failure (which would
  // trip the channel's failure breaker and risk a duplicate on retry).
  if (ok) approvePosted(id, result);
}

/**
 * Approve the posts this job just made, in the account-wide unmoderated queue
 * (bin/browser/reddit-approve.mjs). Best effort by design: every failure is
 * logged and nothing is re-reported.
 */
function approvePosted(id, result) {
  const urls = Array.isArray(result?.urls) && result.urls.length
    ? result.urls
    : (result?.url ? [result.url] : []);
  if (!urls.length) return;

  let run;
  try {
    run = spawnSync(process.execPath, [approveScript, JSON.stringify({ urls })], {
      encoding: 'utf8',
      timeout: approveTimeoutMs,
    });
  } catch (e) {
    log(`approve #${id}: threw: ${(e && e.message) || e}`);
    return;
  }

  let res = null;
  try { res = JSON.parse((run.stdout || '').trim()); } catch (_) {}

  if (res && res.ok) {
    log(`approve #${id}: ${res.approved}/${res.matched} approved in the mod queue`
      + (res.dry ? ' (dry run)' : '')
      + (res.seen ? ` (${res.seen} in the queue)` : '')
      + (res.missing && res.missing.length ? ` | not in the queue: ${res.missing.join(', ')}` : ''));
  } else {
    log(`approve #${id}: failed: ${(res && res.error) || (run.stderr || '').slice(-200) || 'no output'}`);
  }
}

async function report(id, ok, url, error) {
  log(`report #${id}: ${ok ? 'posted' : 'failed'} ${ok ? url : error}`);
  try {
    await fetch(site + `/webhooks/reddit/browser-jobs/${id}/report`, {
      method: 'POST',
      headers,
      body: JSON.stringify({ ok, url: ok ? url : '', error: ok ? '' : error }),
    });
  } catch (e) {
    log('report error: ' + (e.message || e));
  }
}

log(`Started. Polling ${site} every ${pollMs / 1000}s (redirecting to r/ posts via the share-button method).`);
while (true) {
  await poll();
  await new Promise((r) => setTimeout(r, pollMs));
}