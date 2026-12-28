<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Export;

use StoneScriptPHP\ApiResponse;
use StoneScriptPHP\AuditTrail\AuditTrail;
use StoneScriptPHP\AuditTrail\TenancyAuditOwnerVerifier;
use StoneScriptPHP\Database;
use StoneScriptPHP\FileDownloadResponse;
use StoneScriptPHP\IRouteHandler;
use StoneScriptPHP\IStreamingRouteHandler;

use function log_error;

/**
 * "Download my data": GET /portal/tenant/{tenantId}/export answers a ZIP with one CSV per tenant table plus
 * manifest.json (row counts and export time). The counterpart of the teardown endpoints: a platform that lets a
 * person delete their workspace lets them take the data first.
 *
 * Owner only, at most {@see maxPerHour()} downloads an hour and one at a time, and every download is recorded in the
 * tenant database (framework_data_exports). Install the SQL with `php stone generate tenant-export`.
 *
 * Use it as it is, or extend it:
 *
 *     final class ExportDataRoute extends TenantExportRoute
 *     {
 *         protected function extraFiles(TenantExportArchive $archive): void { ... }
 *         protected function excludedTables(): array { return ['search_index']; }
 *     }
 *
 * The route must be an authenticated tenant route, so that the database calls go to that tenant's database.
 */
class TenantExportRoute implements IRouteHandler, IStreamingRouteHandler
{
    /** The {tenantId} of the URL, filled in by the router. */
    public ?string $tenantId = null;

    private ?TenantTableReader $reader = null;

    /** The admitted download whose end is not recorded yet. */
    private ?int $running = null;

    /** @var callable(string, array<int,mixed>):array<int,array<string,mixed>> */
    private $call;

    /** @param (callable(string, array<int,mixed>):array<int,array<string,mixed>>)|null $call test seam */
    public function __construct(?callable $call = null)
    {
        $this->call = $call ?? static fn (string $fn, array $args): array => Database::fn($fn, $args, \StoneScriptPHP\Auth\Actor::platform());
    }

    public function validation_rules(): array
    {
        return [];
    }

    public function process(): ApiResponse
    {
        TenantExportArchive::removeAbandoned();
        $user = auth();
        $identityId = (string) ($user->user_id ?? '');
        $tenantId = (string) ($user->tenant_id ?? '');
        if ($identityId === '' || $tenantId === '') {
            return res_error('Sign in to download your data.', 401);
        }
        if (($this->tenantId !== null && $this->tenantId !== $tenantId) || !$this->isOwner($identityId, $tenantId)) {
            return res_error('Only the owner can download all the data.', 403);
        }
        // Ownership was checked for the token's tenant: the database about to be read must be that tenant's.
        $routed = $this->routedTenant($tenantId);
        if ($routed !== $tenantId) {
            log_error("Data download refused: signed in to tenant $tenantId, database calls go to " . ($routed ?? 'no tenant'));
            return res_error('Only the owner can download all the data.', 403);
        }

        if (!$this->zipInstalled()) {
            log_error('Data download is not available: the PHP extension ext-zip (ZipArchive) is not installed');
            return res_error('The download is not available right now.', 500);
        }
        $limit = $this->timeLimitSeconds();
        // Time waiting on the database does not count against the PHP limit, so a live run can take longer than it.
        $deadAfter = $limit > 0 ? 2 * $limit : TenantExportArchive::ABANDONED_AFTER;
        @set_time_limit($limit);
        try {
            // Whatever the routing says, the data itself must be one tenant's: a shared database is never exported.
            $foreign = ($this->call)('framework_export_foreign_data', [$tenantId]);
            if ($foreign !== []) {
                log_error("Data download refused: the database of tenant $tenantId holds other tenants' data ("
                    . implode(', ', array_column($foreign, 'o_table')) . ')');
                return res_error('Only the owner can download all the data.', 403);
            }
            $start = ($this->call)('framework_export_start', [$identityId, $this->maxPerHour(), $deadAfter])[0] ?? [];
        } catch (\Throwable $e) {
            log_error('Data download could not start: ' . $e->getMessage());
            return res_error('The download is not available right now. Please try again.', 500);
        }
        $exportId = (int) ($start['o_export_id'] ?? 0);
        if ($exportId === 0) {
            $minutes = max(1, (int) ceil(((int) ($start['o_retry_after'] ?? 60)) / 60));
            return res_error("A download was made a little while ago. Please try again in $minutes minute(s).", 429);
        }

        $this->running = $exportId;
        register_shutdown_function($this->recordFatal(...));

        $archive = null;
        try {
            $archive = new TenantExportArchive();
            $this->addTables($archive);
            $this->extraFiles($archive);
            $files = $archive->fileCount();
            $rows = $archive->totalRows();
            // The compression is one call into the zip library: PHP running out of time in there kills the process
            // without any cleanup, so it gets the whole limit to itself.
            @set_time_limit($limit);
            $path = $archive->finish(['tenant_id' => $tenantId, 'left_out' => $this->reader()->leftOut()]);
        } catch (\Throwable $e) {
            $archive?->discard();
            log_error('Data download failed: ' . $e->getMessage());
            $this->record($exportId, 'failed', 0, 0, 0);
            return res_error('The download failed. Please try again.', 500);
        }
        $this->record($exportId, 'completed', $files, $rows, (int) filesize($path));
        return new FileDownloadResponse($path, $this->filename(), 'application/zip');
    }

