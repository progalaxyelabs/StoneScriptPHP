<?php

namespace StoneScriptPHP;

use Exception;
use StoneScriptPHP\Exceptions\ConfigurationException;

class Env
{
    private static ?Env $_instance = null;

    // Environment variable values with typed properties and defaults
    public bool $DEBUG_MODE = false;
    public string $TIMEZONE = 'UTC';

    // HEAD on a GET route: true (default) runs the GET handler and drops the body; false answers every HEAD as a
    // probe (200, headers only, handler NOT run) unless the route opts in with head: 'execute'.
    public bool $HEAD_EXECUTES_GET = true;

    // Persistence contract ("a failed write is never a 2xx"): lenient (default in 12.x; notices
    // only) | enforced (error bodies get a 4xx/5xx, a 2xx after an unacknowledged failed
    // Database::mutate() becomes 500, raw DB errors are mapped to 409/400/422/503).
    // See StoneScriptPHP\Persistence\PersistenceContract. enforced becomes the default in the next major.
    public string $PERSISTENCE_CONTRACT = 'lenient';

    public string $APP_NAME = 'My API';
    public string $APP_ENV = 'development';
    public int $APP_PORT = 9100;

    // Refresh-token persistence (see StoneScriptPHP\Auth\RefreshTokens\RefreshTokenIssuer).
    // REFRESH_TOKEN_STORE: none (default in 12.x: refresh tokens are minted but NOT persisted) | postgres.
    // REFRESH_TOKEN_ROTATE: rotate on every refresh with reuse detection. Off by default: the stock
    // body-mode client does not read a rotated refresh token from the refresh response.
    public string $REFRESH_TOKEN_STORE = 'none';
    public bool $REFRESH_TOKEN_ROTATE = false;
    public int $REFRESH_TOKEN_REUSE_GRACE_SECONDS = 10;
    // Absolute session cap (family lifetime), fixed at login and never slid by rotation. Default 180 days.
    public int $REFRESH_TOKEN_SESSION_MAX_SECONDS = 15552000;

    // Database transport mode: gateway (default) | pgandroid.
    // Selects the DbTransport implementation Database::fn() dispatches
    // through — see src/Db/DbTransport.php. Validated at boot (constructor,
    // below); an unrecognized value fails loud rather than surfacing as a
    // confusing error deep inside Database::initConnection().
    // DB_MODE=direct was removed in 17.0 and is refused at boot (see dbModeError()).
    public string $DB_MODE = 'gateway';

    /** The transports Database::fn() can dispatch through. */
    public const DB_MODES = ['gateway', 'pgandroid'];

    // Row-to-model hydration: legacy (default in 12.x; SQL NULL into a non-nullable
    // model property becomes ''/0/false, with a deprecation notice) | strict (NULL stays
    // NULL, a NULL for a non-nullable property throws, values are converted explicitly).
    // See StoneScriptPHP\Database\RowHydrator. strict becomes the default in the next major.
    public string $DB_HYDRATION_MODE = 'legacy';

    // Database - Gateway Connection (Required in v3+)
    public string $DB_GATEWAY_URL;
    public string $DB_GATEWAY_PLATFORM;
    // Gateway v4 routing: both schema names are required.
    // DB_GATEWAY_SCHEMA_NAME     — main database schema (e.g. "main"). Always required.
    // DB_GATEWAY_TENANT_SCHEMA_NAME — tenant database schema (e.g. "tenant"). Required for multi-tenant platforms only.
    public string $DB_GATEWAY_SCHEMA_NAME;
    public ?string $DB_GATEWAY_TENANT_SCHEMA_NAME = null;
    public ?string $DB_GATEWAY_UUID = null;
    public ?string $DB_GATEWAY_ADMIN_TOKEN = null;
    // The platform's runtime token (ssdb_pt_...): /call and creating a tenant database.
    // Issued from the workstation (`php stone gateway:provision-token`); the application never mints it.
    public ?string $DB_GATEWAY_PLATFORM_TOKEN = null;
    // The platform's teardown-scope token (gateway 5.6+): only POST /teardown/database/remove for
    // this platform's tenant databases. Set it on a platform that closes accounts. The gateway
    // ADMIN token (DB_GATEWAY_ADMIN_TOKEN, workstation tooling only) must not be in an application's runtime .env.
    public ?string $DB_GATEWAY_TEARDOWN_TOKEN = null;
    public string $PLATFORM_ID = '';
    public string $SCHEMA_NAME = 'v1_0';
    public string $DATABASE_ID = 'main';
    public ?string $MAIN_SCHEMA_NAME = null;
    public ?string $TENANT_SCHEMA_NAME = null;

