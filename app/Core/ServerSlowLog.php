<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Read-only parser for MySQL's own slow query log.
 *
 * The application slow-query ring (`storage/logs/slow-queries.json`) only
 * records queries that came through PHP > 1s. MySQL's slow log also contains
 * the backup/dump session and any other direct SQL client (maintenance, drills,
 * phpMyAdmin, ...), so the System page shows it in its own collapsible
 * section instead of hiding or filtering those entries.
 */
final class ServerSlowLog
{
    public const DEFAULT_PATH = '/var/log/mysql/mysql-slow.log';
    public const MAX_ENTRIES  = 200;
    private const MAX_BYTES_PER_FILE = 2 * 1024 * 1024;

    /**
     * Resolve the configured slow log path, with the standard Ubuntu path as
     * a fallback. Uses SHOW GLOBAL VARIABLES (not a filesystem guess) so a
     * custom slow_query_log_file on an install is honoured too.
     */
    public static function path(): string
    {
        try {
            $row = Database::run("SHOW GLOBAL VARIABLES LIKE 'slow_query_log_file'")->fetch();
            if (is_array($row)) {
                $row  = array_change_key_case($row, CASE_LOWER);
                $path = trim((string) ($row['value'] ?? ''));
                if ($path !== '' && $path[0] !== '/') {
                    $dataRow = Database::run("SHOW GLOBAL VARIABLES LIKE 'datadir'")->fetch();
                    if (is_array($dataRow)) {
                        $dataRow = array_change_key_case($dataRow, CASE_LOWER);
                        $dir = rtrim((string) ($dataRow['value'] ?? ''), '/');
                        if ($dir !== '') {
                            $path = $dir . '/' . $path;
                        }
                    }
                }
                if ($path !== '') {
                    return $path;
                }
            }
        } catch (\Throwable $e) {
            // Fall through to the conventional path.
        }

        return self::DEFAULT_PATH;
    }

    /**
     * The current log plus its rotated siblings (mysql-slow.log.1.gz, ...).
     *
     * @return string[]
     */
    public static function files(string $path): array
    {
        $files = [];
        if (is_file($path) && is_readable($path)) {
            $files[] = $path;
        }
        foreach (glob($path . '.[0-9]*') ?: [] as $rotated) {
            if (is_file($rotated) && is_readable($rotated)) {
                $files[] = $rotated;
            }
        }
        return $files;
    }

