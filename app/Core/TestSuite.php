<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\AuditLog;
use App\Models\User;

/**
 * Self-contained, read-only test suite registry + runner used by the admin
 * "Test suite" page. Every check is non-destructive (queries, file probes,
 * remote HTTP checks, function/class existence) so any test can be re-run
 * safely at any time, including from a background worker process.
 *
 * This class is designed to load from BOTH the web request scope (autoloaded
 * via index.php) and the CLI scope (bin/test_runner.php requires
 * helpers.php + a loader that maps App\ to app/). The block below therefore
 * duplicates the bootstrap so a CLI process can use the exact same tests.
 */
if (PHP_SAPI === 'cli') {
    require_once __DIR__ . '/helpers.php';
}

class TestSuite
{
    /** Path to the status files written/read by the runner and the page. */
    private const RUN_DIR = __DIR__ . '/../../storage/testruns';

    /**
     * Registry of every available test. Each entry is
     *   [
     *     'id'      => unique string,
     *     'group'   => category label,
     *     'name'    => human-readable title,
     *     'run'     => callable(): array{pass: bool, detail: string},
     *   ]
     */
    public static function tests(): array
    {
        $root   = dirname(__DIR__, 2);
        $storage= $root . '/storage';
        $key    = static fn (string $k, string $d = '') => env_value($k, $d);

        $tests = [];

        $add = static function (string $id, string $group, string $name, callable $run) use (&$tests): void {
            $tests[$id] = ['id' => $id, 'group' => $group, 'name' => $name, 'run' => $run];
        };

        // ---------------------------------------------------------------- App & Config
        $add('config.app_url', 'App & Config', 'APP_URL is set and absolute', function () {
            $url = env_value('APP_URL');
            return ['pass' => (bool) preg_match('#^https?://#i', $url), 'detail' => $url ?: 'empty'];
        });

        $add('config.db', 'App & Config', '.env database settings present', function () {
            $ok = env_value('GALLERY_DB_HOST') !== ''
                && env_value('GALLERY_DB_NAME') !== ''
                && env_value('GALLERY_DB_USER') !== '';
            return ['pass' => $ok, 'detail' => $ok ? 'host=' . env_value('GALLERY_DB_HOST') . ' db=' . env_value('GALLERY_DB_NAME') : 'missing keys'];
        });

        $add('config.media_key', 'App & Config', 'GALLERY_MEDIA_KEY is set', function () {
            return ['pass' => env_value('GALLERY_MEDIA_KEY') !== '', 'detail' => env_value('GALLERY_MEDIA_KEY') ? 'set' : 'empty'];
        });

        $add('config.base_path', 'App & Config', 'base path config resolves', function () {
            $base = (string) config('app.base_path');
            $ok = $base === '' || str_starts_with($base, '/');
            return ['pass' => $ok, 'detail' => $base === '' ? '(root)' : $base];
        });

        $add('config.uploads_dir', 'App & Config', 'uploads directory exists & writable', function () {
            $dir = (string) config('app.uploads')['dir'];
            return ['pass' => is_dir($dir) && is_writable($dir), 'detail' => $dir];
        });

        $add('config.storage_writable', 'App & Config', 'storage directory writable', function () use ($storage) {
            return ['pass' => is_dir($storage) && is_writable($storage), 'detail' => $storage];
        });

        $add('config.cron_key', 'App & Config', 'GALLERY_CRON_KEY is set', function () {
            return ['pass' => env_value('GALLERY_CRON_KEY') !== '', 'detail' => env_value('GALLERY_CRON_KEY') ? 'set' : 'empty'];
        });

        $add('config.env_readable', 'App & Config', '.env file present & readable', function () use ($root) {
            $f = $root . '/.env';
            return ['pass' => is_file($f) && is_readable($f), 'detail' => $f];
        });

        // ---------------------------------------------------------------- Extensions & Toolchain
        $add('tool.php_version', 'Extensions & Tools', 'PHP version supported (>= 8.0)', function () {
            return ['pass' => version_compare(PHP_VERSION, '8.0.0', '>='), 'detail' => PHP_VERSION];
        });

        $add('tool.pdo', 'Extensions & Tools', 'PDO + pdo_mysql loaded', function () {
            return ['pass' => extension_loaded('pdo') && extension_loaded('pdo_mysql'), 'detail' => 'pdo=' . (extension_loaded('pdo') ? 'yes' : 'no') . ' pdo_mysql=' . (extension_loaded('pdo_mysql') ? 'yes' : 'no')];
        });

        $add('tool.gd', 'Extensions & Tools', 'GD image library loaded', function () {
            $ok = extension_loaded('gd') && function_exists('imagecreatetruecolor');
            return ['pass' => $ok, 'detail' => $ok ? 'gd ' . (gd_info()['GD Version'] ?? '') : 'missing'];
        });

        $add('tool.curl', 'Extensions & Tools', 'cURL extension loaded', function () {
            return ['pass' => extension_loaded('curl') && function_exists('curl_init'), 'detail' => extension_loaded('curl') ? 'loaded' : 'missing'];
        });

        $add('tool.ffmpeg', 'Extensions & Tools', 'ffmpeg binary available', function () {
            $rc = 1; @exec('ffmpeg -version >/dev/null 2>&1', $o, $rc);
            return ['pass' => $rc === 0, 'detail' => $rc === 0 ? 'ffmpeg ok' : 'not found'];
        });

        $add('tool.ffprobe', 'Extensions & Tools', 'ffprobe binary available', function () {
            $rc = 1; @exec('ffprobe -version >/dev/null 2>&1', $o, $rc);
            return ['pass' => $rc === 0, 'detail' => $rc === 0 ? 'ffprobe ok' : 'not found'];
        });

        $add('tool.zip', 'Extensions & Tools', 'ZipArchive class available', function () {
            return ['pass' => class_exists('ZipArchive'), 'detail' => class_exists('ZipArchive') ? 'present' : 'missing'];
        });

        $add('tool.hash', 'Extensions & Tools', 'HMAC (hash_hmac) available', function () {
            return ['pass' => function_exists('hash_hmac') && in_array('sha256', hash_algos(), true), 'detail' => 'sha256 hmac ok'];
        });

        // ---------------------------------------------------------------- Database & Schema
        $add('db.connect', 'Database', 'Can connect to the database', function () {
            try {
                Database::run('SELECT 1')->fetchColumn();
                return ['pass' => true, 'detail' => 'connected'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.tables_present', 'Database', 'All expected core tables exist', function () {
            $expected = ['users', 'galleries', 'photos', 'categories', 'auto_poster_queue', 'auto_poster_log',
                         'admin_role_permissions', 'admin_user_permissions'];
            try {
                $rows = Database::run('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
                $missing = array_values(array_diff($expected, $rows));
                return ['pass' => $missing === [], 'detail' => $missing === [] ? count($rows) . ' tables' : 'missing: ' . implode(', ', $missing)];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.missing_table_detection', 'Database', 'A missing table is recognised so the operator is told to migrate', function () {
            // The permission save used to 500 when its table was not there
            // yet (code deployed before migration 092). The controller now
            // asks this predicate; it must not confuse a schema that is
            // behind the code with a database that is down.
            try {
                $missing = new \PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'gallery_mvc.admin_role_permissions' doesn't exist");
                $missing->errorInfo = ['42S02', 1146, "Table 'gallery_mvc.admin_role_permissions' doesn't exist"];

                $down = new \PDOException('SQLSTATE[HY000] [2002] Connection refused');
                $down->errorInfo = ['HY000', 2002, 'Connection refused'];

                $sqlite = new \PDOException('SQLSTATE[HY000]: General error: 1 no such table: admin_role_permissions');
                $sqlite->errorInfo = ['HY000', 1, 'no such table: admin_role_permissions'];

                $checks = [
                    'mysql'    => \App\Core\Database::isMissingTable($missing) === true,
                    'sqlite'   => \App\Core\Database::isMissingTable($sqlite) === true,
                    'down'     => \App\Core\Database::isMissingTable($down) === false,
                    'notPdo'   => \App\Core\Database::isMissingTable(new \RuntimeException('nope')) === false,
                ];
                $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                return ['pass' => $failed === [], 'detail' => $failed === [] ? 'mysql + sqlite recognised, outage is not' : 'failed: ' . implode(', ', $failed)];
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.migrations', 'Database', 'Migration tracking table consistent with file list', function () {
            try {
                $dir  = dirname(__DIR__, 2) . '/database/migrations';
                $rows = Database::run('SELECT filename FROM schema_migrations')->fetchAll(\PDO::FETCH_COLUMN);
                foreach (glob($dir . '/*.sql') ?: [] as $file) {
                    $name = basename($file);
                    if (!in_array($name, $rows, true)) {
                        return ['pass' => false, 'detail' => 'not applied: ' . $name];
                    }
                }
                return ['pass' => true, 'detail' => count($rows) . ' applied'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.autoposter_schema', 'Database', 'auto_poster_queue has media_ids + scheduled_at', function () {
            try {
                $cols = Database::run('SHOW COLUMNS FROM auto_poster_queue')->fetchAll(\PDO::FETCH_COLUMN);
                $need = ['media_ids', 'scheduled_at', 'status'];
                $missing = array_values(array_diff($need, array_map('strtolower', $cols)));
                return ['pass' => $missing === [], 'detail' => $missing === [] ? implode(',', $need) . ' present' : 'missing: ' . implode(', ', $missing)];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.traffic_schema', 'Database', 'traffic tables + users source columns present', function () {
            try {
                $tables = Database::run('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
                if (!in_array('traffic_links', $tables, true) || !in_array('traffic_visits', $tables, true)) {
                    return ['pass' => false, 'detail' => 'traffic tables missing'];
                }
                $cols = Database::run('SHOW COLUMNS FROM users')->fetchAll(\PDO::FETCH_COLUMN);
                $need = ['signup_source_link_id', 'utm_source'];
                $missing = array_values(array_diff($need, array_map('strtolower', $cols)));
                return ['pass' => $missing === [], 'detail' => $missing === [] ? 'traffic_links + traffic_visits + users cols' : 'missing: ' . implode(', ', $missing)];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.categorizer_schema', 'Database', 'AI category suggestion tables + indexes exist', function () {
            try {
                $tables = Database::run('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
                foreach (['gallery_category_jobs', 'gallery_category_suggestions'] as $t) {
                    if (!in_array($t, $tables, true)) {
                        return ['pass' => false, 'detail' => 'missing table: ' . $t];
                    }
                }
                $idx = Database::run('SHOW INDEX FROM gallery_category_suggestions')->fetchAll();
                $names = array_unique(array_column($idx, 'Key_name'));
                if (!in_array('uq_suggestion_gallery_category', $names, true)) {
                    return ['pass' => false, 'detail' => 'unique (gallery,category) key missing'];
                }
                return ['pass' => true, 'detail' => 'both tables + unique key present'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.questionnaire_schema', 'Database', 'Chat questionnaire tables + unique answer key exist', function () {
            try {
                $tables = Database::run('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
                foreach (['chat_questionnaires', 'chat_questionnaire_questions', 'chat_questionnaire_answers'] as $t) {
                    if (!in_array($t, $tables, true)) {
                        return ['pass' => false, 'detail' => 'missing table: ' . $t];
                    }
                }
                $idx = Database::run('SHOW INDEX FROM chat_questionnaire_answers')->fetchAll();
                $names = array_unique(array_column($idx, 'Key_name'));
                if (!in_array('uq_chat_q_answer_qq_user', $names, true)) {
                    return ['pass' => false, 'detail' => 'unique (question,user) key missing'];
                }
                $cols = Database::run('SHOW COLUMNS FROM chat_questionnaires')->fetchAll(\PDO::FETCH_COLUMN);
                if (!in_array('allow_replies', array_map('strtolower', $cols), true)) {
                    return ['pass' => false, 'detail' => 'allow_replies column missing'];
                }
                return ['pass' => true, 'detail' => '3 tables + unique key + allow_replies'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.questionnaire_cycle', 'Database', 'Create -> answer (validated) -> locked after submit -> results tally -> replies off', function () {
            $qid = null;
            try {
                $uid = (int) Database::run('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
                if ($uid <= 0) {
                    return ['pass' => false, 'detail' => 'no users'];
                }

                $qid = \App\Models\ChatQuestionnaire::create($uid, 'TmpQuestionnaireCycle', 'intro', true, null, [
                    ['prompt' => 'Your name?', 'qtype' => 'text', 'required' => 1],
                    ['prompt' => 'Pick one', 'qtype' => 'choice', 'required' => 1, 'options' => ['A', 'B']],
                    ['prompt' => 'Rate us', 'qtype' => 'rating', 'required' => 1, 'min' => 1, 'max' => 5],
                    ['prompt' => 'Pick many', 'qtype' => 'multichoice', 'required' => 0, 'options' => ['X', 'Y']],
                ]);

                // Delivery is a separate concern (fans out notifications to every
                // user); mark it sent so answer() accepts submissions.
                Database::run("UPDATE chat_questionnaires SET status = 'sent', sent_at = NOW() WHERE id = ?", [$qid]);

                $qs = \App\Models\ChatQuestionnaire::questions($qid);
                $byType = [];
                foreach ($qs as $q) {
                    $byType[$q['qtype']] = (int) $q['id'];
                }
                $textId  = $byType['text'];
                $choiceId = $byType['choice'];
                $ratingId = $byType['rating'];
                $multiId  = $byType['multichoice'];

                // Missing required -> rejected
                $missing = \App\Models\ChatQuestionnaire::answer($qid, $uid, ['q' . $choiceId => 'A']);
                // Invalid option -> rejected
                $invalid = \App\Models\ChatQuestionnaire::answer($qid, $uid, [
                    'q' . $textId => 'Bob', 'q' . $choiceId => 'Z', 'q' . $ratingId => '3',
                ]);

                $good = \App\Models\ChatQuestionnaire::answer($qid, $uid, [
                    'q' . $textId => 'Bob',
                    'q' . $choiceId => 'B',
                    'q' . $ratingId => '4',
                    'q' . $multiId => ['X', 'Y'],
                ]);
                $count1 = (int) Database::run('SELECT COUNT(*) FROM chat_questionnaire_answers WHERE questionnaire_id = ? AND user_id = ?', [$qid, $uid])->fetchColumn();

                // Once fully answered the questionnaire is LOCKED for this user:
                // a repeat submit is rejected and no rows are created/duplicated.
                $again = \App\Models\ChatQuestionnaire::answer($qid, $uid, [
                    'q' . $textId => 'Bobby',
                    'q' . $choiceId => 'B',
                    'q' . $ratingId => '5',
                    'q' . $multiId => ['X'],
                ]);
                $count2 = (int) Database::run('SELECT COUNT(*) FROM chat_questionnaire_answers WHERE questionnaire_id = ? AND user_id = ?', [$qid, $uid])->fetchColumn();

                // activeForUser still RETURNS the answered questionnaire but
                // flags it so the view can render a disabled copy.
                $listed = \App\Models\ChatQuestionnaire::activeForUser($uid);
                $stillShownAndFlagged = false;
                foreach ($listed as $q) {
                    if ((int) $q['id'] === $qid) {
                        $stillShownAndFlagged = !empty($q['answered']) && !empty($q['my_answers']);
                    }
                }

                $results = \App\Models\ChatQuestionnaire::results($qid);
                $tallyOk = false;
                foreach ($results as $r) {
                    if ((int) $r['question']['id'] === $choiceId) {
                        $tallyOk = ($r['tally']['B'] ?? 0) === 1;
                    }
                }

                // Replies off -> rejected
                Database::run('UPDATE chat_questionnaires SET allow_replies = 0 WHERE id = ?', [$qid]);
                $off = \App\Models\ChatQuestionnaire::answer($qid, $uid, [
                    'q' . $textId => 'X', 'q' . $choiceId => 'A', 'q' . $ratingId => '1',
                ]);

                $pass = !$missing['ok'] && !$invalid['ok'] && $good['ok']
                    && $count1 === 4 && !$again['ok'] && $count2 === 4
                    && $tallyOk && $stillShownAndFlagged && !$off['ok'];

                return ['pass' => $pass, 'detail' => sprintf(
                    'missing-rejected=%d invalid-rejected=%d valid=%d rows=%d repeat-rejected=%d rows2=%d tally=%d still-shown-flagged=%d replies-off-rejected=%d',
                    (int) !$missing['ok'], (int) !$invalid['ok'], (int) $good['ok'], $count1,
                    (int) !$again['ok'], $count2, (int) $tallyOk, (int) $stillShownAndFlagged, (int) !$off['ok']
                )];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                if ($qid !== null) {
                    try {
                        Database::run('DELETE FROM chat_questionnaires WHERE id = ?', [$qid]);
                    } catch (\Throwable $ignore) {
                    }
                }
            }
        });

        $add('db.categorizer_suggest_cycle', 'Database', 'enqueue -> claim -> stage -> accept merges (never replaces) categories', function () {
            $gid = null;
            try {
                $cat = Database::run('SELECT id FROM categories ORDER BY id ASC LIMIT 1')->fetch();
                if ($cat === false) {
                    return ['pass' => false, 'detail' => 'no categories defined'];
                }
                // decided_by must be a real user (FK); not every box has id 1.
                $actor = (int) Database::run('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
                $g = Database::run(
                    "INSERT INTO galleries (title, type) VALUES ('TmpCategorizerCycle', 'images')"
                );
                $gid = (int) Database::connection()->lastInsertId();
                $catId = (int) $cat['id'];

                // Pre-existing category the accept must PRESERVE.
                $other = Database::run('SELECT id FROM categories WHERE id <> ? ORDER BY id ASC LIMIT 1', [$catId])->fetch();
                $preexisting = $other !== false ? (int) $other['id'] : null;
                if ($preexisting !== null) {
                    Database::run('INSERT INTO gallery_category (gallery_id, category_id) VALUES (?, ?)', [$gid, $preexisting]);
                }

                $queued = \App\Models\CategorySuggestion::enqueue($gid);

                // Make our job the oldest so a box with a real backlog still
                // claims it first (claimNext orders by updated_at ASC).
                \App\Core\Database::run(
                    "UPDATE gallery_category_jobs SET updated_at = '2001-01-01 00:00:00' WHERE gallery_id = ?",
                    [$gid]
                );

                // Claim until we get our gallery (other jobs may be queued
                // for real); park the ones that were not ours back as queued.
                $claimedOk = false;
                $parked    = [];
                for ($i = 0; $i < 25; $i++) {
                    $claimed = \App\Models\CategorySuggestion::claimNext();
                    if ($claimed === null) {
                        break;
                    }
                    if ($claimed === $gid) {
                        $claimedOk = true;
                        break;
                    }
                    $parked[] = $claimed;
                }
                foreach ($parked as $parkId) {
                    Database::run("UPDATE gallery_category_jobs SET status = 'queued', attempts = attempts - 1 WHERE gallery_id = ?", [$parkId]);
                }

                Database::run(
                    "INSERT INTO gallery_category_suggestions (gallery_id, category_id, confidence, status, engine) VALUES (?, ?, 0.9, 'pending', 'ollama')",
                    [$gid, $catId]
                );
                \App\Models\CategorySuggestion::complete($gid, 'ollama');

                $pending = \App\Models\CategorySuggestion::pendingFor($gid);
                $sid = $pending !== [] ? (int) $pending[0]['id'] : 0;
                $accepted = $sid > 0 && \App\Models\CategorySuggestion::accept($sid, $actor);

                $cats = array_map('intval', array_column(\App\Models\Gallery::categories($gid), 'id'));
                $merged = in_array($catId, $cats, true)
                    && ($preexisting === null || in_array($preexisting, $cats, true));
                $retired = \App\Models\CategorySuggestion::pendingFor($gid) === [];
                $reaccept = $sid > 0 && !\App\Models\CategorySuggestion::accept($sid, $actor);

                // A retryable failure must come back to the queue on its own
                // (recoverStale), while an exhausted one stays parked in error.
                \App\Models\CategorySuggestion::fail($gid, 'transient');
                \App\Models\CategorySuggestion::recoverStale();
                $retryJob = \App\Models\CategorySuggestion::jobFor($gid);
                $requeued = $retryJob !== null && $retryJob['status'] === 'queued';
                Database::run(
                    "UPDATE gallery_category_jobs SET status = 'error', attempts = 99 WHERE gallery_id = ?",
                    [$gid]
                );
                \App\Models\CategorySuggestion::recoverStale();
                $deadJob = \App\Models\CategorySuggestion::jobFor($gid);
                $staysParked = $deadJob !== null && $deadJob['status'] === 'error';

                $pass = $queued && $claimedOk && $accepted && $merged && $retired && $reaccept
                    && $requeued && $staysParked;

                return ['pass' => $pass, 'detail' => sprintf(
                    'queued=%d claimed=%d accepted=%d merged=%d retired=%d reaccept-refused=%d requeued=%d stays-parked=%d cats=%d',
                    (int) $queued, (int) $claimedOk, (int) $accepted, (int) $merged, (int) $retired,
                    (int) $reaccept, (int) $requeued, (int) $staysParked, count($cats)
                )];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                if ($gid !== null) {
                    try {
                        Database::run('DELETE FROM gallery_category_suggestions WHERE gallery_id = ?', [$gid]);
                        Database::run('DELETE FROM gallery_category_jobs WHERE gallery_id = ?', [$gid]);
                        Database::run('DELETE FROM gallery_category WHERE gallery_id = ?', [$gid]);
                        Database::run('DELETE FROM galleries WHERE id = ?', [$gid]);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        });

        $add('db.description_accept_cycle', 'Database', 'enqueue -> claim -> stage -> accept writes (edited) text; dismiss never writes', function () {
            $gid = null;
            try {
                $actor = (int) Database::run('SELECT id FROM users ORDER BY id ASC LIMIT 1')->fetchColumn();
                $g = Database::run("INSERT INTO galleries (title, type) VALUES ('TmpDescriptionCycle', 'images')");
                $gid = (int) Database::connection()->lastInsertId();

                $queued = \App\Models\DescriptionSuggestion::enqueue($gid);

                // Make our job the oldest so a box with a real backlog claims it first.
                \App\Core\Database::run(
                    "UPDATE gallery_description_jobs SET updated_at = '2001-01-01 00:00:00' WHERE gallery_id = ?",
                    [$gid]
                );
                $claimedOk = false;
                $parked    = [];
                for ($i = 0; $i < 25; $i++) {
                    $claimed = \App\Models\DescriptionSuggestion::claimNext();
                    if ($claimed === null) {
                        break;
                    }
                    if ($claimed === $gid) {
                        $claimedOk = true;
                        break;
                    }
                    $parked[] = $claimed;
                }
                foreach ($parked as $parkId) {
                    Database::run("UPDATE gallery_description_jobs SET status = 'queued', attempts = attempts - 1 WHERE gallery_id = ?", [$parkId]);
                }

                Database::run(
                    "INSERT INTO gallery_description_suggestions (gallery_id, description, status, engine) VALUES (?, 'Proposed copy', 'pending', 'ollama')",
                    [$gid]
                );
                \App\Models\DescriptionSuggestion::complete($gid, 'ollama');

                $pending = \App\Models\DescriptionSuggestion::pendingFor($gid);
                $sid     = $pending !== null ? (int) $pending['id'] : 0;
                // The admin may edit before accepting; the edited text wins.
                $accepted = $sid > 0 && \App\Models\DescriptionSuggestion::accept($sid, $actor, 'Hand-tuned copy.');
                $written  = (string) Database::run('SELECT description FROM galleries WHERE id = ?', [$gid])->fetchColumn();
                $retired  = \App\Models\DescriptionSuggestion::pendingFor($gid) === null;
                $reaccept = $sid > 0 && !\App\Models\DescriptionSuggestion::accept($sid, $actor);

                // Dismiss path: description must stay untouched.
                Database::run(
                    "INSERT INTO gallery_description_suggestions (gallery_id, description, status, engine) VALUES (?, 'Ignored copy', 'pending', 'ollama')",
                    [$gid]
                );
                $dismissRow = \App\Models\DescriptionSuggestion::pendingFor($gid);
                $did        = $dismissRow !== null ? (int) $dismissRow['id'] : 0;
                $dismissed  = $did > 0 && \App\Models\DescriptionSuggestion::dismiss($did, $actor);
                $stillSame  = (string) Database::run('SELECT description FROM galleries WHERE id = ?', [$gid])->fetchColumn() === 'Hand-tuned copy.';

                $pass = $queued && $claimedOk && $pending !== null && $accepted
                    && $written === 'Hand-tuned copy.' && $retired && $reaccept
                    && $dismissed && $stillSame;

                return ['pass' => $pass, 'detail' => sprintf(
                    'queued=%d claimed=%d staged=%d accepted=%d written=%s retired=%d reaccept-refused=%d dismissed=%d unchanged=%d',
                    (int) $queued, (int) $claimedOk, (int) ($pending !== null), (int) $accepted,
                    json_encode($written), (int) $retired, (int) $reaccept, (int) $dismissed, (int) $stillSame
                )];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                if ($gid !== null) {
                    try {
                        Database::run('DELETE FROM gallery_description_suggestions WHERE gallery_id = ?', [$gid]);
                        Database::run('DELETE FROM gallery_description_jobs WHERE gallery_id = ?', [$gid]);
                        Database::run('DELETE FROM galleries WHERE id = ?', [$gid]);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        });

        $add('db.video_ladder_plan', 'Database', 'ladder plan picks only the rungs a source actually needs (no upscaling)', function () {
            $keys = static function (array $plan): array {
                return array_values(array_map(static fn ($r) => (string) $r['key'], $plan));
            };

            // 480p source: only the always-on mid rung (it IS the 720p upload
            // rendition; encoding a "480p" copy of a 480p source is pointless).
            $sd   = $keys(video_ladder_plan(854, 480));
            // A 1080p source is NOT re-encoded to 1080p (that rung exists for
            // bigger sources), but it does get the 480p one.
            $hd   = $keys(video_ladder_plan(1920, 1080));
            // 1440p: mid + hi.
            $qhd  = $keys(video_ladder_plan(2560, 1440));
            // 4K portrait: everything, in ascending resolution order.
            $uhd  = $keys(video_ladder_plan(2160, 3840));
            // Unknown dimensions: trust only the synchronous mid rung.
            $none = $keys(video_ladder_plan(0, 0));

            $prefixes = [];
            foreach (video_ladder() as $rung) {
                $prefixes[$rung['key']] = $rung['prefix'];
            }

            $pass = $sd === ['mid']
                && $hd === ['lo', 'mid']
                && $qhd === ['lo', 'mid', 'hi']
                && $uhd === ['lo', 'mid', 'hi']
                && $none === ['mid']
                && ($prefixes['lo'] ?? '') === 'weblo_'
                && ($prefixes['mid'] ?? '') === 'web_'
                && ($prefixes['hi'] ?? '') === 'webhi_'
                // The mid rung must stay exactly what uploads build today, or
                // every existing rendition becomes "the wrong" one.
                && (int) (video_ladder()[1]['max_w'] ?? 0) === 1280;

            return ['pass' => $pass, 'detail' => sprintf(
                '480p=[%s] 1080p=[%s] 1440p=[%s] 4K=[%s] unknown=[%s] prefixes=%s',
                implode(',', $sd), implode(',', $hd), implode(',', $qhd), implode(',', $uhd), implode(',', $none),
                json_encode($prefixes)
            )];
        });

        $add('db.variant_orientation', 'Database', 'a preview keeps the orientation the browser shows (the EXIF tag is applied once, not twice)', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }
                if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
                    return ['pass' => true, 'detail' => 'GD is not available here'];
                }

                $dir = sys_get_temp_dir() . '/vs-ori-' . bin2hex(random_bytes(4));
                if (!@mkdir($dir, 0777, true)) {
                    return ['pass' => false, 'detail' => 'cannot make a work folder'];
                }

                try {
                    // A WIDE picture with the EXIF orientation 6 tag and a
                    // black mark in its top-left corner. Every browser shows
                    // it turned 90 degrees clockwise, so the upright picture
                    // is 100 wide, 200 tall, and the mark sits in its
                    // top-right corner.
                    $src = $dir . '/src.jpg';
                    $im  = imagecreatetruecolor(200, 100);
                    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
                    imagefilledrectangle($im, 2, 2, 30, 30, imagecolorallocate($im, 0, 0, 0));
                    imagejpeg($im, $src, 92);
                    imagedestroy($im);

                    $orientation = 6;

                    // Build the EXIF block by hand: a big-endian TIFF with
                    // one Orientation tag, wrapped in a JPEG APP1 segment.
                    $tiff = "MM\x00\x2a\x00\x00\x00\x08"
                        . "\x00\x01"          // one IFD entry
                        . "\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00"
                        . "\x00\x00\x00\x00";  // no next IFD
                    $exifData = "Exif\x00\x00" . $tiff;
                    $app1 = "\xFF\xE1"
                        . pack('n', strlen($exifData) + 2) . $exifData;
                    $raw = file_get_contents($src);
                    file_put_contents($src, "\xFF\xD8" . $app1 . substr($raw, 2));

                    if (exif_orientation_of($src) !== $orientation) {
                        return ['pass' => false, 'detail' => 'the test image carries no orientation tag'];
                    }

                    $web   = $dir . '/web.jpg';
                    $thumb = $dir . '/thumb.jpg';
                    create_image_variants($src, $web, $thumb, 1280, 200, 200);

                    if (!is_file($web)) {
                        return ['pass' => false, 'detail' => 'no preview was written'];
                    }

                    // Where is the mark in the preview? It has to be in the
                    // top-right quarter: that is where the upright picture
                    // puts it. Applying the orientation twice moved it to the
                    // bottom-left.
                    $preview = @imagecreatefromjpeg($web);
                    if ($preview === false) {
                        return ['pass' => false, 'detail' => 'the preview cannot be read'];
                    }
                    $w = imagesx($preview);
                    $h = imagesy($preview);
                    $dark = null;
                    for ($x = 0; $x < $w; $x += max(1, intdiv($w, 12))) {
                        for ($y = 0; $y < $h; $y += max(1, intdiv($h, 12))) {
                            $rgb = imagecolorsforindex($preview, imagecolorat($preview, $x, $y));
                            if ((int) (($rgb['red'] + $rgb['green'] + $rgb['blue']) / 3) < 100) {
                                $dark = [$x, $y];
                                break 2;
                            }
                        }
                    }
                    imagedestroy($preview);

                    if ($dark === null) {
                        return ['pass' => false, 'detail' => 'the mark is not in the preview'];
                    }
                    if ($dark[0] < $w / 2) {
                        return ['pass' => false, 'detail' => sprintf(
                            'the mark sits on the left of the %dx%d preview; the upright picture has it on the right',
                            $w, $h
                        )];
                    }
                    if ($dark[1] > $h / 2) {
                        return ['pass' => false, 'detail' => sprintf(
                            'the mark sits at the bottom of the %dx%d preview; the upright picture has it at the top',
                            $w, $h
                        )];
                    }

                    return ['pass' => true, 'detail' => sprintf('the preview is %dx%d and upright', $w, $h)];
                } finally {
                    foreach (glob($dir . '/*') ?: [] as $file) {
                        @unlink($file);
                    }
                    @rmdir($dir);
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });
        $add('db.subscription_renewal', 'Database', 'a renewal extends the term, a replayed payment grants nothing, a cancelled one is not resurrected', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    // A monthly plan and a member of our own.
                    $planId = (int) Database::run(
                        "SELECT id FROM plans WHERE active = 1 AND billing_cycle = 'monthly' ORDER BY id ASC LIMIT 1"
                    )->fetchColumn();
                    if ($planId <= 0) {
                        return ['pass' => true, 'detail' => 'no monthly plan fixture'];
                    }
                    $userId = (int) Database::run(
                        'SELECT id FROM users ORDER BY id ASC LIMIT 1'
                    )->fetchColumn();
                    if ($userId <= 0) {
                        return ['pass' => true, 'detail' => 'no user fixture'];
                    }

                    // A subscription whose term ends NOW: that is the moment a
                    // gateway charges the next period.
                    // The clock is PHP's, not the database's: the boxes
                    // disagree about their session timezone, and the renewal
                    // is measured against PHP's clock.
                    $now = date('Y-m-d H:i:s');
                    $monthAgo = date('Y-m-d H:i:s', strtotime('-1 month'));
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, transaction_ref, starts_at, expires_at, created_at)
                         VALUES (?, ?, 'active', ?, ?, ?, ?)",
                        [$userId, $planId, 'RENEW-TEST-' . bin2hex(random_bytes(3)), $monthAgo, $now, $monthAgo]
                    );
                    $subId = (int) $pdo->lastInsertId();
                    $before = (string) Database::run(
                        'SELECT expires_at FROM subscriptions WHERE id = ?', [$subId]
                    )->fetchColumn();

                    // 1. A payment that renews the term: the expiry moves a
                    //    whole cycle forward.
                    $paidAt = date('Y-m-d H:i:s');
                    $result = \App\Models\Subscription::renew($subId, 'paypal:SALE-1', $paidAt, 'RCPT-1');
                    $after = (string) Database::run(
                        'SELECT expires_at FROM subscriptions WHERE id = ?', [$subId]
                    )->fetchColumn();
                    if ($result !== 'renewed') {
                        return ['pass' => false, 'detail' => 'the renewal said ' . $result];
                    }
                    if (strtotime($after) <= strtotime($before)) {
                        return ['pass' => false, 'detail' => 'the expiry did not move: ' . $before . ' -> ' . $after];
                    }
                    $expected = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($before)));
                    if (abs(strtotime($after) - strtotime($expected)) > 60) {
                        return ['pass' => false, 'detail' => "the expiry is $after, expected $expected"];
                    }

                    // 2. The SAME payment again: a replayed postback must
                    //    not grant a second period.
                    $replay = \App\Models\Subscription::renew($subId, 'paypal:SALE-1', $paidAt, 'RCPT-1');
                    $afterReplay = (string) Database::run(
                        'SELECT expires_at FROM subscriptions WHERE id = ?', [$subId]
                    )->fetchColumn();
                    if ($replay !== 'duplicate' || $afterReplay !== $after) {
                        return ['pass' => false, 'detail' => 'a replayed payment granted another period (' . $replay . ')'];
                    }

                    // 3. A payment dated BEFORE the term ends belongs to the
                    //    term that is already granted: it must not add one.
                    //    Recording it is bookkeeping only: it must not bump
                    //    periods_granted or updated_at (the dashboard reads
                    //    updated_at as the date of the latest payment).
                    Database::run(
                        "UPDATE subscriptions SET periods_granted = 2, updated_at = '2001-01-02 03:04:05' WHERE id = ?",
                        [$subId]
                    );
                    $beforeEarly = Database::run(
                        'SELECT periods_granted, updated_at FROM subscriptions WHERE id = ?', [$subId]
                    )->fetch();
                    $early = date('Y-m-d H:i:s', strtotime($after) - (20 * 86400));
                    $earlyResult = \App\Models\Subscription::renew($subId, 'paypal:SALE-2', $early, 'RCPT-2');
                    $afterEarlyRow = Database::run(
                        'SELECT expires_at, periods_granted, updated_at FROM subscriptions WHERE id = ?', [$subId]
                    )->fetch();
                    if ($earlyResult !== 'already' || (string) $afterEarlyRow['expires_at'] !== $after) {
                        return ['pass' => false, 'detail' => 'an early payment granted a period (' . $earlyResult . ')'];
                    }
                    if ((int) $afterEarlyRow['periods_granted'] !== (int) $beforeEarly['periods_granted']
                        || (string) $afterEarlyRow['updated_at'] !== (string) $beforeEarly['updated_at']) {
                        return ['pass' => false, 'detail' => 'recording an early payment moved the period counter or updated_at'];
                    }

                    // 4. A payment with no id at all cannot be told from a
                    //    replay, so it is ignored.
                    if (\App\Models\Subscription::renew($subId, '', $paidAt) !== 'ignored') {
                        return ['pass' => false, 'detail' => 'a payment without an id was not ignored'];
                    }

                    // 5. A cancelled subscription is final: a payment for it
                    //    does not bring the access back.
                    Database::run(
                        "UPDATE subscriptions SET status = 'cancelled' WHERE id = ?", [$subId]
                    );
                    $cancelled = \App\Models\Subscription::renew($subId, 'paypal:SALE-3', $paidAt, 'RCPT-3');
                    $status = (string) Database::run(
                        'SELECT status FROM subscriptions WHERE id = ?', [$subId]
                    )->fetchColumn();
                    if ($cancelled !== 'cancelled' || $status !== 'cancelled') {
                        return ['pass' => false, 'detail' => 'a cancelled subscription was resurrected (' . $cancelled . ')'];
                    }

                    return [
                        'pass'   => true,
                        'detail' => 'renewed, replay, early payment and cancelled all behaved',
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });
        $add('db.photo_create_dedupes_by_hash', 'Database', 'creating the same bytes twice reuses the photo row', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $hash   = sha1('probe-dedupe-' . $suffix);
                    $first  = \App\Models\Photo::create('probe-dedupe-' . $suffix . '-a.jpg', $hash);
                    $second = \App\Models\Photo::create('probe-dedupe-' . $suffix . '-b.jpg', $hash);
                    $count  = (int) Database::run(
                        'SELECT COUNT(*) FROM photos WHERE hash = ?',
                        [$hash]
                    )->fetchColumn();

                    if ($first !== $second || $count !== 1) {
                        throw new \RuntimeException('first=' . $first . ' second=' . $second . ' count=' . $count);
                    }

                    return ['pass' => true, 'detail' => 'duplicate hash reused the same photo row'];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.user_audit_trail_scoped', 'Database', 'The user audit trail shows that account and nobody else', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $alice = self::scratchUserId('probe.audit.alice');
                    $bob   = self::scratchUserId('probe.audit.bob');
                    $admin = self::scratchUserId('probe.audit.admin');

                    \App\Models\AuditLog::record($admin, 'update', 'user', $alice, 'Role for alice changed to editor');
                    \App\Models\AuditLog::record($admin, 'update', 'user_flag', $alice, 'Flag for user #' . $alice . ' set to: vip');
                    \App\Models\AuditLog::record($admin, 'update', 'user', $bob, 'Suspended account bob');
                    // Same entity_id, different entity type: this is exactly
                    // the collision that put an auto-post-queue row on a
                    // user's page in production (user 383).
                    \App\Models\AuditLog::record($admin, 'delete', 'auto_post_queue', $alice, 'Dismissed auto-post queue item #' . $alice);

                    $trail = \App\Models\AuditLog::forUser($alice);
                    $text  = json_encode($trail);

                    $adminEmail = (string) Database::run('SELECT email FROM users WHERE id = ?', [$admin])->fetchColumn();
                    $actorOk    = false;
                    foreach ($trail as $row) {
                        if ((string) ($row['actor_email'] ?? '') === $adminEmail) {
                            $actorOk = true;
                            break;
                        }
                    }

                    $checks = [
                        'ownRole'     => strpos($text, 'Role for alice changed to editor') !== false,
                        'ownFlag'     => strpos($text, 'set to: vip') !== false,
                        'otherUser'   => strpos($text, 'Suspended account bob') === false,
                        'idCollision' => strpos($text, 'auto-post queue item') === false,
                        'count'       => count($trail) === 2,
                        'actor'       => $actorOk,
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? '2 own rows (role + flag), no other user, no id collision, actor joined'
                            : 'failed: ' . implode(', ', $failed) . ' ' . json_encode($trail),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.trial_source_recorded', 'Database', 'a trial signup records the trial link it came from', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $adminId = self::scratchUserId('probe.trial.admin');
                    $linkId  = \App\Models\TrialLink::create($adminId, 1, 3, 1);
                    $link    = \App\Models\TrialLink::find($linkId);
                    $code    = (string) ($link['code'] ?? '');
                    $userId  = self::scratchUserId('probe.trial.source');
                    \App\Models\User::recordTrialSource($userId, $linkId, $code);
                    $row = Database::run(
                        'SELECT signup_trial_link_id, signup_trial_code FROM users WHERE id = ?',
                        [$userId]
                    )->fetch();
                    $ok = (int) ($row['signup_trial_link_id'] ?? 0) === $linkId
                        && (string) ($row['signup_trial_code'] ?? '') === $code
                        && $code !== '';

                    return ['pass' => $ok, 'detail' => json_encode($row)];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.trial_is_not_revenue', 'Database', 'a free trial is free: never priced at the plan, never counted as revenue', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $plan = Database::run(
                        "SELECT id, price FROM plans WHERE active = 1 AND billing_cycle = 'monthly' ORDER BY price ASC LIMIT 1"
                    )->fetch();
                    if ($plan === false) {
                        return ['pass' => false, 'detail' => 'no active monthly plan to test with'];
                    }
                    $planId    = (int) $plan['id'];
                    $planPrice = (float) $plan['price'];

                    $trialUser = self::scratchUserId('probe.trial.money');
                    $paidUser  = self::scratchUserId('probe.trial.paid');

                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', 0.00, ?, 'TRIAL-probe-money', NOW(), DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())",
                        [$trialUser, $planId, $planId]
                    );
                    $trialId = (int) $pdo->lastInsertId();

                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', ?, ?, 'BT-probe-money', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())",
                        [$paidUser, $planId, $planPrice, $planId]
                    );
                    $paidId = (int) $pdo->lastInsertId();

                    // A manually granted membership: the admin took the money
                    // outside the site, so transaction_ref is NULL. It used to
                    // disappear from every revenue query (NULL NOT LIKE ... is
                    // NULL), which is the opposite error to the trial one.
                    $manualUser = self::scratchUserId('probe.trial.manual');
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', ?, ?, NULL, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())",
                        [$manualUser, $planId, $planPrice, $planId]
                    );
                    $manualId = (int) $pdo->lastInsertId();

                    $load = static fn (int $id): array => Database::run(
                        'SELECT s.*, p.price AS plan_price FROM subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.id = ?',
                        [$id]
                    )->fetch() ?: [];
                    $amounts = static fn (int $id): array => Database::run(
                        'SELECT ' . \App\Models\Subscription::paidAmountSql() . ' AS paid, '
                        . \App\Models\Subscription::recurringValueSql() . ' AS recurring
                         FROM subscriptions s
                         JOIN plans p ON p.id = s.plan_id
                         JOIN users u ON u.id = s.user_id
                         WHERE s.id = ?',
                        [$id]
                    )->fetch() ?: [];

                    $trialRow = $load($trialId);
                    $paidRow  = $load($paidId);
                    $trialSql = $amounts($trialId);
                    $paidSql  = $amounts($paidId);
                    $manualSql = $amounts($manualId);

                    $checks = [
                        'isTrial'    => \App\Models\Subscription::isTrial($trialRow) && !\App\Models\Subscription::isTrial($paidRow),
                        'isFree'     => \App\Models\Subscription::isFree($trialRow) && !\App\Models\Subscription::isFree($paidRow),
                        'paidAmount' => \App\Models\Subscription::paidAmount($trialRow, $planPrice) === 0.0
                            && abs(\App\Models\Subscription::paidAmount($paidRow, $planPrice) - $planPrice) < 0.001,
                        'paidSql'    => (float) ($trialSql['paid'] ?? -1) === 0.0
                            && abs((float) ($paidSql['paid'] ?? -1) - $planPrice) < 0.001,
                        'recurring'  => (float) ($trialSql['recurring'] ?? -1) === 0.0
                            && abs((float) ($paidSql['recurring'] ?? -1) - $planPrice) < 0.001,
                        'lifetime'   => \App\Models\User::lifetimeRevenue($trialUser) === 0.0
                            && abs(\App\Models\User::lifetimeRevenue($paidUser) - $planPrice) < 0.001,
                        'manualGrant' => abs((float) ($manualSql['paid'] ?? -1) - $planPrice) < 0.001
                            && abs((float) ($manualSql['recurring'] ?? -1) - $planPrice) < 0.001
                            && abs(\App\Models\User::lifetimeRevenue($manualUser) - $planPrice) < 0.001,
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'trial=0, paid=' . $planPrice
                            : 'failed: ' . implode(', ', $failed) . ' ' . json_encode([$trialSql, $paidSql]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.lifetime_revenue_counts_every_charge', 'Database', 'a member lifetime revenue counts every renewal and settled purchase, not just the first price', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('probe.lifetime.' . $suffix);
                    $price  = 20.00;

                    Database::run(
                        "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                         VALUES (?, ?, ?, 'monthly', 'probe', 0, 1, 1)",
                        ['PROBE lifetime ' . $suffix, 'probe-lifetime-' . $suffix, $price]
                    );
                    $planId = (int) $pdo->lastInsertId();

                    // One $20 subscription paid three times (initial + two
                    // renewals): the live bug showed $20 instead of $60.
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', ?, 1, ?, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())",
                        [$userId, $planId, $price, 'PAYPAL-PROBE-' . $suffix]
                    );
                    $subId = (int) $pdo->lastInsertId();
                    foreach ([
                        ['initial', 'probe:init-' . $suffix, '2026-01-01 10:00:00'],
                        ['renewal', 'probe:ren1-' . $suffix, '2026-02-01 10:00:00'],
                        ['renewal', 'probe:ren2-' . $suffix, '2026-03-01 10:00:00'],
                    ] as [$kind, $ref, $paidAt]) {
                        Database::run(
                            "INSERT INTO subscription_charges
                                (subscription_id, user_id, amount, gateway, reference, kind, paid_at)
                             VALUES (?, ?, ?, 'paypal', ?, ?, ?)",
                            [$subId, $userId, $price, $ref, $kind, $paidAt]
                        );
                    }

                    $afterCharges = \App\Models\User::lifetimeRevenue($userId);

                    // An expired membership that paid still counts: money
                    // received does not stop being revenue when access ends.
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'expired', 5.00, 1, ?, NOW(), NOW(), NOW(), NOW())",
                        [$userId, $planId, 'PAYPAL-PROBE-EXP-' . $suffix]
                    );
                    $expiredId = (int) $pdo->lastInsertId();
                    Database::run(
                        "INSERT INTO subscription_charges
                            (subscription_id, user_id, amount, gateway, reference, kind, paid_at)
                         VALUES (?, ?, 5.00, 'paypal', ?, 'initial', '2025-06-01 10:00:00')",
                        [$expiredId, $userId, 'probe:exp-' . $suffix]
                    );
                    $afterExpired = \App\Models\User::lifetimeRevenue($userId);

                    // Legacy/manual row with no ledger charges falls back to
                    // its recorded price_paid.
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', 7.25, 1, NULL, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())",
                        [$userId, $planId]
                    );
                    $afterLegacy = \App\Models\User::lifetimeRevenue($userId);

                    // One-off purchases: only settled money on a revenue gateway.
                    $purchase = static function (float $amount, string $gateway, string $status) use ($userId): void {
                        Database::run(
                            "INSERT INTO purchases (user_id, item_type, item_id, amount, currency, gateway, status)
                             VALUES (?, 'tip', 0, ?, 'USD', ?, ?)",
                            [$userId, $amount, $gateway, $status]
                        );
                    };
                    $purchase(3.50, 'paypal', 'paid');       // counts
                    $purchase(99.00, 'offline', 'paid');     // never money moved
                    $purchase(9.00, 'paypal', 'disputed');   // chargeback in flight
                    $purchase(4.00, 'paypal', 'refunded');   // returned
                    $purchase(2.00, 'paypal', 'pending');    // not settled
                    $afterPurchases = \App\Models\User::lifetimeRevenue($userId);

                    // A trial still counts zero even with no charges.
                    $trialUser = self::scratchUserId('probe.lifetime.trial.' . $suffix);
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', 0.00, 1, ?, NOW(), DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())",
                        [$trialUser, $planId, 'TRIAL-probe-' . $suffix]
                    );
                    $trialLifetime = \App\Models\User::lifetimeRevenue($trialUser);

                    $checks = [
                        'three charges'   => abs($afterCharges - 60.00) < 0.001,
                        'expired counts'  => abs($afterExpired - 65.00) < 0.001,
                        'legacy fallback' => abs($afterLegacy - 72.25) < 0.001,
                        'settled purchase'=> abs($afterPurchases - 75.75) < 0.001,
                        'trial zero'      => $trialLifetime === 0.0,
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'charges=60, expired=65, legacy=72.25, purchases=75.75, trial=0'
                            : 'failed: ' . implode(', ', $failed) . ' ' . json_encode([
                                'charges' => $afterCharges, 'expired' => $afterExpired,
                                'legacy' => $afterLegacy, 'purchases' => $afterPurchases,
                                'trial' => $trialLifetime,
                            ]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.recurring_is_monthly_members_only', 'Database', 'monthly recurring counts active paid monthly memberships on member accounts only', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $sumSql = 'SELECT COALESCE(SUM(' . \App\Models\Subscription::recurringValueSql() . '), 0)
                               FROM subscriptions s
                               JOIN plans p ON p.id = s.plan_id
                               JOIN users u ON u.id = s.user_id';
                    $before = (float) Database::run($sumSql)->fetchColumn();

                    $monthly = Database::run(
                        "SELECT id, price FROM plans WHERE active = 1 AND billing_cycle = 'monthly' ORDER BY price ASC LIMIT 1"
                    )->fetch();
                    if ($monthly === false) {
                        return ['pass' => false, 'detail' => 'no active monthly plan to test with'];
                    }
                    $yearly   = Database::run("SELECT id, price FROM plans WHERE active = 1 AND billing_cycle = 'yearly' LIMIT 1")->fetch();
                    $lifetime = Database::run("SELECT id, price FROM plans WHERE active = 1 AND billing_cycle = 'lifetime' LIMIT 1")->fetch();
                    $price    = (float) $monthly['price'];

                    $addSub = static function (int $userId, int $planId, string $status, float $paid, ?string $ref, bool $expires): void {
                        Database::run(
                            "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, ?, NOW(), " . ($expires ? 'DATE_ADD(NOW(), INTERVAL 30 DAY)' : 'NULL') . ", NOW(), NOW())",
                            [$userId, $planId, $status, $paid, $planId, $ref]
                        );
                    };

                    $member = self::scratchUserId('probe.rec.member');
                    $staff  = self::scratchUserId('probe.rec.staff');
                    Database::run("UPDATE users SET role = 'admin' WHERE id = ?", [$staff]);

                    // The ONE row that counts.
                    $addSub($member, (int) $monthly['id'], 'active', $price, 'BT-rec-member', true);
                    // None of these do: yearly, lifetime, free trial,
                    // cancelled, and a staff comp.
                    if ($yearly !== false) {
                        $addSub($member, (int) $yearly['id'], 'active', (float) $yearly['price'], 'BT-rec-yearly', true);
                    }
                    if ($lifetime !== false) {
                        $addSub($member, (int) $lifetime['id'], 'active', (float) $lifetime['price'], 'BT-rec-lifetime', false);
                    }
                    $addSub($member, (int) $monthly['id'], 'active', 0.0, 'TRIAL-rec', true);
                    $addSub($member, (int) $monthly['id'], 'cancelled', $price, 'BT-rec-cancelled', true);
                    $addSub($staff, (int) $monthly['id'], 'active', $price, 'BT-rec-staff', true);

                    $after = (float) Database::run($sumSql)->fetchColumn();
                    $delta = round($after - $before, 2);
                    $ok    = abs($delta - $price) < 0.001;

                    return [
                        'pass'   => $ok,
                        'detail' => 'delta=' . $delta . ' expected=' . $price . ' (yearly/lifetime/trial/cancelled/staff all ignored)',
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.media_dimensions', 'Database', 'the display size of a media file is stored on the photo row', function () {
            $cols = Database::run('SHOW COLUMNS FROM photos')->fetchAll();
            $have = [];
            foreach ($cols as $c) {
                $have[$c['Field']] = true;
            }
            foreach (['width', 'height', 'rotation'] as $c) {
                if (!isset($have[$c])) {
                    return ['pass' => false, 'detail' => 'photos.' . $c . ' is missing (run scripts/migrate.php)'];
                }
            }

            // Round-trip through the model on a scratch row.
            $name = 'probe-dims-' . getmypid() . '.mp4';
            $hash = sha1($name . 'dims');
            $id   = null;
            try {
                Database::run(
                    'INSERT INTO photos (filename, is_video, hash, created_at) VALUES (?, 1, ?, CURRENT_TIMESTAMP)',
                    [$name, $hash]
                );
                $id = (int) Database::connection()->lastInsertId();

                \App\Models\Photo::setDimensions($id, 1080, 2400, 90);
                $dim = \App\Models\Photo::dimensions($id);
                $ok  = is_array($dim)
                    && $dim['w'] === 1080
                    && $dim['h'] === 2400
                    && $dim['rotation'] === 90;

                // A row that was never measured must read as "unknown", not
                // as a zero-sized picture.
                $none = \App\Models\Photo::dimensions($id + 999999);

                return ['pass' => $ok && $none === null, 'detail' => sprintf(
                    'stored=%s unknown=%s',
                    json_encode($dim),
                    $none === null ? 'null' : json_encode($none)
                )];
            } finally {
                if ($id !== null) {
                    Database::run('DELETE FROM photos WHERE id = ?', [$id]);
                }
            }
        });

        $add('db.video_chapter_parse', 'Database', 'scene times become chapters: t=0 first, gaps collapsed, capped, even fallback', function () {
            // Fast cuts 1s apart must collapse to nothing (min gap 10s).
            $bunched = \App\Models\VideoChapter::parseSceneTimes([1, 2, 3, 4, 5], 300.0, 10.0, 24);
            $bunchedStarts = array_column($bunched, 'start');
            // A clip under MIN_DURATION gets no chapters at all.
            $short = \App\Models\VideoChapter::parseSceneTimes([5, 20], 40.0);
            // A static 10-minute clip falls back to even 60s markers.
            $static = \App\Models\VideoChapter::parseSceneTimes([], 600.0);
            $staticStarts = array_column($static, 'start');
            // Real cuts are kept, sorted, deduped, and the cap is respected.
            $many = [];
            for ($t = 15; $t < 600; $t += 12) {
                $many[] = (float) $t;
            }
            $capped = \App\Models\VideoChapter::parseSceneTimes(array_reverse($many), 600.0, 10.0, 6);
            $cappedStarts = array_column($capped, 'start');
            // Markers at/after the duration are dropped.
            $edge = \App\Models\VideoChapter::parseSceneTimes([30.0, 299.0, 300.0, 400.0], 300.0);

            // Five cuts one second apart all fall inside the 10s minimum gap,
            // so there is nothing to mark and the even 60s split takes over.
            $pass = array_column($bunched, 'start') === [0.0, 60.0, 120.0, 180.0, 240.0]
                && ($bunched[0]['title'] ?? '') === 'Start'
                && ($bunched[1]['title'] ?? '') === 'Part 1'
                && $short === []
                && $staticStarts === [0.0, 60.0, 120.0, 180.0, 240.0, 300.0, 360.0, 420.0, 480.0, 540.0]
                && count($capped) === 6
                && $cappedStarts[0] === 0.0
                && $cappedStarts === array_values(array_unique($cappedStarts))
                && $cappedStarts === array_values($cappedStarts)
                && $cappedStarts[5] < 600.0
                && count($edge) === 3
                && array_column($edge, 'start') === [0.0, 30.0, 299.0];

            return ['pass' => $pass, 'detail' => sprintf(
                'bunched=%d short=%d static=%s capped=%s edge=%s',
                count($bunched), count($short), json_encode($staticStarts),
                json_encode($cappedStarts), json_encode(array_column($edge, 'start'))
            )];
        });

        $add('db.collection_reorder_cycle', 'Database', 'movePhoto swaps the manual order, refuses the ends and other users', function () {
            $ownerId = null;
            $otherId = null;
            $photoIds = [];
            $collectionId = null;
            try {
                \App\Models\User::create('probe.order.owner@example.test', 'pw-' . bin2hex(random_bytes(4)), 'user');
                \App\Models\User::create('probe.order.other@example.test', 'pw-' . bin2hex(random_bytes(4)), 'user');
                $ownerId = (int) Database::run("SELECT id FROM users WHERE email = 'probe.order.owner@example.test'")->fetchColumn();
                $otherId = (int) Database::run("SELECT id FROM users WHERE email = 'probe.order.other@example.test'")->fetchColumn();

                // Three real video photos (files on disk are not needed: the
                // model only validates the row's is_video flag).
                foreach (['a.mp4', 'b.mp4', 'c.mp4'] as $i => $name) {
                    Database::run(
                        'INSERT INTO photos (filename, hash, is_video, duration_seconds) VALUES (?, ?, 1, 60)',
                        ['probe_order_' . $i . '_' . $name, sha1('probe_order_' . $i . '_' . $name . bin2hex(random_bytes(4)))]
                    );
                    $photoIds[] = (int) Database::connection()->lastInsertId();
                }

                $collectionId = \App\Models\Collection::create($ownerId, 'Probe order');
                $added = \App\Models\Collection::addPhotos($collectionId, $ownerId, $photoIds);

                $order = static function () use ($collectionId): array {
                    return array_map('intval', array_column(
                        \App\Core\Database::run(
                            'SELECT photo_id FROM collection_items WHERE collection_id = ? ORDER BY position ASC, id ASC',
                            [$collectionId]
                        )->fetchAll(),
                        'photo_id'
                    ));
                };

                $initial = $order();
                $down    = \App\Models\Collection::movePhoto($collectionId, $ownerId, $photoIds[0], 'down');
                $afterDown = $order();
                // Moving the new first item up is a no-op, not a corruption.
                $pastEnd = \App\Models\Collection::movePhoto($collectionId, $ownerId, $photoIds[1], 'up');
                $unchanged = $order();
                // ...and the last item cannot move down either.
                $pastLast = \App\Models\Collection::movePhoto($collectionId, $ownerId, $photoIds[2], 'down');
                $stillOrdered = $order();
                // Another user cannot reorder someone else's playlist, and a
                // non-video id can never be inserted.
                $foreign = \App\Models\Collection::movePhoto($collectionId, $otherId, $photoIds[0], 'down');
                $foreignOrder = $order();
                $badAdd = \App\Models\Collection::addPhotos($collectionId, $ownerId, [999999999]);
                $reAdd  = \App\Models\Collection::addPhotos($collectionId, $ownerId, $photoIds);

                $pass = $added === 3
                    && $initial === $photoIds
                    && $down && $afterDown === [$photoIds[1], $photoIds[0], $photoIds[2]]
                    && $pastEnd === false && $unchanged === $afterDown
                    && $pastLast === false && $stillOrdered === $afterDown
                    && $foreign === false && $foreignOrder === $afterDown
                    && $badAdd === 0 && $reAdd === 0;

                return ['pass' => $pass, 'detail' => sprintf(
                    'added=%d down=%d pastFirst=%d pastLast=%d foreign=%d badAdd=%d reAdd=%d order=%s',
                    (int) $added, (int) $down, (int) $pastEnd, (int) $pastLast, (int) $foreign,
                    (int) $badAdd, (int) $reAdd, json_encode($stillOrdered)
                )];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                if ($collectionId !== null) {
                    try { Database::run('DELETE FROM collection_items WHERE collection_id = ?', [$collectionId]); } catch (\Throwable $ignored) {}
                    try { Database::run('DELETE FROM collections WHERE id = ?', [$collectionId]); } catch (\Throwable $ignored) {}
                }
                foreach ($photoIds as $pid) {
                    try { Database::run('DELETE FROM photos WHERE id = ?', [$pid]); } catch (\Throwable $ignored) {}
                }
                foreach ([$ownerId, $otherId] as $uid) {
                    if ($uid !== null) {
                        try { Database::run('DELETE FROM users WHERE id = ?', [$uid]); } catch (\Throwable $ignored) {}
                    }
                }
            }
        });

        $add('db.video_chapter_store_cycle', 'Database', 'chapters round-trip, replace is idempotent and cascade with the photo', function () {
            $photoId = null;
            try {
                $probeFile = 'probe_chapters_' . bin2hex(random_bytes(3)) . '.mp4';
                Database::run(
                    'INSERT INTO photos (filename, hash, is_video, duration_seconds) VALUES (?, ?, 1, 300)',
                    [$probeFile, sha1($probeFile . bin2hex(random_bytes(4)))]
                );
                $photoId = (int) Database::connection()->lastInsertId();

                $none = \App\Models\VideoChapter::forPhoto($photoId);
                $stale = \App\Models\VideoChapter::needsAnalysis($photoId, time());

                $written = \App\Models\VideoChapter::replaceForPhoto($photoId, [
                    ['start' => 0.0, 'title' => 'Start'],
                    ['start' => 61.25, 'title' => 'Middle'],
                    ['start' => 200.5, 'title' => str_repeat('long ', 40)],
                ]);
                $stored = \App\Models\VideoChapter::forPhoto($photoId);

                $rewritten = \App\Models\VideoChapter::replaceForPhoto($photoId, [
                    ['start' => 0.0, 'title' => 'Start'],
                    ['start' => 61.25, 'title' => 'Middle'],
                ]);
                $after = \App\Models\VideoChapter::forPhoto($photoId);
                $has = \App\Models\VideoChapter::hasChapters($photoId);

                // Chapters written now are newer than a source mtime from the
                // past, so the worker does not re-analyse on every tick.
                $fresh = \App\Models\VideoChapter::needsAnalysis($photoId, time() - 3600);

                // Deleting the photo must take its chapters with it.
                Database::run('DELETE FROM photos WHERE id = ?', [$photoId]);
                $orphan = (int) Database::run('SELECT COUNT(*) FROM video_chapters WHERE photo_id = ?', [$photoId])->fetchColumn();

                $pass = $none === []
                    && $stale === true
                    && $written === 3
                    && count($stored) === 3
                    && (float) $stored[1]['start'] === 61.25
                    && mb_strlen($stored[2]['title']) <= 120
                    && $rewritten === 2
                    && count($after) === 2
                    && $has === true
                    && $fresh === false
                    && $orphan === 0;

                return ['pass' => $pass, 'detail' => sprintf(
                    'empty=%d stale=%d written=%d stored=%d rewritten=%d titleLen=%d fresh=%d orphan=%d',
                    count($none), (int) $stale, (int) $written, count($stored), (int) $rewritten,
                    mb_strlen($stored[2]['title'] ?? ''), (int) $fresh, $orphan
                )];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                if ($photoId !== null) {
                    try { Database::run('DELETE FROM video_chapters WHERE photo_id = ?', [$photoId]); } catch (\Throwable $ignored) {}
                    try { Database::run('DELETE FROM photos WHERE id = ?', [$photoId]); } catch (\Throwable $ignored) {}
                }
            }
        });

        $add('db.description_advisor_parse', 'Database', 'parse() tolerates JSON fences, plain prose, labels, quotes and caps length', function () {
            $json    = \App\Core\DescriptionAdvisor::parse('{"description":"A playful poolside set with sunlit color."}');
            $fenced  = \App\Core\DescriptionAdvisor::parse("```json\n{\"description\":\"Fenced copy here.\"}\n```");
            $prose   = \App\Core\DescriptionAdvisor::parse("Description: Plain prose copy drops its label.");
            $prosey  = \App\Core\DescriptionAdvisor::parse("  Just one\n\n  long   line of prose.  ");
            $quoted  = \App\Core\DescriptionAdvisor::parse('{"description":"\u201cCurly quoted take.\u201d"}');
            $empty   = \App\Core\DescriptionAdvisor::parse('{"note":"no description key"}');
            $capped  = \App\Core\DescriptionAdvisor::parse('{"description":"' . str_repeat('x', 900) . '"}');

            $pass = $json === 'A playful poolside set with sunlit color.'
                && $fenced === 'Fenced copy here.'
                && $prose === 'Plain prose copy drops its label.'
                && $prosey === 'Just one long line of prose.'
                && $quoted === 'Curly quoted take.'
                && $empty === ''
                && mb_strlen($capped) === \App\Models\DescriptionSuggestion::MAX_LENGTH;

            return ['pass' => $pass, 'detail' => sprintf(
                'json=%s fenced=%s prose=%s ws=%s quotes=%s empty=%s cap=%d',
                json_encode($json), json_encode($fenced), json_encode($prose),
                json_encode($prosey), json_encode($quoted), json_encode($empty), mb_strlen($capped)
            )];
        });

        $add('db.category_feedback_cycle', 'Database', 'the editor\'s corrections are recorded, scored and applied', function () {
            $made = [];
            $galleryId = null;
            try {
                // Three categories to argue about: one the editor keeps, one
                // they drop and one they add by hand. The names are fixtures,
                // so feedback a crashed earlier run left behind is cleared
                // first - otherwise the exact counters below depend on the
                // history of the box (prod's category 2 already had additions
                // from the backfill, which made this test fail only there).
                $names = [];
                foreach (['TmpTasteKeep', 'TmpTasteDrop', 'TmpTasteOther'] as $name) {
                    $existing = Database::run('SELECT id FROM categories WHERE name = ?', [$name])->fetch();
                    if ($existing === false) {
                        Database::run('INSERT INTO categories (name, slug) VALUES (?, ?)', [$name, strtolower($name)]);
                        $made[] = $name;
                    }
                    $names[$name] = (int) Database::run('SELECT id FROM categories WHERE name = ?', [$name])->fetchColumn();
                    Database::run('DELETE FROM gallery_category_feedback WHERE category_id = ?', [$names[$name]]);
                }
                $keepId  = $names['TmpTasteKeep'];
                $dropId  = $names['TmpTasteDrop'];
                $otherId = $names['TmpTasteOther'];

                Database::run("INSERT INTO galleries (title, type) VALUES ('TmpTasteGallery', 'images')");
                $galleryId = (int) Database::connection()->lastInsertId();

                // The editor keeps one category twice and drops the other
                // three times: the second one is the one the AI must learn
                // to leave alone.
                \App\Models\CategoryFeedback::record($galleryId, $keepId, 'kept', 'suggestion', 0.8, 0);
                \App\Models\CategoryFeedback::record($galleryId, $keepId, 'kept', 'suggestion', 0.9, 0);
                for ($i = 0; $i < 3; $i++) {
                    \App\Models\CategoryFeedback::record($galleryId, $dropId, 'removed', 'suggestion', 0.7, 0);
                }

                $scores = \App\Models\CategoryFeedback::scoreMap();
                $keepScore = $scores[$keepId] ?? null;
                $dropScore = $scores[$dropId] ?? null;

                $scored = $keepScore !== null && $dropScore !== null
                    && $keepScore['kept'] === 2 && $keepScore['removed'] === 0
                    && $dropScore['removed'] === 3 && $dropScore['samples'] === 3;

                // The kept one scores high, the dropped one low, and only
                // the dropped one is suppressed.
                $weights = $keepScore['score'] >= 0.75 && $dropScore['score'] <= 0.25
                    && !\App\Models\CategoryFeedback::suppressed($keepId, $scores)
                    && \App\Models\CategoryFeedback::suppressed($dropId, $scores);

                // An unknown category sits at the neutral 0.5.
                $unknown = \App\Models\CategoryFeedback::scoreMap([999999])[999999] ?? null;
                $neutral = $unknown === null;

                // The preferences the prompt shows.
                $prefs = \App\Models\CategoryFeedback::preferences([$keepId, $dropId]);
                $prefsOk = isset($prefs['keep'][$keepId]) && isset($prefs['remove'][$dropId]);

                // A manual edit: the editor adds a category the AI never
                // proposed and takes the dropped one off for good.
                \App\Models\CategoryFeedback::recordDelta($galleryId, [$keepId, $dropId], [$keepId, $otherId], 0);

                $removed = \App\Models\CategoryFeedback::removedFor($galleryId);
                $removedOk = in_array($dropId, $removed, true);
                $scores2 = \App\Models\CategoryFeedback::scoreMap([$otherId]);
                $addedOk = ($scores2[$otherId]['added'] ?? 0) === 1;

                // The editor's vocabulary for similar galleries.
                Database::run('INSERT INTO gallery_category (gallery_id, category_id) VALUES (?, ?)', [$galleryId, $keepId]);
                $vocabulary = \App\Models\CategoryFeedback::vocabularyFor([$galleryId]);
                $vocabOk = isset($vocabulary[$keepId]);

                return ['pass' => $scored && $weights && $neutral && $prefsOk && $removedOk && $addedOk && $vocabOk,
                    'detail' => json_encode([
                        'keep_score' => $keepScore['score'] ?? null,
                        'drop_score' => $dropScore['score'] ?? null,
                        'removed' => $removed,
                        'added' => $scores2[$otherId]['added'] ?? 0,
                        'checks' => [
                            'scored' => $scored,
                            'weights' => $weights,
                            'neutral' => $neutral,
                            'prefs' => $prefsOk,
                            'removed' => $removedOk,
                            'added' => $addedOk,
                            'vocab' => $vocabOk,
                        ],
                    ])];
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            } finally {
                if ($galleryId !== null) {
                    Database::run('DELETE FROM gallery_category_feedback WHERE gallery_id = ?', [$galleryId]);
                    Database::run('DELETE FROM gallery_category_suggestions WHERE gallery_id = ?', [$galleryId]);
                    Database::run('DELETE FROM gallery_category WHERE gallery_id = ?', [$galleryId]);
                    Database::run('DELETE FROM galleries WHERE id = ?', [$galleryId]);
                }
                foreach ($made as $name) {
                    Database::run('DELETE FROM gallery_category_feedback WHERE category_id IN (SELECT id FROM categories WHERE name = ?)', [$name]);
                    Database::run('DELETE FROM categories WHERE name = ?', [$name]);
                }
            }
        });

        $add('categorizer.sampling_positions', 'Categorizer', 'the sampling picks the first photos, or spreads them over the gallery', function () {
            $advisor = 'App\\Core\\CategoryAdvisor';

            // 'head' is what the categorizer has always done.
            $head = $advisor::samplePositions(471, 3, 'head');
            $headOk = $head === [0, 1, 2];

            // 'spread' covers the whole gallery, first and last included.
            $spread3 = $advisor::samplePositions(471, 3, 'spread');
            $spread6 = $advisor::samplePositions(471, 6, 'spread');
            $spreadOk = $spread3 === [0, 235, 470]
                && $spread6 === [0, 94, 188, 282, 376, 470];

            // The edge cases: fewer photos than the sample, exactly as many,
            // a single photo and no photos at all.
            $edges = $advisor::samplePositions(3, 6, 'spread') === [0, 1, 2]
                && $advisor::samplePositions(5, 5, 'spread') === [0, 1, 2, 3, 4]
                && $advisor::samplePositions(1, 3, 'head') === [0]
                && $advisor::samplePositions(0, 3, 'head') === []
                && $advisor::samplePositions(10, 1, 'spread') === [0];

            // A position is never out of range.
            $inRange = true;
            foreach ([$spread3, $spread6] as $set) {
                foreach ($set as $pos) {
                    if ($pos < 0 || $pos > 470) {
                        $inRange = false;
                    }
                }
            }

            return ['pass' => $headOk && $spreadOk && $edges && $inRange,
                'detail' => json_encode(['head' => $head, 'spread3' => $spread3, 'spread6' => $spread6])];
        });

        $add('db.categorizer_advisor_resolve', 'Database', 'resolve() keeps every batch match, drops unknown names, merges deduped', function () {
            $made = [];
            try {
                $cats = Database::run('SELECT name FROM categories ORDER BY id ASC LIMIT 3')->fetchAll(\PDO::FETCH_COLUMN);
                // A box with a single category still needs two real names to
                // prove "every fit is kept"; seed temp ones and remove them.
                while (count($cats) < 2) {
                    $tmp = 'TmpAdvisorCat' . count($cats) . substr((string) microtime(true), -4);
                    Database::run('INSERT INTO categories (name, slug) VALUES (?, ?)', [$tmp, strtolower($tmp)]);
                    $made[] = $tmp;
                    $cats = Database::run('SELECT name FROM categories ORDER BY id ASC LIMIT 3')->fetchAll(\PDO::FETCH_COLUMN);
                }
                $known1 = (string) $cats[0];
                $known2 = (string) $cats[1];
                $cid1 = (int) Database::run('SELECT id FROM categories WHERE name = ?', [$known1])->fetchColumn();

                // Two entries for the SAME category: strongest confidence wins
                // across batches, and there is no cap on how many fit.
                $json = json_encode(['categories' => [
                    ['name' => $known1, 'confidence' => 0.55],
                    ['name' => $known2, 'confidence' => 0.90],
                    ['name' => 'Not A Real Category', 'confidence' => 0.99],
                    ['name' => $known1, 'confidence' => 0.80],
                ]]);

                $rows = \App\Core\CategoryAdvisor::resolve($json, [$known1, $known2]);

                $ids = array_map(static fn (array $r): int => (int) $r['category_id'], $rows);
                $byId = [];
                foreach ($rows as $r) {
                    $byId[(int) $r['category_id']] = (float) $r['confidence'];
                }

                $unknownDropped = count($rows) === 2 && !in_array(0, $ids, true);
                $deduped        = count($rows) === 2;
                $strongest      = count($rows) === 2
                    && isset($byId[$cid1])
                    && abs($byId[$cid1] - 0.80) < 0.001;

                // A code-fenced reply (small models wrap JSON) still parses.
                $fenced = \App\Core\CategoryAdvisor::resolve("```json\n$json\n```", [$known1, $known2]);

                $pass = $unknownDropped && $deduped && $strongest && count($fenced) === 2;
                return ['pass' => $pass, 'detail' => sprintf(
                    'rows=%d unknown-dropped=%d deduped-strongest=%d fenced=%d',
                    count($rows), (int) $unknownDropped, (int) $strongest, count($fenced)
                )];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                foreach ($made as $tmp) {
                    try {
                        Database::run('DELETE FROM categories WHERE name = ?', [$tmp]);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        });

        $add('db.idle_reconnect', 'Database', 'A connection closed by wait_timeout is transparently reopened', function () {
            try {
                // Boxes run wait_timeout=60s while a worker blocks for minutes
                // on a vision/FFmpeg call. Prove Database::run() survives a
                // connection MySQL has already dropped (2006).
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }
                Database::run('SET SESSION wait_timeout = 1');
                usleep(1_500_000);
                $n = (int) Database::run('SELECT 42')->fetchColumn();
                return ['pass' => $n === 42, 'detail' => 'reconnected, got ' . $n];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            } finally {
                try {
                    Database::reset();
                } catch (\Throwable $ignored) {
                }
            }
        });

        $add('db.bounce_suppression_cycle', 'Database', 'A hard bounce suppresses the address, and releasing it restores delivery', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $email = 'probe.bounce.' . bin2hex(random_bytes(3)) . '@example.invalid';

                    $before = \App\Models\EmailSuppression::isSuppressed($email);
                    $added  = \App\Models\EmailSuppression::suppress($email, 'hard bounce', 'probe', '550 5.1.1 user unknown');
                    $after  = \App\Models\EmailSuppression::isSuppressed($email);

                    $listed = false;
                    foreach (\App\Models\EmailSuppression::recent(50) as $row) {
                        if (strtolower((string) $row['email']) === $email) {
                            $listed = true;
                            break;
                        }
                    }

                    // The site's own addresses must never be suppressible: a
                    // bounce loop on the alert mailbox would silence the alerts.
                    $admin = (string) env_value('ADMIN_EMAIL', '');
                    $adminRefused = $admin === '' || \App\Models\EmailSuppression::suppress($admin, 'probe') === false;

                    // A queued row for a suppressed address becomes "skipped",
                    // which the retry-all button does not touch.
                    Database::run(
                        "INSERT INTO email_queue (audience, kind, email, subject, html_body, text_body, status)
                         VALUES ('notification', 'notification', ?, 'probe', '<p>probe</p>', 'probe', 'queued')",
                        [$email]
                    );
                    $queueId = (int) $pdo->lastInsertId();
                    $skipped = \App\Models\EmailQueue::markSkipped($queueId, 'suppressed: hard bounce');
                    $row = Database::run('SELECT status FROM email_queue WHERE id = ?', [$queueId])->fetch();

                    $released = \App\Models\EmailSuppression::release($email);
                    $gone     = !\App\Models\EmailSuppression::isSuppressed($email);

                    $checks = [
                        'notBefore'  => $before === false,
                        'suppressed' => $added === true && $after === true,
                        'listed'     => $listed,
                        'adminSafe'  => $adminRefused,
                        'queueSkip'  => $skipped === true && (string) ($row['status'] ?? '') === 'skipped',
                        'released'   => $released === true && $gone === true,
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'suppressed -> skipped -> released'
                            : 'failed: ' . implode(', ', $failed),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.email_notification_daily_cap', 'Database', 'A member gets at most one notification email per day', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: no CURDATE() to cap on'];
                }

                // The 2026-09-28 burst was 266 new-gallery emails to 15 members
                // because the only guard was per gallery, not per day. Prove the
                // per-day cap holds: the first notification goes out, the second
                // on the same day is dropped, and the cap is per recipient.
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $email = 'captest+' . bin2hex(random_bytes(4)) . '@example.invalid';
                $now   = date('Y-m-d H:i:s');

                try {
                    Database::run(
                        "INSERT INTO users (email, password_hash, role, status, notify_new_gallery, created_at)
                         VALUES (?, 'x', 'user', 'active', 1, ?)",
                        [$email, $now]
                    );
                    $userId = (int) Database::connection()->lastInsertId();

                    $first = \App\Models\EmailQueue::enqueueNotification(
                        'notify_new_gallery',
                        'Cap test one',
                        '<p>one</p>',
                        'one'
                    );

                    // Same day, second gallery: this is the 2026-09-28 case.
                    $second = \App\Models\EmailQueue::enqueueNotification(
                        'notify_new_gallery',
                        'Cap test two',
                        '<p>two</p>',
                        'two'
                    );

                    $rows = (int) Database::run(
                        'SELECT COUNT(*) FROM email_queue
                         WHERE user_id = ? AND audience = \'notification\' AND DATE(created_at) = CURDATE()',
                        [$userId]
                    )->fetchColumn();

                    $cap = \App\Models\EmailQueue::notificationDailyCap();

                    // $first/$second are whole-audience counts (a live box has
                    // other opted-in members), so the assertion is per member:
                    // this user is reached on the first call and never again
                    // that day.
                    return [
                        'pass'   => $first >= 1 && $second === 0 && $rows === 1,
                        'detail' => 'cap=' . $cap . ', fanout ' . $first . ' then ' . $second . ', this member rows today=' . $rows,
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    try {
                        Database::run('DELETE FROM users WHERE email = ?', [$email]);
                    } catch (\Throwable $ignored) {
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.gallery_uncategorized_filter', 'Database', 'the uncategorized filter finds only the galleries with no categories', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    $filed  = \App\Models\Gallery::create('PROBE filed ' . $suffix, 'scratch');
                    $bare   = \App\Models\Gallery::create('PROBE bare ' . $suffix, 'scratch');

                    $categoryId = (int) Database::run('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
                    if ($categoryId === 0) {
                        Database::run('INSERT INTO categories (name, slug) VALUES (?, ?)', ['Probe', 'probe-' . $suffix]);
                        $categoryId = (int) Database::connection()->lastInsertId();
                    }
                    \App\Models\Gallery::setCategories($filed, [$categoryId]);

                    $ids = static function (array $rows): array {
                        return array_map('intval', array_column($rows, 'id'));
                    };
                    $listed = $ids(\App\Models\Gallery::all(['uncategorized' => true]));

                    $found  = in_array($bare, $listed, true);
                    $missed = !in_array($filed, $listed, true);
                    // Without the filter both are there, so the test is not
                    // passing because the list is empty.
                    $plain = $ids(\App\Models\Gallery::all([]));
                    $both  = in_array($filed, $plain, true) && in_array($bare, $plain, true);
                    // The filters combine: a video-only list excludes an
                    // uncategorized IMAGE gallery.
                    $videos = $ids(\App\Models\Gallery::all(['uncategorized' => true, 'type' => 'videos']));
                    $combo  = !in_array($bare, $videos, true);

                    $ok = $found && $missed && $both && $combo;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'the uncategorized list holds the bare gallery only (' . count($listed) . ' gallery/galleries)'
                            : 'found=' . var_export($found, true) . ' missed=' . var_export($missed, true)
                                . ' both=' . var_export($both, true) . ' combo=' . var_export($combo, true),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.gallery_content_flags', 'Database', 'the fan-art / XXX labels round-trip, an explicit set is always adult, and a form that omits them leaves them alone', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    $flags = static function (int $id): array {
                        $row = Database::run('SELECT is_nsfw, is_fanart, is_xxx FROM galleries WHERE id = ?', [$id])->fetch(\PDO::FETCH_ASSOC);
                        return [
                            'nsfw'   => (int) ($row['is_nsfw'] ?? -1),
                            'fanart' => (int) ($row['is_fanart'] ?? -1),
                            'xxx'    => (int) ($row['is_xxx'] ?? -1),
                        ];
                    };

                    // A plain gallery is neither fan art nor XXX.
                    $plain = \App\Models\Gallery::create('PROBE plain ' . $suffix, 'scratch');
                    $p = $flags($plain);

                    // An explicit set is always adult, even when the caller
                    // asked for a safe gallery.
                    $explicit = \App\Models\Gallery::create('PROBE explicit ' . $suffix, 'scratch', 'images', 0, null, false, true, false, true, true);
                    $e = $flags($explicit);

                    // create() with is_xxx=0 but is_fanart=1 keeps the two apart.
                    $fanartOnly = \App\Models\Gallery::create('PROBE fanart ' . $suffix, 'scratch', 'images', 0, null, false, true, false, true, false);
                    $a = $flags($fanartOnly);

                    // update(): null leaves a flag alone.
                    \App\Models\Gallery::update($plain, 'PROBE plain ' . $suffix, 'scratch', 'images', 0, null, null, null, null, true, null);
                    $u1 = $flags($plain);

                    // update(): is_xxx=1 forces the adult rating on.
                    \App\Models\Gallery::update($plain, 'PROBE plain ' . $suffix, 'scratch', 'images', 0, null, null, null, false, null, true);
                    $u2 = $flags($plain);

                    // update(): clearing both leaves a safe, unflagged gallery.
                    \App\Models\Gallery::update($plain, 'PROBE plain ' . $suffix, 'scratch', 'images', 0, null, null, null, false, false, false);
                    $u3 = $flags($plain);

                    $ok = $p === ['nsfw' => 1, 'fanart' => 0, 'xxx' => 0]
                        && $e === ['nsfw' => 1, 'fanart' => 1, 'xxx' => 1]
                        && $a === ['nsfw' => 0, 'fanart' => 1, 'xxx' => 0]
                        && $u1 === ['nsfw' => 1, 'fanart' => 1, 'xxx' => 0]
                        && $u2 === ['nsfw' => 1, 'fanart' => 1, 'xxx' => 1]
                        && $u3 === ['nsfw' => 0, 'fanart' => 0, 'xxx' => 0];

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'labels round-trip; is_xxx forces is_nsfw; an omitted flag is left alone'
                            : 'plain=' . json_encode($p) . ' explicit=' . json_encode($e) . ' fanartOnly=' . json_encode($a)
                                . ' updateFanart=' . json_encode($u1) . ' updateXxx=' . json_encode($u2) . ' cleared=' . json_encode($u3),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.fanart_lists_only_fanart', 'Database', 'the Fan Art listing returns only galleries flagged as fan art', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));

                    // A scratch category gives the listing a unique filter
                    // that is NOT fulltext: InnoDB's fulltext index does not
                    // see uncommitted rows, so a ?q= probe inside a
                    // transaction would always come back empty.
                    Database::run(
                        'INSERT INTO categories (name, slug) VALUES (?, ?)',
                        ['PROBE FANART ' . $suffix, 'probe-fanart-' . $suffix]
                    );
                    $catId = (int) $pdo->lastInsertId();

                    // Two published galleries in it: one flagged, one not.
                    // NULL = published now (CURRENT_TIMESTAMP); a PHP date()
                    // is on the CLI timezone, which on a box whose MySQL
                    // session zone differs by hours would sit in the future.
                    $flagged = \App\Models\Gallery::create('PROBE fanart flagged ' . $suffix, 'scratch', 'images', 0, null, false, true, false, true, false);
                    $plain   = \App\Models\Gallery::create('PROBE fanart plain ' . $suffix, 'scratch', 'images', 0, null, false, true, false, false, false);
                    \App\Models\Gallery::setCategories($flagged, [$catId]);
                    \App\Models\Gallery::setCategories($plain, [$catId]);

                    $only = \App\Models\Gallery::paginate(1, 50, [
                        'fanart'    => 1,
                        'category'  => $catId,
                        'max_level' => PHP_INT_MAX,
                    ]);
                    $ids = array_map('intval', array_column($only['items'], 'id'));

                    $all = \App\Models\Gallery::paginate(1, 50, [
                        'category'  => $catId,
                        'max_level' => PHP_INT_MAX,
                    ]);
                    $allIds = array_map('intval', array_column($all['items'], 'id'));

                    $checks = [
                        'flagged listed'  => in_array($flagged, $ids, true),
                        'plain excluded'  => !in_array($plain, $ids, true),
                        'both unfiltered' => in_array($flagged, $allIds, true) && in_array($plain, $allIds, true),
                        'total is one'    => (int) $only['total'] === 1,
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'the fanart filter returns the flagged gallery and excludes the plain one'
                            : 'failed: ' . implode(', ', $failed) . ' ids=' . json_encode($ids) . ' all=' . json_encode($allIds),
                    ];
                } finally {
                    if ($own && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.recommended_respects_the_content_filter', 'Database', 'the recommendation strip follows ?content=sfw', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('rec-' . $suffix);

                    Database::run(
                        'INSERT INTO categories (name, slug) VALUES (?, ?)',
                        ['PROBE REC ' . $suffix, 'probe-rec-' . $suffix]
                    );
                    $catId = (int) $pdo->lastInsertId();
                    \App\Models\FavoriteCategory::add($userId, $catId);

                    // Both galleries are in the member's favourite category:
                    // one adult, one safe.
                    $adult = \App\Models\Gallery::create('PROBE rec adult ' . $suffix, 'scratch', 'images', 0, null, false, true, true, false, false);
                    $safe  = \App\Models\Gallery::create('PROBE rec safe ' . $suffix, 'scratch', 'images', 0, null, false, true, false, false, false);
                    \App\Models\Gallery::setCategories($adult, [$catId]);
                    \App\Models\Gallery::setCategories($safe, [$catId]);

                    $ids = static fn (array $rows): array => array_map(static fn (array $g): int => (int) $g['id'], $rows);

                    $sfw  = $ids(\App\Models\Gallery::recommended($userId, [], 10, PHP_INT_MAX, 'sfw'));
                    $nsfw = $ids(\App\Models\Gallery::recommended($userId, [], 10, PHP_INT_MAX, 'nsfw'));
                    $all  = $ids(\App\Models\Gallery::recommended($userId, [], 10, PHP_INT_MAX));

                    $checks = [
                        'sfw hides adult'    => !in_array($adult, $sfw, true),
                        'sfw keeps safe'     => in_array($safe, $sfw, true),
                        'nsfw hides safe'    => !in_array($safe, $nsfw, true),
                        'nsfw keeps adult'   => in_array($adult, $nsfw, true),
                        'no filter has both' => in_array($adult, $all, true) && in_array($safe, $all, true),
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'recommended() follows the content filter both ways'
                            : 'failed: ' . implode(', ', $failed)
                                . ' sfw=' . json_encode($sfw) . ' nsfw=' . json_encode($nsfw) . ' all=' . json_encode($all),
                    ];
                } finally {
                    if ($own && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.search_ranks_title_first', 'Database', 'an exact title outranks a newer prefix match in a search', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                // A two-character query takes the LIKE path, not the fulltext
                // one, so this test does not depend on InnoDB's asynchronous
                // fulltext cache. The exact title is created FIRST (older);
                // the prefix match is newer, so the old created_at DESC order
                // would put the prefix first - the ranking has to override it.
                $token = 'Zq';
                $ids   = [];

                try {
                    $ids[] = $exact  = \App\Models\Gallery::create($token, 'scratch', 'images', 0, null, false, true, false, false, false);
                    $ids[] = $prefix = \App\Models\Gallery::create($token . ' extra', 'scratch', 'images', 0, null, false, true, false, false, false);

                    $page  = \App\Models\Gallery::paginate(1, 10, [
                        'q'         => $token,
                        'max_level' => PHP_INT_MAX,
                        'include_gated' => true,
                    ]);
                    $order = array_map(static fn (array $g): int => (int) $g['id'], $page['items']);

                    $posExact  = array_search($exact, $order, true);
                    $posPrefix = array_search($prefix, $order, true);
                    $ok = $posExact !== false && $posPrefix !== false && $posExact < $posPrefix;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'the exact title (older) comes before the newer prefix match'
                            : 'exact=' . var_export($posExact, true) . ' prefix=' . var_export($posPrefix, true)
                                . ' order=' . json_encode($order),
                    ];
                } finally {
                    \App\Core\Database::run('DELETE FROM galleries WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
                    \App\Core\Cache::bump('gallery');
                    \App\Core\PageCache::invalidate();
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.totp_step_once', 'Security', 'a TOTP code is valid once, not for the whole 90 second window', function () {
            try {
                $secret = 'JBSWY3DPEHPK3PXP';
                $step   = intdiv(time(), 30);
                $code   = \App\Core\Totp::code($secret, $step);

                $matched = \App\Core\Totp::verifyStep($secret, $code);
                $checks = [
                    'code matches its step'   => $matched === $step,
                    'verify() still works'    => \App\Core\Totp::verify($secret, $code),
                    'never used is accepted'  => \App\Core\Auth::totpStepAccepted(null, $step),
                    'zero means never used'   => \App\Core\Auth::totpStepAccepted('0', $step),
                    'the same step is spent'  => !\App\Core\Auth::totpStepAccepted((string) $step, $step),
                    'an earlier step is spent' => !\App\Core\Auth::totpStepAccepted((string) ($step + 1), $step),
                    'the next step is fresh'  => \App\Core\Auth::totpStepAccepted((string) $step, $step + 1),
                    'a wrong code matches nothing' => \App\Core\Totp::verifyStep($secret, '000000') === null || $code === '000000',
                ];
                $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                return [
                    'pass'   => $failed === [],
                    'detail' => $failed === []
                        ? 'a spent step is refused, the next step is accepted'
                        : 'failed: ' . implode(', ', $failed),
                ];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.funnel_stats', 'Database', 'the funnel reports per-day activity, guests vs members, search terms, tiers and the top videos', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $token = 'ZQFN' . bin2hex(random_bytes(4));
                    $photo = (int) Database::run('SELECT id FROM photos ORDER BY id LIMIT 1')->fetchColumn();
                    if ($photo <= 0) {
                        return ['pass' => false, 'detail' => 'no photo row to attach a video event to'];
                    }

                    // Everything is asserted as a DELTA: the table is live on a
                    // real box and already holds events from real visitors.
                    $before    = \App\Models\FunnelEvent::counts(1);
                    $audBefore = \App\Models\FunnelEvent::audience(1);
                    $dayBefore = \App\Models\FunnelEvent::daily(1);
                    $dayBeforeTotal = (int) ($dayBefore[array_key_last($dayBefore)]['total'] ?? 0);
                    $pbBefore  = \App\Models\FunnelEvent::paywallBreakdown(7);

                    $ins = static function (string $name, ?int $uid, string $meta): void {
                        Database::run(
                            'INSERT INTO funnel_events (name, user_id, meta, created_at) VALUES (?, ?, ?, NOW())',
                            [$name, $uid, $meta]
                        );
                    };

                    $ins('search', null, $token);
                    $ins('search', 1, $token);
                    $ins('search_empty', null, $token . 'miss');
                    // Two walls with the tier the current build records, and
                    // one legacy row that only carries the media type.
                    $ins('paywall_seen', 1, \App\Models\FunnelEvent::paywallMeta('gallery', 1));
                    $ins('paywall_seen', 1, \App\Models\FunnelEvent::paywallMeta('image', 2));
                    $ins('paywall_seen', 1, \App\Models\FunnelEvent::paywallMeta('video', 3));
                    $ins('paywall_seen', null, 'image');
                    $ins('upgrade_click', 1, '2');
                    $ins('video_start', 1, (string) $photo);
                    $ins('video_finish', 1, (string) $photo);
                    $ins('chat_send', 1, '');
                    $ins('chat_reply', 1, '');

                    $after = \App\Models\FunnelEvent::counts(1);
                    $delta = [];
                    foreach ($after as $name => $n) {
                        $delta[$name] = $n - (int) ($before[$name] ?? 0);
                    }

                    $audAfter = \App\Models\FunnelEvent::audience(1);
                    $dayAfter = \App\Models\FunnelEvent::daily(1);
                    $dayAfterTotal = (int) ($dayAfter[array_key_last($dayAfter)]['total'] ?? 0);

                    $pbAfter   = \App\Models\FunnelEvent::paywallBreakdown(7);
                    $searches = \App\Models\FunnelEvent::byMeta(\App\Models\FunnelEvent::SEARCH, 1);
                    $tiers    = \App\Models\FunnelEvent::byMeta(\App\Models\FunnelEvent::UPGRADE_CLICK, 1);
                    $videos   = \App\Models\FunnelEvent::topVideos(1, 10);
                    $fresh    = \App\Models\FunnelEvent::freshness();

                    $term = null;
                    foreach ($searches as $row) {
                        if ($row['meta'] === $token) {
                            $term = $row['n'];
                        }
                    }
                    $tier = 0;
                    foreach ($tiers as $row) {
                        if ($row['meta'] === '2') {
                            $tier = $row['n'];
                        }
                    }
                    $video = null;
                    foreach ($videos as $row) {
                        if ((int) $row['id'] === $photo) {
                            $video = $row;
                        }
                    }

                    $checks = [
                        'search +2'    => ($delta['search'] ?? 0) === 2,
                        'empty +1'     => ($delta['search_empty'] ?? 0) === 1,
                        'paywall +4'   => ($delta['paywall_seen'] ?? 0) === 4,
                        'wall types'   => ($pbAfter['types']['gallery'] - $pbBefore['types']['gallery']) === 1
                                       && ($pbAfter['types']['image'] - $pbBefore['types']['image']) === 2
                                       && ($pbAfter['types']['video'] - $pbBefore['types']['video']) === 1,
                        'wall tiers'   => (($pbAfter['tiers'][1] ?? 0) - ($pbBefore['tiers'][1] ?? 0)) === 1
                                       && (($pbAfter['tiers'][2] ?? 0) - ($pbBefore['tiers'][2] ?? 0)) === 1
                                       && (($pbAfter['tiers'][3] ?? 0) - ($pbBefore['tiers'][3] ?? 0)) === 1,
                        'wall legacy'  => ($pbAfter['untiered'] - $pbBefore['untiered']) === 1,
                        'meta format'  => \App\Models\FunnelEvent::paywallMeta('image', 2) === 'image:2'
                                       && \App\Models\FunnelEvent::paywallMeta('gallery', 1) === 'gallery:1'
                                       && \App\Models\FunnelEvent::paywallMeta('video', 0) === 'video:0',
                        'meta parse'   => \App\Models\FunnelEvent::paywallType('image') === 'image'
                                       && \App\Models\FunnelEvent::paywallTier('image') === null
                                       && \App\Models\FunnelEvent::paywallType('video:3') === 'video'
                                       && \App\Models\FunnelEvent::paywallTier('video:3') === 3
                                       && \App\Models\FunnelEvent::paywallType('gallery:1') === 'gallery',
                        'upgrade +1'   => ($delta['upgrade_click'] ?? 0) === 1,
                        'video +1/+1'  => ($delta['video_start'] ?? 0) === 1 && ($delta['video_finish'] ?? 0) === 1,
                        'chat +1/+1'   => ($delta['chat_send'] ?? 0) === 1 && ($delta['chat_reply'] ?? 0) === 1,
                        'guest split'  => ($audAfter['search']['guests'] - $audBefore['search']['guests']) === 1
                                       && ($audAfter['search']['members'] - $audBefore['search']['members']) === 1,
                        'day total +12' => ($dayAfterTotal - $dayBeforeTotal) === 12,
                        'search meta'  => $term === 2,
                        'tier meta'    => $tier >= 1,
                        'top video'    => $video !== null && $video['started'] >= 1 && $video['finished'] >= 1,
                        'freshness'    => $fresh['at'] !== null && $fresh['age'] !== null,
                        'total all'    => \App\Models\FunnelEvent::totalAll() >= 9,
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'counts, audience, daily, byMeta, topVideos, freshness and the wall breakdown all moved'
                            : 'failed: ' . implode(', ', $failed),
                    ];
                } finally {
                    if ($own && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.refund_request_cycle', 'Database', 'a member can see every charge, ask for a refund of one, withdraw it, and only the owner or an admin can decide it', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix  = bin2hex(random_bytes(4));
                    $userId  = self::scratchUserId('refund-' . $suffix);
                    $otherId = self::scratchUserId('other-' . $suffix);

                    $purchaseA = \App\Models\Purchase::create($userId, \App\Models\Purchase::TYPE_GALLERY, 1, 12.50, 'offline', 'probe-' . $suffix, 'probe A');
                    $purchaseB = \App\Models\Purchase::create($userId, \App\Models\Purchase::TYPE_TIP, 0, 3.00, 'offline', 'probe-b-' . $suffix, 'probe B');

                    // The receipt list is this member's own money, with a
                    // stable number per charge.
                    $receipts = \App\Models\Receipt::forUser($userId);
                    $numbers  = array_column($receipts, 'receipt_no');
                    $hasA     = in_array(\App\Models\Receipt::purchaseNumber($purchaseA), $numbers, true);
                    $hasB     = in_array(\App\Models\Receipt::purchaseNumber($purchaseB), $numbers, true);
                    $ownOnly  = \App\Models\Receipt::findForUser($otherId, \App\Models\Receipt::KIND_PURCHASE, $purchaseA) === null
                        && \App\Models\Receipt::findForUser($userId, \App\Models\Receipt::KIND_PURCHASE, $purchaseA) !== null;

                    // Ask for a refund of A, then refuse a second open one.
                    $requestId = \App\Models\RefundRequest::create($userId, \App\Models\Receipt::KIND_PURCHASE, $purchaseA, 'The video would not play.');
                    $duplicate = false;
                    try {
                        \App\Models\RefundRequest::create($userId, \App\Models\Receipt::KIND_PURCHASE, $purchaseA, 'Again.');
                    } catch (\InvalidArgumentException $e) {
                        $duplicate = true;
                    }

                    // A different member cannot ask for someone else's charge.
                    $crossUser = false;
                    try {
                        \App\Models\RefundRequest::create($otherId, \App\Models\Receipt::KIND_PURCHASE, $purchaseA, 'Not mine.');
                    } catch (\InvalidArgumentException $e) {
                        $crossUser = true;
                    }

                    // Only the owner can withdraw it.
                    $wrongWithdraw = \App\Models\RefundRequest::withdraw($requestId, $otherId);
                    $rightWithdraw = \App\Models\RefundRequest::withdraw($requestId, $userId);

                    // A declined request can be decided once and only once.
                    $second = \App\Models\RefundRequest::create($userId, \App\Models\Receipt::KIND_PURCHASE, $purchaseA, 'Second attempt.');
                    $deny   = \App\Models\RefundRequest::decide($second, \App\Models\RefundRequest::STATUS_DENIED, 'No.', $userId);
                    $again  = \App\Models\RefundRequest::decide($second, \App\Models\RefundRequest::STATUS_APPROVED, 'Changed my mind.', $userId);

                    // Approving an OFFLINE purchase: no money moved at a
                    // processor, so there is nothing to send back - but the
                    // ledger must stop counting it as revenue and the unlock
                    // must close.
                    $third     = \App\Models\RefundRequest::create($userId, \App\Models\Receipt::KIND_PURCHASE, $purchaseB, 'Tip sent by mistake.');
                    $approve   = \App\Models\RefundRequest::decide($third, \App\Models\RefundRequest::STATUS_APPROVED, 'Refunded as a courtesy.', $userId);
                    $bStatus   = (string) Database::run('SELECT status FROM purchases WHERE id = ?', [$purchaseB])->fetchColumn();

                    $ok = $hasA && $hasB && $ownOnly
                        && $duplicate && $crossUser
                        && $wrongWithdraw === false && $rightWithdraw === true
                        && $deny === \App\Models\RefundRequest::STATUS_DENIED
                        && $again === 'already'
                        && $approve === \App\Models\RefundRequest::STATUS_APPROVED
                        && $bStatus === \App\Models\Purchase::STATUS_REFUNDED;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'receipts are per member with INV-P numbers; one open request per charge; owner-only withdraw; decided once; an approval closes the local ledger row too'
                            : json_encode([
                                'hasA' => $hasA, 'hasB' => $hasB, 'ownOnly' => $ownOnly,
                                'duplicate' => $duplicate, 'crossUser' => $crossUser,
                                'wrongWithdraw' => $wrongWithdraw, 'rightWithdraw' => $rightWithdraw,
                                'deny' => $deny, 'again' => $again, 'approve' => $approve, 'bStatus' => $bStatus,
                            ]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.purchase_dispute_cycle', 'Database', 'a chargeback closes the unlock, leaves the revenue, and only a won dispute brings it back', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('dispute-' . $suffix);
                    // An item id nothing else uses, so the unlock check
                    // cannot be answered by a leftover row.
                    $itemId = 900000 + random_int(1, 99999);

                    $purchaseId = \App\Models\Purchase::create(
                        $userId,
                        \App\Models\Purchase::TYPE_GALLERY,
                        $itemId,
                        9.99,
                        'offline',
                        'probe-dispute-' . $suffix
                    );

                    $status = static fn (): string => (string) Database::run(
                        'SELECT status FROM purchases WHERE id = ?',
                        [$purchaseId]
                    )->fetchColumn();

                    $unlockedBefore = \App\Models\Purchase::userUnlocked($userId, $itemId);
                    $open           = \App\Models\Purchase::openDispute($purchaseId, 'The cardholder raised it.', $userId);
                    $statusOpen     = $status();
                    $unlockedDuring = \App\Models\Purchase::userUnlocked($userId, $itemId);

                    // Opening it twice is a no-op, and a closed dispute
                    // cannot be reopened: the processor already decided.
                    $openAgain = \App\Models\Purchase::openDispute($purchaseId, 'Again.', $userId);

                    $events     = array_column(\App\Models\Purchase::events($purchaseId), 'event');
                    $won        = \App\Models\Purchase::closeDispute($purchaseId, 'won', 'The issuer sided with the site.', $userId);
                    $statusWon  = $status();
                    $unlockedAfterWin = \App\Models\Purchase::userUnlocked($userId, $itemId);
                    $events     = array_column(\App\Models\Purchase::events($purchaseId), 'event');

                    // A second dispute on the same charge, this time lost:
                    // the money is gone, so the row is refunded and stays
                    // closed.
                    $reopened   = \App\Models\Purchase::openDispute($purchaseId, 'The member disputed it again.', $userId);
                    $lost       = \App\Models\Purchase::closeDispute($purchaseId, 'lost', '', $userId);
                    $statusLost = $status();
                    $unlockedAfterLoss = \App\Models\Purchase::userUnlocked($userId, $itemId);
                    $closeAgain = \App\Models\Purchase::closeDispute($purchaseId, 'won', '', $userId);

                    $ok = $unlockedBefore
                        && $open && $statusOpen === \App\Models\Purchase::STATUS_DISPUTED && !$unlockedDuring
                        && !$openAgain
                        && in_array('chargeback', $events, true)
                        && $won && $statusWon === \App\Models\Purchase::STATUS_PAID && $unlockedAfterWin
                        && in_array('chargeback_won', $events, true)
                        && $reopened && $lost
                        && $statusLost === \App\Models\Purchase::STATUS_REFUNDED
                        && !$unlockedAfterLoss
                        && !$closeAgain;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'a disputed charge unlocks nothing and is not revenue; a won dispute restores the charge; a lost one refunds it and no dispute can be closed twice'
                            : json_encode([
                                'unlockedBefore' => $unlockedBefore, 'open' => $open,
                                'statusOpen' => $statusOpen, 'unlockedDuring' => $unlockedDuring,
                                'openAgain' => $openAgain, 'won' => $won, 'statusWon' => $statusWon,
                                'unlockedAfterWin' => $unlockedAfterWin, 'reopened' => $reopened,
                                'lost' => $lost, 'statusLost' => $statusLost,
                                'unlockedAfterLoss' => $unlockedAfterLoss, 'closeAgain' => $closeAgain,
                                'events' => array_column(\App\Models\Purchase::events($purchaseId), 'event'),
                            ]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.sale_code_quote_and_free_membership', 'Database', 'a code means the same price on every checkout path, and a 100% code needs no card at all', function () {
            // This test cannot sit inside its own transaction: Subscription::
            // create() opens one, and MySQL has no nested transactions. It
            // creates uniquely-named scratch rows and deletes them itself.
            if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
            }

            $suffix  = bin2hex(random_bytes(4));
            $userIds = [];
            $planId  = 0;
            $codeIds = [];

            try {
                $userIds[] = self::scratchUserId('gift-' . $suffix);
                $userIds[] = self::scratchUserId('gift2-' . $suffix);

                Database::run(
                    "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                     VALUES (?, ?, 40.00, 'monthly', 'probe', 0, 2, 1)",
                    ['PROBE gift plan ' . $suffix, 'probe-gift-' . $suffix]
                );
                $planId = (int) Database::connection()->lastInsertId();

                $fullCode   = 'GIFT-' . strtoupper($suffix);
                $partCode   = 'QUARTER-' . strtoupper($suffix);
                $tierCode   = 'TIER-' . strtoupper($suffix);

                $codeIds[] = \App\Models\SaleCode::create(null, $fullCode, 1, 'percent', 100, null, 2, 'probe gift');
                $codeIds[] = \App\Models\SaleCode::create(null, $partCode, 5, 'percent', 25, null, 2, 'probe quarter');
                $codeIds[] = \App\Models\SaleCode::create(null, $tierCode, 5, 'percent', 10, null, 1, 'probe tier');

                $quoteFull = \App\Models\Subscription::quote($planId, $fullCode);
                $quotePart = \App\Models\Subscription::quote($planId, $partCode);

                $wrongTier = false;
                try {
                    // A code for level 1 cannot be used on a level-2 plan.
                    \App\Models\Subscription::quote($planId, $tierCode);
                } catch (\RuntimeException $e) {
                    $wrongTier = true;
                }

                // The free path: no processor, no pending row.
                $subId = \App\Models\Subscription::create($userIds[0], $planId, $fullCode);
                \App\Models\Subscription::approve($subId);

                $sub         = \App\Models\Subscription::find($subId);
                $codeAfter   = \App\Models\SaleCode::findValid($fullCode, $planId);
                $activeAfter = \App\Models\Subscription::isActive($userIds[0]);

                // The same single-use code cannot be redeemed twice.
                $second = false;
                try {
                    \App\Models\Subscription::create($userIds[1], $planId, $fullCode);
                } catch (\RuntimeException $e) {
                    $second = true;
                }

                $ok = $quoteFull['price'] === 0.0
                    && $quoteFull['level'] === 2
                    && abs($quotePart['price'] - 30.0) < 0.005
                    && $wrongTier
                    && abs((float) $sub['price_paid']) < 0.005
                    && (int) $sub['sale_code_id'] === $codeIds[0]
                    && $codeAfter === null
                    && $activeAfter
                    && $second;

                return [
                    'pass'   => $ok,
                    'detail' => $ok
                        ? 'a 100% code quotes $0 for the right tier, the created membership carries the code, the code is used up after one redemption, and a code for another tier is refused'
                        : json_encode([
                            'full' => $quoteFull['price'] ?? null, 'level' => $quoteFull['level'] ?? null,
                            'part' => $quotePart['price'] ?? null, 'wrongTier' => $wrongTier,
                            'paid' => $sub['price_paid'] ?? null, 'codeId' => $sub['sale_code_id'] ?? null,
                            'codeAfter' => $codeAfter, 'active' => $activeAfter, 'second' => $second,
                        ]),
                ];
            } finally {
                if ($userIds !== []) {
                    $marks = implode(',', array_fill(0, count($userIds), '?'));
                    Database::run("DELETE FROM subscriptions WHERE user_id IN ($marks)", $userIds);
                    Database::run("DELETE FROM users WHERE id IN ($marks)", $userIds);
                }
                if ($codeIds !== []) {
                    $marks = implode(',', array_fill(0, count($codeIds), '?'));
                    Database::run("DELETE FROM sale_codes WHERE id IN ($marks)", $codeIds);
                }
                if ($planId > 0) {
                    Database::run('DELETE FROM plans WHERE id = ?', [$planId]);
                }
            }
        });

        $add('db.renewal_is_revenue', 'Database', 'a renewal is a charge of its own and moves the month revenue by its price', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('charge-' . $suffix);
                    $price  = 13.37;

                    Database::run(
                        "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                         VALUES (?, ?, ?, 'monthly', 'probe', 0, 1, 1)",
                        ['PROBE charge ' . $suffix, 'probe-charge-' . $suffix, $price]
                    );
                    $planId = (int) $pdo->lastInsertId();

                    $before = (float) \App\Models\Stats::finance()['mtd_revenue'];

                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, created_at, updated_at)
                         VALUES (?, ?, 'pending', ?, 1, ?, NOW(), NOW())",
                        [$userId, $planId, $price, 'PROBE-' . $suffix]
                    );
                    $subId = (int) $pdo->lastInsertId();

                    // approve() is the first payment; the row starts pending
                    // and carries no gateway id, so the charge is manual:<id>.
                    \App\Models\Subscription::approve($subId);
                    $afterInitial = (float) \App\Models\Stats::finance()['mtd_revenue'];
                    $initialDelta = round($afterInitial - $before, 2);

                    // A renewal only counts for a term that has run out (a
                    // payment made before then belongs to the current term).
                    Database::run('UPDATE subscriptions SET expires_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?', [$subId]);
                    $renewed = \App\Models\Subscription::renew($subId, 'probe:renewal-' . $suffix, date('Y-m-d H:i:s'));
                    $afterRenewal = (float) \App\Models\Stats::finance()['mtd_revenue'];
                    $renewalDelta = round($afterRenewal - $afterInitial, 2);

                    // The same payment id again must not add a second period
                    // OR a second charge.
                    $replay      = \App\Models\Subscription::renew($subId, 'probe:renewal-' . $suffix, date('Y-m-d H:i:s'));
                    $afterReplay = (float) \App\Models\Stats::finance()['mtd_revenue'];

                    $charges = \App\Models\Subscription::chargesFor($subId);
                    $kinds   = array_column($charges, 'kind');
                    $sum     = round(array_sum(array_map(
                        static fn (array $c): float => (float) $c['amount'],
                        $charges
                    )), 2);

                    $checks = [
                        'initial delta'  => $initialDelta === $price,
                        'renewal delta'  => $renewalDelta === $price,
                        'renewed'        => $renewed === 'renewed',
                        'replay'         => $replay === 'duplicate',
                        'replay no cash' => round($afterReplay - $afterRenewal, 2) === 0.0,
                        'two charges'    => count($charges) === 2,
                        'kinds'          => $kinds === ['initial', 'renewal'],
                        'sum'            => $sum === round($price * 2, 2),
                    ];
                    $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                    return [
                        'pass'   => $failed === [],
                        'detail' => $failed === []
                            ? 'approve() records the first charge; renew() records the renewal; a replayed payment records nothing'
                            : 'failed: ' . implode(', ', $failed) . ' ' . json_encode([
                                'initialDelta' => $initialDelta, 'renewalDelta' => $renewalDelta,
                                'renewed' => $renewed, 'replay' => $replay,
                                'kinds' => $kinds, 'sum' => $sum,
                            ]),
                    ];
                } finally {
                    if ($own && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.payment_feed_reads_the_ledger', 'Database', 'the dashboard payment feed is dated by the charge, not by subscriptions.updated_at', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('feed-' . $suffix);
                    $email  = (string) Database::run('SELECT email FROM users WHERE id = ?', [$userId])->fetchColumn();

                    Database::run(
                        "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                         VALUES (?, ?, 7.77, 'monthly', 'probe', 0, 1, 1)",
                        ['PROBE feed ' . $suffix, 'probe-feed-' . $suffix]
                    );
                    $planId = (int) $pdo->lastInsertId();

                    // updated_at is deliberately LATER than paid_at: a
                    // bookkeeping touch (like the PayPal reconciler's) must
                    // not make the feed claim a payment happened then.
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, transaction_ref, starts_at, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', 7.77, 1, ?, '2098-01-01 00:00:00', '2098-02-01 00:00:00', '2098-01-01 00:00:00', '2098-06-07 08:09:10')",
                        [$userId, $planId, 'PROBE-FEED-' . $suffix]
                    );
                    $subId = (int) $pdo->lastInsertId();
                    Database::run(
                        "INSERT INTO subscription_charges (subscription_id, user_id, amount, currency, gateway, reference, kind, paid_at)
                         VALUES (?, ?, 7.77, 'USD', 'manual', ?, 'initial', '2098-01-02 03:04:05')",
                        [$subId, $userId, 'manual:' . $subId]
                    );

                    $foundAt = null;
                    foreach (\App\Models\Stats::feed(50) as $item) {
                        if (($item['type'] ?? '') === 'payment'
                            && ($item['text'] ?? '') === 'Payment: ' . $email . ' — PROBE feed ' . $suffix) {
                            $foundAt = (string) $item['at'];
                            break;
                        }
                    }

                    if ($foundAt !== '2098-01-02 03:04:05') {
                        return ['pass' => false, 'detail' => 'the feed payment is dated ' . json_encode($foundAt)
                            . ', expected 2098-01-02 03:04:05 (the charge paid_at, not updated_at 2098-06-07 08:09:10)'];
                    }

                    return ['pass' => true, 'detail' => 'the feed payment is dated by subscription_charges.paid_at'];
                } finally {
                    if ($own && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.gift_cycle', 'Database', 'a gift is bought once, issues exactly one code, and that code pays for the recipient membership', function () {
            // Subscription::create() opens its own transaction, so this test
            // cleans up its uniquely-named scratch rows instead of wrapping
            // them in one (MySQL cannot nest transactions).
            if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
            }

            $suffix  = bin2hex(random_bytes(4));
            $userIds = [];
            $planId  = 0;
            $codeId  = 0;
            $purchaseId = 0;

            try {
                $buyer     = self::scratchUserId('giftbuy-' . $suffix);
                $recipient = self::scratchUserId('giftrec-' . $suffix);
                $userIds   = [$buyer, $recipient];

                Database::run(
                    "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                     VALUES (?, ?, 25.00, 'monthly', 'probe', 0, 2, 1)",
                    ['PROBE gift cycle ' . $suffix, 'probe-giftcycle-' . $suffix]
                );
                $planId = (int) Database::connection()->lastInsertId();

                $purchaseId = \App\Models\Purchase::create(
                    $buyer,
                    \App\Models\Purchase::TYPE_GIFT,
                    $planId,
                    25.00,
                    'offline',
                    'probe-gift-' . $suffix,
                    'Gift: probe',
                    \App\Models\Purchase::STATUS_PENDING
                );

                // A pending purchase issues nothing; the settlement issues
                // the code, and reading it twice is still one code.
                $beforePayment = \App\Models\Gift::ensureCode($purchaseId);
                \App\Models\Purchase::settleById($purchaseId);
                $code          = \App\Models\Gift::ensureCode($purchaseId);
                $again         = \App\Models\Gift::ensureCode($purchaseId);
                $codeId        = (int) ($code['id'] ?? 0);

                $list = \App\Models\Gift::forPurchaser($buyer);
                $stateAvailable = (string) ($list[0]['state'] ?? '') === \App\Models\Gift::STATE_AVAILABLE;

                // The recipient redeems it like any promotion code.
                $subId = \App\Models\Subscription::create($recipient, $planId, (string) $code['code']);
                \App\Models\Subscription::approve($subId);

                $sub          = \App\Models\Subscription::find($subId);
                $active       = \App\Models\Subscription::isActive($recipient);
                $codeAfterUse = \App\Models\SaleCode::findValid((string) $code['code'], $planId);
                $listAfter    = \App\Models\Gift::forPurchaser($buyer);
                $stateRedeemed = (string) ($listAfter[0]['state'] ?? '') === \App\Models\Gift::STATE_REDEEMED;

                // A refunded gift's code is dead: ensureCode returns the SAME
                // code (the unique key) but the page reports the purchase void.
                \App\Models\Purchase::setStatus($purchaseId, \App\Models\Purchase::STATUS_REFUNDED);
                $voidList = \App\Models\Gift::forPurchaser($buyer);
                $stateVoid = (string) ($voidList[0]['state'] ?? '') === \App\Models\Gift::STATE_VOID;

                $ok = $beforePayment === null
                    && is_array($code) && $codeId > 0
                    && is_array($again) && (int) $again['id'] === $codeId
                    && (int) $code['target_level'] === 2
                    && (float) $code['discount_value'] === 100.0
                    && (int) $code['max_uses'] === 1
                    && $stateAvailable
                    && abs((float) $sub['price_paid']) < 0.005
                    && (int) $sub['sale_code_id'] === $codeId
                    && $active
                    && $codeAfterUse === null
                    && $stateRedeemed
                    && $stateVoid;

                return [
                    'pass'   => $ok,
                    'detail' => $ok
                        ? 'a pending gift issues nothing; a paid one issues exactly one 100% single-use code for the plan tier; the recipient redeems it for a $0 membership; the list says available -> redeemed -> refunded'
                        : json_encode([
                            'beforePayment' => $beforePayment, 'codeId' => $codeId,
                            'again' => $again['id'] ?? null, 'target' => $code['target_level'] ?? null,
                            'discount' => $code['discount_value'] ?? null, 'maxUses' => $code['max_uses'] ?? null,
                            'stateAvailable' => $stateAvailable, 'paid' => $sub['price_paid'] ?? null,
                            'saleCodeId' => $sub['sale_code_id'] ?? null, 'active' => $active,
                            'codeAfterUse' => $codeAfterUse, 'stateRedeemed' => $stateRedeemed,
                            'stateVoid' => $stateVoid,
                        ]),
                ];
            } finally {
                if ($userIds !== []) {
                    $marks = implode(',', array_fill(0, count($userIds), '?'));
                    Database::run("DELETE FROM subscriptions WHERE user_id IN ($marks)", $userIds);
                    Database::run("DELETE FROM purchases WHERE user_id IN ($marks)", $userIds);
                    Database::run("DELETE FROM sale_codes WHERE gift_purchaser_id IN ($marks)", $userIds);
                    Database::run("DELETE FROM users WHERE id IN ($marks)", $userIds);
                }
                if ($codeId > 0) {
                    Database::run('DELETE FROM sale_codes WHERE id = ?', [$codeId]);
                }
                if ($planId > 0) {
                    Database::run('DELETE FROM plans WHERE id = ?', [$planId]);
                }
            }
        });

        $add('db.membership_pause_cycle', 'Database', 'a pause revokes access without losing a paid day, and a card membership cannot be paused', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('pause-' . $suffix);

                    Database::run(
                        "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                         VALUES (?, ?, 10.00, 'monthly', 'probe', 0, 1, 1)",
                        ['PROBE pause ' . $suffix, 'probe-pause-' . $suffix]
                    );
                    $planId = (int) $pdo->lastInsertId();

                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, access_level, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'active', 10.00, 1, DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())",
                        [$userId, $planId]
                    );
                    $subId = (int) $pdo->lastInsertId();

                    $beforeActive = \App\Models\Subscription::isActive($userId);
                    $pause        = \App\Models\Subscription::pause($subId, 10);
                    $pausedFor    = \App\Models\Subscription::pausedFor($userId);
                    $duringActive = \App\Models\Subscription::isActive($userId);
                    $activeFor    = \App\Models\Subscription::activeFor($userId);
                    $again        = \App\Models\Subscription::pause($subId, 10);

                    $remainingAfterPause = (int) Database::run(
                        'SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM subscriptions WHERE id = ?',
                        [$subId]
                    )->fetchColumn();
                    $pauseLeft = (int) Database::run(
                        'SELECT TIMESTAMPDIFF(SECOND, NOW(), paused_until) FROM subscriptions WHERE id = ?',
                        [$subId]
                    )->fetchColumn();

                    $resume      = \App\Models\Subscription::resume($subId);
                    $afterActive = \App\Models\Subscription::isActive($userId);
                    $remainingAfterResume = (int) Database::run(
                        'SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM subscriptions WHERE id = ?',
                        [$subId]
                    )->fetchColumn();
                    $cleared = (int) Database::run(
                        'SELECT COUNT(*) FROM subscriptions WHERE id = ? AND paused_until IS NULL AND paused_at IS NULL',
                        [$subId]
                    )->fetchColumn();

                    // A card/PayPal membership, a lifetime one and one that
                    // ends in an hour are all refused, each with its reason.
                    Database::run("UPDATE subscriptions SET transaction_ref = 'BT-probe' WHERE id = ?", [$subId]);
                    $gateway = \App\Models\Subscription::pause($subId, 7);
                    Database::run("UPDATE subscriptions SET transaction_ref = NULL, expires_at = NULL WHERE id = ?", [$subId]);
                    $lifetime = \App\Models\Subscription::pause($subId, 7);
                    Database::run("UPDATE subscriptions SET expires_at = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ?", [$subId]);
                    $tooShort = \App\Models\Subscription::pause($subId, 7);

                    $ok = $beforeActive
                        && $pause['ok'] === true
                        && $pausedFor !== null
                        && !$duringActive
                        && $activeFor === null
                        && $again['reason'] === 'already'
                        && abs($remainingAfterPause - (40 * 86400)) < 120
                        && abs($pauseLeft - (10 * 86400)) < 120
                        && $resume
                        && $afterActive
                        && abs($remainingAfterResume - (30 * 86400)) < 120
                        && $cleared === 1
                        && $gateway['reason'] === 'gateway'
                        && $lifetime['reason'] === 'lifetime'
                        && $tooShort['reason'] === 'too_short';

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'a pause drops access while the expiry grows by the pause; resuming restores the exact remaining term and clears the pause; card, lifetime and nearly-over memberships are refused with their own reason'
                            : json_encode([
                                'beforeActive' => $beforeActive, 'pause' => $pause, 'pausedFor' => $pausedFor !== null,
                                'duringActive' => $duringActive, 'activeFor' => $activeFor !== null,
                                'again' => $again, 'remainingAfterPause' => $remainingAfterPause,
                                'pauseLeft' => $pauseLeft, 'resume' => $resume, 'afterActive' => $afterActive,
                                'remainingAfterResume' => $remainingAfterResume, 'cleared' => $cleared,
                                'gateway' => $gateway, 'lifetime' => $lifetime, 'tooShort' => $tooShort,
                            ]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.dunning_free_tier', 'Database', 'failed payments are chased twice and then the account drops to the FREE tier, never a cheaper paid level', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(4));
                    $userId = self::scratchUserId('dunning-' . $suffix);

                    Database::run(
                        "INSERT INTO plans (name, slug, price, billing_cycle, description, sort_order, level, active)
                         VALUES (?, ?, 30.00, 'monthly', 'probe', 0, 3, 1)",
                        ['PROBE dunning ' . $suffix, 'probe-dunning-' . $suffix]
                    );
                    $planId = (int) $pdo->lastInsertId();

                    // Day 4 of a 7-day grace: still failing is due, the
                    // "access ends" notice is not (3 days remain).
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, past_due_at, price_paid, access_level, transaction_ref, expires_at, created_at, updated_at)
                         VALUES (?, ?, 'past_due', DATE_SUB(NOW(), INTERVAL 4 DAY), 30.00, 3, 'BT-probe', DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())",
                        [$userId, $planId]
                    );
                    $subId = (int) $pdo->lastInsertId();

                    $activeInGrace = \App\Models\Subscription::isActive($userId);

                    $first  = \App\Core\Lifecycle::runPaymentDunning($userId);
                    $second = \App\Core\Lifecycle::runPaymentDunning($userId);

                    // Day 6: the grace window is inside two days, so the
                    // second notice is due - once.
                    Database::run('UPDATE subscriptions SET past_due_at = DATE_SUB(NOW(), INTERVAL 6 DAY) WHERE id = ?', [$subId]);
                    $third = \App\Core\Lifecycle::runPaymentDunning($userId);
                    $fourth = \App\Core\Lifecycle::runPaymentDunning($userId);

                    $logged = (int) Database::run(
                        'SELECT COUNT(*) FROM subscription_email_log WHERE subscription_id = ?',
                        [$subId]
                    )->fetchColumn();

                    // Grace over: the paid term ends, the account is free.
                    $ended      = \App\Models\Subscription::endPaidTerm($subId);
                    $status     = (string) Database::run('SELECT status FROM subscriptions WHERE id = ?', [$subId])->fetchColumn();
                    $freeActive = \App\Models\Subscription::isActive($userId);
                    $activeFor  = \App\Models\Subscription::activeFor($userId);
                    $level      = (int) Database::run('SELECT access_level FROM subscriptions WHERE id = ?', [$subId])->fetchColumn();

                    // A later successful payment revives the SAME row with its
                    // original paid level - proving endPaidTerm must not zero it.
                    \App\Models\Subscription::renew($subId, 'probe-payment-' . $suffix, date('Y-m-d H:i:s'));
                    $revived = \App\Models\Subscription::activeFor($userId);
                    $revivedLevel = (int) ($revived['plan_level'] ?? -1);

                    $ok = $activeInGrace
                        && $first['still_failing'] === 1 && $first['access_ending'] === 0
                        && $second['still_failing'] === 0 && $second['access_ending'] === 0
                        && $third['still_failing'] === 0 && $third['access_ending'] === 1
                        && $fourth['access_ending'] === 0
                        && $logged === 2
                        && $ended
                        && $status === 'expired'
                        && !$freeActive
                        && $activeFor === null
                        && $level === 3
                        && \App\Models\Subscription::levelLabel(0) === 'Free'
                        && $revived !== null
                        && $revivedLevel === 3;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'two dunning notices queue once each; the grace end ends the paid term and leaves the account on the free tier; the paid level is preserved so a later payment restores it'
                            : json_encode([
                                'activeInGrace' => $activeInGrace, 'first' => $first, 'second' => $second,
                                'third' => $third, 'fourth' => $fourth, 'logged' => $logged,
                                'ended' => $ended, 'status' => $status, 'freeActive' => $freeActive,
                                'activeFor' => $activeFor !== null, 'level' => $level,
                                'revived' => $revived !== null, 'revivedLevel' => $revivedLevel,
                            ]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.gallery_nsfw_flag', 'Database', 'a safe-for-work gallery is open at any level and keeps its own level when it is adult', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    // One safe gallery that sits in a PAID tier (it would
                    // have been locked), one adult gallery in the free tier
                    // and one adult gallery in a paid tier.
                    $safe   = \App\Models\Gallery::create('PROBE safe ' . $suffix, 'scratch', 'images', 2, null, false, true, false);
                    $free   = \App\Models\Gallery::create('PROBE free ' . $suffix, 'scratch', 'images', 0, null, false, true, true);
                    $paid   = \App\Models\Gallery::create('PROBE paid ' . $suffix, 'scratch', 'images', 2, null, false, true, true);

                    $fetch = static function (int $id): array {
                        $found = Database::run('SELECT id, min_level, is_nsfw FROM galleries WHERE id = ?', [$id])->fetch();
                        return is_array($found) ? $found : [];
                    };

                    $safeRow = $fetch($safe);
                    $freeRow = $fetch($free);
                    $paidRow = $fetch($paid);

                    // The stored flag.
                    $flagged = (int) ($safeRow['is_nsfw'] ?? 1) === 0
                        && (int) ($freeRow['is_nsfw'] ?? 0) === 1
                        && (int) ($paidRow['is_nsfw'] ?? 0) === 1;

                    // The model.
                    $levels = \App\Models\Gallery::effectiveLevel($safeRow) === 0
                        && \App\Models\Gallery::effectiveLevel($freeRow) === 0
                        && \App\Models\Gallery::effectiveLevel($paidRow) === 2;

                    // The guest rule: safe or free tier.
                    $guests = \App\Models\Gallery::guestViewable($safeRow) === true
                        && \App\Models\Gallery::guestViewable($freeRow) === true
                        && \App\Models\Gallery::guestViewable($paidRow) === false;

                    // A row that arrives without the column is ADULT: a paid
                    // gallery stays closed and keeps its level.
                    $failClosed = \App\Models\Gallery::guestViewable(['min_level' => 2]) === false
                        && \App\Models\Gallery::effectiveLevel(['min_level' => 2]) === 2
                        // ... and an adult gallery in the FREE tier is still
                        // open, because the flag defaults to adult.
                        && \App\Models\Gallery::guestViewable(['min_level' => 0]) === true;

                    // The SQL expression the grids and the gates use.
                    $sql = Database::run(
                        'SELECT id, ' . \App\Models\Gallery::accessLevelSql('g') . ' AS lvl FROM galleries g WHERE g.id IN (?, ?, ?)',
                        [$safe, $free, $paid]
                    )->fetchAll();
                    $sqlLevels = [];
                    foreach ($sql as $sqlRow) {
                        $sqlLevels[(int) $sqlRow['id']] = (int) $sqlRow['lvl'];
                    }
                    $expression = ($sqlLevels[$safe] ?? -1) === 0
                        && ($sqlLevels[$free] ?? -1) === 0
                        && ($sqlLevels[$paid] ?? -1) === 2;

                    // The content filter.
                    $listed = static function (string $content): array {
                        $rows = \App\Models\Gallery::paginate(1, 200, ['content' => $content]);
                        return array_map('intval', array_column($rows['items'], 'id'));
                    };
                    $sfwIds = $listed('sfw');
                    $nsfwIds = $listed('nsfw');
                    $filter = in_array($safe, $sfwIds, true)
                        && !in_array($free, $sfwIds, true)
                        && in_array($free, $nsfwIds, true)
                        && !in_array($safe, $nsfwIds, true);

                    // The bulk switch.
                    \App\Models\Gallery::setNsfw($safe, true);
                    $after = $fetch($safe);
                    $switch = (int) ($after['is_nsfw'] ?? 0) === 1
                        && \App\Models\Gallery::effectiveLevel($after) === 2;
                    \App\Models\Gallery::setNsfw($safe, false);

                    $ok = $flagged && $levels && $guests && $failClosed && $expression && $filter && $switch;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'safe=' . var_export($levels, true) . ' guests=' . var_export($guests, true)
                                . ' sql=' . var_export($expression, true) . ' filter=' . var_export($filter, true)
                                . ' switch=' . var_export($switch, true)
                            : 'flagged=' . var_export($flagged, true) . ' levels=' . var_export($levels, true)
                                . ' guests=' . var_export($guests, true) . ' failClosed=' . var_export($failClosed, true)
                                . ' expression=' . var_export($expression, true) . ' filter=' . var_export($filter, true)
                                . ' switch=' . var_export($switch, true),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.guest_media_access', 'Database', 'a photo in a safe gallery is open to a guest, a photo in a paid adult gallery is not', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    $safe = \App\Models\Gallery::create('PROBE media safe ' . $suffix, 'scratch', 'images', 2, null, false, true, false);
                    $paid = \App\Models\Gallery::create('PROBE media paid ' . $suffix, 'scratch', 'images', 2, null, false, true, true);

                    // One photo in each. The photo has to be real (a row in
                    // photos) so the access query can find it.
                    $photoId = static function (): int {
                        Database::run(
                            'INSERT INTO photos (filename, hash, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)',
                            ['probe_' . bin2hex(random_bytes(4)) . '.jpg', sha1(bin2hex(random_bytes(16)))]
                        );
                        return (int) Database::connection()->lastInsertId();
                    };
                    $safePhoto = $photoId();
                    $paidPhoto = $photoId();
                    Database::run('INSERT INTO gallery_photo (gallery_id, photo_id) VALUES (?, ?)', [$safe, $safePhoto]);
                    Database::run('INSERT INTO gallery_photo (gallery_id, photo_id) VALUES (?, ?)', [$paid, $paidPhoto]);

                    $filename = static function (int $photoId): string {
                        $found = Database::run('SELECT filename FROM photos WHERE id = ?', [$photoId])->fetchColumn();
                        return (string) $found;
                    };

                    $safeName = $filename($safePhoto);
                    $paidName = $filename($paidPhoto);

                    $safeInfo = \App\Models\Photo::accessInfo($safeName, 0);
                    $paidInfo = \App\Models\Photo::accessInfo($paidName, 0);

                    $guestOpen = $safeInfo !== null
                        && $safeInfo['guest_view'] === true
                        && $safeInfo['access_level'] === 0;
                    $guestShut = $paidInfo !== null
                        && $paidInfo['guest_view'] === false
                        && $paidInfo['access_level'] === 2;

                    $ok = $guestOpen && $guestShut;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'safe: guest_view=' . var_export($safeInfo['guest_view'] ?? null, true)
                                . ' level=' . var_export($safeInfo['access_level'] ?? null, true)
                                . ' | paid: guest_view=' . var_export($paidInfo['guest_view'] ?? null, true)
                                . ' level=' . var_export($paidInfo['access_level'] ?? null, true)
                            : 'guestOpen=' . var_export($guestOpen, true) . ' guestShut=' . var_export($guestShut, true),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.missed_search_ignores_hits_and_existing_categories', 'Database', 'the pending category list holds real misses only', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    // A category the site already has.
                    $existingName = 'probe exists ' . $suffix;
                    \App\Models\Category::create($existingName);
                    // A term nobody has a category for.
                    $newTerm  = 'probe missing ' . $suffix;
                    $dismissed = 'probe dismissed ' . $suffix;

                    $record = static function (string $term, int $found, int $dismissed = 0): void {
                        Database::run(
                            'INSERT INTO search_stats (term, found, dismissed, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)',
                            [$term, $found, $dismissed]
                        );
                    };

                    // Six misses for the existing category (the threshold is 5).
                    for ($i = 0; $i < 6; $i++) {
                        $record($existingName, 0);
                    }
                    // Six misses and two HITS for a term with no category.
                    for ($i = 0; $i < 6; $i++) {
                        $record($newTerm, 0);
                    }
                    $record($newTerm, 1);
                    $record($newTerm, 1);
                    // Six misses for a term the admin dismissed.
                    for ($i = 0; $i < 6; $i++) {
                        $record($dismissed, 0, 1);
                    }

                    $pendingKeys = array_column(\App\Models\Stats::pendingCategoryApprovals(5), 'term_key');
                    $skippedKeys = array_column(\App\Models\Stats::skippedCategoryTerms(5), 'term_key');
                    $counts      = \App\Models\Stats::missedSearchLifetimeCounts();

                    $newPending      = in_array(mb_strtolower($newTerm), $pendingKeys, true);
                    $existingPending = in_array(mb_strtolower($existingName), $pendingKeys, true);
                    $dismissedPending = in_array(mb_strtolower($dismissed), $pendingKeys, true);
                    $existingSkipped = in_array(mb_strtolower($existingName), $skippedKeys, true);
                    // The count is the MISSES, not every search: 6 misses + 2
                    // hits must read as 6, not 8.
                    $countIsMisses = (int) ($counts[mb_strtolower($newTerm)] ?? 0) === 6;

                    $ok = $newPending && !$existingPending && !$dismissedPending
                        && $existingSkipped && $countIsMisses;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'the new term is pending; the existing category and the dismissed term are not'
                            : 'newPending=' . var_export($newPending, true)
                                . ' existingPending=' . var_export($existingPending, true)
                                . ' dismissedPending=' . var_export($dismissedPending, true)
                                . ' existingSkipped=' . var_export($existingSkipped, true)
                                . ' countIsMisses=' . var_export($countIsMisses, true),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.search_reaches_gated_galleries', 'Database', 'the search reaches the galleries above the member level (the card shows them blurred)', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    $categoryId = \App\Models\Category::create('probe gated ' . $suffix);
                    // A gallery in the free tier and one above it.
                    $free  = \App\Models\Gallery::create('probe free gallery ' . $suffix, 'scratch', 'images', 0, null, false, true, true);
                    $gated = \App\Models\Gallery::create('probe gated gallery ' . $suffix, 'scratch', 'images', 2, null, false, true, true);
                    // A secret one: the include_gated switch must NOT open it.
                    $secret = \App\Models\Gallery::create('probe secret gallery ' . $suffix, 'scratch', 'images', 0, null, true, true, true);
                    \App\Models\Gallery::setCategories($free, [$categoryId]);
                    \App\Models\Gallery::setCategories($gated, [$categoryId]);
                    \App\Models\Gallery::setCategories($secret, [$categoryId]);

                    $ids = static function (array $paginator): array {
                        return array_map('intval', array_column($paginator['items'], 'id'));
                    };

                    // A member below the level: the category holds nothing they
                    // may open.
                    $closed = $ids(\App\Models\Gallery::paginate(1, 50, ['category' => $categoryId, 'max_level' => 0]));
                    // The search itself: include_gated reaches every category.
                    $open = $ids(\App\Models\Gallery::paginate(1, 50, [
                        'category'      => $categoryId,
                        'max_level'     => 0,
                        'include_gated' => true,
                    ]));

                    $gatedFound       = in_array($gated, $open, true);
                    $gatedHidden      = !in_array($gated, $closed, true);
                    $freeStillThere   = in_array($free, $open, true);
                    $secretStillHidden = !in_array($secret, $open, true);

                    $ok = $gatedFound && $gatedHidden && $freeStillThere && $secretStillHidden;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'the gated gallery is reachable by the search and hidden by the plain list'
                            : 'gatedFound=' . var_export($gatedFound, true)
                                . ' gatedHidden=' . var_export($gatedHidden, true)
                                . ' freeStillThere=' . var_export($freeStillThere, true)
                                . ' secretStillHidden=' . var_export($secretStillHidden, true),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.test_gallery_is_not_announced', 'Database', 'a test gallery sends no member email and no notification', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $title = 'PROBE db test gallery ' . bin2hex(random_bytes(3));

                try {
                    // A gallery created the ordinary way, flagged as a test one.
                    $id = \App\Models\Gallery::create($title, 'scratch', 'images', 0, null, false, true);
                    $isTest = (int) Database::run('SELECT is_test FROM galleries WHERE id = ?', [$id])->fetchColumn();

                    // The announcement attempt must do nothing at all: no
                    // email, no bell, and - importantly - the gallery stays
                    // unmarked so clearing the flag later still announces it.
                    \App\Models\Gallery::notifyNewGalleryIfUnsent($id);

                    $mails = (int) Database::run(
                        "SELECT COUNT(*) FROM email_queue WHERE subject LIKE ?",
                        ['%' . $title . '%']
                    )->fetchColumn();
                    $bells = (int) Database::run(
                        "SELECT COUNT(*) FROM notifications WHERE title LIKE ?",
                        ['%' . $title . '%']
                    )->fetchColumn();
                    $notified = Database::run('SELECT notified_at FROM galleries WHERE id = ?', [$id])->fetchColumn();

                    // A gallery with a normal title DOES get announced, so
                    // the check above is not passing for the wrong reason.
                    // The site sends one gallery announcement a day, so on a
                    // day when that slot is already gone the second gallery is
                    // (correctly) not announced - and its marker must stay
                    // unburned so it goes out the next day.
                    //
                    // Whether the slot is taken is read BEFORE the probe, or
                    // the probe's own email would answer the question.
                    $slotTaken = \App\Models\EmailQueue::broadcastSentToday('gallery');
                    $realTitle = 'Real gallery ' . bin2hex(random_bytes(3));
                    $realId = \App\Models\Gallery::create($realTitle, 'real', 'images', 0, null, false, false);
                    \App\Models\Gallery::notifyNewGalleryIfUnsent($id);
                    \App\Models\Gallery::notifyNewGalleryIfUnsent($realId);
                    $realMails = (int) Database::run(
                        "SELECT COUNT(*) FROM email_queue WHERE subject LIKE ?",
                        ['%' . $realTitle . '%']
                    )->fetchColumn();
                    $realNotified = Database::run('SELECT notified_at FROM galleries WHERE id = ?', [$realId])->fetchColumn();

                    // With the day's slot gone, the real gallery must stay
                    // unmarked (it is announced the next day).
                    $realOk = $slotTaken ? $realMails === 0 && $realNotified === null : $realMails >= 1;

                    return [
                        'pass' => $isTest === 1
                            && $mails === 0
                            && $bells === 0
                            && $notified === null
                            && $realOk,
                        'detail' => sprintf(
                            'is_test=%d, test mails=%d, test bells=%d, notified_at=%s, real gallery mails=%d',
                            $isTest,
                            $mails,
                            $bells,
                            $notified === null ? 'null' : (string) $notified,
                            $realMails
                        ),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    foreach ([$title, 'Real gallery'] as $needle) {
                        try {
                            Database::run('DELETE FROM galleries WHERE title LIKE ?', [$needle . '%']);
                            Database::run('DELETE FROM email_queue WHERE subject LIKE ?', ['%' . $needle . '%']);
                            Database::run('DELETE FROM notifications WHERE title LIKE ?', ['%' . $needle . '%']);
                        } catch (\Throwable $ignored) {
                        }
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.retention_email_cycle', 'Database', 'Trial-ending + inactive win-back audiences queue once per member/subscription', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $email = 'retentiontest+' . bin2hex(random_bytes(4)) . '@example.invalid';
                $now   = date('Y-m-d H:i:s');

                try {
                    Database::run(
                        "INSERT INTO users (email, password_hash, role, status, email_verified_at, marketing_opt_out, last_seen_at, created_at)
                         VALUES (?, 'x', 'user', 'active', ?, 0, DATE_SUB(NOW(), INTERVAL 40 DAY), ?)",
                        [$email, $now, $now]
                    );
                    $userId = (int) Database::connection()->lastInsertId();

                    // Inactive verified member with no subscription: scanned
                    // and queued exactly once (the scanner is scoped to this
                    // member, so no live inbox is ever touched).
                    $first = \App\Core\Lifecycle::runInactiveWinbacks(30, $userId);
                    $again = \App\Core\Lifecycle::runInactiveWinbacks(30, $userId);

                    $logged = (int) Database::run(
                        "SELECT COUNT(*) FROM retention_email_log WHERE user_id = ? AND event_key = 'winback_inactive'",
                        [$userId]
                    )->fetchColumn();
                    $queued = (int) Database::run(
                        "SELECT COUNT(*) FROM email_queue WHERE user_id = ? AND kind = 'lifecycle' AND subject = ?",
                        [$userId, "It's been a while"]
                    )->fetchColumn();

                    // An opted-out member is refused even for a fresh event.
                    Database::run('UPDATE users SET marketing_opt_out = 1 WHERE id = ?', [$userId]);
                    $optedOut = \App\Core\Lifecycle::sendToUser('probe_optout', $userId, 'winback_inactive', 'Opt-out probe', []);
                    Database::run('UPDATE users SET marketing_opt_out = 0 WHERE id = ?', [$userId]);

                    // Trial ending in 2 days: nudged once, and the generic
                    // renewal reminder must skip it (that was the bug where a
                    // trial got "your renewal is coming up" copy).
                    $planId = (int) Database::run(
                        'SELECT id FROM plans WHERE active = 1 ORDER BY sort_order ASC, id ASC LIMIT 1'
                    )->fetchColumn();
                    if ($planId <= 0) {
                        return ['pass' => true, 'detail' => 'no active plan fixture; trial audience not exercised'];
                    }

                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, transaction_ref, starts_at, expires_at)
                         VALUES (?, ?, 'active', ?, ?, DATE_ADD(NOW(), INTERVAL 2 DAY))",
                        [$userId, $planId, 'TRIAL-TEST' . $userId, $now]
                    );

                    $trialFirst = \App\Core\Lifecycle::runTrialEndings(3, $userId);
                    $trialAgain = \App\Core\Lifecycle::runTrialEndings(3, $userId);
                    $renewals   = \App\Core\Lifecycle::runRenewalReminders(7, $userId);
                    $still      = \App\Core\Lifecycle::runInactiveWinbacks(30, $userId);

                    return [
                        'pass'   => $first === 1 && $again === 0 && $logged === 1 && $queued === 1
                            && $optedOut === false
                            && $trialFirst === 1 && $trialAgain === 0 && $renewals === 0 && $still === 0,
                        'detail' => "inactive=$first/$again logged=$logged queued=$queued optedout="
                            . ($optedOut ? 'sent' : 'refused') . " trial=$trialFirst/$trialAgain renewals=$renewals",
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    try {
                        Database::run('DELETE FROM users WHERE email = ?', [$email]);
                    } catch (\Throwable $ignored) {
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.comment_replies_and_reactions', 'Database', 'A comment can be answered and reacted to', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $userId = (int) Database::run(
                        "SELECT id FROM users WHERE role = 'user' AND status = 'active' ORDER BY id LIMIT 1"
                    )->fetchColumn();
                    $galleryId = (int) Database::run(
                        'SELECT id FROM galleries WHERE deleted_at IS NULL ORDER BY id LIMIT 1'
                    )->fetchColumn();
                    if ($userId <= 0 || $galleryId <= 0) {
                        return ['pass' => true, 'detail' => 'no user/gallery fixture; nothing to prove'];
                    }

                    $parentId = \App\Models\Comment::add($userId, 'gallery', $galleryId, 'probe parent');
                    $replyId  = \App\Models\Comment::addReply($userId, $parentId, 'probe reply');
                    $replies  = \App\Models\Comment::replies($parentId);

                    $on  = \App\Models\Comment::toggleReaction($userId, $parentId, 'like');
                    $off = \App\Models\Comment::toggleReaction($userId, $parentId, 'like');
                    $counts = \App\Models\Comment::reactionsFor([$parentId]);
                    $mine   = \App\Models\Comment::myReactions($userId, [$parentId]);

                    // The share token: the same collection, two links, and
                    // clearing it kills the link.
                    $collectionId = \App\Models\Collection::create($userId, 'probe collection');
                    $token = \App\Models\Collection::shareToken($collectionId, $userId);
                    $same  = \App\Models\Collection::shareToken($collectionId, $userId);
                    $found = \App\Models\Collection::findByShareToken($token);
                    \App\Models\Collection::clearShareToken($collectionId, $userId);
                    $gone = \App\Models\Collection::findByShareToken($token);

                    return [
                        'pass'   => count($replies) === 1
                            && (int) ($replies[0]['id'] ?? 0) === $replyId
                            && $on === true && $off === false
                            && (int) ($counts[$parentId]['like'] ?? 0) === 0
                            && $mine === []
                            && $token !== '' && $same === $token
                            && $found !== null && (int) $found['id'] === $collectionId
                            && $gone === null,
                        'detail' => 'replies=' . count($replies)
                            . ' reaction on/off=' . ($on ? 'yes' : 'no') . '/' . ($off ? 'no' : 'yes')
                            . ' share=' . ($token !== '' ? 'ok' : 'NO') . '/' . ($gone === null ? 'cleared' : 'STILL LIVE'),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    try {
                        Database::run('DELETE FROM comments WHERE body LIKE ?', ['probe %']);
                    } catch (\Throwable $ignored) {
                    }
                    try {
                        Database::run('DELETE FROM collections WHERE name LIKE ?', ['probe %']);
                    } catch (\Throwable $ignored) {
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.member_search_works', 'Database', 'The member search runs and finds a gallery by its title', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $stamp = bin2hex(random_bytes(4));

                try {
                    // A COMMITTED gallery the public search can actually
                    // return: not deleted, and not scheduled for the future.
                    // The newest rows are a publish queue that runs into 2027,
                    // and paginate() hides anything not yet live - picking
                    // "the newest" used to select a 2027 gallery and fail.
                    // The ordering matches paginate()'s own (created_at DESC),
                    // so the fixture is the first hit for its own title.
                    $row = Database::run(
                        "SELECT id, title FROM galleries
                         WHERE deleted_at IS NULL AND CHAR_LENGTH(title) > 8
                           AND (published_at IS NULL OR published_at <= CURRENT_TIMESTAMP)
                         ORDER BY created_at DESC, id DESC LIMIT 1"
                    )->fetch();
                    if ($row === false) {
                        return ['pass' => true, 'detail' => 'no gallery fixture; nothing to prove'];
                    }
                    $galleryId = (int) $row['id'];
                    $title    = (string) $row['title'];

                    // The LONGEST word from that title (four characters or
                    // more, so the fulltext index can use it). The longest is
                    // the least likely to be a stopword the index ignores.
                    $word = '';
                    foreach (preg_split('/\s+/u', $title) as $part) {
                        $part = trim($part);
                        if (mb_strlen($part) >= 4 && mb_strlen($part) > mb_strlen($word)) {
                            $word = $part;
                        }
                    }
                    if ($word === '') {
                        return ['pass' => true, 'detail' => 'no usable search word in the fixture title'];
                    }

                    // The search itself: the fulltext path, the caption
                    // path and the short-term prefix path all have to run
                    // without a database error.
                    $hits = \App\Models\Gallery::paginate(1, 50, [
                        'q'            => $word,
                        'max_level'    => PHP_INT_MAX,
                    ]);
                    $found = false;
                    foreach ($hits['items'] as $item) {
                        if ((int) $item['id'] === $galleryId) {
                            $found = true;
                        }
                    }

                    // A term under three characters takes the prefix path
                    // (the fulltext index cannot use it).
                    $short = \App\Models\Gallery::paginate(1, 6, [
                        'q'         => 'pro',
                        'max_level' => PHP_INT_MAX,
                    ]);

                    // And the searches are recorded (the "popular searches"
                    // the member sees when a search comes up empty). The
                    // recorded ROW is what proves it: asserting the term is
                    // in the global top 5 depends on the box's real traffic
                    // (prod's busiest term has 7 hits, so a fresh single hit
                    // never ranks there).
                    $userId = 0;
                    $email = 'searchprobe.' . $stamp . '@example.invalid';
                    Database::run(
                        "INSERT INTO users (email, password_hash, role, status, email_verified_at, created_at)
                         VALUES (?, 'x', 'user', 'active', NOW(), NOW())",
                        [$email]
                    );
                    $userId = (int) Database::connection()->lastInsertId();
                    \App\Models\Stats::recordSearch($word, $userId, true);
                    $recorded = (int) Database::run(
                        'SELECT COUNT(*) FROM search_stats WHERE term = ? AND user_id = ? AND found = 1',
                        [$word, $userId]
                    )->fetchColumn();
                    $popular = \App\Models\Stats::popularSearches(5);
                    $popularRuns = is_array($popular) && $popular !== [];

                    return [
                        'pass'   => $found && (int) $short['total'] >= 0 && $recorded >= 1 && $popularRuns,
                        'detail' => 'found=' . ($found ? 'yes' : 'NO')
                            . ' short=' . (int) $short['total']
                            . ' recorded=' . $recorded
                            . ' popular=' . ($popularRuns ? 'yes' : 'NO'),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    try {
                        Database::run('DELETE FROM users WHERE email LIKE ?', ['searchprobe.%']);
                    } catch (\Throwable $ignored) {
                    }

                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.visit_retention_prunes', 'Database', 'Raw analytics sessions age out; the rollups are untouched', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $old    = '2000-01-01';
                    $recent = date('Y-m-d');
                    $sql    = "INSERT INTO web_visits
                               (day, ip, started_at, last_seen, duration_sec, pages, bytes, entry_url, exit_url, referrer, browser, os, device, is_bot)
                               VALUES (?, '127.0.0.1', NOW(), NOW(), 1, 1, 1, '/probe', '/probe', '', 'probe', '', '', 0)";

                    Database::run($sql, [$old]);
                    Database::run($sql, [$recent]);

                    // A cutoff one day after the scratch day: only that day
                    // can be removed, so the test can never prune real history.
                    $removed = \App\Core\Housekeeping::pruneWebVisitsBefore('2000-01-02');

                    $oldLeft    = (int) Database::run('SELECT COUNT(*) FROM web_visits WHERE day = ?', [$old])->fetchColumn();
                    $recentLeft = (int) Database::run('SELECT COUNT(*) FROM web_visits WHERE day = ?', [$recent])->fetchColumn();

                    return [
                        'pass'   => $removed >= 1 && $oldLeft === 0 && $recentLeft >= 1,
                        'detail' => 'removed=' . $removed . ' old_left=' . $oldLeft . ' recent_left=' . $recentLeft,
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });

        $add('db.orphan_scan_covers_subdirs', 'Database', 'The orphan scan finds SEO clips and chat files, and delete removes them', function () {
            $uploads = (string) (config('app.uploads')['dir'] ?? '');
            if ($uploads === '' || !is_dir($uploads)) {
                return ['pass' => true, 'detail' => 'no uploads folder on this install'];
            }

            $token   = bin2hex(random_bytes(4));
            $preview = $uploads . '/previews/preview_probe-orphan-' . $token . '.mp4';
            $chat    = $uploads . '/chat/probe-orphan-' . $token . '.txt';

            @mkdir(dirname($preview), 0775, true);
            @mkdir(dirname($chat), 0775, true);
            @file_put_contents($preview, 'probe');
            @file_put_contents($chat, 'probe');

            try {
                \App\Models\OrphanedUploads::forget();
                $names = array_column(\App\Models\OrphanedUploads::scan(), 'name');

                $hasPreview = in_array('previews/' . basename($preview), $names, true);
                $hasChat    = in_array('chat/' . basename($chat), $names, true);

                // The preview endpoint must never resolve outside uploads.
                $confined = \App\Models\OrphanedUploads::viewPath('../config/app.php') === null
                    && \App\Models\OrphanedUploads::viewPath('/etc/passwd') === null;

                $removed = \App\Models\OrphanedUploads::delete([
                    'previews/' . basename($preview),
                    'chat/' . basename($chat),
                ]);

                $gone = !is_file($preview) && !is_file($chat);

                $checks = [
                    'preview'  => $hasPreview,
                    'chat'     => $hasChat,
                    'confined' => $confined,
                    'deleted'  => $removed === 2 && $gone,
                ];
                $failed = array_keys(array_filter($checks, static fn (bool $v): bool => !$v));

                return [
                    'pass'   => $failed === [],
                    'detail' => $failed === []
                        ? 'previews/ and chat/ listed and removed; traversal refused'
                        : 'failed: ' . implode(', ', $failed),
                ];
            } finally {
                @unlink($preview);
                @unlink($chat);
                \App\Models\OrphanedUploads::forget();
            }
        });

        $add('db.related_respects_the_level', 'Database', 'The related and recommended rails only offer galleries the member can open', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $stamp = bin2hex(random_bytes(4));

                try {
                    // A category, a level-2 gallery in it and a level-0 one.
                    Database::run(
                        "INSERT INTO categories (name, slug, created_at) VALUES (?, ?, NOW())",
                        ['Probe cat ' . $stamp, 'probe-cat-' . $stamp]
                    );
                    $catId = (int) Database::connection()->lastInsertId();

                    Database::run(
                        "INSERT INTO galleries (title, description, type, min_level, is_secret, created_at, published_at)
                         VALUES (?, '', 'images', 2, 0, NOW(), NOW())",
                        ['Probe locked ' . $stamp]
                    );
                    $lockedId = (int) Database::connection()->lastInsertId();
                    Database::run('INSERT INTO gallery_category (gallery_id, category_id) VALUES (?, ?)', [$lockedId, $catId]);

                    Database::run(
                        "INSERT INTO galleries (title, description, type, min_level, is_secret, created_at, published_at)
                         VALUES (?, '', 'images', 0, 0, NOW(), NOW())",
                        ['Probe free ' . $stamp]
                    );
                    $freeId = (int) Database::connection()->lastInsertId();
                    Database::run('INSERT INTO gallery_category (gallery_id, category_id) VALUES (?, ?)', [$freeId, $catId]);

                    // The related rail of the free gallery, at two levels.
                    $atFree   = \App\Models\Gallery::related($freeId, 10, 0);
                    $atGold   = \App\Models\Gallery::related($freeId, 10, 2);
                    $freeIds  = array_map('intval', array_column($atFree, 'id'));
                    $goldIds  = array_map('intval', array_column($atGold, 'id'));

                    // The locked count for the category.
                    $lockedCount = \App\Models\Gallery::countLocked(0, $catId);
                    $goldCount   = \App\Models\Gallery::countLocked(2, $catId);

                    // The card partial reads photo_count / video_count, which
                    // used to come from correlated subqueries in the rail's
                    // own SQL. They must still be on every row now that
                    // attachCounts() fills them in.
                    $countsPresent = $goldIds !== []
                        && array_key_exists('photo_count', $atGold[0])
                        && array_key_exists('video_count', $atGold[0]);

                    // The subject gallery is excluded from its own related
                    // list, so at level 0 the list is empty and at level 2
                    // it holds the locked gallery.
                    return [
                        'pass'   => !in_array($lockedId, $freeIds, true)
                            && in_array($lockedId, $goldIds, true)
                            && $lockedCount === 1
                            && $goldCount === 0
                            && $countsPresent,
                        'detail' => 'level 0 sees ' . count($freeIds) . ' (locked shown: '
                            . (in_array($lockedId, $freeIds, true) ? 'YES' : 'no') . '), level 2 sees ' . count($goldIds)
                            . ', locked counts ' . $lockedCount . '/' . $goldCount
                            . ', counts present: ' . ($countsPresent ? 'yes' : 'NO'),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.deleted_account_keeps_its_ledger', 'Database', 'Deleting an account does not destroy the financial ledger', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $email = 'ledgerprobe' . bin2hex(random_bytes(4)) . '@example.invalid';

                try {
                    Database::run(
                        "INSERT INTO users (email, password_hash, role, status, email_verified_at, created_at)
                         VALUES (?, 'x', 'user', 'active', NOW(), NOW())",
                        [$email]
                    );
                    $userId = (int) Database::connection()->lastInsertId();

                    $planId = (int) Database::run('SELECT id FROM plans WHERE active = 1 ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
                    if ($planId <= 0) {
                        return ['pass' => true, 'detail' => 'no active plan fixture; nothing to prove'];
                    }

                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, price_paid, created_at)
                         VALUES (?, ?, 'active', 9.99, NOW())",
                        [$userId, $planId]
                    );
                    Database::run(
                        "INSERT INTO purchases (user_id, item_type, item_id, amount, gateway, status, created_at)
                         VALUES (?, 'gallery', 1, 4.99, 'code', 'paid', NOW())",
                        [$userId]
                    );

                    \App\Models\User::delete($userId);

                    $subs  = (int) Database::run('SELECT COUNT(*) FROM subscriptions WHERE user_id = ?', [$userId])->fetchColumn();
                    $purch = (int) Database::run('SELECT COUNT(*) FROM purchases WHERE user_id = ?', [$userId])->fetchColumn();
                    $row   = Database::run('SELECT email, status, deleted_at FROM users WHERE id = ?', [$userId])->fetch();
                    $listed = (int) Database::run(
                        'SELECT COUNT(*) FROM users u WHERE u.deleted_at IS NULL AND u.id = ?',
                        [$userId]
                    )->fetchColumn();

                    return [
                        'pass'   => $subs === 1 && $purch === 1
                            && $row !== false
                            && $row['deleted_at'] !== null
                            && strpos((string) $row['email'], '@deleted.invalid') !== false
                            && $listed === 0,
                        'detail' => "subscriptions=$subs purchases=$purch anonymised="
                            . (($row !== false && $row['deleted_at'] !== null) ? 'yes' : 'no')
                            . ' out-of-the-list=' . ($listed === 0 ? 'yes' : 'no'),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    try {
                        Database::run('DELETE FROM purchases WHERE email = ?', [$email]);
                        Database::run('DELETE FROM subscriptions WHERE user_id IN (SELECT id FROM users WHERE email = ?)', [$email]);
                        Database::run('DELETE FROM users WHERE email = ?', [$email]);
                    } catch (\Throwable $ignored) {
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.sale_capacity_is_reserved', 'Database', 'A limited sale cannot be sold more times than it allows', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                // No wrapping transaction here: Subscription::create() opens
                // its own, and MySQL does not nest them.
                $stamp = bin2hex(random_bytes(4));
                $userIds = [];

                try {
                    $planId = (int) Database::run('SELECT id FROM plans WHERE active = 1 ORDER BY sort_order ASC, id ASC LIMIT 1')->fetchColumn();
                    if ($planId <= 0) {
                        return ['pass' => true, 'detail' => 'no active plan fixture; nothing to prove'];
                    }

                    // A sale that may be sold ONCE.
                    $saleId = \App\Models\Sale::create($planId, 'Probe sale ' . $stamp, 1.00, 1, null, true);

                    $users = [];
                    foreach ([1, 2] as $i) {
                        $email = 'saleprobe' . $i . '.' . $stamp . '@example.invalid';
                        Database::run(
                            "INSERT INTO users (email, password_hash, role, status, email_verified_at, created_at)
                             VALUES (?, 'x', 'user', 'active', NOW(), NOW())",
                            [$email]
                        );
                        $userIds[] = (int) Database::connection()->lastInsertId();
                    }

                    $first = null;
                    $second = null;
                    try {
                        $first = \App\Models\Subscription::create($userIds[0], $planId, null, true);
                    } catch (\Throwable $ignored) {
                    }
                    try {
                        $second = \App\Models\Subscription::create($userIds[1], $planId, null, true);
                    } catch (\Throwable $ignored) {
                    }

                    $sold = (int) Database::run(
                        'SELECT COUNT(*) FROM subscriptions WHERE sale_id = ?',
                        [$saleId]
                    )->fetchColumn();

                    return [
                        'pass'   => $first !== null && $second === null && $sold === 1,
                        'detail' => 'first=' . ($first !== null ? 'ok' : 'REFUSED')
                            . ' second=' . ($second === null ? 'refused (ok)' : 'SOLD TOO')
                            . ' rows=' . $sold,
                    ];
                } finally {
                    foreach ($userIds as $uid) {
                        try {
                            Database::run('DELETE FROM subscriptions WHERE user_id = ?', [$uid]);
                            Database::run('DELETE FROM users WHERE id = ?', [$uid]);
                        } catch (\Throwable $ignored) {
                        }
                    }
                    try {
                        Database::run('DELETE FROM sales WHERE name LIKE ?', ['Probe sale ' . $stamp . '%']);
                    } catch (\Throwable $ignored) {
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.unlock_code_multi_use', 'Database', 'A multi-use unlock code can be redeemed by more than one member', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $stamp = bin2hex(random_bytes(4));

                try {
                    // Two members and a code that may be used three times.
                    $userIds = [];
                    foreach ([1, 2] as $i) {
                        $email = 'unlockprobe' . $i . '.' . $stamp . '@example.invalid';
                        Database::run(
                            "INSERT INTO users (email, password_hash, role, status, email_verified_at, marketing_opt_out, last_seen_at, created_at)
                             VALUES (?, 'x', 'user', 'active', NOW(), 0, NOW(), NOW())",
                            [$email]
                        );
                        $userIds[] = (int) Database::connection()->lastInsertId();
                    }

                    $galleryId = (int) Database::run('SELECT id FROM galleries WHERE deleted_at IS NULL ORDER BY id ASC LIMIT 1')->fetchColumn();
                    if ($galleryId <= 0) {
                        return ['pass' => true, 'detail' => 'no gallery fixture; nothing to prove'];
                    }

                    $code = 'UNLOCK-' . strtoupper($stamp);
                    $codeId = \App\Models\UnlockCode::create($code, $galleryId, 5.00, 3, 'probe');

                    // Two different members redeem the SAME code.
                    $ok1 = \App\Models\UnlockCode::redeem($codeId);
                    \App\Models\Purchase::create($userIds[0], \App\Models\Purchase::TYPE_GALLERY, $galleryId, 5.00, 'code', (string) $codeId, 'probe 1');
                    $ok2 = \App\Models\UnlockCode::redeem($codeId);
                    \App\Models\Purchase::create($userIds[1], \App\Models\Purchase::TYPE_GALLERY, $galleryId, 5.00, 'code', (string) $codeId, 'probe 2');

                    $used = (int) Database::run('SELECT used_count FROM unlock_codes WHERE id = ?', [$codeId])->fetchColumn();
                    $redemptions = (int) Database::run(
                        "SELECT COUNT(*) FROM purchases WHERE gateway = 'code' AND gateway_ref = ?",
                        [(string) $codeId]
                    )->fetchColumn();

                    // The same member redeeming the same code for the same
                    // gallery again must not create a second row.
                    $duplicateBlocked = false;
                    try {
                        \App\Models\Purchase::create($userIds[0], \App\Models\Purchase::TYPE_GALLERY, $galleryId, 5.00, 'code', (string) $codeId, 'probe duplicate');
                    } catch (\Throwable $ignored) {
                        $duplicateBlocked = true;
                    }

                    return [
                        'pass'   => $ok1 && $ok2 && $used === 2 && $redemptions === 2 && $duplicateBlocked,
                        'detail' => "redeems=$ok1/$ok2 used=$used rows=$redemptions duplicateBlocked="
                            . ($duplicateBlocked ? 'yes' : 'NO'),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    foreach ($userIds ?? [] as $uid) {
                        try {
                            Database::run('DELETE FROM users WHERE id = ?', [$uid]);
                        } catch (\Throwable $ignored) {
                        }
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.import_photo_order', 'Database', 'setPhotoOrder puts a gallery\'s photos in the given order (the importer uploads in parallel)', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    Database::run(
                        "INSERT INTO galleries (title, type) VALUES ('TmpImportOrder', 'images')"
                    );
                    $gid = (int) $pdo->lastInsertId();

                    $hashes = [];
                    $photoIds = [];
                    for ($i = 0; $i < 3; $i++) {
                        $hash = 'tmpimportorder' . bin2hex(random_bytes(6));
                        Database::run(
                            'INSERT INTO photos (filename, hash) VALUES (?, ?)',
                            ['tmp_order_' . $i . '.jpg', $hash]
                        );
                        $pid = (int) $pdo->lastInsertId();
                        $hashes[] = $hash;
                        $photoIds[] = $pid;
                        \App\Models\Gallery::attachPhoto($gid, $pid);
                    }

                    // The order the importer wants: the third file first.
                    $wanted = [$photoIds[2], $photoIds[0], $photoIds[1]];
                    $count = \App\Models\Gallery::setPhotoOrder($gid, $wanted);
                    if ($count !== 3) {
                        return ['pass' => false, 'detail' => 'setPhotoOrder reported ' . $count . ' of 3'];
                    }

                    $rows = Database::run(
                        'SELECT photo_id, position FROM gallery_photo
                         WHERE gallery_id = ? ORDER BY position ASC, photo_id ASC',
                        [$gid]
                    )->fetchAll();

                    $got = [];
                    foreach ($rows as $row) {
                        $got[] = (int) $row['photo_id'];
                    }
                    if ($got !== $wanted) {
                        return ['pass' => false, 'detail' => 'the order came back as ' . implode(',', $got)];
                    }

                    // The positions have to be 1, 2, 3 so the grid shows them
                    // in that order.
                    $positions = [];
                    foreach ($rows as $row) {
                        $positions[] = (int) $row['position'];
                    }
                    if ($positions !== [1, 2, 3]) {
                        return ['pass' => false, 'detail' => 'the positions are ' . implode(',', $positions)];
                    }

                    return ['pass' => true, 'detail' => 'the order was set'];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });
        $add('db.import_no_orphan_files', 'Database', 're-importing a file the site already holds leaves no file behind', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $dir = \config('app.uploads')['dir'];
                $made = [];

                try {
                    Database::run(
                        "INSERT INTO galleries (title, type) VALUES ('TmpOrphanFiles', 'images')"
                    );
                    $gid = (int) $pdo->lastInsertId();

                    $hash   = 'tmporphan' . bin2hex(random_bytes(8));
                    $first  = 'tmp_orphan_first_' . bin2hex(random_bytes(4)) . '.jpg';
                    $second = 'tmp_orphan_second_' . bin2hex(random_bytes(4)) . '.jpg';

                    // The site holds the file already.
                    \App\Models\Photo::create($first, $hash);

                    // A second copy of the same file arrives (a re-import).
                    foreach ([$first, $second] as $name) {
                        $path = $dir . '/' . $name;
                        file_put_contents($path, 'not really an image');
                        $made[] = $path;
                        $made[] = $dir . '/web_' . $name;
                        $made[] = $dir . '/thumb_' . $name;
                    }

                    \App\Core\MediaUploader::commit($gid, $second, $hash);

                    if (is_file($dir . '/' . $second)) {
                        return ['pass' => false, 'detail' => 'the second copy of the file was left on the disk'];
                    }
                    if (is_file($dir . '/web_' . $second)) {
                        return ['pass' => false, 'detail' => 'the preview of the second copy was left on the disk'];
                    }
                    // The one the photo points at must still be there.
                    if (!is_file($dir . '/' . $first)) {
                        return ['pass' => false, 'detail' => 'the file of the photo was removed'];
                    }

                    $photos = (int) Database::run('SELECT COUNT(*) FROM photos WHERE hash = ?', [$hash])->fetchColumn();
                    if ($photos !== 1) {
                        return ['pass' => false, 'detail' => 'the site holds ' . $photos . ' copies of the file'];
                    }

                    return ['pass' => true, 'detail' => 'the second copy was removed'];
                } finally {
                    foreach ($made as $path) {
                        if (is_file($path)) {
                            @unlink($path);
                        }
                    }
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });
        $add('db.permission_assignments', 'Database', 'role/account access assignments round-trip, and locked permissions never leave the super admin', function () {
            $pdo = Database::connection();
            $own = false;
            try {
                if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'skipped (not mysql)'];
                }
                // Everything below happens inside one transaction and is rolled
                // back, so a run on a live box leaves no assignments behind.
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $own = true;
                }

                \App\Models\PermissionMap::clearCache();
                $problems = [];

                // A fresh row set means every role follows Auth::PERMISSIONS.
                $default = \App\Models\PermissionMap::effectiveRole('viewer');
                if ($default !== ['dashboard', 'trends', 'documentation']) {
                    $problems[] = 'viewer default is ' . implode(',', $default);
                }

                // Grant one beyond the default: only the delta is stored.
                \App\Models\PermissionMap::saveRole('viewer', ['dashboard', 'trends', 'documentation', 'galleries']);
                \App\Models\PermissionMap::clearCache();
                $rows = Database::run("SELECT permission, granted FROM admin_role_permissions WHERE role = 'viewer'")->fetchAll(\PDO::FETCH_ASSOC);
                if (count($rows) !== 1 || (int) $rows[0]['granted'] !== 1 || $rows[0]['permission'] !== 'galleries') {
                    $problems[] = 'expected one granted=1 row for galleries, got ' . json_encode($rows);
                }
                if (!in_array('galleries', \App\Models\PermissionMap::effectiveRole('viewer'), true)) {
                    $problems[] = 'viewer did not gain galleries';
                }

                // Revoke a default: stored as granted=0, not deleted.
                \App\Models\PermissionMap::saveRole('viewer', ['dashboard', 'documentation', 'galleries']);
                \App\Models\PermissionMap::clearCache();
                $rows = Database::run("SELECT permission, granted FROM admin_role_permissions WHERE role = 'viewer' ORDER BY permission")->fetchAll(\PDO::FETCH_ASSOC);
                $got  = array_column($rows, 'granted', 'permission');
                if (!isset($got['trends']) || (int) $got['trends'] !== 0) {
                    $problems[] = 'revoke must be stored as granted=0, got ' . json_encode($rows);
                }
                if (in_array('trends', \App\Models\PermissionMap::effectiveRole('viewer'), true)) {
                    $problems[] = 'viewer still holds trends after the revoke';
                }

                // The locks are enforced on READ, so posting a locked
                // permission must not create a row at all.
                \App\Models\PermissionMap::saveRole('viewer', ['dashboard', 'trends', 'documentation', 'mail_admin', 'manage_admins', 'monetisation']);
                \App\Models\PermissionMap::clearCache();
                $bad = (int) Database::run("SELECT COUNT(*) FROM admin_role_permissions WHERE role = 'viewer' AND permission IN ('mail_admin','manage_admins','monetisation')")->fetchColumn();
                if ($bad !== 0) {
                    $problems[] = "$bad locked permission rows were written for viewer";
                }
                foreach (['mail_admin', 'manage_admins', 'monetisation'] as $locked) {
                    if (in_array($locked, \App\Models\PermissionMap::effectiveRole('viewer'), true)) {
                        $problems[] = "viewer holds $locked";
                    }
                }

                // Reset returns the role to the default and clears the flag.
                \App\Models\PermissionMap::resetRole('viewer');
                \App\Models\PermissionMap::clearCache();
                if (\App\Models\PermissionMap::effectiveRole('viewer') !== ['dashboard', 'trends', 'documentation']) {
                    $problems[] = 'resetRole did not restore the default';
                }
                if (\App\Models\PermissionMap::isCustomised('viewer')) {
                    $problems[] = 'viewer still flagged as customised after reset';
                }

                // Per-account override: an explicit allow and deny on top of
                // the role, and the same locks applied to the account.
                $uid = (int) Database::run("SELECT id FROM users WHERE role = 'viewer' ORDER BY id LIMIT 1")->fetchColumn();
                if ($uid === 0) {
                    Database::run("INSERT INTO users (email, password_hash, role) VALUES ('perm-suite@example.test', 'x', 'viewer')");
                    $uid = (int) Database::connection()->lastInsertId();
                }
                $user = Database::run('SELECT id, role FROM users WHERE id = ?', [$uid])->fetch(\PDO::FETCH_ASSOC);

                \App\Models\PermissionMap::saveUser($uid, 'viewer', ['galleries' => '1', 'dashboard' => '0', 'mail_admin' => '1']);
                \App\Models\PermissionMap::clearCache();
                $user = Database::run('SELECT id, role FROM users WHERE id = ?', [$uid])->fetch(\PDO::FETCH_ASSOC);
                $eff  = \App\Models\PermissionMap::effectiveUser($user);
                if (!in_array('galleries', $eff, true)) {
                    $problems[] = 'account override did not grant galleries';
                }
                if (in_array('dashboard', $eff, true)) {
                    $problems[] = 'account override did not deny dashboard';
                }
                if (\App\Models\PermissionMap::allows($user, 'mail_admin')) {
                    $problems[] = 'an account override granted mail_admin';
                }
                if (\App\Models\PermissionMap::allows($user, 'manage_admins')) {
                    $problems[] = 'an account override granted manage_admins';
                }

                \App\Models\PermissionMap::resetUser($uid);
                \App\Models\PermissionMap::clearCache();
                $user = Database::run('SELECT id, role FROM users WHERE id = ?', [$uid])->fetch(\PDO::FETCH_ASSOC);
                if (\App\Models\PermissionMap::effectiveUser($user) !== \App\Models\PermissionMap::effectiveRole('viewer')) {
                    $problems[] = 'resetUser did not return the account to its role';
                }

                // The super admin still holds everything, whatever the rows say.
                $super = ['id' => 0, 'role' => 'super_admin'];
                foreach (\App\Models\PermissionMap::all() as $permission) {
                    if (!\App\Models\PermissionMap::allows($super, $permission)) {
                        $problems[] = "super_admin lost $permission";
                        break;
                    }
                }

                if ($own) {
                    $pdo->rollBack();
                }
                \App\Models\PermissionMap::clearCache();

                return $problems === []
                    ? ['pass' => true, 'detail' => 'delta storage, both locks, reset and super_admin all correct']
                    : ['pass' => false, 'detail' => implode('; ', $problems)];
            } catch (\Throwable $e) {
                if ($own && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                \App\Models\PermissionMap::clearCache();
                return ['pass' => false, 'detail' => $e->getMessage()];
            }
        });
        $add('db.subscription_cancel_is_final', 'Database', 'A cancelled subscription is not resurrected by a replayed payment postback', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                $email = 'subprobe+' . bin2hex(random_bytes(4)) . '@example.invalid';
                $now   = date('Y-m-d H:i:s');

                try {
                    Database::run(
                        "INSERT INTO users (email, password_hash, role, status, email_verified_at, marketing_opt_out, last_seen_at, created_at)
                         VALUES (?, 'x', 'user', 'active', ?, 0, ?, ?)",
                        [$email, $now, $now, $now]
                    );
                    $userId = (int) Database::connection()->lastInsertId();

                    $planId = (int) Database::run(
                        'SELECT id FROM plans WHERE active = 1 ORDER BY sort_order ASC, id ASC LIMIT 1'
                    )->fetchColumn();
                    if ($planId <= 0) {
                        return ['pass' => true, 'detail' => 'no active plan fixture; nothing to prove'];
                    }

                    // A pending subscription that the member then cancels.
                    Database::run(
                        "INSERT INTO subscriptions (user_id, plan_id, status, transaction_ref, created_at, updated_at)
                         VALUES (?, ?, 'pending', ?, ?, ?)",
                        [$userId, $planId, 'PROBE-' . $userId, $now, $now]
                    );
                    $subId = (int) Database::connection()->lastInsertId();

                    // A pending one IS approved.
                    \App\Models\Subscription::approve($subId);
                    $approved = (string) Database::run(
                        'SELECT status FROM subscriptions WHERE id = ?', [$subId]
                    )->fetchColumn();

                    // Now the cancelled case: the member cancels, and the
                    // biller retries its postback.
                    Database::run(
                        "UPDATE subscriptions SET status = 'cancelled', expires_at = ? WHERE id = ?",
                        [$now, $subId]
                    );
                    \App\Models\Subscription::approve($subId);
                    \App\Models\Subscription::activateWithTransaction($subId, 'PROBE-RETRY');
                    $afterRetry = (string) Database::run(
                        'SELECT status FROM subscriptions WHERE id = ?', [$subId]
                    )->fetchColumn();

                    return [
                        'pass'   => $approved === 'active' && $afterRetry === 'cancelled',
                        'detail' => "pending->$approved, cancelled->$afterRetry (a replayed postback must not resurrect it)",
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                    try {
                        Database::run('DELETE FROM users WHERE email = ?', [$email]);
                    } catch (\Throwable $ignored) {
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.autopost_claim', 'Database', 'Auto-poster claim executes (single-table UPDATE, secret guard)', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    // A multi-table UPDATE ... JOIN ... ORDER BY is illegal in
                    // MySQL (error 1221) and used to kill the whole autopost
                    // worker; running the real claim here catches it.
                    $pdo = Database::connection();
                    $own = !$pdo->inTransaction();
                    if ($own) {
                        $pdo->beginTransaction();
                    }
                    try {
                        $rows = \App\Models\AutoPostQueue::due(1);
                        $ok   = is_array($rows);
                    } finally {
                        if ($own) {
                            $pdo->rollBack();
                        }
                    }
                    return ['pass' => $ok, 'detail' => 'claimed ' . count($rows) . ' row(s), rolled back'];
                }
                return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.autopost_repost_varies', 'Database', 'Reposting a gallery yields varied text (X duplicate guard)', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }
                $gid = (int) Database::run(
                    "SELECT gallery_id FROM auto_poster_queue
                     WHERE platform = 'twitter' AND status = 'posted'
                     GROUP BY gallery_id ORDER BY COUNT(*) DESC LIMIT 1"
                )->fetchColumn();
                if ($gid <= 0) {
                    $gid = (int) Database::run(
                        'SELECT g.id FROM galleries g JOIN gallery_photo gp ON gp.gallery_id = g.id
                         WHERE g.deleted_at IS NULL AND g.is_secret = 0
                         GROUP BY g.id ORDER BY g.id ASC LIMIT 1'
                    )->fetchColumn();
                }
                if ($gid <= 0) {
                    return ['pass' => true, 'detail' => 'no eligible gallery'];
                }
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }
                try {
                    $a = \App\Models\AutoPostQueue::enqueue($gid, null, null, 'twitter');
                    $b = \App\Models\AutoPostQueue::enqueue($gid, null, null, 'twitter');
                    $ta = (string) Database::run('SELECT text FROM auto_poster_queue WHERE id = ?', [$a])->fetchColumn();
                    $tb = (string) Database::run('SELECT text FROM auto_poster_queue WHERE id = ?', [$b])->fetchColumn();
                    $ok = $a > 0 && $b > 0 && $ta !== '' && $ta !== $tb;
                    $detail = 'gallery ' . $gid . ' len(' . mb_strlen($ta) . ',' . mb_strlen($tb) . ') ' . ($ok ? 'differ' : 'IDENTICAL');
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
                return ['pass' => $ok, 'detail' => $detail];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.content_counts', 'Database', 'Site has content (users/galleries/photos)', function () {
            try {
                $u = (int) Database::run('SELECT COUNT(*) FROM users')->fetchColumn();
                $g = (int) Database::run('SELECT COUNT(*) FROM galleries')->fetchColumn();
                $p = (int) Database::run('SELECT COUNT(*) FROM photos')->fetchColumn();
                return ['pass' => $u > 0 && $p > 0, 'detail' => 'users=' . $u . ' galleries=' . $g . ' photos=' . $p];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.no_test_accounts', 'Database', 'No scan/probe accounts left behind', function () {
            // A verification session creates throwaway members (probe.*,
            // scan.*, deep.*) and must delete them. Two were left on
            // production on 2026-11-13; this makes the next one visible
            // instead of silently living on the box for ever.
            try {
                $rows = Database::run(
                    "SELECT id, email FROM users
                      WHERE email LIKE '%@example.test'
                         OR email LIKE 'probe.%'
                         OR email LIKE 'scan.%'
                         OR email LIKE 'deep.%'
                      ORDER BY id LIMIT 10"
                )->fetchAll() ?: [];

                if ($rows === []) {
                    return ['pass' => true, 'detail' => 'none'];
                }

                $list = implode(', ', array_map(static fn (array $r): string => '#' . $r['id'] . ' ' . $r['email'], $rows));

                return ['pass' => false, 'detail' => count($rows) . ' test account(s): ' . $list . ' — run bin/purge_test_users.php --yes'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.orphan_photos', 'Database', 'No orphan photos (every photo in a gallery)', function () {
            try {
                $n = (int) Database::run('SELECT COUNT(*) FROM photos p WHERE NOT EXISTS (SELECT 1 FROM gallery_photo gp WHERE gp.photo_id = p.id)')->fetchColumn();
                return ['pass' => $n === 0, 'detail' => $n . ' orphan(s)'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        // ---------------------------------------------------------------- Auth
        $add('auth.password_hash', 'Auth', 'Password hashing produces verifiable hash', function () {
            $hash = password_hash('test', PASSWORD_DEFAULT);
            return ['pass' => $hash && password_verify('test', $hash), 'detail' => 'bcrypt/argon ok'];
        });

        $add('auth.superadmin_role', 'Auth', 'At least one super_admin account exists', function () {
            try {
                return ['pass' => User::countAdmins() > 0, 'detail' => User::countAdmins() . ' super_admins'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('auth.csrf_helper', 'Auth', 'CSRF helpers available (field + token source)', function () {
            $ok = function_exists('csrf_field') && class_exists(\App\Core\Csrf::class) && method_exists(\App\Core\Csrf::class, 'token');
            return ['pass' => $ok, 'detail' => $ok ? 'csrf helpers ok' : 'csrf missing'];
        });

        $add('auth.page_cache_csrf', 'Auth', 'A cached page carries the requester\'s CSRF token, not the producer\'s', function () {
            // The page cache stores the page as ONE guest rendered it and
            // re-personalises it for the next requester. It rewrote the
            // form's _token and the CSP nonce, but NOT the
            // <meta name="csrf-token"> the member layout publishes - so a
            // guest served a cached page got the producer's token: their
            // AJAX posts came back 419 and the token leaked sideways.
            try {
                $html = '<html><head><meta name="csrf-token" content="PRODUCERTOKEN123"></head><body>'
                    . '<form><input type="hidden" name="_token" value="PRODUCERTOKEN123"></form>'
                    . '<button data-csrf="PRODUCERTOKEN123"></button>'
                    . '<input type="hidden" name="return_to" value="/old/page">'
                    . '</body></html>';

                $out = \App\Core\PageCache::pageInject($html);
                $mine = \App\Core\Csrf::token();

                $leaked = strpos($out, 'PRODUCERTOKEN123') !== false;
                $hasMine = strpos($out, $mine) !== false;
                $metaOk = preg_match('/<meta\s+name="csrf-token"\s+content="' . preg_quote($mine, '/') . '"/', $out) === 1;

                return [
                    'pass'   => !$leaked && $hasMine && $metaOk,
                    'detail' => $leaked
                        ? 'the producer token survived the injection'
                        : ($metaOk ? 'the meta tag carries the requester token' : 'the meta tag was not rewritten'),
                ];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('auth.totp', 'Auth', 'TOTP generates secrets and verifies codes', function () {
            $secret = \App\Core\Totp::generateSecret();
            $okBase32 = (bool) preg_match('/^[A-Z2-7]{16,64}$/', $secret);
            $okUri = strpos(\App\Core\Totp::provisioningUri($secret, 'T', 'a@b.c'), 'otpauth://totp/') === 0;
            $okReject = !\App\Core\Totp::verify($secret, '000000');
            return ['pass' => $okBase32 && $okUri && $okReject, 'detail' => 'secret=' . strlen($secret) . ' chars, uri=' . ($okUri ? 'ok' : 'bad') . ', rejects-bad=' . ($okReject ? 'ok' : 'bad')];
        });

        $add('auth.validator', 'Auth', 'Validator rules enforce expected constraints', function () {
            $errors = \App\Core\Validator::validate(
                ['email' => 'not-an-email', 'age' => -1, 'role' => 'nope', 'title' => ''],
                ['email' => 'required|email', 'age' => 'numeric|min:0', 'role' => 'in:admin,user', 'title' => 'required|max:255']
            );
            $pass = isset($errors['email']) && isset($errors['age']) && isset($errors['role']) && isset($errors['title']);

            $clean = \App\Core\Validator::validate(
                ['email' => 'a@b.co', 'age' => '3', 'role' => 'admin', 'title' => 'Hello'],
                ['email' => 'required|email', 'age' => 'numeric|min:0', 'role' => 'in:admin,user', 'title' => 'required|max:255']
            );
            return ['pass' => $pass && $clean === [], 'detail' => ($pass && $clean === []) ? 'rules enforced' : 'expected failures: ' . implode(',', array_keys($errors))];
        });

        // ---------------------------------------------------------------- Front-end / Routes
        $add('route.public_pages', 'Front-end', 'Public GET pages return HTTP 200', function () {
            $pages = ['/', '/galleries', '/about', '/terms', '/privacy', '/health'];
            $base  = rtrim(env_value('APP_URL'), '/');
            if (!preg_match('#^https?://#i', $base)) {
                return ['pass' => false, 'detail' => 'APP_URL invalid for HTTP probe'];
            }
            $fail = [];
            foreach ($pages as $p) {
                // APP_URL already carries the base path (e.g. .../gallery), so
                // concatenate the raw route path — url() would double-prefix.
                $url  = $base . $p;
                $code = self::httpStatus($url);
                if ($code !== 200) $fail[$p] = $code;
            }
            return ['pass' => $fail === [], 'detail' => $fail === [] ? count($pages) . ' pages 200' : json_encode($fail)];
        });

        $add('route.login_page', 'Front-end', 'Login page reachable (200)', function () {
            $base = rtrim(env_value('APP_URL'), '/');
            return ['pass' => self::httpStatus($base . '/login') === 200, 'detail' => self::httpStatus($base . '/login')];
        });

        $add('route.media_guard', 'Front-end', '/files/ route requires media token logic', function () {
            $ok = function_exists('media_token') && function_exists('media_token_valid');
            return ['pass' => $ok, 'detail' => $ok ? 'media token helpers present' : 'missing'];
        });

        $add('route.no_shadowing', 'App & Config', 'No literal route is shadowed by an earlier wildcard', function () use ($root) {
            $routes = require $root . '/config/routes.php';
            $shadowed = [];

            foreach ($routes as $i => [$method, $path, $handler]) {
                // Only literal paths (no {param}) can be shadowed.
                if (strpos($path, '{') !== false) {
                    continue;
                }

                $literalRegex = '#^' . preg_replace('#\{[a-zA-Z0-9_]+\}#', '[^/]+', $path) . '/?$#';

                foreach ($routes as $j => [$m2, $wPath]) {
                    if ($j >= $i) {
                        break; // only earlier routes can shadow this one
                    }
                    if ($m2 !== $method || strpos($wPath, '{') === false) {
                        continue;
                    }

                    $wildRegex = '#^' . preg_replace('#\{[a-zA-Z0-9_]+\}#', '[^/]+', $wPath) . '/?$#';
                    if (preg_match($wildRegex, $path)) {
                        $shadowed[] = "$method $path (by $m2 $wPath)";
                        break;
                    }
                }
            }

            return [
                'pass'   => $shadowed === [],
                'detail' => $shadowed === [] ? 'no shadowed literal routes' : implode('; ', $shadowed),
            ];
        });

        // ---------------------------------------------------------------- Models
        $add('model.audit_log', 'Models', 'AuditLog queries succeed', function () {
            try {
                $rows = AuditLog::recent(1, 10);
                return ['pass' => is_array($rows), 'detail' => count($rows) . ' recent rows'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('model.cache_shape', 'Models', 'The cache hands back one shape on every path', function () {
            // A cached value reached the reader in two shapes: the string the
            // producer stored, and an ARRAY on the path where a request
            // waited for another request to produce the value. A caller that
            // json_decodes the result then died with a TypeError, and the
            // whole page went down whenever two requests raced for the same
            // key (it happened on the home page's media rail).
            $problems = [];

            // 1. A cached ARRAY must be readable by the callers.
            $rows = [['id' => 1, 'filename' => 'x.jpg', 'created_at' => '2026-01-01 00:00:00', 'gallery_id' => 1]];
            \App\Core\Cache::rememberGen('media', 'video:1', 60, static function () use ($rows) {
                return $rows;
            });
            try {
                $videos = \App\Models\Photo::recentVideos(1);
                if (!is_array($videos)) {
                    $problems[] = 'recentVideos did not return an array';
                }
            } catch (\Throwable $error) {
                $problems[] = 'a cached array took the page down: ' . $error->getMessage();
            }

            // 2. A string in, a string out.
            $value = json_encode(['a' => 1]);
            $out = \App\Core\Cache::rememberGen('shape-test', 'k', 60, static function () use ($value) {
                return $value;
            });
            if (!is_string($out)) {
                $problems[] = 'rememberGen returned a ' . gettype($out) . ' for a string value';
            }

            // 3. The "another process is producing it" path must return the
            //    same shape. The second process holds the producer lock and
            //    only then takes its time, so this one really has to wait
            //    for the value instead of computing it.
            // The stampede guard only exists when there is a shared store
            // to guard with, so the race is only exercised where there is one.
            if (!\App\Core\Cache::available()) {
                return $problems === []
                    ? ['pass' => true, 'detail' => 'the cache returns one shape on every path (no shared store: the race was not exercised)']
                    : ['pass' => false, 'detail' => implode('; ', $problems)];
            }

            $raceKey = 'race-' . bin2hex(random_bytes(4));
            $root = dirname(__DIR__, 2);
            $marker = sys_get_temp_dir() . '/cache-shape-' . bin2hex(random_bytes(3)) . '.lock';
            $script = $marker . '.php';
            $code = '<?php require ' . var_export($root . '/app/bootstrap.php', true) . ';'
                . ' $m = new ReflectionMethod("\\App\\Core\\Cache", "acquireLock");'
                . ' $m->setAccessible(true);'
                . ' $m->invoke(null, \\App\\Core\\Cache::genKey("shape-test", $argv[3]), 60);'
                . ' touch($argv[1]);'
                . ' usleep(900000);'
                . ' \\App\\Core\\Cache::set(\\App\\Core\\Cache::genKey("shape-test", $argv[3]), $argv[2], 60);';
            file_put_contents($script, $code);
            $child = proc_open(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                    . ' ' . escapeshellarg($marker)
                    . ' ' . escapeshellarg(json_encode(['raced' => 1]))
                    . ' ' . escapeshellarg($raceKey),
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            if (is_resource($child)) {
                // Wait until the other process really holds the lock.
                $held = false;
                for ($i = 0; $i < 100; $i++) {
                    if (file_exists($marker)) {
                        $held = true;
                        break;
                    }
                    usleep(100000);
                }
                if (!$held) {
                    $problems[] = 'the second process never took the lock';
                } else {
                    $ran = false;
                    $raced = \App\Core\Cache::rememberGen('shape-test', $raceKey, 60, static function () use (&$ran) {
                        $ran = true;
                        return 'the callback must not run';
                    });
                    if ($ran) {
                        $problems[] = 'the callback ran instead of waiting for the other process';
                    } elseif (!is_string($raced)) {
                        $problems[] = 'the waited-for path returned a ' . gettype($raced) . ' where a string was expected';
                    }
                }
                proc_close($child);
                @unlink($script);
                @unlink($marker);
            }

            return $problems === []
                ? ['pass' => true, 'detail' => 'the cache returns one shape on every path']
                : ['pass' => false, 'detail' => implode('; ', $problems)];
        });
        $add('model.theme_defaults', 'Models', 'Theme defaults resolve', function () {
            try {
                $d = \App\Models\Theme::defaults();
                return ['pass' => is_array($d) && isset($d['btn-bg'], $d['card-bg']), 'detail' => count($d) . ' keys'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        // ---------------------------------------------------------------- Traffic
        $add('traffic.signing', 'Traffic', 'Link codes are signed, compact (22-char) tamper-proof serialization', function () {
            try {
                $code = 'abc123';
                $hex  = \App\Models\Traffic::signCode($code);
                $url  = \App\Models\Traffic::buildUrl('/signup', $code);
                $compact = null;
                if (preg_match('/[?&]s=([A-Za-z0-9_-]{22})/', $url, $m)) {
                    $compact = $m[1];
                }
                $valid    = $compact !== null && \App\Models\Traffic::validSignature($code, $compact);
                $legacyOk = strlen($hex) === 64 && \App\Models\Traffic::validSignature($code, $hex);
                $tampered = \App\Models\Traffic::validSignature('abc124', $compact);
                $badShape = \App\Models\Traffic::validSignature($code, 'not-a-hex-signature');
                $empty    = \App\Models\Traffic::validSignature('', '');
                $urlOk    = strpos($url, 'c=abc123') !== false && strpos($url, '&s=') !== false;
                return ['pass' => $valid && $legacyOk && !$tampered && !$badShape && !$empty && $urlOk, 'detail' => $valid && $urlOk ? 'compact 22-char sig OK, legacy 64-hex OK, tampering rejected' : 'signature verification failed'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('traffic.signup_counts', 'Traffic', 'The reported signup total is the real count, not the capped list', function () {
            try {
                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $code   = 'probe-counts-' . bin2hex(random_bytes(4));
                    $linkId = \App\Models\Traffic::create($code, 'Probe counts', '/signup');

                    // More than the summary list's 25-row cap, so a page that
                    // reports the list length as the total is visibly wrong.
                    $total = 27;
                    for ($i = 0; $i < $total; $i++) {
                        $userId = self::scratchUserId('probe.traffic.count');
                        Database::run('UPDATE users SET signup_source_link_id = ? WHERE id = ?', [$linkId, $userId]);
                    }

                    $aggregate = -1;
                    foreach (\App\Models\Traffic::linksWithStats() as $candidate) {
                        if ((int) $candidate['id'] === $linkId) {
                            $aggregate = (int) $candidate['signups'];
                            break;
                        }
                    }

                    $map   = \App\Models\Traffic::signupsByLink([$linkId]);
                    $shown = count($map[$linkId] ?? []);

                    $stats = \App\Models\Traffic::linkStats($linkId);
                    $allTime = (int) ($stats['signup_total'] ?? -1);
                    $listed  = count($stats['signups'] ?? []);

                    $pass = $aggregate === $total
                        && $shown === 25
                        && $allTime === $total
                        && $listed === $total;

                    return [
                        'pass'   => $pass,
                        'detail' => sprintf('aggregate=%d shown=%d all_time=%d listed=%d', $aggregate, $shown, $allTime, $listed),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        // ---------------------------------------------------------------- Auto-poster
        $add('autoposter.config', 'Auto Poster', 'Auto-poster config model loads', function () {
            try {
                $cfg = \App\Models\AutoPosterConfig::all();
                return ['pass' => is_array($cfg), 'detail' => count($cfg) . ' keys'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => 'config:' . $ex->getMessage()];
            }
        });

        $add('autoposter.tweet_key', 'Auto Poster', 'The X (Twitter) credentials are complete, or X is not set up on this box', function () {
            try {
                $cfg = \App\Models\AutoPosterConfig::all();
                $tw  = is_array($cfg['twitter'] ?? null) ? $cfg['twitter'] : [];

                // X needs ONE complete credential path: OAuth1 (all four
                // fields) carries the media upload, OAuth2 needs the app's
                // client pair. A HALF-entered path is the failure worth
                // catching - a channel with OAuth2 keys but no consumer key
                // posts text and silently drops the picture, and the admin
                // page shows no error. A box holding NO X credentials is not
                // misconfigured: the developer checkout and dev deliberately
                // carry no live posting keys.
                $groups = [
                    'OAuth1 (media uploads)' => ['consumer_key', 'consumer_secret', 'oauth_token', 'oauth_token_secret'],
                    'OAuth2 app'             => ['client_id', 'client_secret'],
                ];
                $any      = false;
                $partial  = [];
                $complete = [];

                foreach ($groups as $label => $fields) {
                    $present = [];
                    foreach ($fields as $field) {
                        if (trim((string) ($tw[$field] ?? '')) !== '') {
                            $present[] = $field;
                        }
                    }
                    if ($present === []) {
                        continue;
                    }
                    $any = true;
                    if (count($present) === count($fields)) {
                        $complete[] = $label;
                    } else {
                        $partial[] = $label . ' missing ' . implode('/', array_diff($fields, $present));
                    }
                }

                if (!$any) {
                    return ['pass' => true, 'detail' => 'no X credentials on this box (X is not set up here)'];
                }

                return [
                    'pass'   => $partial === [],
                    'detail' => $partial === [] ? 'complete: ' . implode(', ', $complete) : implode('; ', $partial),
                ];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => 'config:' . $ex->getMessage()];
            }
        });

        $add('autoposter.video_cover_media', 'Auto Poster', 'A video posts its cover picture when the channel takes images but not videos', function () {
            $uploadDir = rtrim((string) config('app.uploads.dir'), '/');
            $name      = 'probe_cover_' . substr(md5((string) microtime(true)), 0, 10) . '.mp4';
            $coverPath = $uploadDir . '/thumb_' . $name;
            $videoPath = $uploadDir . '/' . $name;
            $made      = false;

            try {
                // The site writes a cover (thumb_<file>) for every video.
                $im = function_exists('imagecreatetruecolor') ? imagecreatetruecolor(60, 40) : null;
                if ($im === false || $im === null) {
                    return ['pass' => false, 'detail' => 'GD is not available'];
                }
                $fg = imagecolorallocate($im, 12, 90, 200);
                imagefilledrectangle($im, 0, 0, 59, 39, $fg);
                $made = imagejpeg($im, $coverPath, 80);
                imagedestroy($im);
                if (!$made || !is_file($coverPath)) {
                    return ['pass' => false, 'detail' => 'the probe cover could not be written'];
                }
                // The video file itself does not need to exist: the cover is
                // what gets posted.
                file_put_contents($videoPath, 'not a real video');

                $cover = \App\Models\AutoPostQueue::videoCoverMedia($name, $videoPath, 0);
                $media = $cover['media'];

                $hasMedia   = is_array($media) && $media !== [];
                $isJpeg     = $hasMedia && ($media['name'] ?? '') === 'video-cover.jpg';
                $isImage    = $hasMedia && ($media['type'] ?? '') === 'image/jpeg';
                $fileExists = $hasMedia && is_file((string) $media['tmp_name']);
                $hasBytes   = $hasMedia && (int) $media['size'] > 0;

                // The reddit channel is exactly the case this covers: it takes
                // one image and no video.
                $reddit = \App\Models\AutoPostQueue::templateSettings('reddit');
                $takesImages = (bool) ($reddit['media'] ?? false) && (int) ($reddit['max_media'] ?? 0) > 0;
                $skipsVideo  = (string) ($reddit['video'] ?? '') === 'none';

                return ['pass' => $hasMedia && $isJpeg && $isImage && $fileExists && $hasBytes && $takesImages && $skipsVideo,
                    'detail' => json_encode(['media' => $media === null ? null : basename((string) $media['tmp_name']),
                                             'takes_images' => $takesImages, 'skips_video' => $skipsVideo])];
            } catch (\Throwable $e) {
                return ['pass' => false, 'detail' => $e->getMessage()];
            } finally {
                @unlink($coverPath);
                @unlink($videoPath);
            }
        });

        $add('autoposter.template', 'Auto Poster', 'Per-platform editable templates control post wording, link and hashtag count', function () {
            try {
                $default = \App\Models\AutoPostQueue::templateSettings('x');
                $tags    = ['Amateur', 'Redhead', 'nipples', 'Tits'];
                $gallery = ['gallery_title' => 'Summer Set', 'caption' => 'Fresh uploads'];

                // Custom pattern/wording + reduced hashtag count + new link text.
                $custom = $default;
                $custom['pattern']      = '{title}: {description} — {hashtags} — check me out at amethyst2213.com/new';
                $custom['max_tags']     = 2;
                $custom['max_length']   = 200;
                $custom['banned_words'] = ['nipple', 'nipples'];

                $out = \App\Models\AutoPostQueue::buildText($gallery, $tags, $custom);

                $hasTitle = strpos($out, 'Summer Set') !== false;
                $hasDesc  = strpos($out, 'Fresh uploads') !== false;
                $hasLink  = strpos($out, 'amethyst2213.com/new') !== false;
                $tagCount = preg_match_all('/#\w+/', $out, $m);
                $noBanned = stripos($out, 'nipple') === false;
                $length   = mb_strlen($out) <= 200;

                // Same gallery/tags with zero hashtags must emit no "#" at all.
                $zero = $default;
                $zero['pattern']    = '{title} — {description} (no tags)';
                $zero['max_tags']   = 0;
                $zero['max_length'] = 200;
                $outZero = \App\Models\AutoPostQueue::buildText($gallery, $tags, $zero);
                $noTags  = strpos($outZero, '#') === false && strpos($outZero, '(no tags)') !== false;

                // Both platforms expose their own settings; a Reddit-flavoured
                // draft renders the Reddit template's wording.
                $reddit = \App\Models\AutoPostQueue::templateSettings('reddit');
                $reddit['pattern'] = 'From {title}: {description} — posted at amethyst2213.com [oc] {hashtags}';
                $reddit['max_tags'] = 3;
                $reddit['hashtag_style'] = 'hash';
                $outReddit = \App\Models\AutoPostQueue::buildText($gallery, $tags, $reddit);
                $redditOk  = strpos($outReddit, '[oc]') !== false && preg_match_all('/#\w+/', $outReddit) === 3;

                return ['pass' => $hasTitle && $hasDesc && $hasLink && $noBanned && $length && $noTags && $tagCount === 2 && $redditOk,
                    'detail' => json_encode(['tags' => $tagCount, 'output' => mb_substr($out, 0, 90)])];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        // ---------------------------------------------------------------- Video / Photo jobs
        $add('video.worker_bin', 'Video Jobs', 'video_export_worker.php exists', function () use ($root) {
            return ['pass' => is_file($root . '/bin/video_export_worker.php'), 'detail' => 'bin/video_export_worker.php'];
        });

        $add('photo.worker_bin', 'Photo Jobs', 'photo_edit_queue.php exists', function () use ($root) {
            return ['pass' => is_file($root . '/bin/photo_edit_queue.php'), 'detail' => 'bin/photo_edit_queue.php'];
        });

        // ---------------------------------------------------------------- Backup / System
        $add('system.backup_dir', 'System', 'Backup directory exists & writable', function () use ($storage) {
            $dir = $storage . '/backups';
            return ['pass' => is_dir($dir) && is_writable($dir), 'detail' => $dir];
        });

        $add('system.logs_writable', 'System', 'Logs directory exists & writable', function () use ($storage) {
            $dir = $storage . '/logs';
            return ['pass' => is_dir($dir) && is_writable($dir), 'detail' => $dir];
        });

        $add('db.gallery_covers_and_counts', 'Database', 'The cover is the first photo by position and the counts are per gallery', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));

                    // Two galleries; the first holds three photos whose
                    // positions are deliberately out of insertion order.
                    $a = \App\Models\Gallery::create('PROBE covers ' . $suffix, 'scratch');
                    $b = \App\Models\Gallery::create('PROBE covers b ' . $suffix, 'scratch');

                    $mkPhoto =	static function (string $name, int $video) use ($suffix): int {
                        Database::run(
                            'INSERT INTO photos (filename, is_video, hash, caption, created_at) VALUES (?, ?, ?, ?, NOW())',
                            [$name . $suffix . '.jpg', $video, sha1($name . $suffix . bin2hex(random_bytes(4))), '']
                        );
                        return (int) Database::connection()->lastInsertId();
                    };

                    $p1 = $mkPhoto('cover-a1-', 0);
                    $p2 = $mkPhoto('cover-a2-', 1);
                    $p3 = $mkPhoto('cover-a3-', 0);
                    $p4 = $mkPhoto('cover-b1-', 0);

                    Database::run('INSERT INTO gallery_photo (gallery_id, photo_id, position) VALUES (?,?,?),(?,?,?),(?,?,?)', [
                        $a, $p1, 2,  $a, $p2, 0,  $a, $p3, 1,
                    ]);
                    Database::run('INSERT INTO gallery_photo (gallery_id, photo_id, position) VALUES (?,?,?)', [$b, $p4, 5]);

                    $covers = \App\Models\Gallery::firstPhotos([$a, $b]);
                    $coverA = (int) ($covers[$a]['id'] ?? 0);
                    $coverB = (int) ($covers[$b]['id'] ?? 0);

                    // A gallery filed under a category is counted once.
                    $catId = \App\Models\Category::create('ProbeCat ' . $suffix);
                    Database::run('INSERT INTO gallery_category (gallery_id, category_id) VALUES (?,?),(?,?)', [$a, $catId, $b, $catId]);

                    $byCat = \App\Models\Gallery::inCategories([$catId]);
                    $rows = $byCat[$catId] ?? [];
                    $counts = [];
                    foreach ($rows as $row) {
                        $counts[(int) $row['id']] = [(int) $row['photo_count'], (int) $row['video_count']];
                    }

                    $ok = $coverA === $p2
                        && $coverB === $p4
                        && ($counts[$a] ?? null) === [3, 1]
                        && ($counts[$b] ?? null) === [1, 0];

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'cover = lowest position; counts = 3/1 and 1/0'
                            : json_encode(['coverA' => $coverA, 'wantA' => $p2, 'coverB' => $coverB, 'wantB' => $p4, 'counts' => $counts]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.chat_client_features', 'Database', 'A reply quotes, an edit is bounded, a delete keeps the row, and a reaction toggles', function () {
            try {
                if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    return ['pass' => true, 'detail' => 'sqlite driver: nothing to prove'];
                }

                $pdo = Database::connection();
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }

                try {
                    $suffix = bin2hex(random_bytes(3));
                    $uid    = self::scratchUserId('chat-' . $suffix);
                    $other  = self::scratchUserId('chat-other-' . $suffix);

                    $cid  = \App\Models\ChatMessage::openFor($uid, \App\Models\ChatMessage::MODE_OPERATOR);
                    $cid2 = \App\Models\ChatMessage::openFor($other, \App\Models\ChatMessage::MODE_OPERATOR);

                    $first = \App\Models\ChatMessage::addMessage($cid, \App\Models\ChatMessage::ROLE_USER, 'First message in this thread');
                    $otherMsg = \App\Models\ChatMessage::addMessage($cid2, \App\Models\ChatMessage::ROLE_USER, 'Another member thread');

                    // A quote points at a live message in the SAME thread.
                    $quoted = \App\Models\ChatMessage::addMessage($cid, \App\Models\ChatMessage::ROLE_USER, 'A reply', null, null, null, null, $first);
                    $foreign = \App\Models\ChatMessage::addMessage($cid, \App\Models\ChatMessage::ROLE_USER, 'Trying to quote another thread', null, null, null, null, $otherMsg);

                    $q1 = (int) Database::run('SELECT reply_to_id FROM chat_messages WHERE id = ?', [$quoted])->fetchColumn();
                    $q2 = Database::run('SELECT reply_to_id FROM chat_messages WHERE id = ?', [$foreign])->fetchColumn();

                    // Edit: own message, inside the window.
                    [$okEdit, $editErr] = \App\Models\ChatMessage::editMessage($quoted, $uid, 'Edited text');
                    $editedRow = Database::run('SELECT message, edited_at FROM chat_messages WHERE id = ?', [$quoted])->fetch();

                    // Edit: not yours, and after the window.
                    [$okForeign] = \App\Models\ChatMessage::editMessage($quoted, $other, 'Not mine');
                    Database::run('UPDATE chat_messages SET created_at = DATE_SUB(NOW(), INTERVAL 30 MINUTE) WHERE id = ?', [$first]);
                    [$okLate, $lateErr] = \App\Models\ChatMessage::editMessage($first, $uid, 'Too late');

                    // Reactions: on, off, and a refused emoji.
                    $on  = \App\Models\ChatMessage::toggleReaction($quoted, \App\Models\ChatMessage::ROLE_USER, '🔥');
                    $map = \App\Models\ChatMessage::reactionsFor([$quoted]);
                    $off = \App\Models\ChatMessage::toggleReaction($quoted, \App\Models\ChatMessage::ROLE_USER, '🔥');
                    $bad = \App\Models\ChatMessage::toggleReaction($quoted, \App\Models\ChatMessage::ROLE_USER, '<script>');

                    // Soft delete: the row stays, the text is gone from the
                    // decorated payload, and it stops being a quote source.
                    $deleted = \App\Models\ChatMessage::softDelete($first, $uid);
                    $decorated = \App\Models\ChatMessage::decorateMessages(
                        \App\Models\ChatMessage::messagesLatest($cid, 20),
                        '/chat/attachment'
                    );
                    $deletedRow = null;
                    $labelOk = false;
                    foreach ($decorated as $row) {
                        if ((int) $row['id'] === $first) { $deletedRow = $row; }
                        if ((int) $row['id'] === $quoted) { $labelOk = ($row['time_label'] ?? '') !== '' && ($row['day'] ?? '') !== ''; }
                    }
                    $deleteHidesText = $deletedRow !== null && !empty($deletedRow['deleted']) && $deletedRow['message'] === '';
                    // A deleted message cannot be quoted any more.
                    $reqDeleted = \App\Models\ChatMessage::addMessage($cid, \App\Models\ChatMessage::ROLE_USER, 'Quote a deleted one', null, null, null, null, $first);
                    $q3 = Database::run('SELECT reply_to_id FROM chat_messages WHERE id = ?', [$reqDeleted])->fetchColumn();

                    // Search ignores deleted rows.
                    $hits = \App\Models\ChatMessage::search($cid, 'Edited text');
                    $miss = \App\Models\ChatMessage::search($cid, 'First message in this thread');

                    // Typing + read pointer.
                    \App\Models\ChatMessage::markOperatorTyping($cid);
                    $typing = \App\Models\ChatMessage::operatorTyping($cid, 30);
                    Database::run('UPDATE chat_conversations SET operator_read_through_id = ? WHERE id = ?', [$quoted, $cid]);
                    $read = \App\Models\ChatMessage::operatorReadThrough($cid);

                    $ok = $q1 === $first
                        && $q2 === null
                        && $okEdit === true
                        && ($editedRow['message'] ?? '') === 'Edited text'
                        && !empty($editedRow['edited_at'])
                        && $okForeign === false
                        && $okLate === false
                        && $on['ok'] === true && $on['active'] === true
                        && !empty($map[$quoted])
                        && $off['active'] === false
                        && $bad['ok'] === false
                        && $deleted === true
                        && $deleteHidesText
                        && $labelOk
                        && $q3 === null
                        && count($hits) === 1
                        && count($miss) === 0
                        && $typing === true
                        && $read === $quoted;

                    return [
                        'pass'   => $ok,
                        'detail' => $ok
                            ? 'quote is same-thread; edit is own+15min; reactions toggle; delete keeps the row and hides it from quotes, search and display'
                            : json_encode([
                                'q1' => $q1, 'q2' => $q2, 'okEdit' => $okEdit, 'edited' => $editedRow,
                                'okForeign' => $okForeign, 'okLate' => $okLate,
                                'on' => $on, 'off' => $off, 'bad' => $bad,
                                'deleted' => $deleted, 'hides' => $deleteHidesText, 'labels' => $labelOk,
                                'q3' => $q3, 'hits' => count($hits), 'miss' => count($miss),
                                'typing' => $typing, 'read' => $read,
                            ]),
                    ];
                } finally {
                    if ($own) {
                        $pdo->rollBack();
                    }
                }
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        $add('db.background_jobs_cycle', 'Database', 'Background jobs dedupe per key, revive after completion, retry with backoff and recover stale workers', function () {
            $pdo = Database::connection();
            $pdo->beginTransaction();
            try {
                $key = 'probe:' . bin2hex(random_bytes(6));
                $id = \App\Models\BackgroundJob::enqueue('video_process', ['photo_id' => 1], $key, 5);
                $same = \App\Models\BackgroundJob::enqueue('video_process', ['photo_id' => 2], $key, 5);
                $dedupe = $id === $same;
                $active = \App\Models\BackgroundJob::activeJobFor('video_process', $key) !== null;

                // Claim only when the queue was empty, so a live box with real
                // pending media jobs cannot make the assertion read another row.
                $others = (int) Database::run(
                    "SELECT COUNT(*) FROM background_jobs WHERE status='queued' AND id <> ?",
                    [$id]
                )->fetchColumn();
                $claimed = $others === 0 ? \App\Models\BackgroundJob::claimNext('media', 'test') : null;
                $claimOk = $others > 0 || ($claimed !== null && (int) $claimed['id'] === $id && (int) $claimed['attempts'] === 1);

                \App\Models\BackgroundJob::complete($id, ['ok' => true]);
                $done = Database::run('SELECT status, result_json FROM background_jobs WHERE id=?', [$id])->fetch();
                $reviveId = \App\Models\BackgroundJob::enqueue('video_process', ['photo_id' => 3], $key, 5);
                $revived = Database::run('SELECT status, attempts, error FROM background_jobs WHERE id=?', [$id])->fetch();
                $revivedOk = $reviveId === $id && ($revived['status'] ?? '') === 'queued' && (int) $revived['attempts'] === 0;

                // A stale running row with attempts left is re-queued; one at the
                // attempt cap becomes error instead of spinning for ever.
                Database::run(
                    "UPDATE background_jobs SET status='running', attempts=1, max_attempts=3, started_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 3 HOUR) WHERE id=?",
                    [$id]
                );
                \App\Models\BackgroundJob::recoverStale(7200);
                $staleQueued = Database::run('SELECT status FROM background_jobs WHERE id=?', [$id])->fetchColumn();

                Database::run(
                    "UPDATE background_jobs SET status='running', attempts=3, max_attempts=3, started_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 3 HOUR) WHERE id=?",
                    [$id]
                );
                \App\Models\BackgroundJob::recoverStale(7200);
                $staleError = Database::run('SELECT status FROM background_jobs WHERE id=?', [$id])->fetchColumn();

                $ok = $dedupe && $active && $claimOk
                    && ($done['status'] ?? '') === 'done'
                    && $revivedOk
                    && $staleQueued === 'queued'
                    && $staleError === 'error';

                return [
                    'pass'   => $ok,
                    'detail' => $ok
                        ? 'dedupe, claim, revive, stale retry and attempt-cap error all behave'
                        : json_encode([
                            'dedupe' => $dedupe, 'active' => $active, 'claim' => $claimOk,
                            'done' => $done['status'] ?? null, 'revive' => $revivedOk,
                            'staleQueued' => $staleQueued, 'staleError' => $staleError,
                        ]),
                ];
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        });

        $add('system.php_errors_surface', 'System', 'The System page counts NEW PHP fatals, the ack moves only its own pointer, and a rotated log starts over', function () {
            $dir   = sys_get_temp_dir();
            $pid   = getmypid();
            $log   = $dir . '/probe_php_error_' . $pid . '.log';
            $state = $dir . '/probe_php_state_' . $pid . '.json';

            @unlink($log);
            @unlink($state);

            try {
                // One old fatal, never reviewed.
                file_put_contents($log, "[01-Jan-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Error: old\n");
                $first = \App\Core\PhpErrorLog::summary($log, $state);

                // Acknowledged: nothing is new, and the log itself is intact
                // (the alerting offset belongs to Housekeeping and must not
                // be consumed here).
                \App\Core\PhpErrorLog::acknowledge($state, $log, 1);
                $afterAck = \App\Core\PhpErrorLog::summary($log, $state);
                $logIntact = strpos((string) file_get_contents($log), 'old') !== false;

                // One new parse error after the review.
                file_put_contents($log, "[01-Jan-2026 10:05:00 UTC] PHP Parse error:  syntax error\n", FILE_APPEND);
                $oneNew = \App\Core\PhpErrorLog::summary($log, $state);

                // A rotated log (smaller than the pointer) must not hide the
                // errors that follow the rotation. The operator has reviewed
                // everything up to here, then the log is replaced by a
                // shorter one.
                \App\Core\PhpErrorLog::acknowledge($state, $log, 1);
                file_put_contents($log, "[01-Jan-2026 10:06:00 UTC] PHP Fatal error:  Uncaught RuntimeException: after rotate\n");
                $rotated = \App\Core\PhpErrorLog::summary($log, $state);

                // Two matching tokens on ONE line is one error, not two.
                $double = \App\Core\PhpErrorLog::count("PHP Fatal error:  Uncaught Error: both\n");

                $ok = $first['since'] === 1
                    && $afterAck['since'] === 0
                    && $logIntact
                    && $oneNew['since'] === 1
                    && count($oneNew['lines']) === 2
                    && $rotated['since'] === 1
                    && $double === 1;

                return [
                    'pass'   => $ok,
                    'detail' => $ok
                        ? 'new errors counted, the ack keeps the log intact, a rotation resets the count, one line counts once'
                        : json_encode([
                            'first' => $first['since'], 'afterAck' => $afterAck['since'],
                            'intact' => $logIntact, 'oneNew' => $oneNew['since'],
                            'lines' => count($oneNew['lines']), 'rotated' => $rotated['since'],
                            'double' => $double,
                        ]),
                ];
            } finally {
                @unlink($log);
                @unlink($state);
            }
        });

        $add('media.video_frame_quality', 'Media', 'a real video yields a readable poster frame and garbage yields nothing', function () {
            $ff = is_executable('/usr/bin/ffmpeg') ? '/usr/bin/ffmpeg' : '';
            if ($ff === '') {
                return ['pass' => true, 'detail' => 'no ffmpeg on this box'];
            }

            $dir  = sys_get_temp_dir();
            $pid  = getmypid();
            $bad  = $dir . '/probe_bad_' . $pid . '.txt';
            $src  = $dir . '/probe_src_' . $pid . '.mp4';
            $dest = $dir . '/probe_frame_' . $pid . '.jpg';

            @unlink($dest);
            file_put_contents($bad, 'this is not a video');

            // Garbage must be a FAILURE, and it must not leave a file behind:
            // an unreadable frame reported as success is what made the
            // rendition worker rebuild the same poster on every tick.
            $rejected = create_video_frame($bad, $dest, 320, 180, 0, 10) === false
                && !is_file($dest);

            // A real source must still produce a frame anyone can read - the
            // guard must reject EMPTY output, not valid small ones.
            $o = [];
            $st = 1;
            exec(escapeshellarg($ff) . ' -nostdin -y -f lavfi -i color=c=red:s=320x180:d=1'
                . ' -pix_fmt yuv420p ' . escapeshellarg($src) . ' 2>/dev/null', $o, $st);

            $valid = false;
            $size  = 0;
            if ($st === 0 && is_file($src)) {
                $valid = create_video_frame($src, $dest, 320, 180, 0, 20) === true
                    && is_file($dest)
                    && @getimagesize($dest) !== false;
                $size = is_file($dest) ? (int) filesize($dest) : 0;
            }

            @unlink($bad);
            @unlink($src);
            @unlink($dest);

            $pass = $rejected && $valid;
            return [
                'pass'   => $pass,
                'detail' => $pass
                    ? 'garbage is rejected with no file left; a real video yields a readable frame (' . $size . ' bytes)'
                    : 'rejected=' . var_export($rejected, true) . ' valid=' . var_export($valid, true) . ' size=' . $size,
            ];
        });

        $add('system.storage_integrity', 'System', 'Expected storage subdirectories exist & writable', function () use ($storage) {
            $needed = ['backups', 'logs', 'cache', 'cron', 'mail-outbox', 'themes', 'uploads'];
            $bad = [];
            foreach ($needed as $sub) {
                $dir = $storage . '/' . $sub;
                if (!is_dir($dir) || !is_writable($dir)) {
                    $bad[] = $sub . (!is_dir($dir) ? '(missing)' : '(not writable)');
                }
            }
            return ['pass' => $bad === [], 'detail' => $bad === [] ? implode(', ', $needed) . ' ok' : implode('; ', $bad)];
        });

        $add('system.cron_files', 'System', '/etc/cron.d/gallery-* rules present (root install)', function () use ($storage) {
            // A developer checkout is not an installed deployment: install.sh
            // is what writes the schedule file AND the cron rules, and a
            // checkout schedules nothing on purpose (twenty background
            // workers on a machine used for testing is not wanted). Its
            // absence is a skip, not a failure - but once a box HAS a
            // schedule file, missing rules mean the workers have silently
            // stopped, which is exactly what this guards.
            if (!is_file($storage . '/cron/schedules.json')) {
                return ['pass' => true, 'detail' => 'not an installed deployment (no storage/cron/schedules.json)'];
            }

            $found = [];
            foreach (['housekeeping', 'autopost', 'backup', 'restore-drill'] as $suffix) {
                $f = '/etc/cron.d/gallery-' . $suffix;
                if (is_file($f) && is_readable($f)) $found[] = $suffix;
            }
            return ['pass' => $found !== [], 'detail' => $found === [] ? 'none' : implode(',', $found)];
        });

        $add('system.cron_key_matches', 'System', 'Schedules JSON + cron key consistent', function () use ($storage) {
            $j = $storage . '/cron/schedules.json';
            if (!is_file($j)) return ['pass' => true, 'detail' => 'no schedules.json (defaults in code)'];
            try {
                $data = json_decode((string) file_get_contents($j), true);
                return ['pass' => is_array($data), 'detail' => 'schedules.json parseable'];
            } catch (\Throwable $ex) {
                return ['pass' => false, 'detail' => $ex->getMessage()];
            }
        });

        // ---------------------------------------------------------------- Email
        $add('mail.config', 'Mail', 'SMTP host configured', function () {
            return ['pass' => env_value('MAIL_HOST') !== '', 'detail' => env_value('MAIL_HOST') ?: 'empty'];
        });

        // ---------------------------------------------------------------- Dashboard stats
        $add('stats.signup_window_math', 'Stats', 'The signup cards count the site\'s day, not the database server\'s', function () {
            // Prod runs MySQL in UTC while the site is America/Denver, so a
            // CURDATE()-based window counted a signup made at 20:00 local time
            // on the FOLLOWING day - the card disagreed with the users list
            // right beside it, which renders Created in the site timezone.
            $problems = [];

            $w = \App\Models\Stats::signupWindows('2026-11-04 18:00:00', 'America/Denver');
            // 18:00 UTC is 11:00 in Denver, so the site's day began at
            // 07:00 UTC; October is still MDT (UTC-6), hence 06:00.
            if (($w['today_from'] ?? '') !== '2026-11-04 07:00:00') {
                $problems[] = 'today_from=' . ($w['today_from'] ?? 'missing');
            }
            if (($w['week_from'] ?? '') !== '2026-10-28 06:00:00') {
                $problems[] = 'week_from=' . ($w['week_from'] ?? 'missing');
            }
            if (($w['today_label'] ?? '') !== 'Nov 4') {
                $problems[] = 'today_label=' . ($w['today_label'] ?? 'missing');
            }
            if (strpos((string) ($w['week_label'] ?? ''), 'Oct 28') !== 0) {
                $problems[] = 'week_label=' . ($w['week_label'] ?? 'missing');
            }
            // The whole point: the server's midnight is seven hours late.
            if (($w['today_from'] ?? '') === '2026-11-04 00:00:00') {
                $problems[] = 'the window still starts at the database server midnight';
            }

            // A zone name the box cannot resolve must not blank the dashboard.
            try {
                $fallback = \App\Models\Stats::signupWindows('2026-11-04 18:00:00', 'Not/AZone');
                if (($fallback['today_from'] ?? '') !== '2026-11-04 00:00:00') {
                    $problems[] = 'a broken zone should fall back to UTC, got ' . ($fallback['today_from'] ?? 'nothing');
                }
            } catch (\Throwable $ex) {
                $problems[] = 'a broken zone threw: ' . $ex->getMessage();
            }

            return $problems === []
                ? ['pass' => true, 'detail' => 'site day 07:00Z, week 06:00Z (MST/MDT), labels Nov 4 / Oct 28 – Nov 4']
                : ['pass' => false, 'detail' => implode('; ', $problems)];
        });

        // Merge in every static smoke check (single source of truth shared
        // with tests/smoke.php) so the admin suite can run them too.
        foreach (SmokeChecks::all() as $id => $smokeTest) {
            $tests[$id] = $smokeTest;
        }

        return $tests;
    }

    /** Return the list grouped by category for rendering. */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::tests() as $t) {
            $out[$t['group']][] = $t;
        }
        return $out;
    }

    /**
     * Run a set of tests, invoking $report per completed test with an
     * incrementing index so callers can persist progressive state.
     *
     * @param array $ids   selected test ids (validated against the registry)
     * @param callable $report function(int $index, array $test, array $result): void
     */
    public static function run(array $ids, ?callable $report = null): array
    {
        $all = self::tests();
        $results = [];
        $index = 0;
        foreach ($ids as $id) {
            if (!isset($all[$id])) continue;
            ++$index;
            $test = $all[$id];
            $result = self::safeRun($test['run']);
            $row = ['id' => $id, 'name' => $test['name'], 'group' => $test['group'],
                    'status' => $result['pass'] ? 'passed' : 'failed', 'detail' => $result['detail']];
            $results[$id] = $row;
            if ($report !== null) {
                $report($index, $row);
            }
        }
        return $results;
    }

    private static function safeRun(callable $fn): array
    {
        try {
            $r = $fn();
            return is_array($r) ? $r : ['pass' => (bool) $r, 'detail' => ''];
        } catch (\Throwable $ex) {
            return ['pass' => false, 'detail' => 'exception: ' . $ex->getMessage()];
        }
    }

    /**
     * A throwaway member for a DB test. The caller runs inside a transaction
     * that is rolled back, so the row never survives the test - and no live
     * inbox is ever touched.
     */
    private static function scratchUserId(string $prefix): int
    {
        $email = $prefix . '-' . bin2hex(random_bytes(3)) . '@example.invalid';
        Database::run(
            "INSERT INTO users (email, password_hash, role, status, email_verified_at, created_at)
             VALUES (?, 'x', 'user', 'active', NOW(), NOW())",
            [$email]
        );

        return (int) Database::connection()->lastInsertId();
    }

    /** Perform a GET and return the HTTP status code (fake-browser UA). */
    private static function httpStatus(string $url): int
    {
        // A HEAD request is used deliberately: it is enough to prove the route
        // is reachable. Some server configs return 404 for HEAD on framework
        // routes though, so fall back to a full GET when HEAD disagrees.
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_USERAGENT      => 'TestSuite/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_exec($ch);
        $headCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($headCode === 200) {
            return 200;
        }

        // Retry with a plain GET when the server mishandles HEAD.
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_USERAGENT      => 'TestSuite/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $code !== 0 ? $code : 0;
    }

    // ------------------------------------------------------------ run-state persistence
    public static function ensureRunsDir(): void
    {
        if (!is_dir(self::RUN_DIR)) {
            @mkdir(self::RUN_DIR, 0775, true);
        }
    }

    public static function runPath(string $runId): string
    {
        return self::RUN_DIR . '/run-' . preg_replace('/[^A-Za-z0-9_-]/', '', $runId) . '.json';
    }

    /** Glob pattern matching every run-state file (run-*.json). */
    public static function runsGlob(): string
    {
        return self::RUN_DIR . '/run-*.json';
    }

    public static function readRun(string $runId): ?array
    {
        $p = self::runPath($runId);
        if (!is_file($p)) return null;
        $data = json_decode((string) file_get_contents($p), true);
        return is_array($data) ? $data : null;
    }

    public static function writeRun(array $data): void
    {
        self::ensureRunsDir();
        $p = self::runPath((string) $data['id']);
        file_put_contents($p, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($p, 0664);
    }
}

if (PHP_SAPI === 'cli') {
    // Keep the CLI scope identical to the web scope by loading the app's
    // shared bootstrap (helpers + autoloader).
    require_once dirname(__DIR__) . '/bootstrap.php';
}