    public ?string $ZEPTOMAIL_BOUNCE_ADDRESS = null;
    public ?string $ZEPTOMAIL_SENDER_EMAIL = null;
    public ?string $ZEPTOMAIL_SENDER_NAME = null;
    public ?string $ZEPTOMAIL_SEND_MAIL_TOKEN = null;

    // Test-domain email routing (MailerFactory) — mirrors the platforms's central
    // auth service's provider routing. When a recipient's domain matches TEST_EMAIL_DOMAIN and
    // MAILPIT_SMTP_* is configured, MailerFactory routes the email to Mailpit
    // (plain SMTP, no auth/TLS) instead of the production provider (ZeptoMail),
    // so test-address mail is captured in Mailpit in dev — and, if you wire
    // MAILPIT_SMTP_* in prod too, in prod. The Mailpit path needs symfony/mailer
    // (a require-dev dependency), so it is a dev/test feature by default; a
    // prod --no-dev build without symfony/mailer simply falls back to ZeptoMail.
    public ?string $TEST_EMAIL_DOMAIN = null;
    public ?string $MAILPIT_SMTP_HOST = null;
    public ?string $MAILPIT_SMTP_PORT = null;

    public bool $EMAIL_VERIFICATION_ENABLED = true;

    // Audit trail (separate-audit-DB design, see StoneScriptPHP\Audit) -- opt-in
    // per platform. false (default): StoneScriptPHP\Audit\AuditRecorder::record()
    // is a complete no-op for every request -- zero gateway calls, zero
    // overhead. Turn this on only AFTER the gateway operator has provisioned
    // this platform's {platform}_audit database (POST /admin/audit/provision)
    // and set AUDIT_DATABASE_URL on the gateway -- enabling it before that
    // just means every mutating request logs a caught-and-swallowed gateway
    // error (see AuditRecorder's no-fake-success failure rule), not a crash,
    // but there is no point turning it on early.
    public bool $AUDIT_TRAIL_ENABLED = false;

    public ?string $CSRF_SECRET_KEY = null;
    public ?string $HCAPTCHA_SITE_KEY = null;
    public ?string $HCAPTCHA_SECRET_KEY = null;

    public string $JWT_PRIVATE_KEY_PATH = './keys/jwt-private.pem';
    public string $JWT_PUBLIC_KEY_PATH = './keys/jwt-public.pem';
    public ?string $JWT_PRIVATE_KEY_PASSPHRASE = null;
    // JWT_ISSUER: the 'iss' claim stamped on every JWT this platform mints.
    // MUST be set explicitly in .env (e.g. https://api.exampleapp.in).
    // Default is empty — RsaJwtHandler::generateToken() throws if empty.
    // The old default was 'example.com', removed because it silently produced
    // tokens with a placeholder issuer that worked locally but broke after
    // any issuer correction, creating hard-to-diagnose 401 errors.
    public string $JWT_ISSUER = '';
    public int $JWT_ACCESS_TOKEN_EXPIRY = 900;
    public int $JWT_REFRESH_TOKEN_EXPIRY = 15552000;

    // TTL (seconds) of the platform API token ("apiaccesstoken" — the token a
    // platform mints for its OWN routes via POST {prefix}/exchange or
    // /provision-tenant; historically called the "card" token). Previously
    // hardcoded to 3600 in ExternalAuthConfig with no env override; now
    // configurable so a platform (or a compressed test run) can shorten/lengthen
    // it without a code change. Default of 3600 is IDENTICAL to the old hardcoded
    // value, so leaving this unset changes nothing. An explicit `exchange_ttl`
    // option passed to ExternalAuthRoutes::register() still wins over this env var.
    public int $API_ACCESS_TOKEN_EXPIRY = 3600;

