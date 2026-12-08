<?php

declare(strict_types=1);

namespace StoneScriptPHP\AuditTrail;

use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Database;
use StoneScriptPHP\Env;
use StoneScriptPHP\RequestLogging\PathScrubber;
use StoneScriptPHP\RequestLogging\RequestContext;
use StoneScriptPHP\RequestLogging\RequestLogger;
use StoneScriptPHP\Tenancy\Provisioning\MainDbScope;
use StoneScriptPHP\Tenancy\Provisioning\TenantDbScope;
use Throwable;

use function log_error;

/**
 * THE audit trail of a StoneScriptPHP application (schema: `php stone generate audit-trail`).
 *
 * Every record goes into `framework_audit_records` of the SAME database as the audited row (the request's tenant
 * database, or the main database), with who (the verified identity), when, why, the request id (shared with
 * request_logs), the source (route or CLI), platform and tenant:
 *
 *     $audit = AuditTrail::current();
 *     $audit->created('orders', ['id' => $id]);                       // no row copy
 *     $audit->updated('orders', ['id' => $id], $before, $after);       // only changed columns
 *     $audit->retrieved('orders', [['id' => 1], ['id' => 2]]);         // keys only, one record per table per request
 *     $removal = $audit->delete('orders', ['id' => $id], 'customer asked'); // THE way to delete (see below)
 *     $audit->restore($removal->removalGroup, 'deleted by mistake');
 *
 * create / update / retrieve are buffered and written in ONE gateway call per request, after the response was sent
 * (shutdown, behind RequestLogger's fastcgi_finish_request), so they add no latency. A failed write is logged
 * loudly and never fails the request.
 *
 * delete is synchronous: `framework_audit_delete` MOVES the row and every row that references it into the audit table
 * in one transaction (entire row as JSON, one removal_group). It refuses (AuditTrailException, nothing removed) on
 * cycles, tables without a primary key, ON DELETE SET NULL children, more than $maxRows rows. Use it instead of any
 * raw DELETE.
 *
 * Secret columns (password hashes, tokens, API keys, OAuth tokens and client secrets, TOTP secrets: decided by
 * `framework_audit_is_secret` in the database, default name patterns plus the platform's
 * `framework_audit_secret_overrides`) are recorded as the text "[blanked]" in deleted rows and in update old/new pairs,
 * never by value. restore() puts such a column back as NULL and lists it in {@see AuditRemoval::$blankedColumns}.
 *
 * Reading audit records ({@see query()}) is allowed ONLY to the tenant's owner ({@see AuditOwnerVerifier}); every
 * other caller gets 403, and every read is itself recorded as a retrieve. There is no way to change or remove an
 * audit record through the framework.
 */
final class AuditTrail
{
    /** Buffered entries that trigger an early flush. */
    public const MAX_BUFFERED = 500;
    private const IDENT = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    private static ?self $current = null;
    private static ?AuditOwnerVerifier $ownerVerifier = null;

    /** @var callable(?string, string, array<int,mixed>):array<mixed> */
    private $call;
    /** @var callable():?string */
    private $routedTenant;
    /** @var array<string, array{tenant:?string, actor:AuditActor, entries:list<array<string,mixed>>, reads:array<string,int>, seen:array<string,true>}> */
    private array $batches = [];
    private int $buffered = 0;
    private bool $shutdownArmed = false;
    private ?AuditActor $actor = null;
    private ?string $source = null;
    private ?string $requestId = null;

    /**
     * @param (callable(?string, string, array<int,mixed>):array<mixed>)|null $call test seam: (tenant route or null for
     *        main, function, positional args) => rows. Default: Database::fn in that database.
     * @param (callable():?string)|null $routedTenant test seam: the tenant the request is routed to (null = main)
     */
    public function __construct(?callable $call = null, ?callable $routedTenant = null)
    {
        $this->call = $call ?? static function (?string $tenant, string $fn, array $args): array {
            $work = static fn (): array => Database::fn($fn, $args);
            if (!Database::isGatewayMode()) {
                return $work(); // direct / pgandroid / fake: one database, nothing to route
            }
            return $tenant === null ? (new MainDbScope())->run($work) : TenantDbScope::run($tenant, $work);
        };
        // The database the NEXT Database::fn call would reach: the gateway client's live route (MainDbScope clears it
        // even inside a TenantDbScope, so a record made there goes to main). Outside gateway mode: one database.
        $this->routedTenant = $routedTenant ?? static function (): ?string {
            if (!Database::isGatewayMode()) {
                return null;
            }
            try {
                $id = Database::getGatewayClient()->getTenantId();
            } catch (Throwable) {
                return null;
            }
            return is_string($id) && $id !== '' ? $id : null;
        };
    }