    /**
     * The newest slow-log entries, newest first.
     *
     * @return array{available:bool,path:string,total:int,entries:array<int,array<string,mixed>>,files:int}
     */
    public static function recent(int $limit = self::MAX_ENTRIES): array
    {
        $path  = self::path();
        $files = self::files($path);

        if ($files === []) {
            return ['available' => false, 'path' => $path, 'total' => 0, 'entries' => [], 'files' => 0];
        }

        $entries = [];
        foreach ($files as $file) {
            $text = self::readTail($file);
            if ($text === null || $text === '') {
                continue;
            }
            $entries = array_merge($entries, self::parse($text));
        }

        usort($entries, static function (array $a, array $b): int {
            return strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? ''));
        });

        $total = count($entries);
        $entries = array_slice($entries, 0, max(1, $limit));

        return [
            'available' => true,
            'path'      => $path,
            'total'     => $total,
            'entries'   => $entries,
            'files'     => count($files),
        ];
    }

    /**
     * Parse the text of a MySQL slow log into entries.
     *
     * Handles both `# Time: YYYY-MM-DDTHH:MM:SS.ffffffZ` (MySQL 8) and the
     * older space-separated form, multi-line SQL, rotated/concatenated files
     * and the restart header lines mysqld writes between sessions.
     *
     * @return array<int, array{at:string,user:string,seconds:float,lock_time:float,rows_sent:int,rows_examined:int,sql:string}>
     */
    public static function parse(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $blocks = preg_split('/^# Time: /m', $text);
        if (!is_array($blocks)) {
            return [];
        }
        array_shift($blocks); // preamble before the first entry

        $entries = [];
        foreach ($blocks as $block) {
            $lines = explode("\n", $block);
            $first = array_shift($lines);
            $at = trim((string) $first);
            // Normalise the ISO timestamp for display/sorting: 2026-12-29 04:00:06
            if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})/', $at, $m) === 1) {
                $at = $m[1] . ' ' . $m[2];
            }

            $user = '';
            $seconds = null;
            $lockTime = 0.0;
            $rowsSent = 0;
            $rowsExamined = 0;

            foreach ($lines as $line) {
                if (preg_match('/^# User@Host:\s*([^\s\[@]+)/', $line, $m) === 1) {
                    $user = $m[1];
                }
                if (preg_match('/^# Query_time:\s*([\d.]+)\s+Lock_time:\s*([\d.]+)\s+Rows_sent:\s*(\d+)\s+Rows_examined:\s*(\d+)/', $line, $m) === 1) {
                    $seconds      = (float) $m[1];
                    $lockTime     = (float) $m[2];
                    $rowsSent     = (int) $m[3];
                    $rowsExamined = (int) $m[4];
                }
            }

            if ($seconds === null) {
                continue;
            }

            $sql = '';
            foreach ($lines as $i => $line) {
                if (preg_match('/^SET timestamp=\d+;\s*$/', $line) === 1) {
                    $sql = implode("\n", array_slice($lines, $i + 1));
                    break;
                }
            }
            if ($sql === '') {
                // No SET timestamp line (administrator commands): collect the
                // lines after the header metadata.
                $sqlLines = [];
                foreach ($lines as $line) {
                    if (str_starts_with($line, '#')) {
                        continue;
                    }
                    if (preg_match('/^use\s+\S+;\s*$/', $line) === 1) {
                        continue;
                    }
                    if (preg_match('/^SET timestamp=\d+;\s*$/', $line) === 1) {
                        continue;
                    }
                    $sqlLines[] = $line;
                }
                $sql = implode("\n", $sqlLines);
            }

            // A concatenated/rotated file can carry the server banner inside a
            // block; stop the SQL there.
            $sql = (string) preg_replace('/\n\/usr\/sbin\/mysqld, Version:.*$/s', '', $sql);
            $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
            if ($sql === '') {
                continue;
            }

            $entries[] = [
                'at'            => $at,
                'user'          => $user !== '' ? $user : '—',
                'seconds'       => $seconds,
                'lock_time'     => $lockTime,
                'rows_sent'     => $rowsSent,
                'rows_examined' => $rowsExamined,
                'sql'           => mb_substr($sql, 0, 2000),
            ];
        }

        return $entries;
    }

    /** Read a plain log or gzip log, bounded to the last MAX_BYTES_PER_FILE. */
    private static function readTail(string $file): ?string
    {
        if (preg_match('/\.gz$/i', $file) === 1) {
            if (!function_exists('gzopen')) {
                return null;
            }
            $gz = @gzopen($file, 'rb');
            if ($gz === false) {
                return null;
            }
            $out = '';
            while (!gzeof($gz)) {
                $chunk = gzread($gz, 65536);
                if ($chunk === false) {
                    break;
                }
                $out .= $chunk;
                if (strlen($out) > self::MAX_BYTES_PER_FILE) {
                    $out = substr($out, -self::MAX_BYTES_PER_FILE);
                }
            }
            gzclose($gz);
            return $out;
        }

        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return null;
        }
        $size = (int) (@filesize($file) ?: 0);
        if ($size > self::MAX_BYTES_PER_FILE) {
            fseek($fp, -self::MAX_BYTES_PER_FILE, SEEK_END);
            $out = (string) stream_get_contents($fp);
            // Drop the partial first line.
            $nl = strpos($out, "\n");
            if ($nl !== false) {
                $out = substr($out, $nl + 1);
            }
        } else {
            $out = (string) stream_get_contents($fp);
        }
        fclose($fp);
        return $out;
    }
}