    // Authentication Mode (v2.2.0+) - Supports microservices architecture
    // Modes: 'builtin' (local RSA), 'external' (JWKS), 'hybrid' (validate external + issue own)
    public string $AUTH_MODE = 'builtin';
    // No default. AUTH_SERVICE_URL is only required in 'external'/'hybrid' AUTH_MODE
    // (see Application::buildJwtHandler / buildAuthRouteOptions and
    // ExternalAuthConfig::__construct, which throw a loud RuntimeException when this
    // is empty). The old default of 'http://localhost:3139' silently pointed every
    // platform that forgot to set this env var at loopback instead of the real auth
    // service, and the failure only surfaced as an opaque "Failed to connect to
    // localhost port 3139" deep in a curl call — not at boot, where it belongs.
    public string $AUTH_SERVICE_URL = '';

    // Issuer for JWT 'iss' claim validation (v3.6.0+).
    // In Docker: AUTH_SERVICE_URL = http://auth-container:3139 (container URL, for JWKS fetch)
    //            AUTH_ISSUER      = http://localhost:3139      (public URL stamped in JWT 'iss' claim)
    // Leave empty to fall back to AUTH_SERVICE_URL (single-host and local dev setups).
    public string $AUTH_ISSUER = '';

    // Platform identity sent to the auth service in every request (v3.6.0+).
    public string $PLATFORM_CODE = '';
    public ?string $EXTERNAL_AUTH_CLIENT_SECRET = null;

    // Tenancy. PLATFORM_CLIENT_ID / PLATFORM_CLIENT_SECRET are the platform credential written by
    // `php stone platform:register` (and PLATFORM_CLIENT_ID_NEXT / PLATFORM_CLIENT_SECRET_NEXT by
    // `platform:rotate-credential`). They are separate variables on purpose: EXTERNAL_AUTH_CLIENT_SECRET is the
    // legacy (14.x) X-Platform-Secret and is never written or replaced by the framework. PLATFORM_UUID is the
    // registered platform's uuid (the audience identity tokens must carry); it is NOT the legacy PLATFORM_ID, which
    // is the platform slug. LEGACY_TENANCY stays true (the legacy 14.x provisioning flow, unchanged) until a
    // platform is switched to the current flow by setting it to false.
    public ?string $PLATFORM_CLIENT_ID = null;
    public ?string $PLATFORM_CLIENT_SECRET = null;
    public string $PLATFORM_UUID = '';
    // The service's OWN credential towards the auth service (19.0.0): client id, private key file (mode 0600, readable by
    // the PHP user only) and the key's kid. When set, the shared secret above is not read and not sent.
    public ?string $SERVICE_CLIENT_ID = null;
    public ?string $SERVICE_KEY_FILE = null;
    public ?string $SERVICE_KEY_ID = null;
    public bool $LEGACY_TENANCY = true;

    public string $AUTH_COOKIE_DOMAIN = '';
    public ?bool $AUTH_COOKIE_SECURE = null;

    // No hardcoded guess here on purpose (was 'http://localhost:3000,http://localhost:4200'
    // — a generic default that happened to match nobody's real dev port and let CORS
    // silently, permanently fail for any platform that forgot to configure this).
    // Real default is computed in __construct() from src/config/allowed-origins.php
    // (if the app defines one), BEFORE the env-var override loop below runs — so an
    // explicit ALLOWED_ORIGINS env var still always wins. If neither is set, this
    // stays empty: CorsMiddleware then allows no origin at all (fail-closed), never
    // '*' — Access-Control-Allow-Credentials is always sent true, and browsers reject
    // (and it would be unsafe regardless of browser behavior) Access-Control-Allow-Origin:
    // * combined with credentials.
    public string $ALLOWED_ORIGINS = '';

    // Redis / cache (v4.1.0+) — typed so they flow through the central secret
    // resolution chain instead of Cache.php reading $_ENV directly.
    public string $REDIS_HOST = '127.0.0.1';
    public int $REDIS_PORT = 6379;
    public ?string $REDIS_USERNAME = null; // Redis ACL user; empty = Redis' `default` user
    public ?string $REDIS_PASSWORD = null;
    public int $REDIS_DATABASE = 0;
    public string $REDIS_PREFIX = 'stonescript:';
    public int $CACHE_DEFAULT_TTL = 3600;
    public bool $CACHE_ENABLED = true;

    /**
     * Config keys that MUST be present and non-empty for the framework to
     * boot WHEN DB_MODE=gateway (the default). A missing one fails fast at
     * construction time with a clear message rather than surfacing as a
     * silent runtime 500.
     *
     * Note: these are also covered by the typed properties above; they are
     * listed here so the boot-time validation is explicit and auditable.
     * DB_MODE=pgandroid has no eager entry here — its bridge is
     * host-provided and is validated lazily inside
     * Database::initConnection(), the same pattern DB_GATEWAY_SCHEMA_NAME
     * already uses for gateway mode (see Database.php).
     *
     * @var string[]
     */
    protected array $requiredSecrets = [
        'DB_GATEWAY_URL',
        'DB_GATEWAY_PLATFORM',
    ];

