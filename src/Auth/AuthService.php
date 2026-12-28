<?php

namespace StoneScriptPHP\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;

/**
 * Dual-mode authentication service
 *
 * STANDALONE MODE (default):
 * - Stores users and refresh tokens through the framework's auth_sa_* PostgreSQL functions
 *   (Database::fn; activate with `php stone gateway:migrate-vendor-main --only=StandaloneAuth`)
 * - Generates JWT locally
 * - Perfect for OSS users
 *
 * CENTRALIZED MODE (external auth):
 * - Proxies to external auth service
 * - Validates JWT using JWKS
 * - Shared identity across platforms
 */
class AuthService
{
    private string $mode;
    private ?StandaloneAuth $standaloneAuth = null;
    private ?CentralizedAuth $centralizedAuth = null;

    /**
     * 17.0: there is no database-connection argument any more. Standalone mode reads and writes through
     * Database::fn(); an old `new AuthService($pdo, $config)` call fails with a TypeError at boot.
     */
    public function __construct(array $config = [])
    {
        // Detect mode from environment (defaults to standalone)
        $this->mode = getenv('AUTH_MODE') ?: 'standalone';

        if ($this->mode === 'centralized') {
            $this->centralizedAuth = new CentralizedAuth($config);
        } else {
            $this->standaloneAuth = new StandaloneAuth($config);
        }
    }

    /**
     * Get authentication mode
     */
    public function getMode(): string
    {
        return $this->mode;
    }

    /**
     * Validate request and extract user info
     */
    public function validateRequest(): ?array
    {
        return $this->mode === 'centralized'
            ? $this->centralizedAuth->validateRequest()
            : $this->standaloneAuth->validateRequest();
    }

    /**
     * Get current authenticated user
     */
    public function getCurrentUser(): ?array
    {
        return $this->mode === 'centralized'
            ? $this->centralizedAuth->getCurrentUser()
            : $this->standaloneAuth->getCurrentUser();
    }

    /**
     * Login with email and password
     */
    public function login(string $email, string $password): array
    {
        return $this->mode === 'centralized'
            ? $this->centralizedAuth->login($email, $password)
            : $this->standaloneAuth->login($email, $password);
    }

    /**
     * Register new user
     */
    public function register(string $email, string $password, ?string $name = null): array
    {
        return $this->mode === 'centralized'
            ? $this->centralizedAuth->register($email, $password, $name)
            : $this->standaloneAuth->register($email, $password, $name);
    }

    /**
     * Refresh access token
     */
    public function refresh(string $refreshToken): array
    {
        return $this->mode === 'centralized'
            ? $this->centralizedAuth->refresh($refreshToken)
            : $this->standaloneAuth->refresh($refreshToken);
    }

    /**
     * Logout
     */
    public function logout(string $refreshToken): array
    {
        return $this->mode === 'centralized'
            ? $this->centralizedAuth->logout($refreshToken)
            : $this->standaloneAuth->logout($refreshToken);
    }
}

/**
 * Standalone Authentication Implementation
 * Self-contained, works out-of-the-box for OSS users.
 *
 * Storage is the framework's StandaloneAuth schema (src/Auth/StandaloneAuth/Schema): two tables and one
 * single-purpose PostgreSQL function per operation, called through Database::fn(). Refresh tokens are stored
 * as SHA-256 hashes only. The schema is NOT created at runtime; activate it once with
 * `php stone gateway:migrate-vendor-main --only=StandaloneAuth`.
 */
class StandaloneAuth
{
    private ?string $jwtSecret;
    private ?string $jwtPrivateKey;
    private ?string $jwtPublicKey;
    private int $accessTokenTTL = 900; // 15 minutes
    private int $refreshTokenTTL = 15552000; // 180 days

