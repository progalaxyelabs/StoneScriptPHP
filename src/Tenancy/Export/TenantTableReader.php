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
        . '|tenant_provision_requests$)|(^|_)(refresh|personal_access|verification|password_reset)_tokens?$'
        . '|(^|_)(password|passwd)(s|_?(history|histories|hash(es)?))?$/';

    /**
     * Credential stores by name: the column in it may be just `key` or `code`. `secretaries` is not one; a queue's
     * `tokens` comes back with includedTables().
     */
    private const CREDENTIAL_TABLE = '/credential|secret(?!ar)|token|api_?keys?$|(^|_)otps?(_|$)'
        . '|(^|_)(mfa|2fa|two_factor|totp|backup|recovery|verification|verify|login|reset|magic|access|o?auth|authorization'
        . '|one_time|sms|email|signin|sign_in|confirmation|security|authentication|device|pass)_?codes?$'
        . '|(^|_)(phone|email|mobile|sms)_?verifications?$'
        . '|(^|_)(user|login|staff|account|[mt]|upi)_?pins?(_?(hash(es)?|history))?$/';

    /** Sign-in session stores. */
    private const SESSION_TABLE = '/(^|_)sessions$|^((user|auth|login|web|php)_)?session$/';

    /** With a key column and a value column such a table can hold an SMTP password under a name no rule sees. */
    private const SETTINGS_TABLE = '/(^|_)(settings?|configs?|configurations?|options|preferences|params|parameters|env)$/';
    private const SETTINGS_KEY = '/^((setting|config|option|preference|param|parameter|env|secret)_)?(key|name)$/';
    private const SETTINGS_VALUE = '/^((setting|config|option|preference|param|parameter|env|secret)_)?(val|value|data)(_(text|json|jsonb))?$/';

    /**
     * Matched against the name as it is and in snake_case. Words that are also ordinary data count only in the shapes
     * that hold a secret: `token_number`, `state_code` and `pass_percent` are data. So are the postal `pin_code` and
     * `*_pin` after a word for an address or a party to a delivery; `pin` alone and any other `*_pin` is a login PIN.
     * `store_pin` and the like are too (a till asks for one), unless the name also has an address word:
     * `delivery_store_pin`.
     */
    private const SECRET_COLUMN = '/password|passwd|passcode|passphrase|passkey|(^|_)pass_(word|code|phrase|key)|secret(?!ar)|credential'
        . '|(recovery|backup)_?code|cipher|encrypted|_enc$|totp_'
        . '|(private|access|signing|encryption|decryption|master|licen[cs]e|api|client|ssh|session|auth)_?key(?!word|note)|key_hash|(access|refresh|reset|device|session)_?token'
        . '|(^|_)token_(plain|sha\d+|value)|(^|_)(tokens?|otps?|salts?)(_hash(es)?)?$'
        . '|(^|_)(pwds?|pass|pws?)(_?(hash(es)?|salts?))?$|(^|_)(jwt|totp)s?$|_seed$|security_answer|(^|_)(magic|reset|login)_?link(?!ed)'
        . '|(^|_)(otp|mfa|2fa|two_factor|verification|verify|reset|login|access|auth|authorization|magic)_?codes?(_hash(es)?)?$'
        . '|(^|_)code_(hash(es)?|verifier)$|^pins?$|^(hash|digest)(es)?$'
        . '|^(?!(.*_)?(address|postal|delivery|shipping|billing|pincode)_(.*_)?(store|shop|branch|office|site|company|business|home)_pins?$)'
        . '(.*_)?(?!(from|to|delivery|shipping|billing|mailing|pickup|drop|origin|destination|dest|source|postal|area|city|district|address|addr'
        . '|warehouse|hub|depot|residential|permanent|registered'
        . '|consignor|consignee|sender|receiver|recipient|shipper|buyer|seller|supplier|vendor)_pins?$)[a-z0-9]+_pins?$'
        . '|(^|_)[mt]pins?$|(^|_)([mt]|login_)pin_?codes?$|(upi|login)_?pin(s|_?(hash(es)?|salts?|codes?))?$'
        . '|(^|_)[mt]?pin_?(hash(es|ed)?|salts?|sha\d+|digest)$'
        . '|(^|_)hmac|(^|_)cookies?(_(hash|value|jar))?$|(^|_)webhook(_ur[il]s?)?$/i';

    /** @var list<string> tables that exist and were left out */
    private array $leftOutTables = [];

    /** @var list<string> "table.column" left out */
    private array $leftOutColumns = [];

    /** @var list<string> "table.column" that look like a secret and were kept because the platform said so */
    private array $broughtBack = [];

    /** Written exactly as PostgreSQL gives them: a negative one is not mistaken for a spreadsheet formula. */
    private const NUMBER_TYPES = ['int2', 'int4', 'int8', 'numeric', 'float4', 'float8', 'oid'];

    /** @var callable(string, array<int,mixed>):array<int,array<string,mixed>> */
    private $call;

    /** @param (callable(string, array<int,mixed>):array<int,array<string,mixed>>)|null $call test seam */
    public function __construct(?callable $call = null)
    {
        $this->call = $call ?? static fn (string $fn, array $args): array => Database::fn($fn, $args, \StoneScriptPHP\Auth\Actor::platform());
    }

    /**
     * @param list<string> $excluded more table names to leave out
     * @param list<string> $excludedColumns "table.column" entries to leave out
     * @param list<string> $included session, token or settings tables that are the tenant's data after all
     * @param list<string> $includedColumns "table.column" entries that only look like a secret; $excludedColumns wins
     * @return list<array{table:string,columns:list<array{key:string,label:string,type:string}>}>
     */
    public function tables(array $excluded = [], array $excludedColumns = [], array $included = [], array $includedColumns = []): array
    {
        $tables = [];
        $this->leftOutTables = $this->leftOutColumns = $this->broughtBack = [];
        foreach (($this->call)('framework_export_tables', []) as $row) {
            $name = (string) $row['o_table'];
            $all = self::decode($row['o_columns']);
            $names = array_column($all, 'name');
            if (self::isInternal($name) || in_array($name, $excluded, true)
                || (!in_array($name, $included, true) && self::mayHoldSecretRows($name, $names))) {
                $this->leftOutTables[] = $name;
                continue;
            }
            $mayBringBack = !self::isKeyValueSettings($name, $names);
            $columns = [];
            foreach ($all as $c) {
                $key = (string) $c['name'];
                $secret = self::isSecretColumn($key);
                $bringBack = $secret && $mayBringBack && in_array("$name.$key", $includedColumns, true);
                if (($secret && !$bringBack) || in_array("$name.$key", $excludedColumns, true)) {
                    $this->leftOutColumns[] = "$name.$key";
                    continue;
                }
                if ($bringBack) {
                    $this->broughtBack[] = "$name.$key";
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

    /** @return list<string> the $includedColumns entries that had an effect in the last tables() call */
    public function broughtBack(): array
    {
        return $this->broughtBack;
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

    private static function isInternal(string $table): bool
    {
        return preg_match(self::INTERNAL, $table) === 1 || preg_match(self::INTERNAL, self::snake($table)) === 1;
    }

    /** @param list<string> $columns */
    private static function mayHoldSecretRows(string $table, array $columns): bool
    {
        return preg_match(self::SESSION_TABLE, self::snake($table)) === 1
            || self::isCredentialTable($table)
            || self::isKeyValueSettings($table, $columns);
    }

    private static function isCredentialTable(string $table): bool
    {
        return preg_grep(self::CREDENTIAL_TABLE, [strtolower($table), self::snake($table)]) !== [];
    }

    /** @param list<string> $columns */
    private static function isKeyValueSettings(string $table, array $columns): bool
    {
        $columns = array_map(self::snake(...), $columns);
        return (preg_match(self::SETTINGS_TABLE, self::snake($table)) === 1 || self::isCredentialTable($table))
            && preg_grep(self::SETTINGS_KEY, $columns) !== []
            && preg_grep(self::SETTINGS_VALUE, $columns) !== [];
    }

    private static function isSecretColumn(string $name): bool
    {
        // The middle one for "2FA Code", which snake() splits after the 2.
        return preg_grep(self::SECRET_COLUMN, [$name, (string) preg_replace('/[\s-]+/', '_', $name), self::snake($name)]) !== [];
    }

    /** userSessions, OTPCode and "Login PIN" as user_sessions, otp_code and login_pin. */
    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/[\s_-]+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name));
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