    /**
     * Raw resolved string values for every key that went through the
     * secret-resolution chain, keyed by the original (un-lowercased) name.
     * Populated for typed properties during construction, and lazily for
     * ad-hoc keys requested via secret(). Used by secret() so callers can
     * read secrets that are NOT declared as typed properties (e.g.
     * REDIS_PASSWORD historically, JWT_PRIVATE_KEY) through one path.
     *
     * @var array<string, ?string>
     */
    protected array $resolved = [];

    /** Validation failure from construction (see bootFailure()). */
    private ?\Throwable $bootFailure = null;

    protected function __construct()
    {
        // Break a real reentrancy hazard: get_instance() only assigns
        // self::$_instance AFTER `new static()` (this constructor) fully
        // returns. src/config/allowed-origins.php is `require`d further down,
        // and it's an app-owned file this class doesn't control the contents
        // of — if it ever called Env::get_instance() itself (not an
        // unreasonable thing for someone to try), self::$_instance would
        // still be null at that point, triggering a second `new static()`,
        // which would read allowed-origins.php again, which would call
        // get_instance() again — infinite recursion, hard crash at boot.
        // Assigning $this here, before any app-level file is read, means a
        // reentrant get_instance() call gets back this same (still
        // mid-construction) instance instead of recursing. Any property read
        // through that reentrant path before this constructor finishes will
        // see not-yet-fully-resolved values (class defaults / whatever has
        // been resolved so far) rather than final ones — an acceptable, far
        // safer tradeoff than a boot crash. allowed-origins.php should use
        // getenv() directly (like every real platform's copy already does)
        // rather than Env::get_instance(), precisely to avoid depending on
        // this partially-initialized window at all.
        self::$_instance = $this;

        // Load .env file if it exists. A MISSING .env is legitimate (env-only deployments:
        // Docker, systemd, PHP-FPM pool env[] - required keys are still enforced below).
        // A .env that EXISTS but cannot be read or parsed is a broken deployment and must
        // fail loudly: silently continuing would boot with class defaults only (builtin
        // auth, empty issuer, no gateway config) and ignore the operator's real settings.
        $env_file_path = ROOT_PATH . DIRECTORY_SEPARATOR . '.env';
        if (is_dir($env_file_path)) {
            // Typically a Docker bind-mount of a host file that did not exist (the daemon creates a
            // directory). There is no file to read: treat it as missing and rely on real environment
            // variables, but say so - the operator probably expected a file.
            error_log('[StoneScriptPHP] ' . $env_file_path . ' is a directory, not a file; ignoring it and using '
                . 'real environment variables only (check the volume/bind mount).');
        } elseif (file_exists($env_file_path)) {
            if (!is_readable($env_file_path)) {
                throw new ConfigurationException(
                    "Cannot read the environment file '{$env_file_path}' (it exists but this PHP process may not "
                    . 'read it). Fix its permissions/ownership so the PHP-FPM user can read it, or remove it and '
                    . 'provide every setting through real environment variables.'
                );
            }
            try {
                $dotenv = \Dotenv\Dotenv::createImmutable(ROOT_PATH);
                $dotenv->load();
            } catch (\Dotenv\Exception\ExceptionInterface $e) {
                // Map by exception class. Never forward Dotenv's own text: it quotes the offending line,
                // which may be a secret.
                $reason = match (true) {
                    $e instanceof \Dotenv\Exception\InvalidFileException => 'it is not valid dotenv syntax',
                    $e instanceof \Dotenv\Exception\InvalidPathException => 'it could not be read',
                    default => 'it could not be processed',
                };
                throw new ConfigurationException(
                    "The environment file '{$env_file_path}' could not be loaded ({$reason}). "
                    . 'Use "# comment" lines, KEY=value pairs, and quote values that contain spaces or special '
                    . 'characters. Check it with: php stone env:check'
                );
            }
        }

        // ALLOWED_ORIGINS base: src/config/allowed-origins.php, if the app defines
        // one — read BEFORE the env-var override loop below, so an explicit
        // ALLOWED_ORIGINS env var (set via docker-compose/.env/CLI/secret) always
        // wins over it, matching how every other typed property here already
        // resolves (env > default). This is the file every platform already gets
        // from the skeleton; it was previously scaffolded but never actually read
        // by the framework. Config file wins over the hardcoded class default
        // (now empty); env var wins over the config file.
        if (defined('CONFIG_PATH')) {
            $fileOrigins = $this->loadOriginsFromFile(CONFIG_PATH . 'allowed-origins.php');
            if ($fileOrigins !== null) {
                $this->ALLOWED_ORIGINS = $fileOrigins;
            }
        }

        // Use reflection to discover all public properties and override with env vars
        $reflection = new \ReflectionClass($this);
        $properties = $reflection->getProperties(\ReflectionProperty::IS_PUBLIC);

        foreach ($properties as $property) {
            $propName = $property->getName();

            // Resolve via the full chain:
            //   1. getenv(VAR) / $_ENV[VAR]           (existing behaviour)
            //   2. getenv(VAR_FILE) -> read that file (Docker secret convention)
            //   3. /run/secrets/<lowercase var>       (Docker Swarm default mount)
            // Tiers 2-3 read FILES inside the PHP worker, so they are immune to
            // PHP-FPM clear_env stripping bash-exported vars.
            $rawValue = $this->resolveRaw($propName);

            // Record the raw resolved value so secret() can serve it without
            // re-running the chain (and so ad-hoc, non-typed keys share the path).
            $this->resolved[$propName] = $rawValue;

            if ($rawValue !== null) {
                // Cast value based on property type
                $this->$propName = $this->castValue($rawValue, $property->getType());
            }
            // If nothing resolved, property keeps its default value
        }

        // Everything above loaded the configuration. Validation failures below leave a fully
        // resolved instance (CLI tools that need no gateway keep using it), but the failure is
        // REMEMBERED so serving code can refuse to run on it: see bootFailure().
        try {
            $this->validate();
        } catch (\Throwable $e) {
            $this->bootFailure = $e;
            throw $e;
        }
    }