    public function __construct(array $config = [])
    {
        // JWT can use either secret (HS256) or RSA keys (RS256).
        // Route through Env::secret() so these flow through the central
        // resolution chain (env -> *_FILE -> /run/secrets) instead of a
        // parallel raw getenv() path that bypasses native secret reading.
        $this->jwtSecret = $config['jwt_secret'] ?? \StoneScriptPHP\Env::secret('JWT_SECRET');
        $this->jwtPrivateKey = $config['jwt_private_key'] ?? \StoneScriptPHP\Env::secret('JWT_PRIVATE_KEY');
        $this->jwtPublicKey = $config['jwt_public_key'] ?? \StoneScriptPHP\Env::secret('JWT_PUBLIC_KEY');

        // Auto-generate secret if not provided (for quick start)
        if (!$this->jwtSecret && !$this->jwtPrivateKey) {
            $this->jwtSecret = bin2hex(random_bytes(32));
            log_error("Warning: Using auto-generated JWT secret. Set JWT_SECRET env var for production.");
        }
    }

    /** Refresh tokens are looked up and stored by this hash only; the raw token never reaches the database. */
    private static function tokenHash(string $refreshToken): string
    {
        return hash('sha256', $refreshToken);
    }

    /**
     * Validate JWT from request
     */
    public function validateRequest(): ?array
    {
        $jwt = $this->extractJWT();
        if (!$jwt) {
            return null;
        }

        return $this->validateJWT($jwt);
    }

    /**
     * Extract JWT from Authorization header
     */
    private function extractJWT(): ?string
    {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? null;

        if (!$authHeader) {
            return null;
        }

        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Validate JWT token
     */
    private function validateJWT(string $jwt): ?array
    {
        try {
            if ($this->jwtPublicKey) {
                // RS256 verification
                $decoded = JWT::decode($jwt, new Key($this->jwtPublicKey, 'RS256'));
            } else {
                // HS256 verification
                $decoded = JWT::decode($jwt, new Key($this->jwtSecret, 'HS256'));
            }

            return (array) $decoded;
        } catch (\Exception $e) {
            log_error("JWT validation failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }

    /**
     * Get current user from JWT
     */
    public function getCurrentUser(): ?array
    {
        $claims = $this->validateRequest();
        if (!$claims) {
            return null;
        }

        return [
            'id' => $claims['sub'] ?? null,
            'email' => $claims['email'] ?? null,
        ];
    }

    /**
     * Login with email and password
     */
    public function login(string $email, string $password): array
    {
        $row = \StoneScriptPHP\Database::fn('auth_sa_find_user_by_email', [$email], Actor::publicReader())[0] ?? null;

        if (!$row) {
            return ['error' => 'Invalid credentials'];
        }

        if (!password_verify($password, (string) $row['o_password_hash'])) {
            return ['error' => 'Invalid credentials'];
        }

        $user = ['id' => $row['o_id'], 'email' => $row['o_email'], 'name' => $row['o_name']];

        // Generate tokens
        $accessToken = $this->generateAccessToken($user);
        $refreshToken = $this->generateRefreshToken($user);

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $this->accessTokenTTL,
        ];
    }

    /**
     * Register new user
     */
    public function register(string $email, string $password, ?string $name = null): array
    {
        // One call checks and inserts: no row back means the email is already registered.
        $passwordHash = password_hash($password, PASSWORD_BCRYPT);
        $created = \StoneScriptPHP\Database::fn('auth_sa_create_user', [$email, $passwordHash, $name], Actor::publicReader())[0] ?? null;
        if (!$created) {
            return ['error' => 'Email already registered'];
        }

        $userId = $created['o_id'];
        $user = [
            'id' => $userId,
            'email' => $email,
            'name' => $name,
        ];

        // Generate tokens
        $accessToken = $this->generateAccessToken($user);
        $refreshToken = $this->generateRefreshToken($user);

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $this->accessTokenTTL,
        ];
    }

    /**
     * Refresh access token
     */
    public function refresh(string $refreshToken): array
    {
        $result = \StoneScriptPHP\Database::fn('auth_sa_find_refresh_token_user', [self::tokenHash($refreshToken)], Actor::publicReader())[0] ?? null;

        if (!$result) {
            return ['error' => 'Invalid or expired refresh token'];
        }

        $user = [
            'id' => $result['o_user_id'],
            'email' => $result['o_email'],
            'name' => $result['o_name'],
        ];

        // Generate new access token
        $accessToken = $this->generateAccessToken($user);

        return [
            'access_token' => $accessToken,
            'expires_in' => $this->accessTokenTTL,
        ];
    }

    /**
     * Logout
     */
    public function logout(string $refreshToken): array
    {
        \StoneScriptPHP\Database::fn('auth_sa_delete_refresh_token', [self::tokenHash($refreshToken)], Actor::publicReader());

        return ['success' => true];
    }

    /**
     * Generate access token (JWT)
     */
    private function generateAccessToken(array $user): string
    {
        $now = time();
        $payload = [
            'iss' => 'stonescriptphp-standalone',
            'sub' => (string) $user['id'],
            'email' => $user['email'],
            'iat' => $now,
            'exp' => $now + $this->accessTokenTTL,
        ];

        if ($this->jwtPrivateKey) {
            // RS256 signing
            return JWT::encode($payload, $this->jwtPrivateKey, 'RS256');
        } else {
            // HS256 signing
            return JWT::encode($payload, $this->jwtSecret, 'HS256');
        }
    }

    /**
     * Generate refresh token
     */
    private function generateRefreshToken(array $user): string
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $this->refreshTokenTTL);

        \StoneScriptPHP\Database::fn('auth_sa_store_refresh_token', [$user['id'], self::tokenHash($token), $expiresAt], Actor::publicReader());

        return $token;
    }
}

