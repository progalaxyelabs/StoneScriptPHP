<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Provisioning;

use StoneScriptPHP\Tenancy\TenantIdRule;

/**
 * Removes a tenant database through the StoneScriptDB Gateway's database remove path (gateway 4.15+,
 * `POST /teardown/database/remove`, gateway 5.6+): one exported snapshot is dumped, the dump is test-restored into a scratch database and
 * compared, the database must be quiet, and only then it is dropped and forgotten by the registry. The dump is kept (the
 * restore key is the returned removal id). Never `DROP DATABASE` by hand.
 *
 * Why the DATABASE remove and not the gateway's tenant remove: the tenant remove also walks the platform and
 * authority rows through foreign keys and archives them in the gateway's own archive. The platform decides what is
 * archived (and what a law makes it KEEP, e.g. billing records) in its `archive_business_rows` hook, so only the
 * database part is delegated here.
 *
 * CREDENTIAL: the platform's TEARDOWN-scope token (DB_GATEWAY_TEARDOWN_TOKEN; the workstation issues it with
 * `POST /admin/platform-token {"scope":"teardown"}`). It reaches only this call, only for this platform's tenant
 * databases (never a main database); the gateway admin token never belongs in an application environment. The gateway
 * must run with remove enabled (GATEWAY_REMOVE_ENABLED); otherwise it answers 403 remove_disabled and this class fails
 * loudly.
 */
final class GatewayTenantDatabaseRemover implements TenantDatabaseRemover
{
    /** @var callable(string,string,string):array{0:int,1:string|false,2:string} (path, json payload, bearer) => [http status, body, curl error] */
    private $transport;

    public function __construct(
        private readonly string $platformSlug,
        private readonly string $gatewayUrl,
        #[\SensitiveParameter] private readonly string $teardownToken,
        private readonly string $tenantSchema = 'tenant',
        ?callable $transport = null,
    ) {
        $this->transport = $transport ?? $this->curl(...);
    }

    public function remove(string $platformTenantId, string $actorId, string $reason, ?string $storedDatabaseName = null): ?string
    {
        $step = DeprovisioningException::STEP_DATABASE;
        if ($this->teardownToken === '') {
            throw new DeprovisioningException($step, 'DB_GATEWAY_TEARDOWN_TOKEN is not configured for database removal');
        }
        $why = TenantIdRule::violation($platformTenantId, $this->platformSlug, $this->tenantSchema);
        if ($why !== null) {
            throw new DeprovisioningException($step, 'Tenant id is not safe to map to a database name: ' . $why);
        }
        $database = TenantIdRule::databaseName($this->platformSlug, $this->tenantSchema, $platformTenantId);
        if ($storedDatabaseName !== null && $storedDatabaseName !== '' && $storedDatabaseName !== $database) {
            // a legacy / hand-made name: removing "the derived name" would miss the real database and report success
            throw new DeprovisioningException($step, 'The tenant row records a database name that does not match this platform\'s naming; refusing to guess');
        }

        $payload = json_encode([
            'actor' => $actorId,
            'reason' => $reason,
            'platform' => $this->platformSlug,
            'database' => $database,
        ], JSON_THROW_ON_ERROR);
        [$status, $body] = ($this->transport)('/teardown/database/remove', $payload, $this->teardownToken);
        if ($body === false) {
            throw new DeprovisioningException($step, 'Gateway unreachable while removing the tenant database');
        }
        $decoded = json_decode($body, true);
        $decoded = is_array($decoded) ? $decoded : [];
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
        $code = is_string($decoded['error'] ?? null) && preg_match('/^[a-z][a-z0-9_]*$/', $decoded['error']) === 1 ? $decoded['error'] : null;

        if ($status === 404 && $code === 'not_found') {
            // the GATEWAY says this database is neither in PostgreSQL nor in its registry: already removed. A bare 404
            // (wrong URL, a proxy, a route the gateway does not have) is NOT believed: it fails below.
            return null;
        }
        if ($status < 200 || $status >= 300) {
            throw new DeprovisioningException($step, "Gateway refused to remove the tenant database (HTTP $status" . ($code !== null ? " $code" : '') . ')');
        }
        $id = $data['removal_id'] ?? $decoded['removal_id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array{0:int,1:string|false,2:string} */
    private function curl(string $path, string $payload, #[\SensitiveParameter] string $bearer): array
    {
        $ch = curl_init(rtrim($this->gatewayUrl, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $bearer],
            // a dump + test restore of a big database takes minutes; the gateway keeps going if this call times out
            CURLOPT_TIMEOUT => 900,
        ]);
        $response = curl_exec($ch);
        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $response, curl_error($ch)];
    }
}
