<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth;

use StoneScriptPHP\Support\PrivateDir;

/**
 * The list of identities the central auth service has turned off, with a cut-off time each: a token issued at or before
 * the cut-off is dead, whatever its own `exp` says.
 *
 * Auth publishes the list at `GET <auth>/api/auth/revocations` (`{"revoked":[{"identity_id","revoked_before"}]}`, epoch
 * seconds). This class reads it, keeps the last good copy in a file for a few seconds (every PHP-FPM worker shares it, so
 * auth sees about one request per TTL per server, not one per API call) and answers {@see isRevoked()}.
 *
 * A list that cannot be read is never taken as "nobody is revoked": the last good copy is used for up to
 * `$maxStaleSeconds`, after that {@see TokenVerifierUnavailableException} is thrown and the verifier refuses the token.
 *
 * @since 17.9.0
 */
final class IdentityRevocationFeed
{
    /** @var (callable(string): ?string)|null body fetcher, replaced in tests */
    private $fetcher;

    /** @var array<string, int>|null identity_id => revoked_before, loaded once per process and TTL */
    private ?array $loaded = null;
    private int $loadedAt = 0;

    /** After a failed read, wait this long before asking auth again. */
    private const RETRY_SECONDS = 5;
    private int $failedAt = 0;

    public function __construct(
        private readonly string $url,
        private readonly ?string $cacheDir = null,
        private readonly int $ttlSeconds = 15,
        private readonly int $maxStaleSeconds = 600,
        ?callable $fetcher = null,
        private readonly int $timeoutSeconds = 3,
    ) {
        if (trim($url) === '') {
            throw new \InvalidArgumentException('IdentityRevocationFeed needs the revocations URL of the auth service.');
        }
        $this->fetcher = $fetcher;
    }

    /**
     * Is a token of this identity, issued at `$issuedAt`, dead? A token without `iat` of a listed identity is dead.
     *
     * @throws TokenVerifierUnavailableException when the list cannot be read and no copy young enough exists
     */
    public function isRevoked(string $identityId, ?int $issuedAt): bool
    {
        $cutOff = $this->list()[strtolower($identityId)] ?? null;
        if ($cutOff === null) {
            return false;
        }
        return $issuedAt === null || $issuedAt <= $cutOff;
    }

    /**
     * The feed that belongs to a JWKS: central auth publishes its list next to it (`/api/auth/jwks` ->
     * `/api/auth/revocations`). Any other JWKS (a third-party identity provider) has none: null.
     */
    public static function forJwksUrl(string $jwksUrl, ?string $cacheDir = null, ?callable $fetcher = null): ?self
    {
        return str_ends_with($jwksUrl, '/api/auth/jwks')
            ? new self(substr($jwksUrl, 0, -strlen('jwks')) . 'revocations', $cacheDir, fetcher: $fetcher)
            : null;
    }

    /**
     * {@see isRevoked()} for the claims of a token whose signature is already verified.
     *
     * @param array<string, mixed> $claims
     * @throws TokenVerifierUnavailableException
     */
    public function refuses(array $claims): bool
    {
        $id = $claims['identity_id'] ?? $claims['sub'] ?? null;
        return is_string($id) && $id !== '' && $this->isRevoked($id, self::signInTime($claims));
    }

    /**
     * {@see refuses()} against a list read from auth just now, never from the copy kept for a few seconds (or up to
     * `$maxStaleSeconds` while auth is down). For decisions that mint something new from an old token (the tenant token
     * exchange): an identity turned off a minute ago must not still pass.
     *
     * @param array<string, mixed> $claims
     * @throws TokenVerifierUnavailableException when auth cannot be asked
     */
    public function refusesFresh(array $claims): bool
    {
        $id = $claims['identity_id'] ?? $claims['sub'] ?? null;
        if (!is_string($id) || $id === '') {
            return true; // a token that names nobody cannot be checked, so it must not mint anything
        }
        $askedAt = time();
        $list = $this->fetch();
        if ($list === null) {
            throw new TokenVerifierUnavailableException("The identity revocation list at {$this->url} cannot be read.");
        }
        $this->writeCache($this->cachePath(), ['at' => $askedAt, 'failed_at' => 0, 'list' => $list]);
        $this->loaded = $list;
        $this->loadedAt = $askedAt;
        $cutOff = $list[strtolower($id)] ?? null;
        $time = self::signInTime($claims);
        return $cutOff !== null && ($time === null || $time <= $cutOff);
    }

    /**
     * The time the person signed in: `auth_time` (carried unchanged through every rotation), else the token's own `iat`
     * (a token that was never rotated IS the sign-in). Comparing the original sign-in time, not the rotated `iat`,
     * means a token minted just before a turn-off cannot outlive it: its successors keep the old sign-in time and are
     * refused. A person turned off, turned on and signed in again has a new sign-in time, later than the cut-off.
     *
     * @param array<string, mixed> $claims
     */
    public static function signInTime(array $claims): ?int
    {
        $t = $claims['auth_time'] ?? $claims['iat'] ?? null;
        return is_int($t) ? $t : null;
    }