/**
 * Centralized Authentication Implementation
 * For platforms with an external auth service
 * Supports both single-issuer (legacy) and multi-issuer modes
 */
class CentralizedAuth
{
    private string $authServiceUrl;
    private ?array $jwksCache = null;
    private int $jwksCacheTime = 0;
    private int $jwksCacheTTL = 3600; // 1 hour
    private ?MultiAuthJwtValidator $multiAuthValidator = null;
    private bool $multiAuthMode = false;

    public function __construct(array $config = [])
    {
        // Auth service URL (for legacy single-issuer mode). NO localhost default —
        // an empty value here is only a problem for callers that actually reach the
        // single-issuer JWKS/proxy paths (getJWKS(), callWithAuth()); multi-auth-mode
        // callers that never touch those paths are unaffected. Those methods raise
        // their own loud error when the URL is empty, rather than silently hitting
        // http://localhost:3139.
        $this->authServiceUrl = $config['auth_service_url'] ?? (getenv('AUTH_SERVICE_URL') ?: '');

        // Initialize multi-auth if configured
        if (isset($config['auth_servers']) && is_array($config['auth_servers'])) {
            $this->multiAuthValidator = new MultiAuthJwtValidator($config['auth_servers']);
            $this->multiAuthMode = true;
        }
    }

    /**
     * Validate JWT token from request header
     * @return array|null Decoded JWT claims or null if invalid
     */
    public function validateRequest(): ?array
    {
        $jwt = $this->extractJWT();
        if (!$jwt) {
            return null;
        }

        return $this->validateJWT($jwt);
    }

    /**
     * Check if multi-auth mode is enabled
     * @return bool
     */
    public function isMultiAuthMode(): bool
    {
        return $this->multiAuthMode;
    }