    /**
     * The validation failure recorded when this process's Env was constructed, or null when the
     * configuration is valid. Application::run() refuses to serve while this is set, because
     * bootstrap.php swallows the constructor exception for the benefit of CLI tools - without
     * this the failure would be forgotten and the app would serve on an invalid configuration.
     */
    /**
     * Forget the Env singleton so the next get_instance() re-reads the environment. For test suites that
     * set their own environment variables after composer's autoload already built it from a developer's
     * real .env. Not for application code.
     *
     * @internal
     */
    public static function resetForTesting(): void
    {
        self::$_instance = null;
        \StoneScriptPHP\Auth\LocalSigningIdentity::resetDefault();
    }

    public static function bootFailure(): ?\Throwable
    {
        return self::$_instance?->bootFailure;
    }

    /**
     * The boot error for a DB_MODE value that is not a supported transport.
     * DB_MODE=direct (removed in 17.0) gets a message that names the replacement.
     */
    public static function dbModeError(string $mode): string
    {
        if (strtolower(trim($mode)) === 'direct') {
            return "DB_MODE=direct was removed in StoneScriptPHP 17.0: the framework no longer opens its own "
                . "PostgreSQL connection. Set DB_MODE=gateway (the default) and point DB_GATEWAY_URL / "
                . "DB_GATEWAY_PLATFORM at a StoneScriptDB gateway; every Database::fn() call goes through it. "
                . "See docs/upgrading/UPGRADE-17.md.";
        }
        return sprintf("Invalid DB_MODE '%s'. Must be one of: %s.", $mode, implode(', ', self::DB_MODES));
    }

