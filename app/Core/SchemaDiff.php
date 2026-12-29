<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Parse schema.sql into [table => [column => true]] for the System page's
 * schema health check.
 *
 * The old inline parser used a regex over [^;]* and split on semicolons, so
 * a semicolon inside a `--` comment cut the table body short ("found",
 * "dismissed", "user_id", "created_at" in search_stats and the live_sessions
 * timestamps looked live-only), and continuation lines such as
 * `REFERENCES users(id)` were mistaken for a column called "references".
 * Comments are now removed with a quote-aware scanner and each CREATE TABLE
 * body is read to its matching closing parenthesis.
 */
final class SchemaDiff
{
    /**
     * @return array<string, array<string, bool>>
     */
    public static function parseSchema(string $sql): array
    {
        $clean = self::stripComments($sql);
        $wanted = [];

        if (preg_match_all(
            '/CREATE TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([A-Za-z0-9_]+)`?\s*\(/i',
            $clean,
            $matches,
            PREG_OFFSET_CAPTURE
        ) === false) {
            return [];
        }

        foreach ($matches[0] as $i => $hit) {
            $name  = strtolower($matches[1][$i][0]);
            $start = $hit[1] + strlen($hit[0]);
            $body  = self::tableBody($clean, $start);
            if ($body === null) {
                continue;
            }

            $cols = [];
            foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
                $line = trim(trim((string) $line), ',');
                if ($line === '') {
                    continue;
                }
                if (preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FULLTEXT|SPATIAL|CHECK|FOREIGN|REFERENCES|ON|MATCH|USING)\b/i', $line) === 1) {
                    continue;
                }
                if (preg_match('/^`?([A-Za-z0-9_]+)`?\s+/', $line, $m) === 1) {
                    $cols[strtolower($m[1])] = true;
                }
            }

            $wanted[$name] = $cols;
        }

        return $wanted;
    }

    /** Text between the opening "(" (after it) and its matching ")". */
    private static function tableBody(string $sql, int $start): ?string
    {
        $len   = strlen($sql);
        $depth = 1;
        $body  = '';
        $inSingle = false;
        $inDouble = false;

        for ($p = $start; $p < $len; $p++) {
            $ch = $sql[$p];

            if ($inSingle) {
                $body .= $ch;
                if ($ch === '\\' && $p + 1 < $len) {
                    $body .= $sql[++$p];
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                $body .= $ch;
                if ($ch === '\\' && $p + 1 < $len) {
                    $body .= $sql[++$p];
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $body .= $ch;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $body .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                $body .= $ch;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $body;
                }
                $body .= $ch;
                continue;
            }
            $body .= $ch;
        }

        return null;
    }

    /** Remove `--` line comments and block comments without touching quoted strings. */
    private static function stripComments(string $sql): string
    {
        $out  = '';
        $len  = strlen($sql);
        $inSingle = false;
        $inDouble = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[++$i];
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[++$i];
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $out .= $ch;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $out .= $ch;
                continue;
            }
            if ($ch === '-' && ($sql[$i + 1] ?? '') === '-') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                if ($i < $len) {
                    $out .= "\n";
                }
                continue;
            }
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $i += 2;
                while ($i < $len && !($sql[$i] === '*' && ($sql[$i + 1] ?? '') === '/')) {
                    $i++;
                }
                $i++; // skip the closing "/"
                continue;
            }
            $out .= $ch;
        }

        return $out;
    }
}