    /** Extra files for this platform (its own readable reports, documents as PDF). */
    protected function extraFiles(TenantExportArchive $archive): void
    {
    }

    /** @return list<string> tables that are not the tenant's data (caches, indexes) */
    protected function excludedTables(): array
    {
        return [];
    }

    /**
     * Tables left out because they look like a session store, a credential store or key/value settings, but are the
     * tenant's data (`class_sessions`, or the `queue_tokens` of a waiting room). Their secret columns stay out. The
     * framework's own tables, migration ledgers, `request_logs`, `api_keys`, `oauth_providers` and its token stores
     * cannot be included.
     *
     * Careful: including a key/value table exports every value in it, secrets included.
     *
     * @return list<string>
     */
    protected function includedTables(): array
    {
        return [];
    }

    /** The folder the per-table CSV files go into, '' for the top of the ZIP. */
    protected function tablesFolder(): string
    {
        return 'all-data';
    }

    /**
     * Fails closed. The default asks the main database whether this identity is the tenant's owner
     * (framework_audit_is_tenant_owner, `php stone generate audit-trail`); a platform with its own idea of "owner"
     * overrides it.
     */
    protected function isOwner(string $identityId, string $tenantId): bool
    {
        return (new TenancyAuditOwnerVerifier())->isOwner($identityId, $tenantId);
    }

    /**
     * The tenant whose database the calls of this request reach. Behind the gateway that is the client's routing, and
     * null (a shared or main database) is refused. An install that holds one workspace in one database overrides this.
     */
    protected function routedTenant(string $tenantId): ?string
    {
        return Database::isGatewayMode() ? Database::getGatewayClient()->getTenantId() : $tenantId;
    }

    /** @return list<string> "table.column" entries to leave out, besides the columns that are secrets by name */
    protected function excludedColumns(): array
    {
        return [];
    }

    /**
     * "table.column" entries left out because the name looks like a secret, but that are plain data: a `customer_pin`
     * that is a postal code, say. No effect on a table that is left out, on a key/value settings table, or on a column
     * that excludedColumns() names too.
     *
     * @return list<string>
     */
    protected function includedColumns(): array
    {
        return [];
    }

    protected function maxPerHour(): int
    {
        return 5;
    }

    protected function timeLimitSeconds(): int
    {
        return 300;
    }

    protected function zipInstalled(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    protected function filename(): string
    {
        return 'data-' . gmdate('Y-m-d') . '.zip';
    }

    protected function reader(): TenantTableReader
    {
        return $this->reader ??= new TenantTableReader($this->call);
    }

    /**
     * What a download would hold, without reading a row (`php stone tenant-export:preview`).
     *
     * @return array{tables:list<array{table:string,columns:list<array{key:string,label:string,type:string}>}>,
     *     left_out:array{tables:list<string>,columns:list<string>}, unmatched:list<string>} unmatched: names from the
     *     hooks that had no effect, a typing mistake most likely
     */
    public function preview(): array
    {
        $tables = $this->exportedTables();
        $out = $this->reader()->leftOut();
        $unmatched = [
            ...array_diff($this->excludedTables(), $out['tables']),
            ...array_filter(
                array_diff($this->excludedColumns(), $out['columns']),
                static fn (string $c): bool => !in_array(strstr($c, '.', true), $out['tables'], true),
            ),
            ...array_diff($this->includedTables(), array_column($tables, 'table')),
            ...array_diff($this->includedColumns(), $this->reader()->broughtBack()),
        ];
        return ['tables' => $tables, 'left_out' => $out, 'unmatched' => $unmatched];
    }

    /** @return list<array{table:string,columns:list<array{key:string,label:string,type:string}>}> */
    private function exportedTables(): array
    {
        return $this->reader()->tables(
            $this->excludedTables(),
            $this->excludedColumns(),
            $this->includedTables(),
            $this->includedColumns(),
        );
    }

    private function addTables(TenantExportArchive $archive): void
    {
        $folder = trim($this->tablesFolder(), '/');
        $used = [];
        foreach ($this->exportedTables() as $table) {
            $name = preg_replace('/[^A-Za-z0-9_]+/', '_', $table['table']);
            // "Loose Notes" and "Loose_Notes" must not end up as one file.
            for ($base = $name, $n = 2; isset($used[strtolower($name)]); $n++) {
                $name = "{$base}_$n";
            }
            $used[strtolower($name)] = true;
            $file = ($folder === '' ? '' : "$folder/") . "$name.csv";
            $archive->csv($file, $table['columns'], $this->reader()->rows($table['table'], $table['columns']));
        }
    }

    /** A memory or time-limit fatal skips every catch: without this the row would stay 'running' and block a retry. */
    private function recordFatal(): void
    {
        if ($this->running !== null) {
            @set_time_limit(30);
            $this->record($this->running, 'failed', 0, 0, 0);
        }
    }

    private function record(int $exportId, string $status, int $files, int $rows, int $bytes): void
    {
        $this->running = null;
        try {
            ($this->call)('framework_export_finish', [$exportId, $status, $files, $rows, $bytes]);
            if ($status === 'completed') {
                $this->audit($exportId);
            }
        } catch (\Throwable $e) {
            // The export row from framework_export_start stays as 'running': the download itself is still recorded.
            log_error('Data download could not be recorded: ' . $e->getMessage());
        }
    }

    /** Also into the audit trail, when the platform has one. */
    protected function audit(int $exportId): void
    {
        AuditTrail::current()->retrieved('framework_data_exports', [['id' => $exportId]]);
    }
}
