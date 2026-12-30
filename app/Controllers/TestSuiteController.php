<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Csrf;
use App\Core\TestSuite;
use App\Models\AuditLog;

/**
 * Admin "Test suite": a self-contained, read-only diagnostic suite that runs
 * front-end and back-end checks against the whole site. Tests run in a
 * detached background PHP worker so the page can stream status updates
 * (pending -> running -> passed/failed) in real time via JSON polling.
 */
class TestSuiteController extends Controller
{
    private string $root;

    public function __construct($request)
    {
        parent::__construct($request);
        Auth::requirePermission('logs');

        $this->root = dirname(__DIR__, 2);
        TestSuite::ensureRunsDir();
    }

    /** Admin page: list every available test + the latest run state. */
    public function index(): void
    {
        $this->viewAdmin('test_suite', [
            'groups'  => TestSuite::grouped(),
            'runs'    => $this->recentRuns(),
            'running' => $this->activeRunId(),
            'canRun'  => (Auth::user()['role'] ?? '') === 'super_admin',
        ]);
    }

    /**
     * Accept a CSRF-protected POST with a set of test ids (or none = all) and
     * detach a worker to execute them. Returns JSON so the page's client can
     * begin polling immediately. Rejects the request while a run is active.
     */
    public function run(): void
    {
        if (!$this->isSafeToSpawn()) {
            $this->json(['ok' => false, 'error' => 'PHP exec worker unavailable']);
        }

        if ($this->activeRunId() !== null) {
            $this->json(['ok' => false, 'error' => 'A test run is already in progress.']);
        }

        $all       = TestSuite::tests();
        $requested = $this->request->post('tests');
        $ids       = [];

        if (is_array($requested) && $requested !== []) {
            foreach ($requested as $id) {
                $id = (string) $id;
                if (isset($all[$id])) $ids[$id] = $id;
            }
            // Fall back to running everything when nothing valid was supplied.
            if ($ids === []) $ids = array_keys($all);
        } else {
            $ids = array_keys($all);
        }

        // If every test was requested we just mark "all".
        $runId = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $state = [
            'id'         => $runId,
            'started_at' => date('c'),
            'status'     => 'pending',
            'total'      => count($ids),
            'passed'     => 0,
            'failed'     => 0,
            'ran'        => 0,
            'tests'      => [],
        ];
        foreach ($ids as $id) {
            $state['tests'][$id] = [
                'id' => $id, 'name' => $all[$id]['name'], 'group' => $all[$id]['group'],
                'status' => 'pending', 'detail' => '',
            ];
        }
        TestSuite::writeRun($state);

        // Persist the selected ids for the worker to consume.
        file_put_contents(TestSuite::runPath($runId) . '.spec.php',
            '<?php return ' . var_export(array_values($ids), true) . ';');

        AuditLog::record(Auth::user()['id'] ?? null, 'create', 'test_suite_run', null,
            'Started test suite run ' . $runId . ' (' . count($ids) . ' tests)');

        try {
            $this->spawnWorker($runId);
        } catch (\Throwable $e) {
            @unlink(TestSuite::runPath($runId) . '.spec.php');
            $state['status'] = 'failed';
            $state['error'] = 'Could not queue the test run: ' . $e->getMessage();
            $state['finished_at'] = date('c');
            TestSuite::writeRun($state);
            $this->json(['ok' => false, 'error' => $state['error']]);
            return;
        }

        $this->json(['ok' => true, 'run' => $runId, 'count' => count($ids)]);
    }

    /** Real-time polling endpoint: current state of a run as JSON. */
    public function status(): void
    {
        $runId = (string) $this->request->query('run');
        if ($runId === '' || !preg_match('/^[A-Za-z0-9-]+$/', $runId)) {
            $this->json(['ok' => false, 'error' => 'bad run']);
        }
        $state = TestSuite::readRun($runId);
        if ($state === null) {
            $this->json(['ok' => false, 'error' => 'no such run']);
        }
        // Normalise the tests map (id => result) to a plain list so the
        // client can iterate it directly without knowing the internal shape.
        if (is_array($state['tests'] ?? null) && !array_is_list($state['tests'])) {
            $state['tests'] = array_values($state['tests']);
        }
        $state['ok'] = true;
        echo json_encode($state);
    }

    private function isSafeToSpawn(): bool
    {
        return class_exists(\App\Models\BackgroundJob::class);
    }

    /**
     * Return the runId of an in-flight run, if any. A stale pending/running
     * state (a worker killed before it could write the final status, or an
     * abandoned run from the old shell_exec spawn path) must not block new runs
     * for ever, so anything older than 6 hours is ignored.
     */
    private function activeRunId(): ?string
    {
        foreach ($this->recentRuns() as $r) {
            if (!in_array($r['status'] ?? '', ['pending', 'running'], true)) {
                continue;
            }
            $started = strtotime((string) ($r['started_at'] ?? ''));
            if ($started !== false && time() - $started > 6 * 3600) {
                continue;
            }
            return (string) $r['id'];
        }
        return null;
    }

    /** Newest finished/in-flight runs for the page. */
    private function recentRuns(int $limit = 8): array
    {
        $glob = TestSuite::runsGlob();
        $paths = array_values(array_filter(array_map('realpath', glob($glob) ?: []),
            static fn (string $p): bool => str_ends_with($p, '.json')));
        usort($paths, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $runs = [];
        foreach (array_slice($paths, 0, $limit) as $p) {
            $data = json_decode((string) file_get_contents($p), true);
            if (is_array($data) && isset($data['id'], $data['status'])) {
                $runs[] = $data;
            }
        }
        return $runs;
    }

    /**
     * Queue the worker instead of spawning a detached bash via shell_exec()
     * (disabled in the PHP-FPM pool, which used to 500 after writing the
     * pending run state and leave activeRunId() stuck for ever).
     */
    private function spawnWorker(string $runId): void
    {
        \App\Models\BackgroundJob::enqueue(
            \App\Models\BackgroundJob::TYPE_TEST_SUITE_RUN,
            ['run_id' => $runId],
            'test_suite:' . $runId,
            3
        );
    }
}