    /**
     * Extract JWT from Authorization header
     */
    private function extractJWT(): ?string
    {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? null;

        if (!$authHeader) {
            return null;
        }

        // Remove "Bearer " prefix
        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Validate JWT using public key from JWKS endpoint
     * @param string $jwt JWT token
     * @return array|null Decoded claims or null if invalid
     */
    public function validateJWT(string $jwt): ?array
    {
        // Use multi-auth validator if configured
        if ($this->multiAuthMode) {
            return $this->multiAuthValidator->validateJWT($jwt);
        }

        // Fallback to legacy single-issuer validation
        try {
            $jwks = $this->getJWKS();

            // Decode and verify
            $decoded = JWT::decode($jwt, $jwks);

            // The auth service's JWKS accepted it: another issuer's token never selects a tenant here.
            return TenantClaimPolicy::forForeignIssuer(TenantClaimPolicy::forPlatform((array) $decoded));
        } catch (\Exception $e) {
            log_error("JWT validation failed: " . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }

    /**
     * Fetch JWKS from auth service (with caching)
     */
    private function getJWKS(): array
    {
        $now = time();

        // Return cached JWKS if still valid
        if ($this->jwksCache && ($now - $this->jwksCacheTime) < $this->jwksCacheTTL) {
            return $this->jwksCache;
        }

        // Fetch fresh JWKS. Fail loud instead of silently hitting an empty/localhost URL.
        if (trim($this->authServiceUrl) === '') {
            throw new \RuntimeException(
                "AUTH_SERVICE_URL is required to fetch JWKS but is not configured. "
                . "Set the AUTH_SERVICE_URL env var or pass 'auth_service_url' in config."
            );
        }
        $url = $this->authServiceUrl . '/auth/jwks';
        $response = file_get_contents($url);

        if (!$response) {
            throw new \Exception("Failed to fetch JWKS from auth service");
        }

        $jwksData = json_decode($response, true);
        $this->jwksCache = JWK::parseKeySet($jwksData);
        $this->jwksCacheTime = $now;

        return $this->jwksCache;
    }

    /**
     * Get current authenticated user info from JWT
     * @return array|null User info or null if not authenticated
     */
    public function getCurrentUser(): ?array
    {
        $claims = $this->validateRequest();

        if (!$claims) {
            return null;
        }

        // Include issuer_type for multi-auth authorization rules
        $user = [
            'id' => $claims['sub'] ?? null,
            'email' => $claims['email'] ?? null,
            'tenant_id' => $claims['tenant_id'] ?? null,
            'tenant_role' => $claims['tenant_role'] ?? null,
        ];

        // Add issuer type if in multi-auth mode
        if (isset($claims['issuer_type'])) {
            $user['issuer_type'] = $claims['issuer_type'];
        }

        return $user;
    }

    /**
     * Proxy login request to auth service
     */
    public function login(string $email, string $password): array
    {
        return $this->proxyAuthRequest('/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
    }

    /**
     * Proxy registration request to auth service
     */
    public function register(string $email, string $password, ?string $name = null): array
    {
        return $this->proxyAuthRequest('/auth/register', [
            'email' => $email,
            'password' => $password,
            'name' => $name,
        ]);
    }

    /**
     * Proxy token refresh request to auth service
     */
    public function refresh(string $refreshToken): array
    {
        return $this->proxyAuthRequest('/auth/refresh', [
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Proxy logout request to auth service
     */
    public function logout(string $refreshToken): array
    {
        return $this->proxyAuthRequest('/auth/logout', [
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Generic auth request proxy
     */
    private function proxyAuthRequest(string $endpoint, array $data): array
    {
        if (trim($this->authServiceUrl) === '') {
            throw new \RuntimeException(
                "AUTH_SERVICE_URL is required to proxy '{$endpoint}' but is not configured. "
                . "Set the AUTH_SERVICE_URL env var or pass 'auth_service_url' in config."
            );
        }
        $url = $this->authServiceUrl . $endpoint;

        $options = [
            'http' => [
                'header'  => "Content-type: application/json\r\n",
                'method'  => 'POST',
                'content' => json_encode($data),
            ],
        ];

        $context = stream_context_create($options);
        $response = file_get_contents($url, false, $context);

        if ($response === false) {
            return ['error' => 'Failed to connect to auth service'];
        }

        return json_decode($response, true);
    }
}