    /** The audit trail of the current request (or CLI run). */
    public static function current(): self
    {
        return self::$current ??= new self();
    }

    /** @internal tests: replace (or clear) the current instance and the owner verifier. */
    public static function resetForTests(?self $instance = null): void
    {
        self::$current = $instance;
        self::$ownerVerifier = null;
    }

    /**
     * Register the platform's owner DEFINITION (default: {@see TenancyAuditOwnerVerifier}) once, at boot, for a
     * platform whose tenant owner is not an active `tenant_memberships.is_tenant_owner` membership. It can be set only
     * ONCE per process: a second call (any code trying to widen who may read) throws. It is logged.
     */
    public static function useOwnerVerifier(AuditOwnerVerifier $verifier): void
    {
        if (self::$ownerVerifier !== null && self::$ownerVerifier !== $verifier) {
            log_error('AuditTrail: refused to replace the audit owner verifier (it can be set once)');
            throw new \LogicException('The audit owner verifier is already set and cannot be replaced');
        }
        self::$ownerVerifier = $verifier;
        log_info('AuditTrail: audit reads use owner verifier ' . get_class($verifier));
    }

    /** Act as another verified identity, e.g. `AuditActor::service('svc-test-cleaner')` in a job. */
    public function actingAs(AuditActor $actor): self
    {
        $this->actor = $actor;
        return $this;
    }

    /** Override the source (default: "<METHOD> <scrubbed path>" for HTTP, "cli:<script>" for CLI). */
    public function withSource(string $source): self
    {
        $this->source = $source;
        return $this;
    }

    /** Override the request / correlation id (default: the request_logs id of this request). */
    public function withRequestId(string $requestId): self
    {
        $this->requestId = $requestId;
        return $this;
    }

    /** @param array<string, scalar> $pk */
    public function created(string $table, array $pk, ?string $reason = null, ?string $sourceTask = null): void
    {
        [$schema, $name] = self::splitTable($table);
        $this->buffer(null, [
            'action' => 'create', 'table_schema' => $schema, 'table_name' => $name, 'row_pk' => self::pk($pk),
            'reason' => $reason, 'source_task' => $sourceTask,
        ]);
    }

    /**
     * Records ONLY the columns whose value changed, as {column: [old, new]}. Pass the row before and after from the
     * same source (e.g. both as returned by the database). Columns absent from $after were not written and are
     * ignored. Returns false (and records nothing) when nothing changed.
     *
     * @param array<string, scalar> $pk
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function updated(string $table, array $pk, array $before, array $after, ?string $reason = null, ?string $sourceTask = null): bool
    {
        [$schema, $name] = self::splitTable($table);
        $changes = self::changes($before, $after);
        if ($changes === []) {
            return false;
        }
        $this->buffer(null, [
            'action' => 'update', 'table_schema' => $schema, 'table_name' => $name, 'row_pk' => self::pk($pk),
            'changes' => $changes, 'reason' => $reason, 'source_task' => $sourceTask,
        ]);
        return true;
    }

    /**
     * Records that these rows were READ (keys only). All reads of one table in one request become one record.
     *
     * @param array<array<string, scalar>> $pks one primary-key map per row read
     */
    public function retrieved(string $table, array $pks): void
    {
        if ($pks === []) {
            return;
        }
        [$schema, $name] = self::splitTable($table);
        $this->bufferRead(null, $schema, $name, array_map(static fn (array $pk): array => self::pk($pk), array_values($pks)));
    }

