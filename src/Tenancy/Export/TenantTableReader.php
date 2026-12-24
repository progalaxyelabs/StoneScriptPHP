<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Export;

use StoneScriptPHP\Database;

/**
 * Reads the tables of the tenant database the request is routed to, through the framework_export_* functions
 * (`php stone generate tenant-export`). Columns that hold secrets are never returned.
 */
final class TenantTableReader
{
    private const PAGE = 500;

    /** Framework bookkeeping and credential stores: never exported. A platform adds its own with excludedTables(). */
    private const INTERNAL = '/^(framework_|_|request_logs$|webhook_quarantine$|schema_migrations$|migrations$|api_keys$|oauth_providers$'
        . '|tenant_provision_requests$|email_verification_tokens$|password_reset_tokens$)|_refresh_tokens$/';

    /** Sign-in session stores. */
    private const SESSION_TABLE = '/(^|_)sessions$|^((user|auth|login|web|php)_)?session$/';

    /** With a key column and a value column such a table can hold an SMTP password under a name no rule sees. */
    private const SETTINGS_TABLE = '/(^|_)(settings?|configs?|configurations?|options|preferences|params|parameters|env|secrets)$/';
    private const SETTINGS_KEY = '/^((setting|config|option|preference|param|parameter|env|secret)_)?(key|name)$/';
    private const SETTINGS_VALUE = '/^((setting|config|option|preference|param|parameter|env|secret)_)?(val|value|data)(_(text|json|jsonb))?$/';

    /**
     * Matched against the name as it is and in snake_case. Words that are also ordinary data count only in the shapes
     * that hold a secret: `token_number`, `state_code` and `pass_percent` are data. So are the postal `pin`, `pin_code`
     * and `*_pin` after a word for a place or a party to a delivery; any other `*_pin` is a login PIN.
     */
    private const SECRET_COLUMN = '/password|passwd|passcode|passphrase|passkey|secret(?!ar)|credential|recovery_code|cipher|encrypted|_enc$|totp_'
        . '|(private|access|signing|encryption|api|client)_?key|key_hash|(access|refresh|reset|device|session)_?token'
        . '|(^|_)token_(plain|sha\d+|value)|(^|_)(token|tokens|otps?|salt)(_hash)?$'
        . '|(^|_)(pwd|pass)(_?(hash|salt))?$'
        . '|(^|_)(otp|mfa|2fa|two_factor|verification|verify|reset|backup|login)_?codes?(_hash)?$|(^|_)code_hash$'
        . '|(^|_)(?!(from|to|delivery|shipping|billing|mailing|pickup|drop|origin|destination|dest|source|postal|area|city|district|address|addr'
        . '|office|branch|store|shop|warehouse|hub|depot|site|company|business|home|residential|permanent|current|registered'
        . '|consignor|consignee|sender|receiver|recipient|shipper|buyer|seller|supplier|vendor)_pin$)[a-z0-9]+_pin$'
        . '|(^|_)[mt]pin$|(^|_)([mt]|login_)pin_?code$'
        . '|(^|_)[mt]?pin_?(hash|salt)$'
        . '|(^|_)hmac|(^|_)cookies?(_(hash|value|jar))?$|(^|_)webhook(_ur[il]s?)?$/i';

    /** @var list<string> tables that exist and were left out */
    private array $leftOutTables = [];

    /** @var list<string> "table.column" left out */
    private array $leftOutColumns = [];

    /** Written exactly as PostgreSQL gives them: a negative one is not mistaken for a spreadsheet formula. */
    private const NUMBER_TYPES = ['int2', 'int4', 'int8', 'numeric', 'float4', 'float8', 'oid'];

    /** @var callable(string, array<int,mixed>):array<int,array<string,mixed>> */
    private $call;

    /** @param (callable(string, array<int,mixed>):array<int,array<string,mixed>>)|null $call test seam */
    public function __construct(?callable $call = null)
    {
        $this->call = $call ?? static fn (string $fn, array $args): array => Database::fn($fn, $args);
    }

