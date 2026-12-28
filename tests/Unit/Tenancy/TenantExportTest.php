<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit\Tenancy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\AuthContext;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\FileDownloadResponse;
use StoneScriptPHP\Http\ResponseEmitter;
use StoneScriptPHP\Tenancy\Export\TenantExportArchive;
use StoneScriptPHP\Tenancy\Export\TenantExportRoute;
use StoneScriptPHP\Tenancy\Export\TenantTableReader;
use StoneScriptPHP\Tests\Unit\CliProjectHarness;

/** "Download my data": the reader, the archive, the route's gates and the generator. SQL: tests/sql/run-tenant-export-sql.sh */
final class TenantExportTest extends TestCase
{
    private const TENANT = '11111111-1111-4111-8111-111111111111';
    private const OWNER = '22222222-2222-4222-8222-222222222222';

    /** @var list<array{0:string,1:array<int,mixed>}> */
    private array $calls = [];

    protected function tearDown(): void
    {
        AuthContext::clear();
    }

    private function signIn(): void
    {
        AuthContext::setUser(AuthenticatedUser::fromPayload(['identity_id' => self::OWNER, 'tenant_id' => self::TENANT]));
    }

    /** A fake database: two tables, `items` with 1001 rows so that it takes two pages. */
    private function database(array $start = ['o_export_id' => 7, 'o_retry_after' => 0], ?string $failOn = null, array $foreign = []): \Closure
    {
        return function (string $fn, array $args) use ($start, $failOn, $foreign): array {
            $this->calls[] = [$fn, $args];
            if ($fn === $failOn) {
                throw new \RuntimeException('database gone');
            }
            return match ($fn) {
                'framework_export_foreign_data' => $foreign,
                'framework_export_start' => [$start],
                'framework_export_finish' => [],
                'framework_export_tables' => [
                    ['o_table' => 'framework_audit_records', 'o_columns' => '[{"name":"id","type":"int8","scale":null}]'],
                    ['o_table' => 'items', 'o_columns' => [
                        ['name' => 'id', 'type' => 'int4', 'scale' => null],
                        ['name' => 'item_name', 'type' => 'text', 'scale' => null],
                        ['name' => 'balance', 'type' => 'numeric', 'scale' => 2],
                        ['name' => 'password_hash', 'type' => 'text', 'scale' => null],
                        ['name' => 'footprint', 'type' => 'text', 'scale' => null],
                        ['name' => 'api_key', 'type' => 'text', 'scale' => null],
                    ]],
                    ['o_table' => 'search_cache', 'o_columns' => '[{"name":"id","type":"int4","scale":null}]'],
                ],
                'framework_export_rows' => $this->page($args[1], $args[2]),
                default => throw new \LogicException($fn),
            };
        };
    }

    private function page(?string $after, int $limit): array
    {
        $from = $after === null ? 0 : (int) json_decode($after, true)['id'];
        $rows = [];
        for ($id = $from + 1; $id <= min($from + $limit, 1001); $id++) {
            $rows[] = [
                'o_row' => json_encode(['id' => (string) $id, 'item_name' => $id === 1 ? '=HYPERLINK("x")' : "Item $id", 'balance' => '-5.50', 'password_hash' => 'secret', 'footprint' => 'f', 'api_key' => 'k']),
                'o_key' => json_encode(['id' => $id]),
            ];
        }
        return $rows;
    }

    private function route(\Closure $db, bool $owner = true, ?string $routed = self::TENANT): TenantExportRoute
    {
        return new class ($db, $owner, $routed) extends TenantExportRoute {
            public function __construct(\Closure $db, private readonly bool $owner, private readonly ?string $routed)
            {
                parent::__construct($db);
            }

            protected function routedTenant(string $tenantId): ?string
            {
                return $this->routed;
            }

            protected function isOwner(string $identityId, string $tenantId): bool
            {
                return $this->owner;
            }

            protected function excludedTables(): array
            {
                return ['search_cache'];
            }

            protected function extraFiles(TenantExportArchive $archive): void
            {
                $archive->csv('summary.csv', [['key' => 'n', 'label' => 'Items']], [['n' => 1001]]);
            }

            protected function audit(int $exportId): void
            {
            }
        };
    }