    private function validate(): void
    {
        // DB_MODE selects the database transport (gateway | pgandroid).
        // Fail loud at boot on an unrecognized value — same discipline as
        // the required-secret checks below — instead of deferring to a
        // confusing failure deep inside Database::initConnection(). The
        // removed DB_MODE=direct gets its own message naming the replacement:
        // it must never fall back silently to another transport.
        if (!in_array($this->DB_MODE, self::DB_MODES, true)) {
            throw new Exception(self::dbModeError($this->DB_MODE));
        }

        // Validate required secrets/config are present and non-empty.
        // Fail fast at boot with a clear message instead of a silent runtime 500.
        // Only DB_MODE=gateway (the default) has eager requirements here —
        // pgandroid validates its own bridge lazily in
        // Database::initConnection() (see requiredSecrets docblock above).
        if ($this->DB_MODE === 'gateway') {
            foreach ($this->requiredSecrets as $required) {
                $value = $this->resolved[$required] ?? $this->resolveRaw($required);
                if ($value === null || trim($value) === '') {
                    throw new Exception(sprintf(
                        "Required configuration '%s' is missing or empty. "
                        . "Set the %s env var, the %s_FILE env var pointing at a file, "
                        . "or mount a Docker secret at /run/secrets/%s. "
                        . "(StoneScriptPHP v3+ uses gateway-only mode. Run: php stone setup)",
                        $required,
                        $required,
                        $required,
                        strtolower($required)
                    ));
                }
            }
        }
    }

    /**
     * Read an app-owned "list of strings" config file (e.g. allowed-origins.php)
     * and return it as a comma-joined string, or null if the file doesn't
     * exist / doesn't return a non-empty array. Extracted as its own method
     * (rather than inlined in __construct()) specifically so it's testable
     * against an arbitrary path — CONFIG_PATH is a global constant defined
     * once at bootstrap and can't be swapped per-test.
     *
     * The file is validated at the TOKEN level, BEFORE it is ever executed —
     * only a bare `return [...]` array-literal-of-strings shape is accepted.
     * This is not just a style rule: this method runs mid-Env::__construct()
     * (before get_instance() is safe to call reentrantly, before most of
     * Env's own properties are resolved), so any function/method call in
     * this file — Env::get_instance(), getenv(), array_merge(), anything —
     * runs in that same unsafe, partially-initialized window. Rejecting the
     * file at the token level means the code inside it is guaranteed to
     * never execute at all, not just "discouraged" by a comment.
     */
    protected function loadOriginsFromFile(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        $source = @file_get_contents($path);
        if ($source === false) {
            return null;
        }

        if (!$this->isPureArrayReturnSource($source)) {
            log_warning(
                "Env: '$path' is not a plain `return [...]` array of string literals — " .
                'ignoring it. Config files under src/config/ that Env reads at construction ' .
                'time must not call any function (including Env::get_instance() itself, ' .
                'getenv(), array_merge(), etc.) — this file is read before Env is safely ' .
                're-entrant. Falling back to the ALLOWED_ORIGINS env var / empty default.'
            );
            return null;
        }

        // Safe to execute now — validated above to contain nothing but a
        // literal array return.
        $origins = include $path;
        if (!is_array($origins) || empty($origins)) {
            return null;
        }

        return implode(',', $origins);
    }

    /**
     * Token-level check: $source must be nothing but an opening <?php tag,
     * optional comments/whitespace, and a single `return <array literal of
     * scalars>;` — no function/method calls, no `::`/`->`, no variables, no
     * `new`/`function`/`fn`/`include`/`require`/`static`. Deliberately
     * conservative (reject-by-default): anything this doesn't explicitly
     * recognize as safe array-literal syntax is rejected, not allowed
     * through.
     */
    private function isPureArrayReturnSource(string $source): bool
    {
        $tokens = @token_get_all($source);
        if ($tokens === false) {
            return false;
        }

        $forbiddenTokenIds = [
            T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_VARIABLE, T_FUNCTION, T_FN,
            T_NEW, T_STATIC, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE,
        ];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $forbiddenTokenIds[] = T_NULLSAFE_OBJECT_OPERATOR;
        }

        $lastBareword = null; // text of the most recent T_STRING, for the "name(" function-call check below

        foreach ($tokens as $token) {
            if (!is_array($token)) {
                // Single-character structural token: ( ) [ ] , ; - etc.
                if ($token === '(' && $lastBareword !== null && strtolower($lastBareword) !== 'array') {
                    return false; // bareword immediately followed by '(' and it isn't the `array(...)` literal form — a function call
                }
                $lastBareword = null;
                continue;
            }

            [$id, $text] = $token;

            if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
                continue;
            }

            if (in_array($id, $forbiddenTokenIds, true)) {
                return false;
            }

            if ($id === T_STRING) {
                $lastBareword = $text;
                continue;
            }