    /**
     * Delete a row and every row referencing it, moving all of them into the audit trail in one transaction.
     *
     * @param array<string, scalar> $pk all primary-key columns of $table
     * @param string|null $removalGroup (16.2) group the rows under this UUID instead of a fresh one, so several deletes of
     *        one request (e.g. a tenant removal) restore together; null = a new group per call
     * @param \DateTimeInterface|null $eraseAfter (16.2) the date the archived rows may be destroyed by
     *        framework_audit_erase_expired(); null = kept forever
     * @throws AuditTrailException when refused (nothing was removed)
     */
    public function delete(string $table, array $pk, string $reason, ?string $sourceTask = null, int $maxRows = 1000, ?string $removalGroup = null, ?\DateTimeInterface $eraseAfter = null): AuditRemoval
    {
        [$schema, $name] = self::splitTable($table);
        if (trim($reason) === '' || $maxRows < 1 || $maxRows > 10000
            || ($removalGroup !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $removalGroup) !== 1)) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        $actor = $this->actor();
        $rows = $this->callDb(($this->routedTenant)(), 'framework_audit_delete', [
            $schema . '.' . $name, self::json(self::pk($pk)), $actor->id, $actor->kind, $reason, $sourceTask,
            $this->requestId(), $this->source(), self::platformCode(), $this->tenantColumn(),
            $maxRows, $removalGroup, $eraseAfter?->format('Y-m-d\TH:i:sP'),
        ]);
        return self::removal($rows, 'o_removal_group');
    }

    /**
     * Put back every row of a removal group (parents first). Refused, with nothing restored, if any row exists again.
     *
     * @throws AuditTrailException
     */
    public function restore(string $removalGroup, string $reason, ?string $sourceTask = null): AuditRemoval
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $removalGroup) !== 1 || trim($reason) === '') {
            throw new AuditTrailException('framework_audit_invalid');
        }
        $actor = $this->actor();
        $rows = $this->callDb(($this->routedTenant)(), 'framework_audit_restore', [
            $removalGroup, $actor->id, $actor->kind, $reason, $sourceTask,
            $this->requestId(), $this->source(), self::platformCode(), $this->tenantColumn(),
        ]);
        $result = self::removal($rows, null);
        return new AuditRemoval($removalGroup, $result->rows, $result->tables, $result->blankedColumns, $result->skippedRows);
    }

    /**
     * Read audit records. ONLY the owner of the caller's tenant may read (hardcoded; no role, grant or override):
     * everyone else gets AuditTrailException 403. The read itself is recorded as a retrieve of the returned records.
     *
     * @return list<array<string, mixed>>
     * @throws AuditTrailException
     */
    public function query(AuditQuery $q): array
    {
        $user = AuthContext::getUser();
        $identity = $user !== null ? ($user->identity_id ?? $user->user_id) : null;
        $tenant = $user?->tenant_id;
        $verifier = self::$ownerVerifier ?? new TenancyAuditOwnerVerifier();
        if ($identity === null || $identity === '' || $tenant === null || $tenant === '' || !$verifier->isOwner($identity, $tenant)) {
            log_error('AuditTrail: audit read refused (not the tenant owner)');
            throw new AuditTrailException('framework_audit_forbidden');
        }

        $route = $q->scope === AuditQuery::SCOPE_TENANT ? $tenant : null;
        [$schema, $name] = $q->table !== null ? self::splitTable($q->table) : [null, null];
        $rows = $this->callDb($route, 'framework_audit_query', [
            $schema, $name, $q->rowPk !== null ? self::json(self::pk($q->rowPk)) : null, $q->actorId, $q->action,
            $q->from?->format(DATE_ATOM), $q->to?->format(DATE_ATOM),
            $q->scope === AuditQuery::SCOPE_MAIN ? $tenant : null,
            $q->beforeId, $q->limit,
        ]);

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rec = [];
            foreach ($row as $k => $v) {
                $key = str_starts_with((string) $k, 'o_') ? substr((string) $k, 2) : (string) $k;
                $rec[$key] = in_array($key, ['row_pk', 'row_pks', 'changes', 'record'], true) && is_string($v) ? json_decode($v, true) : $v;
            }
            $out[] = $rec;
        }
        if ($out !== []) {
            // The read of audit records is itself recorded BEFORE anything is returned, synchronously: if that record
            // cannot be written, the owner gets an error, never unaudited data.
            $actor = $this->actor();
            try {
                ($this->call)($route, 'framework_audit_append', [
                    $actor->id, $actor->kind, $this->requestId(), $this->source(), self::platformCode(), $tenant,
                    self::json([[
                        'action' => 'retrieve', 'table_schema' => 'public', 'table_name' => 'framework_audit_records',
                        'row_pks' => array_map(static fn (array $r): array => ['id' => (string) $r['id']], $out),
                    ]]),
                ]);
            } catch (Throwable $e) {
                log_error('AuditTrail: audit read refused, its own record could not be written: ' . get_class($e));
                throw new AuditTrailException('framework_audit_unavailable', $e);
            }
        }
        return $out;
    }

    /** Write everything buffered (one call per database and actor). Never throws. Returns the records written. */
    public function flush(): int
    {
        $batches = $this->batches;
        $this->batches = [];
        $this->buffered = 0;
        $written = 0;
        foreach ($batches as $batch) {
            foreach (array_chunk($batch['entries'], 1000) as $chunk) {
                try {
                    $rows = ($this->call)($batch['tenant'], 'framework_audit_append', [
                        $batch['actor']->id, $batch['actor']->kind, $this->requestId(), $this->source(),
                        self::platformCode(), $this->tenantColumn($batch['tenant']), self::json($chunk),
                    ]);
                    $first = $rows[0] ?? null;
                    $written += is_array($first) ? (int) (reset($first) ?: 0) : 0;
                } catch (Throwable $e) {
                    // No silent loss: log loudly (identifiers only) and mark the request; never fail it.
                    log_error('AuditTrail: could not write ' . count($chunk) . ' audit record(s): ' . get_class($e)
                        . ' ' . (AuditTrailException::fromDatabaseFailure($e)?->reason() ?? ''));
                    RequestContext::noteHandled('audit_trail', $e);
                }
            }
        }
        return $written;
    }

    /** Entries waiting for {@see flush()}. */
    public function pending(): int
    {
        return $this->buffered;
    }

    /**
     * {column: [old, new]} for every column of $after whose value differs from $before (JSON comparison).
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{0:mixed, 1:mixed}>
     */
    public static function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $col => $new) {
            $old = $before[$col] ?? null;
            if (!array_key_exists($col, $before) || json_encode($old) !== json_encode($new)) {
                if (array_key_exists($col, $before) || $new !== null) {
                    $changes[(string) $col] = [$old, $new];
                }
            }
        }
        return $changes;
    }

    /** @param array<string, mixed> $entry */
    private function buffer(?string $tenantOverride, array $entry, bool $explicitRoute = false): void
    {
        $tenant = $explicitRoute ? $tenantOverride : ($this->routedTenant)();
        $actor = $this->actor();
        $key = ($tenant ?? '') . '|' . $actor->key();
        $this->batches[$key] ??= ['tenant' => $tenant, 'actor' => $actor, 'entries' => [], 'reads' => [], 'seen' => []];
        $this->batches[$key]['entries'][] = array_filter($entry, static fn ($v): bool => $v !== null);
        $this->buffered++;
        $this->afterBuffer();
    }

    /** @param list<array<string, scalar>> $pks */
    private function bufferRead(?string $tenantOverride, string $schema, string $name, array $pks, bool $explicitRoute = false): void
    {
        $tenant = $explicitRoute ? $tenantOverride : ($this->routedTenant)();
        $actor = $this->actor();
        $key = ($tenant ?? '') . '|' . $actor->key();
        $this->batches[$key] ??= ['tenant' => $tenant, 'actor' => $actor, 'entries' => [], 'reads' => [], 'seen' => []];
        $batch = &$this->batches[$key];
        $readKey = $schema . '.' . $name;
        if (!isset($batch['reads'][$readKey])) {
            $batch['entries'][] = ['action' => 'retrieve', 'table_schema' => $schema, 'table_name' => $name, 'row_pks' => []];
            $batch['reads'][$readKey] = count($batch['entries']) - 1;
            $this->buffered++;
        }
        $idx = $batch['reads'][$readKey];
        foreach ($pks as $pk) {
            $seenKey = $readKey . '|' . self::json($pk);
            if (isset($batch['seen'][$seenKey])) {
                continue;
            }
            $batch['seen'][$seenKey] = true;
            if (count($batch['entries'][$idx]['row_pks']) >= 10000) {
                // A full read entry: start a new one for the same table.
                $batch['entries'][] = ['action' => 'retrieve', 'table_schema' => $schema, 'table_name' => $name, 'row_pks' => []];
                $idx = $batch['reads'][$readKey] = count($batch['entries']) - 1;
                $this->buffered++;
            }
            $batch['entries'][$idx]['row_pks'][] = $pk;
        }
        unset($batch);
        $this->afterBuffer();
    }

    private function afterBuffer(): void
    {
        if (!$this->shutdownArmed) {
            $this->shutdownArmed = true;
            register_shutdown_function([$this, 'flush']);
        }
        if ($this->buffered >= self::MAX_BUFFERED) {
            $this->flush();
        }
    }

    /**
     * @param array<int, mixed> $args
     * @return array<mixed>
     */
    private function callDb(?string $tenant, string $fn, array $args): array
    {
        try {
            return ($this->call)($tenant, $fn, $args);
        } catch (Throwable $e) {
            $mapped = AuditTrailException::fromDatabaseFailure($e);
            if ($mapped !== null) {
                log_error("AuditTrail: $fn refused: " . $mapped->reason());
                throw $mapped;
            }
            throw $e;
        }
    }

    /** @param array<mixed> $rows */
    private static function removal(array $rows, ?string $groupKey): AuditRemoval
    {
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            throw new AuditTrailException('framework_audit_unavailable');
        }
        $tables = $row['o_tables'] ?? [];
        if (is_string($tables)) {
            $tables = json_decode($tables, true);
        }
        $blanked = $row['o_blanked'] ?? [];
        if (is_string($blanked)) {
            $blanked = json_decode($blanked, true);
        }
        $blankedColumns = [];
        foreach (is_array($blanked) ? $blanked : [] as $table => $cols) {
            if (is_array($cols) && $cols !== []) {
                $blankedColumns[(string) $table] = array_values(array_map('strval', $cols));
            }
        }
        $skipped = $row['o_skipped'] ?? [];
        if (is_string($skipped)) {
            $skipped = json_decode($skipped, true);
        }
        return new AuditRemoval(
            $groupKey !== null ? (string) ($row[$groupKey] ?? '') : '',
            (int) ($row['o_rows'] ?? 0),
            is_array($tables) ? array_map('intval', $tables) : [],
            $blankedColumns,
            is_array($skipped) ? array_map('intval', $skipped) : []
        );
    }

    private function actor(): AuditActor
    {
        return $this->actor ?? AuditActor::fromAuthContext();
    }

    private function requestId(): string
    {
        return $this->requestId ??= RequestLogger::requestId();
    }

    private function source(): string
    {
        if ($this->source !== null) {
            return $this->source;
        }
        if (PHP_SAPI === 'cli' && !isset($_SERVER['REQUEST_METHOD'])) {
            return 'cli:' . basename((string) ($_SERVER['argv'][0] ?? 'php'));
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) . ' ' . PathScrubber::scrub($path);
    }

    /** The tenant the record belongs to: the verified token's tenant, else the database's tenant route. */
    private function tenantColumn(?string $route = null): ?string
    {
        $fromToken = AuthContext::getUser()?->tenant_id;
        if (is_string($fromToken) && $fromToken !== '') {
            return $fromToken;
        }
        return $route ?? ($this->routedTenant)();
    }

    private static function platformCode(): ?string
    {
        try {
            $env = Env::get_instance();
            $code = $env->PLATFORM_CODE;
            if ($code === '') {
                $code = isset($env->DB_GATEWAY_PLATFORM) ? $env->DB_GATEWAY_PLATFORM : '';
            }
            return $code !== '' ? $code : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{0:string, 1:string} [schema, table] */
    private static function splitTable(string $table): array
    {
        $parts = explode('.', $table);
        if (count($parts) === 1) {
            array_unshift($parts, 'public');
        }
        if (count($parts) !== 2 || preg_match(self::IDENT, $parts[0]) !== 1 || preg_match(self::IDENT, $parts[1]) !== 1) {
            throw new AuditTrailException('framework_audit_unknown_table');
        }
        return [$parts[0], $parts[1]];
    }

    /**
     * Canonical primary key: every value as TEXT ({"id": "7"}), the form the database records for every action, so
     * `['id' => 7]` and `['id' => '7']` name the same record.
     *
     * @param array<mixed> $pk validated here: a non-empty map of column => scalar
     * @return array<string, string>
     */
    private static function pk(array $pk): array
    {
        if ($pk === [] || array_is_list($pk)) {
            throw new AuditTrailException('framework_audit_invalid');
        }
        $out = [];
        foreach ($pk as $col => $v) {
            if (preg_match(self::IDENT, (string) $col) !== 1 || !is_scalar($v)) {
                throw new AuditTrailException('framework_audit_invalid');
            }
            $out[(string) $col] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        }
        ksort($out);
        return $out;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