    /** @return array<string, int> */
    private function list(): array
    {
        if ($this->loaded !== null && time() - $this->loadedAt < $this->ttlSeconds) {
            return $this->loaded;
        }

        $path = $this->cachePath();
        $cached = $this->readCache($path);
        if ($this->mayAsk($cached)) {
            // One reader asks auth; the others go on with the last good copy, or wait for the answer when there is none.
            $lock = $path === null ? false : @fopen($path . '.lock', 'c');
            $giveUpAt = microtime(true) + ($this->usable($cached) ? 0 : $this->timeoutSeconds + 1);
            while (!($mine = $lock === false || flock($lock, LOCK_EX | LOCK_NB)) && microtime(true) < $giveUpAt) {
                usleep(20_000);
            }
            try {
                $cached = $this->readCache($path) ?? $cached;
                if ($mine && $this->mayAsk($cached)) {
                    $cached = $this->refresh($path, $cached);
                }
            } finally {
                if ($lock !== false) {
                    fclose($lock); // releases the lock
                }
            }
        }
        if ($cached !== null && $this->usable($cached)) {
            $this->loaded = $cached['list'];
            $this->loadedAt = $cached['at'];
            return $cached['list'];
        }
        throw new TokenVerifierUnavailableException("The identity revocation list at {$this->url} cannot be read and no recent copy exists.");
    }

    /**
     * The copy is too old, and auth did not fail to answer a moment ago (no request should wait for that timeout again).
     *
     * @param array{at:int, failed_at:int, list:array<string,int>}|null $cached
     */
    private function mayAsk(?array $cached): bool
    {
        return ($cached === null || time() - $cached['at'] >= $this->ttlSeconds)
            && time() - max($this->failedAt, $cached['failed_at'] ?? 0) >= self::RETRY_SECONDS;
    }

    /** @param array{at:int, failed_at:int, list:array<string,int>}|null $cached */
    private function usable(?array $cached): bool
    {
        return $cached !== null && time() - $cached['at'] < max($this->ttlSeconds, $this->maxStaleSeconds);
    }

    /**
     * Ask auth. On failure the last good copy is kept and only the time of the failure is recorded.
     *
     * @param array{at:int, failed_at:int, list:array<string,int>}|null $cached
     * @return array{at:int, failed_at:int, list:array<string,int>}
     */
    private function refresh(?string $path, ?array $cached): array
    {
        $askedAt = time();
        $list = $this->fetch();
        if ($list !== null) {
            $this->failedAt = 0;
            $new = ['at' => $askedAt, 'failed_at' => 0, 'list' => $list];
        } else {
            $this->failedAt = time(); // after the wait, so the pause is a full one
            $new = ['at' => $cached['at'] ?? 0, 'failed_at' => $this->failedAt, 'list' => $cached['list'] ?? []];
            log_error("IdentityRevocationFeed: {$this->url} unreadable, last good copy: "
                . ($new['at'] > 0 ? ($this->failedAt - $new['at']) . 's old.' : 'none.'));
        }
        $this->writeCache($path, $new);
        return $new;
    }

    /** @return array<string, int>|null null = unreadable or malformed */
    private function fetch(): ?array
    {
        $body = $this->fetcher !== null ? ($this->fetcher)($this->url) : $this->httpGet();
        if ($body === null) {
            return null;
        }
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['revoked']) || !is_array($data['revoked'])) {
            return null;
        }
        $list = [];
        foreach ($data['revoked'] as $row) {
            if (!is_array($row) || !is_string($row['identity_id'] ?? null) || !is_int($row['revoked_before'] ?? null)) {
                return null; // a list we cannot read completely is not a list
            }
            $list[strtolower($row['identity_id'])] = $row['revoked_before'];
        }
        return $list;
    }

    private function httpGet(): ?string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => $this->timeoutSeconds,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\n",
        ]]);
        $fp = @fopen($this->url, 'r', false, $ctx);
        if ($fp === false) {
            return null;
        }
        $body = stream_get_contents($fp, 10_000_000);
        $status = 0;
        foreach ((array) (stream_get_meta_data($fp)['wrapper_data'] ?? []) as $h) {
            if (is_string($h) && preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        fclose($fp);
        return $body !== false && $status === 200 ? $body : null;
    }

    /** Null = no private place for a file copy: then only this process remembers the list. */
    private function cachePath(): ?string
    {
        $dir = PrivateDir::forAuthCache($this->cacheDir);
        return $dir === null ? null : $dir . '/identity-revocations-' . md5($this->url) . '.json';
    }

    /** @return array{at:int, failed_at:int, list:array<string,int>}|null a copy dated in the future is not believed */
    private function readCache(?string $path): ?array
    {
        $raw = $path === null ? false : @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $now = time();
        $d = json_decode($raw, true);
        if (!is_array($d) || !is_int($d['at'] ?? null) || !is_array($d['list'] ?? null) || $d['at'] > $now) {
            return null;
        }
        $failedAt = is_int($d['failed_at'] ?? null) && $d['failed_at'] <= $now ? $d['failed_at'] : 0;
        return ['at' => $d['at'], 'failed_at' => $failedAt, 'list' => $d['list']];
    }

    /** @param array{at:int, failed_at:int, list:array<string,int>} $copy */
    private function writeCache(?string $path, array $copy): void
    {
        if ($path === null) {
            return;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $written = @file_put_contents($tmp, json_encode($copy), LOCK_EX);
        if ($written === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            log_error("IdentityRevocationFeed: cannot save the list to {$path} (disk full?); every request now asks auth.");
        }
    }
}