    /** @return array<string,string> */
    private static function unzip(string $path): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        return $files;
    }

    public function test_owner_gets_every_table_without_secrets_and_a_manifest(): void
    {
        $this->signIn();
        $response = $this->route($this->database())->process();

        self::assertInstanceOf(FileDownloadResponse::class, $response);
        $files = self::unzip($response->path);
        self::assertSame(['all-data/items.csv', 'summary.csv', 'manifest.json'], array_keys($files));

        $lines = explode("\r\n", rtrim($files['all-data/items.csv']));
        self::assertSame("\xEF\xBB\xBFID,Item name,Balance,Footprint", $lines[0]);
        self::assertCount(1002, $lines, 'one header and 1001 rows across two pages');
        self::assertSame('1,"\'=HYPERLINK(""x"")",-5.50,f', $lines[1], 'formula guarded, negative number left a number');
        self::assertStringStartsWith('1001,', $lines[1001]);

        $manifest = json_decode($files['manifest.json'], true);
        self::assertSame(self::TENANT, $manifest['tenant_id']);
        self::assertNotEmpty($manifest['exported_at']);
        self::assertSame([['file' => 'all-data/items.csv', 'rows' => 1001], ['file' => 'summary.csv', 'rows' => 1]], $manifest['files']);

        $finish = end($this->calls);
        self::assertSame('framework_export_finish', $finish[0]);
        self::assertSame([7, 'completed', 2, 1002], array_slice($finish[1], 0, 4));
        unlink($response->path);
    }

    public function test_non_owner_is_refused_before_the_database_is_read(): void
    {
        $this->signIn();
        $response = $this->route($this->database(), owner: false)->process();

        self::assertSame(403, $response->httpStatusCode);
        self::assertSame([], $this->calls);
    }

    public function test_another_tenants_database_is_never_read(): void
    {
        $this->signIn();
        $other = '33333333-3333-4333-8333-333333333333';

        // the URL names another tenant (store_access routes there)
        $route = $this->route($this->database(), routed: $other);
        $route->tenantId = $other;
        self::assertSame(403, $route->process()->httpStatusCode);
        // the database calls go elsewhere, or to no tenant database at all
        self::assertSame(403, $this->route($this->database(), routed: $other)->process()->httpStatusCode);
        self::assertSame(403, $this->route($this->database(), routed: null)->process()->httpStatusCode);
        self::assertSame([], $this->calls);
    }

    public function test_credential_stores_and_secret_columns_are_left_out_and_listed(): void
    {
        $column = static fn (string $n): array => ['name' => $n, 'type' => 'text', 'scale' => null];
        $reader = new TenantTableReader(static fn (): array => [
            ['o_table' => 'api_keys', 'o_columns' => [$column('id')]],
            ['o_table' => 'auth_refresh_tokens', 'o_columns' => [$column('id')]],
            ['o_table' => 'webhook_subscriptions', 'o_columns' => array_map($column, [
                'id', 'access_key', 'signing_key', 'credentials', 'login_pin', 'reset_token', 'token_number', 'pin_code', 'notes',
            ])],
        ]);
        $tables = $reader->tables([], ['webhook_subscriptions.notes']);

        self::assertSame(['webhook_subscriptions'], array_column($tables, 'table'));
        self::assertSame(['id', 'token_number', 'pin_code'], array_column($tables[0]['columns'], 'key'));
        self::assertSame(['api_keys', 'auth_refresh_tokens'], $reader->leftOut()['tables']);
        self::assertContains('webhook_subscriptions.notes', $reader->leftOut()['columns']);
    }

    public function test_discard_after_finish_removes_the_zip(): void
    {
        $archive = new TenantExportArchive();
        $archive->file('a.txt', 'x');
        $path = $archive->finish([]);
        $archive->discard();
        self::assertFileDoesNotExist($path);
    }

    public function test_signed_out_is_refused(): void
    {
        self::assertSame(401, $this->route($this->database())->process()->httpStatusCode);
    }

    public function test_over_the_limit_answers_429_with_the_wait(): void
    {
        $this->signIn();
        $response = $this->route($this->database(['o_export_id' => null, 'o_retry_after' => 130]))->process();

        self::assertSame(429, $response->httpStatusCode);
        self::assertStringContainsString('3 minute', $response->message);
        self::assertSame(['framework_export_foreign_data', 'framework_export_start'], array_column($this->calls, 0));
    }

    public function test_a_shared_database_is_refused_even_when_routing_says_it_is_the_tenants(): void
    {
        $this->signIn();
        // route() overrides routedTenant() to answer the signed-in tenant, as a single-database install would
        $response = $this->route($this->database(foreign: [['o_table' => 'items']]))->process();

        self::assertSame(403, $response->httpStatusCode);
        self::assertSame(['framework_export_foreign_data'], array_column($this->calls, 0));
    }

    public function test_nothing_is_read_when_the_shared_database_check_cannot_run(): void
    {
        $this->signIn();
        $response = $this->route($this->database(failOn: 'framework_export_foreign_data'))->process();

        self::assertSame(500, $response->httpStatusCode);
        self::assertSame(['framework_export_foreign_data'], array_column($this->calls, 0));
    }

    public function test_encrypted_and_token_columns_are_secrets(): void
    {
        $secrets = [
            'rzp_webhook_enc', 'google_refresh_enc', 'access_token_encrypted', 'refresh_token_encrypted',
            'device_token_plain', 'token_sha256', 'container_ciphertext', 'totp_pending_enc', 'otp_code', 'passcode',
            'accessToken', 'session_token_id',
        ];
        $data = ['token_number', 'pin_code', 'encoding', 'shipping_note', 'account_key_number'];
        $reader = new TenantTableReader(static fn (): array => [['o_table' => 't', 'o_columns' => array_map(
            static fn (string $n): array => ['name' => $n, 'type' => 'text'],
            [...$secrets, ...$data],
        )]]);

        self::assertSame($data, array_column($reader->tables()[0]['columns'], 'key'));
    }

    /** @return iterable<string,array{string}> */
    public static function secretColumns(): iterable
    {
        foreach ([
            'mpin', 'tpin', 'pin_hash', 'mpin_hash', 'login_pin', 'user_pin', 'staff_pin', 'pinHash',
            'owner_pin', 'kiosk_pin', 'new_pin', 'customer_login_pin', 'loginPin', 'mpin_code', 'login_pin_code',
            'pwd', 'user_pwd', 'pass', 'pass_hash', 'smtp_pass', 'db_pass', 'smtpPass',
            'verification_code', 'reset_code', 'otp', 'otps', 'otp_code', 'otp_codes', 'OTPCode', 'login_otp', 'mfa_code',
            'mfa_codes', 'backup_code', 'backup_codes', 'backup_codes_hash', 'recovery_codes', 'code_hash',
            'hmac', 'hmac_key', 'request_hmac', 'secret', 'app_secret_value', 'client_secrets', 'razorpay_secret_live',
            'cookie', 'cookies', 'session_cookie', 'webhook_url', 'slack_webhook_url', 'webhook_urls', 'passkey',
            'store_pin', 'shop_pin', 'branch_pin', 'office_pin', 'site_pin', 'company_pin', 'business_pin', 'home_pin', 'current_pin',
            'main_store_pin', 'storePin', 'customer_pin', 'delivery_login_pin',
            'pw', 'pw_hash', 'pwhash', 'user_pw', 'pw_salt', 'jwt', 'user_jwt', 'totp', 'user_totp', 'totp_seed', 'wallet_seed',
            'security_answer', 'security_answer_1', 'ssh_key', 'sshkey', 'session_key', 'auth_key', 'authKey', 'magic_link',
            'reset_link', 'login_link', 'magiclink', 'upipin', 'upi_pin', 'customer_upipin', 'loginpin', 'loginpin_hash',
            'Login PIN', 'login-pin', 'Store PIN', 'user password', 'API Key', 'reset - code',
            '2FA Code', '2FA-Code', '2faCode', 'oauth_key', 'password_reset_link', 'login_link_url',
            'pin', 'PIN', 'pins', 'login_pins', 'staff_pins', 'store_pins', 'mpins', 'pin_hashes', 'pwds', 'pass_hashes', 'passcodes',
            'key_hash', 'key_hashes', 'token_hashes', 'code_hashes', 'salts', 'jwts', 'totps', 'totp_secret', 'login_pin_codes',
            'access_key', 'signing_keys', 'encryption_key', 'license_key', 'licence_key', 'license_keys', 'licenseKey',
            'credentials', 'tokens', 'passwords', 'auth_code', 'authorization_code', 'magic_code', 'code_verifier',
            'pass_code', 'Pass Code', 'pass_phrase', 'pass_key', 'pass_word', 'backup_codes_json', 'backup_code_1', 'backupCodes',
            'decryption_key', 'master_key', 'access_code', 'pin_hashed', 'pin_sha256', 'pin_digest', 'user__pin',
            'from_store_pin', 'registered_office_pin',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('secretColumns')]
    public function test_secret_column_is_left_out(string $name): void
    {
        self::assertSame(['id'], $this->exportedColumns(['id', $name]));
    }

    /** @return iterable<string,array{string}> */
    public static function dataColumns(): iterable
    {
        foreach ([
            'from_pin', 'to_pin', 'delivery_pin', 'delivery_pins', 'pin_code', 'pin_codes', 'pincode', 'store_address_pins',
            'license_number', 'driving_licence_no', 'image_hashes', 'author_code', 'pins_count',
            'compass_code', 'bypass_key_number', 'delivery__pin',
            'store_address_pin', 'branch_address_pin', 'current_address_pin', 'delivery_store_pin', 'billing_head_office_pin',
            'homeAddressPin', 'store_pincode', 'store_pin_code', 'fromPin', 'frompin', 'Delivery PIN', 'warehouse_pin',
            'seed_variety', 'pwa_enabled', 'author_key', 'link', 'linked_at', 'security_deposit', 'upi_id',
            'preset_link', 'login_linked_at', 'session_keywords', 'session_keynote',
            'customer_delivery_pin', 'consignee_pin', 'deliveryPin', 'customer_pin_code', 'shipping', 'pinned',
            'state_code', 'hsn_code', 'reason_code', 'codes', 'verification_status', 'verified_at', 'otp_verified',
            'pass_percent', 'passed', 'passport_number', 'compass', 'secretary_name', 'cookie_consent', 'website_url',
            'webhook_status', 'item_key', 'content_hash', 'session_id',
            'hashtags', 'passbook', 'device_id',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('dataColumns')]
    public function test_data_column_is_kept(string $name): void
    {
        self::assertSame(['id', $name], $this->exportedColumns(['id', $name]));
    }

    /** @param list<string> $names @return list<string> */
    private function exportedColumns(array $names): array
    {
        return array_column(self::readerOf(['t' => $names])->tables()[0]['columns'], 'key');
    }

    /** @param array<string,list<string>> $tables table => columns */
    private static function readerOf(array $tables): TenantTableReader
    {
        return new TenantTableReader(static fn (): array => array_map(
            static fn (string $table, array $columns): array => [
                'o_table' => $table,
                'o_columns' => array_map(static fn (string $n): array => ['name' => $n, 'type' => 'text'], $columns),
            ],
            array_keys($tables),
            $tables,
        ));
    }

    public function test_session_stores_and_key_value_settings_are_left_out(): void
    {
        $out = [
            'sessions' => ['id', 'payload'],
            'user_sessions' => ['id', 'ip_address'],
            'device_pairing_sessions' => ['id'],
            'session' => ['sid', 'sess'],
            'userSessions' => ['id'],
            'settings' => ['id', 'setting_key', 'setting_value'],
            'app_settings' => ['key', 'value'],
            'config' => ['config_key', 'config_value', 'note'],
            'mail_config' => ['name', 'value'],
            'site_settings' => ['key', 'value_json'],
            'configs' => ['key', 'val'],
        ];
        $kept = [
            // one typed column per setting: the column filter sees each name
            'store_settings' => ['id', 'store_name', 'invoice_prefix'],
            'product_attributes' => ['id', 'key', 'value'],
            'session_notes' => ['id', 'note'],
        ];
        $reader = self::readerOf($out + $kept);

        self::assertSame(array_keys($kept), array_column($reader->tables(), 'table'));
        self::assertSame(array_keys($out), $reader->leftOut()['tables']);
    }

    public function test_a_platform_can_keep_a_session_table_but_never_a_credential_store(): void
    {
        $reader = self::readerOf(['class_sessions' => ['id', 'topic', 'join_token'], 'api_keys' => ['id'], 'pos_sessions' => ['id']]);
        $tables = $reader->tables(['pos_sessions'], [], ['class_sessions', 'api_keys', 'pos_sessions']);

        self::assertSame(['class_sessions'], array_column($tables, 'table'));
        self::assertSame(['id', 'topic'], array_column($tables[0]['columns'], 'key'));
    }

    public function test_tables_named_after_credentials_are_left_out_whole(): void
    {
        $out = array_fill_keys([
            'refresh_tokens', 'personal_access_tokens', 'verification_tokens', 'email_verification_tokens', 'password_reset_tokens',
            'refreshTokens', 'user_credentials', 'credential', 'app_secrets', 'secretArchive', 'tokens', 'queue_tokens', 'DeviceToken',
            'user_api_keys', 'userApiKeys', 'mfa_backup_codes', 'otp_codes', 'otps', 'login_otp_requests', 'verification_codes',
            'magic_codes', 'access_codes', 'oauth_authorization_codes', 'password_history', 'passwordHistory',
            'auth_codes', 'oauth_auth_codes', 'oauth_codes', 'verify_codes', 'user_passwords', 'password_hashes',
            'password', 'user_password', 'passwords',
            'phone_verifications', 'email_verifications', 'mobile_verifications', 'one_time_codes', 'sms_codes', 'email_codes',
            'signin_codes', 'sign_in_codes', 'confirmation_codes', 'security_codes', 'passcodes', 'authentication_codes',
            'device_codes', 'oauth_device_codes', 'user_pins',
        ], ['id', 'key', 'code', 'hash']);
        $kept = array_fill_keys(
            ['secretaries', 'items', 'hsn_codes', 'discount_codes', 'api_key_usage', 'laptops', 'options_list', 'history',
                'author_codes', 'promo_codes', 'coupon_codes', 'zip_codes',
                'phone_codes', 'mobile_codes', 'country_phone_codes', 'pwd_categories', 'access_logs', 'access_levels', 'login_history'],
            ['id', 'key', 'code', 'hash'],
        );
        $reader = self::readerOf($out + $kept);

        self::assertSame(array_keys($kept), array_column($reader->tables(), 'table'));
        self::assertSame(array_keys($out), $reader->leftOut()['tables']);

        // a platform's own data comes back, a token store never does
        $back = array_column($reader->tables([], [], array_keys($out)), 'table');
        self::assertSame(
            [
                'user_credentials', 'credential', 'app_secrets', 'secretArchive', 'tokens', 'queue_tokens', 'DeviceToken',
                'user_api_keys', 'userApiKeys', 'mfa_backup_codes', 'otp_codes', 'otps', 'login_otp_requests', 'verification_codes',
                'magic_codes', 'access_codes', 'oauth_authorization_codes',
                'auth_codes', 'oauth_auth_codes', 'oauth_codes', 'verify_codes',
                'phone_verifications', 'email_verifications', 'mobile_verifications', 'one_time_codes', 'sms_codes', 'email_codes',
                'signin_codes', 'sign_in_codes', 'confirmation_codes', 'security_codes', 'passcodes', 'authentication_codes',
                'device_codes', 'oauth_device_codes', 'user_pins',
                ...array_keys($kept),
            ],
            $back,
        );
    }

    public function test_a_bare_hash_or_digest_column_is_dropped_and_can_be_brought_back(): void
    {
        $reader = self::readerOf(['users' => ['id', 'email', 'hash'], 'files' => ['id', 'digest']]);
        $tables = $reader->tables();
        self::assertSame(['id', 'email'], array_column($tables[0]['columns'], 'key'));
        self::assertSame(['id'], array_column($tables[1]['columns'], 'key'));
        $back = $reader->tables([], [], [], ['files.digest']);
        self::assertSame(['id', 'digest'], array_column($back[1]['columns'], 'key'));
    }

    public function test_included_columns_bring_back_only_what_the_name_rule_dropped(): void
    {
        $reader = self::readerOf([
            'orders' => ['id', 'customer_pin', 'login_pin', 'branch_pin'],
            'buyers' => ['id', 'customer_pin'],
            'refresh_tokens' => ['id', 'token'],
            'user_sessions' => ['id', 'session_token'],
            'class_sessions' => ['id', 'join_token'],
            'settings' => ['key', 'value', 'smtp_password'],
            'credentials' => ['name', 'secret_value'],
        ]);
        $tables = $reader->tables([], ['orders.branch_pin'], ['class_sessions', 'settings', 'refresh_tokens', 'credentials'], [
            'credentials.secret_value',
            'orders.customer_pin', 'orders.branch_pin', 'orders.id', 'orders.nope', 'refresh_tokens.token',
            'user_sessions.session_token', 'class_sessions.join_token', 'settings.smtp_password',
        ]);

        self::assertSame([
            'orders' => ['id', 'customer_pin'],
            'buyers' => ['id'],
            'class_sessions' => ['id', 'join_token'],
            'settings' => ['key', 'value'],
            'credentials' => ['name'],
        ], array_map(static fn (array $c): array => array_column($c, 'key'), array_column($tables, 'columns', 'table')));
        self::assertSame(['orders.customer_pin', 'class_sessions.join_token'], $reader->broughtBack());
        self::assertSame(
            ['orders.login_pin', 'orders.branch_pin', 'buyers.customer_pin', 'settings.smtp_password', 'credentials.secret_value'],
            $reader->leftOut()['columns'],
        );
        self::assertSame(['refresh_tokens', 'user_sessions'], $reader->leftOut()['tables']);
    }

    public function test_plain_data_dropped_by_name_comes_back_with_included_columns(): void
    {
        $reader = self::readerOf(['products' => ['id', 'product_master_key', 'boarding_pass_code', 'backup_codes_remaining', 'name']]);
        self::assertSame(['id', 'name'], array_column($reader->tables()[0]['columns'], 'key'));

        $back = ['products.product_master_key', 'products.boarding_pass_code', 'products.backup_codes_remaining'];
        $tables = $reader->tables([], [], [], $back);
        self::assertSame(
            ['id', 'product_master_key', 'boarding_pass_code', 'backup_codes_remaining', 'name'],
            array_column($tables[0]['columns'], 'key'),
        );
        self::assertSame($back, $reader->broughtBack());
    }

    public function test_the_included_columns_hook_reaches_the_file_and_the_preview(): void
    {
        $this->signIn();
        $route = new class ($this->database()) extends TenantExportRoute {
            protected function isOwner(string $identityId, string $tenantId): bool
            {
                return true;
            }

            protected function routedTenant(string $tenantId): ?string
            {
                return $tenantId;
            }

            protected function includedColumns(): array
            {
                return ['items.api_key', 'items.item_name', 'framework_audit_records.id'];
            }

            protected function audit(int $exportId): void
            {
            }
        };
        self::assertSame(['items.item_name', 'framework_audit_records.id'], $route->preview()['unmatched']);

        $response = $route->process();
        self::assertInstanceOf(FileDownloadResponse::class, $response);
        $files = self::unzip($response->path);
        unlink($response->path);
        $lines = explode("\r\n", $files['all-data/items.csv']);
        self::assertSame("\xEF\xBB\xBFID,Item name,Balance,Footprint,Api key", $lines[0]);
        self::assertStringEndsWith(',f,k', $lines[1]);
        self::assertSame(['items.password_hash'], json_decode($files['manifest.json'], true)['left_out']['columns']);
    }

    public function test_preview_reads_no_row_and_reports_hook_names_without_effect(): void
    {
        $route = new class ($this->database()) extends TenantExportRoute {
            protected function excludedTables(): array
            {
                return ['search_cache', 'serach_index'];
            }

            protected function excludedColumns(): array
            {
                return ['items.footprint', 'items.nope', 'search_cache.id'];
            }

            protected function includedTables(): array
            {
                return ['class_sessions'];
            }
        };
        $preview = $route->preview();

        self::assertSame(['id', 'item_name', 'balance'], array_column($preview['tables'][0]['columns'], 'key'));
        self::assertSame(['framework_audit_records', 'search_cache'], $preview['left_out']['tables']);
        self::assertSame(['items.password_hash', 'items.footprint', 'items.api_key'], $preview['left_out']['columns']);
        self::assertSame(['serach_index', 'items.nope', 'class_sessions'], $preview['unmatched']);
        self::assertSame(['framework_export_tables'], array_column($this->calls, 0));
    }

    public function test_preview_command(): void
    {
        $project = new CliProjectHarness();
        try {
            $autoload = $project->dir . '/vendor/autoload.php';
            $rows = [
                ['o_table' => 'items', 'o_columns' => '[{"name":"id","type":"int4"},{"name":"mpin","type":"text"},{"name":"notes","type":"text"}]'],
                ['o_table' => 'sessions', 'o_columns' => '[{"name":"id","type":"int4"}]'],
            ];
            file_put_contents($autoload, (string) file_get_contents($autoload)
                . 'putenv(' . var_export('PLATFORM_ACTOR_ID=' . getenv('PLATFORM_ACTOR_ID'), true) . ");\n"   // the CLI runs as the platform service account
                . '\StoneScriptPHP\Database::fake(["framework_export_tables" => ' . var_export($rows, true) . "]);\n"
                . 'class AppExport extends \StoneScriptPHP\Tenancy\Export\TenantExportRoute {'
                . ' protected function excludedColumns(): array { return ["items.notes"]; } }' . "\n"
                . 'class TypoExport extends \StoneScriptPHP\Tenancy\Export\TenantExportRoute {'
                . ' protected function excludedTables(): array { return ["itms"]; } }' . "\n");

            [$status, $out] = $project->stone(['tenant-export:preview']);
            self::assertSame(0, $status, $out);
            self::assertStringContainsString("EXPORTED: 1 table(s)\n  items: id, notes\n", $out);
            self::assertStringContainsString("LEFT OUT: 1 tables\n  sessions\n", $out);
            self::assertStringContainsString("LEFT OUT: 1 columns\n  items.mpin\n", $out);

            [$status, $out] = $project->stone(['tenant-export:preview', '--route=AppExport']);
            self::assertSame(0, $status, $out);
            self::assertStringContainsString("  items: id\n", $out);

            [$status, $out] = $project->stone(['tenant-export:preview', '--route=TypoExport']);
            self::assertSame(1, $status);
            self::assertStringContainsString('no effect here: itms', $out);

            self::assertSame(1, $project->stone(['tenant-export:preview', '--route=stdClass'])[0]);
            self::assertSame(1, $project->stone(['tenant-export:preview', '--rout=x'])[0]);

            $project->write('src/postgresql/tenant/postgresql/tables/things.pgsql', '');
            [$status, $out] = $project->stone(['tenant-export:preview']);
            self::assertSame(1, $status);
            self::assertStringContainsString('--tenant=<uuid> is required', $out);
            [$status, $out] = $project->stone(['tenant-export:preview', '--tenant=' . self::TENANT]);
            self::assertSame(0, $status, $out);
            self::assertStringContainsString('for tenant ' . self::TENANT, $out);
        } finally {
            $project->cleanup();
        }
    }

    public function test_missing_zip_extension_is_a_500_that_names_it_and_uses_up_no_download(): void
    {
        $this->signIn();
        $route = new class ($this->database()) extends TenantExportRoute {
            protected function isOwner(string $identityId, string $tenantId): bool
            {
                return true;
            }

            protected function routedTenant(string $tenantId): ?string
            {
                return $tenantId;
            }

            protected function zipInstalled(): bool
            {
                return false;
            }
        };
        $dir = sys_get_temp_dir() . '/ssp-log-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $previous = getenv('STONESCRIPTPHP_LOG_DIR');
        putenv("STONESCRIPTPHP_LOG_DIR=$dir");
        try {
            $response = $route->process();
            $logged = implode('', array_map(file_get_contents(...), glob("$dir/*") ?: []));
        } finally {
            putenv('STONESCRIPTPHP_LOG_DIR' . ($previous === false ? '' : "=$previous"));
            exec('rm -rf ' . escapeshellarg($dir));
        }

        self::assertSame(500, $response->httpStatusCode);
        self::assertStringNotContainsString('zip', $response->message);
        self::assertStringContainsString('ext-zip (ZipArchive) is not installed', $logged);
        self::assertSame([], $this->calls);
    }

    public function test_the_dead_run_window_follows_the_time_limit(): void
    {
        $this->signIn();
        foreach ([300 => 600, 1200 => 2400, 0 => 21600] as $limit => $window) {
            $this->calls = [];
            $route = new class ($this->database(['o_export_id' => null]), $limit) extends TenantExportRoute {
                public function __construct(\Closure $db, private readonly int $limit)
                {
                    parent::__construct($db);
                }

                protected function isOwner(string $identityId, string $tenantId): bool
                {
                    return true;
                }

                protected function routedTenant(string $tenantId): ?string
                {
                    return $tenantId;
                }

                protected function timeLimitSeconds(): int
                {
                    return $this->limit;
                }
            };
            self::assertSame(429, $route->process()->httpStatusCode);
            self::assertSame([self::OWNER, 5, $window], $this->calls[1][1]);
        }
        set_time_limit(0);
    }

    public function test_files_of_a_killed_worker_are_removed_on_entry_even_when_the_request_is_refused(): void
    {
        $old = (string) tempnam(sys_get_temp_dir(), 'ssp_export_');
        $live = (string) tempnam(sys_get_temp_dir(), 'ssp_export_');
        touch($old, time() - 6 * 3600 - 60);
        touch($live, time() - 5 * 3600);
        try {
            self::assertSame(401, $this->route($this->database())->process()->httpStatusCode);
            self::assertFileDoesNotExist($old);
            self::assertFileExists($live);
        } finally {
            @unlink($live);
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function fatals(): iterable
    {
        yield 'memory' => ['$a = []; while (true) { $a[] = str_repeat("x", 100000); }', 'Allowed memory size'];
        yield 'time limit' => ['while (true) { md5("x"); }', 'Maximum execution time'];
    }

    /** In a process of its own, with the framework's own fatal handler installed as in a running app. */
    #[DataProvider('fatals')]
    public function test_a_fatal_marks_the_download_failed_and_leaves_no_file(string $body, string $error): void
    {
        $dir = sys_get_temp_dir() . '/ssp-fatal-' . bin2hex(random_bytes(6));
        mkdir($dir . '/tmp', 0700, true);
        $script = '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
            use StoneScriptPHP\Tenancy\Export\{TenantExportArchive, TenantExportRoute};
            StoneScriptPHP\ExceptionHandler::getInstance()->register();
            StoneScriptPHP\Auth\AuthContext::setUser(StoneScriptPHP\Auth\AuthenticatedUser::fromPayload(
                ["identity_id" => "' . self::OWNER . '", "tenant_id" => "' . self::TENANT . '"]));
            final class R extends TenantExportRoute {
                protected function isOwner(string $i, string $t): bool { return true; }
                protected function routedTenant(string $t): ?string { return $t; }
                protected function timeLimitSeconds(): int { return 1; }
                protected function extraFiles(TenantExportArchive $archive): void {
                    $archive->csv("a.csv", [["key" => "n", "label" => "N"]], [["n" => 1]]);
                    file_put_contents(' . var_export("$dir/before", true) . ', count(glob(sys_get_temp_dir() . "/ssp_export_*")));
                    ' . $body . '
                }
            }
            (new R(function (string $fn, array $args): array {
                file_put_contents(' . var_export("$dir/calls", true) . ', json_encode([$fn, $args]) . "\n", FILE_APPEND);
                return $fn === "framework_export_start" ? [["o_export_id" => 7]] : [];
            }))->process();';
        file_put_contents("$dir/run.php", $script);
        try {
            $proc = proc_open(
                [PHP_BINARY, '-d', 'memory_limit=64M', '-d', "sys_temp_dir=$dir/tmp", '-d', 'display_errors=stderr', "$dir/run.php"],
                [1 => ['pipe', 'w'], 2 => ['file', "$dir/err", 'w']],
                $pipes,
                $dir,
            );
            stream_get_contents($pipes[1]);
            proc_close($proc);

            self::assertStringContainsString($error, (string) file_get_contents("$dir/err"));
            self::assertSame('2', file_get_contents("$dir/before"), 'files existed when the fatal struck');
            $calls = explode("\n", trim((string) file_get_contents("$dir/calls")));
            self::assertSame('["framework_export_finish",[7,"failed",0,0,0]]', end($calls));
            self::assertCount(4, $calls);
            self::assertSame([], glob("$dir/tmp/ssp_export_*"));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_numbers_of_any_precision_are_written_exactly(): void
    {
        $values = ['n' => '-5.5', 'long' => '-12345678901234567890.000123', 'tiny' => '-1e-07', 'count' => '-3', 'nan' => 'NaN', 'note' => '-cmd'];
        $types = ['n' => 'numeric', 'long' => 'numeric', 'tiny' => 'float8', 'count' => 'int8', 'nan' => 'numeric', 'note' => 'text'];
        $reader = new TenantTableReader(static fn (string $fn): array => $fn === 'framework_export_tables'
            ? [['o_table' => 't', 'o_columns' => array_map(static fn (string $n, string $t): array => ['name' => $n, 'type' => $t], array_keys($types), $types)]]
            : [['o_row' => json_encode($values), 'o_key' => '{"id":"1"}']]);
        $table = $reader->tables()[0];
        $archive = new TenantExportArchive();
        $archive->csv('t.csv', $table['columns'], $reader->rows('t', $table['columns']));
        $path = $archive->finish([]);

        self::assertSame("-5.5,-12345678901234567890.000123,-1e-07,-3,NaN,'-cmd", explode("\r\n", self::unzip($path)['t.csv'])[1]);
        unlink($path);
    }

    public function test_a_failure_is_recorded_and_leaves_no_temporary_file(): void
    {
        $this->signIn();
        $before = glob(sys_get_temp_dir() . '/ssp_export_*');
        $response = $this->route($this->database(failOn: 'framework_export_rows'))->process();

        self::assertSame(500, $response->httpStatusCode);
        self::assertSame([7, 'failed', 0, 0, 0], end($this->calls)[1]);
        self::assertSame($before, glob(sys_get_temp_dir() . '/ssp_export_*'));
    }

    public function test_the_response_is_a_download(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 't');
        file_put_contents($path, 'PK12345');
        $rendered = ResponseEmitter::render(new FileDownloadResponse($path, "my data\r\n.zip", 'application/zip'), 'GET');

        self::assertSame(200, $rendered['status']);
        self::assertSame('application/zip', $rendered['headers']['Content-Type']);
        self::assertSame('7', $rendered['headers']['Content-Length']);
        self::assertSame('attachment; filename="my-data-.zip"', $rendered['headers']['Content-Disposition']);
        self::assertSame('', $rendered['body']);

        ob_start();
        ob_start();
        ResponseEmitter::emit(new FileDownloadResponse($path, 'a.zip'), 'GET');
        ob_end_clean();
        self::assertSame('PK12345', ob_get_clean());
        self::assertFileDoesNotExist($path);
    }

    public function test_two_files_cannot_share_a_name(): void
    {
        $archive = new TenantExportArchive();
        $archive->file('a.pdf', 'x');
        try {
            $this->expectException(\InvalidArgumentException::class);
            $archive->file('a.pdf', 'y');
        } finally {
            $archive->discard();
        }
    }

    public function test_labels(): void
    {
        self::assertSame('Customer ID', TenantTableReader::label('customer_id'));
        self::assertSame('GSTIN', TenantTableReader::label('gstin'));
    }

    public function test_generator_writes_into_the_tenant_schema_and_keeps_existing_files(): void
    {
        $project = new CliProjectHarness();
        try {
            $project->write('src/postgresql/tenant/postgresql/tables/things.pgsql', "CREATE TABLE things (id INT PRIMARY KEY);\n");
            [$status, $out] = $project->stone(['generate', 'tenant-export']);
            self::assertSame(0, $status, $out);
            $base = $project->dir . '/src/postgresql/tenant/postgresql';
            self::assertFileExists("$base/tables/framework_data_exports.pgsql");
            foreach (['start', 'finish', 'tables', 'rows', 'foreign_data'] as $name) {
                self::assertFileExists("$base/functions/framework_export_$name.pgsql");
            }

            file_put_contents("$base/functions/framework_export_rows.pgsql", "-- Framework data download: old\n");
            [, $out] = $project->stone(['generate', 'tenant-export']);
            self::assertStringContainsString('Skipped', $out);
            self::assertSame("-- Framework data download: old\n", file_get_contents("$base/functions/framework_export_rows.pgsql"));
            $project->stone(['generate', 'tenant-export', '--update']);
            self::assertStringContainsString('CREATE OR REPLACE FUNCTION', (string) file_get_contents("$base/functions/framework_export_rows.pgsql"));
        } finally {
            $project->cleanup();
        }
    }
}
