<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Support;

/**
 * Finds direct database access in PHP source: anything that opens its own PostgreSQL connection, executes SQL on
 * one, or carries SQL statement text. The framework has exactly one database API (Database::fn, dispatched by the
 * transports in src/Db/); this scanner is what keeps a second one from coming back.
 *
 * Comments and docblocks are ignored (they are tokenized away); string literals are checked, because SQL built
 * in PHP lives in strings.
 */
final class DirectSqlScanner
{
    /** Identifiers/calls that mean "a database connection of our own". */
    private const CODE_PATTERNS = [
        'PDO class' => '/(?<![A-Za-z0-9_])\\\\?PDO(?:Statement)?(?![A-Za-z0-9_])/',
        'pg_* driver call' => '/(?<![A-Za-z0-9_>:$])pg_(?:p?connect|query(?:_params)?|prepare|execute|exec|send_\w+|copy_(?:from|to)|fetch_\w+|close|last_error|num_rows|affected_rows|insert|update|delete|select)\s*\(/',
        'statement execution' => '/->\s*(?:prepare|exec)\s*\(/',
        'pgsql DSN' => '/[\'"]pgsql:/',
    ];

    /**
     * SQL statement text inside PHP strings. Checked on each string literal AND on all string pieces of one PHP
     * statement joined together, so a statement split across concatenated strings ("SELECT * " . "FROM t") is
     * still caught. Upper-case keywords (as SQL is usually written) match loosely; any letter case matches the
     * tighter statement shapes in SQL_TEXT_ANY_CASE, so ordinary English ("select a plan from the list") is not SQL.
     */
    private const SQL_TEXT = '/\b(?:SELECT\s+[\s\S]{1,2000}?\s+FROM\s|INSERT\s+INTO\s|UPDATE\s+[A-Za-z_"][\w".]*\s+SET\s|DELETE\s+FROM\s|CREATE\s+(?:TABLE|INDEX|FUNCTION)\s|ALTER\s+TABLE\s|DROP\s+(?:TABLE|DATABASE|SCHEMA|FUNCTION)\s|TRUNCATE\s|DECLARE\s+\w+\s+CURSOR|FETCH\s+FORWARD)/';

    private const SQL_TEXT_ANY_CASE = '/\b(?:select\s+(?:\*|[\w".]+(?:\s*,\s*[\w".*]+)*)\s+from\s+[\w".]+|insert\s+into\s+[\w".]+\s*[(]|insert\s+into\s+[\w".]+\s+(?:values|select)\b|update\s+[\w".]+\s+set\s+[\w".]+\s*=|delete\s+from\s+[\w".]+\s*(?:where\b|;|$)|(?:create|alter|drop|truncate)\s+table\s+[\w".]+|declare\s+\w+\s+cursor\b|fetch\s+forward\s+\d)/i';

    /** A pg_* driver function named in a string (call_user_func('pg_query', ...), $fn = 'pg_connect'). */
    private const PG_NAME_IN_STRING = '/^[\'"]\\\\?pg_(?:p?connect|query(?:_params)?|prepare|execute|exec|send_\w+|copy_(?:from|to)|fetch_\w+|close|insert|update|delete|select)[\'"]$/i';

    /** The psql client started from a string (exec/shell_exec/proc_open/backticks). */
    private const PSQL_COMMAND = '/(?:^|[\s\'"`;|&(\/])psql(?:\s|[\'"`]|$)/';

    /**
     * @param bool $checkSqlText Also flag SQL statement text in strings. Off for code generators, whose job is
     *   to write SQL files; connection and execution are flagged either way.
     * @return list<string> One line per finding: "<line>: <kind>: <excerpt>"
     */
    public static function scanSource(string $source, bool $checkSqlText = true): array
    {
        $findings = [];
        $tokens = token_get_all($source);
        $code = '';
        $codeLine = 1;
        $flush = function () use (&$code, &$codeLine, &$findings): void {
            foreach (self::CODE_PATTERNS as $kind => $re) {
                if (preg_match_all($re, $code, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$hit, $off]) {
                        $findings[] = ($codeLine + substr_count(substr($code, 0, $off), "\n")) . ": $kind: " . trim($hit);
                    }
                }
            }
            $code = '';
        };

        // String pieces of the current PHP statement, joined and checked when the statement ends.
        $stmt = '';
        $stmtLine = 0;
        $flushStatement = function () use (&$stmt, &$stmtLine, &$findings, $checkSqlText): void {
            if ($checkSqlText && $stmt !== '' && ($hit = self::sqlText($stmt)) !== null) {
                $findings[] = "$stmtLine: SQL text in a string: $hit";
            }
            $stmt = '';
        };

        foreach ($tokens as $t) {
            if (!is_array($t)) {
                if ($t === ';' || $t === '{' || $t === '}') {
                    $flushStatement();
                }
                $code .= $t;
                continue;
            }
            [$id, $text, $line] = $t;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                $code .= str_repeat("\n", substr_count($text, "\n"));
                continue;
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                if ($checkSqlText && ($hit = self::sqlText($text)) !== null) {
                    $findings[] = "$line: SQL text in a string: $hit";
                }
                if (preg_match(self::PG_NAME_IN_STRING, $text)) {
                    $findings[] = "$line: pg_* driver function named in a string: $text";
                }
                if (preg_match(self::PSQL_COMMAND, $text)) {
                    $findings[] = "$line: psql command in a string: " . trim(substr(preg_replace('/\s+/', ' ', $text), 0, 80));
                }
                if ($stmt === '') {
                    $stmtLine = $line;
                }
                $stmt .= ' ' . trim($text, '\'"');
            }
            if ($code === '') {
                $codeLine = $line;
            }
            $code .= $text;
        }
        $flushStatement();
        $flush();

        sort($findings);
        return array_values(array_unique($findings));
    }

    /** The SQL statement text found in $text (whitespace collapsed, at most 120 chars), or null. */
    private static function sqlText(string $text): ?string
    {
        if (preg_match(self::SQL_TEXT, $text, $m) || preg_match(self::SQL_TEXT_ANY_CASE, $text, $m)) {
            return substr(trim((string) preg_replace('/\s+/', ' ', $m[0])), 0, 120);
        }
        return null;
    }

    /**
     * Scan every *.php and *.php.template file under $root, except the files whose path (relative to $root,
     * '/'-separated) is exactly one of $excludedFiles. Exact match only: a sibling such as `X.php.template` next to
     * an exempt `X.php` is still scanned.
     *
     * @param list<string> $excludedFiles
     * @return array<string, list<string>> relative path => findings (files without findings are omitted)
     */
    public static function scanTree(string $root, array $excludedFiles, bool $checkSqlText = true): array
    {
        $root = rtrim($root, '/');
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $path = $file->getPathname();
            if (!preg_match('/\.php(\.template)?$/', $path)) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
            if (in_array($rel, $excludedFiles, true)) {
                continue;
            }
            $findings = self::scanSource((string) file_get_contents($path), $checkSqlText);
            if ($findings !== []) {
                $out[$rel] = $findings;
            }
        }
        ksort($out);
        return $out;
    }
}