    /**
     * @param list<string> $excluded more table names to leave out
     * @param list<string> $excludedColumns "table.column" entries to leave out
     * @param list<string> $included session or settings tables that are the tenant's data after all
     * @return list<array{table:string,columns:list<array{key:string,label:string,type:string}>}>
     */
    public function tables(array $excluded = [], array $excludedColumns = [], array $included = []): array
    {
        $tables = [];
        $this->leftOutTables = $this->leftOutColumns = [];
        foreach (($this->call)('framework_export_tables', []) as $row) {
            $name = (string) $row['o_table'];
            $all = self::decode($row['o_columns']);
            if (preg_match(self::INTERNAL, $name) === 1 || in_array($name, $excluded, true)
                || (!in_array($name, $included, true) && self::mayHoldSecretRows($name, array_column($all, 'name')))) {
                $this->leftOutTables[] = $name;
                continue;
            }
            $columns = [];
            foreach ($all as $c) {
                $key = (string) $c['name'];
                if (self::isSecretColumn($key) || in_array("$name.$key", $excludedColumns, true)) {
                    $this->leftOutColumns[] = "$name.$key";
                    continue;
                }
                $columns[] = [
                    'key' => $key,
                    'label' => self::label($key),
                    'type' => in_array((string) $c['type'], self::NUMBER_TYPES, true) ? 'number' : 'text',
                ];
            }
            if ($columns !== []) {
                $tables[] = ['table' => $name, 'columns' => $columns];
            }
        }
        return $tables;
    }

    /** @return array{tables:list<string>,columns:list<string>} what the last tables() call left out, for the manifest */
    public function leftOut(): array
    {
        return ['tables' => $this->leftOutTables, 'columns' => $this->leftOutColumns];
    }

    /**
     * Every row of one table, fetched a page at a time.
     *
     * @param list<array{key:string,type:string}> $columns the columns to keep, as returned by tables()
     * @return \Generator<int,array<string,mixed>>
     */
    public function rows(string $table, array $columns): \Generator
    {
        $after = null;
        do {
            $page = ($this->call)('framework_export_rows', [$table, $after, self::PAGE]);
            foreach ($page as $line) {
                $values = self::decode($line['o_row']);
                $row = [];
                foreach ($columns as $c) {
                    $row[$c['key']] = $values[$c['key']] ?? null;
                }
                yield $row;
            }
            if ($page !== []) {
                $last = $page[array_key_last($page)]['o_key'];
                $next = is_string($last) ? $last : json_encode($last, JSON_THROW_ON_ERROR);
                if ($next === $after) {
                    throw new \RuntimeException("Reading table '$table' does not advance");
                }
                $after = $next;
            }
        } while (count($page) === self::PAGE);
    }

    public static function label(string $name): string
    {
        $label = ucfirst(str_replace('_', ' ', $name));
        return preg_replace(
            ['/\bid\b/i', '/\bgst\b/i', '/\bgstin\b/i', '/\bhsn\b/i', '/\bmrp\b/i', '/\buom\b/i'],
            ['ID', 'GST', 'GSTIN', 'HSN', 'MRP', 'UOM'],
            $label,
        ) ?? $label;
    }

    /** @param list<string> $columns */
    private static function mayHoldSecretRows(string $table, array $columns): bool
    {
        $table = self::snake($table);
        $columns = array_map(self::snake(...), $columns);
        return preg_match(self::SESSION_TABLE, $table) === 1
            || (preg_match(self::SETTINGS_TABLE, $table) === 1
                && preg_grep(self::SETTINGS_KEY, $columns) !== []
                && preg_grep(self::SETTINGS_VALUE, $columns) !== []);
    }

    private static function isSecretColumn(string $name): bool
    {
        return preg_match(self::SECRET_COLUMN, $name) === 1 || preg_match(self::SECRET_COLUMN, self::snake($name)) === 1;
    }

    /** userSessions and OTPCode as user_sessions and otp_code. */
    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name));
    }

    /** @return array<mixed> a jsonb value, whether the transport decoded it or not */
    private static function decode(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        }
        return is_object($value) ? (array) $value : (is_array($value) ? $value : []);
    }
}