            $lastBareword = null;
        }

        return true;
    }

    /**
     * Resolve a config/secret value through the native chain. Returns the
     * raw (uncast) string, or null when nothing resolves.
     *
     * Priority order (mirrors the Rust auth service config.rs and the Docker
     * community standard):
     *   1. getenv(VAR) (non-empty)  OR  $_ENV[VAR]
     *   2. getenv(VAR . "_FILE") -> read the file at that path
     *   3. /run/secrets/<lowercase VAR> -> read the file
     */
    protected function resolveRaw(string $name): ?string
    {
        // Tier 1: direct env var (existing behaviour, unchanged).
        $envValue = getenv($name);
        if ($envValue === false && isset($_ENV[$name])) {
            $envValue = $_ENV[$name];
        }
        if ($envValue !== false && $envValue !== '') {
            return $envValue;
        }

        // Tier 2: <VAR>_FILE convention — explicit file path passed via env.
        $filePathEnv = getenv($name . '_FILE');
        if ($filePathEnv === false && isset($_ENV[$name . '_FILE'])) {
            $filePathEnv = $_ENV[$name . '_FILE'];
        }
        if ($filePathEnv !== false && $filePathEnv !== '' && is_file($filePathEnv) && is_readable($filePathEnv)) {
            $contents = @file_get_contents($filePathEnv);
            if ($contents !== false) {
                return $this->trimSecret($contents);
            }
        }

        // Tier 3: /run/secrets/<lowercase var> — Docker Swarm default mount.
        $secretPath = '/run/secrets/' . strtolower($name);
        if (is_file($secretPath) && is_readable($secretPath)) {
            $contents = @file_get_contents($secretPath);
            if ($contents !== false) {
                return $this->trimSecret($contents);
            }
        }

        // Tier 1 returned an empty string (env var explicitly set to "") —
        // preserve that as-is so callers can distinguish "" from "unset".
        if ($envValue === '') {
            return '';
        }

        return null;
    }

    /**
     * Trim a single trailing newline (and surrounding whitespace) from a
     * secret file's contents. Secret files commonly have a trailing newline
     * that would corrupt tokens/keys if not stripped.
     */
    private function trimSecret(string $value): string
    {
        return rtrim($value, "\r\n");
    }

    /**
     * Resolve a config/secret by name through the native chain
     * (env -> <NAME>_FILE -> /run/secrets/<name>).
     *
     * Prefer this over raw getenv()/$_ENV[]/$_SERVER[] for ANY config or
     * secret access — it reads /run/secrets/<name> and <NAME>_FILE natively
     * and is immune to PHP-FPM clear_env. Works for keys that are NOT declared
     * as typed Env properties (e.g. JWT_PRIVATE_KEY, REDIS_PASSWORD).
     *
     * @param string      $name    The config/secret variable name.
     * @param string|null $default Returned when nothing resolves.
     */
    public static function secret(string $name, ?string $default = null): ?string
    {
        $env = self::get_instance();

        // Serve a previously-resolved typed property value if we have it.
        if (array_key_exists($name, $env->resolved)) {
            $value = $env->resolved[$name];
            return $value ?? $default;
        }

        // Ad-hoc key (not a typed property): run the chain and memoize.
        $value = $env->resolveRaw($name);
        $env->resolved[$name] = $value;
        return $value ?? $default;
    }

    /**
     * Cast a string value from environment to the appropriate type
     */
    private function castValue(string $value, ?\ReflectionType $type)
    {
        if (!$type) {
            return $value;
        }

        $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'string';

        switch ($typeName) {
            case 'int':
                return (int) $value;
            case 'float':
                return (float) $value;
            case 'bool':
                $lower = strtolower(trim($value));
                return in_array($lower, ['true', '1', 'yes', 'on'], true);
            default:
                return $value;
        }
    }

    public static function get_instance(): static
    {
        if (!self::$_instance) {
            try {
                self::$_instance = new static();
            } catch (\Throwable $e) {
                // The constructor publishes $this as the singleton BEFORE it finishes (reentrancy guard).
                // If the CONFIGURATION could not be loaded (unreadable/unparseable .env), that object
                // holds class defaults only (AUTH_MODE=builtin, empty config); keeping it would make every
                // later get_instance() succeed on it and the failure would be silently forgotten, so drop it.
                // A later validation failure (missing required key) leaves a fully loaded instance whose
                // failure is recorded and exposed through bootFailure().
                if (self::bootFailure() === null) {
                    self::$_instance = null;
                }
                throw $e;
            }
        }

        return self::$_instance;
    }
}
