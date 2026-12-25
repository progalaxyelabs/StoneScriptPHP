<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Auth\BuiltinOAuth\AccountQuestion;
use StoneScriptPHP\Auth\BuiltinOAuth\GoogleOAuthAccountResolver;
use StoneScriptPHP\Auth\BuiltinOAuth\GoogleOAuthCallbackRoute;
use StoneScriptPHP\Auth\BuiltinOAuth\GoogleOAuthInitiateRoute;
use StoneScriptPHP\Auth\BuiltinOAuth\GoogleOAuthRoutes;
use StoneScriptPHP\Auth\BuiltinOAuth\GoogleOAuthUserResolver;
use StoneScriptPHP\Auth\JwtHandlerInterface;
use StoneScriptPHP\RedirectResponse;
use StoneScriptPHP\Routing\Router;
use StoneScriptPHP\Support\DeprecationNotice;

/** Login never creates an account; Register never signs in to an existing one. */
final class OAuthLoginRegisterTest extends TestCase
{
    private const PROFILE = [
        'sub' => 'g-1', 'email' => 'ann@example.com', 'email_verified' => true, 'name' => 'Ann Lee', 'picture' => null,
    ];

    protected function setUp(): void
    {
        $_SERVER['HTTP_HOST'] = 'api.example.test';
        $_SERVER['HTTPS'] = 'on';
        unset($_SERVER['HTTP_REFERER']);
        DeprecationNotice::reset(false);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['HTTPS']);
        DeprecationNotice::reset();
    }

    /** @return array<string,array{string,bool,string,int}> intent, account exists, answer, accounts afterwards */
    public static function rows(): array
    {
        return [
            'login, no account' => ['signin', false, 'no_account_here', 0],
            'login, account' => ['signin', true, 'oauth_success', 1],
            'register, no account' => ['signup', false, 'oauth_success', 1],
            'register, account' => ['signup', true, 'account_exists_here', 1],
            'unknown intent is a login' => ['SIGNUP', false, 'no_account_here', 0],
            'no intent is a login' => ['', false, 'no_account_here', 0],
        ];
    }

    #[DataProvider('rows')]
    public function testTheScreenDecides(string $intent, bool $exists, string $answer, int $accounts): void
    {
        $resolver = $this->resolver($exists);
        $jwt = $this->jwt();
        $route = new GoogleOAuthCallbackRoute('cid', 'sec', 'https://x/cb', $jwt, $resolver);

        $data = $this->posted($this->quietly(fn () => $route->withIntent($intent)->resolveAndMintTokens(self::PROFILE))->html);

        $this->assertCount($accounts, $resolver->accounts);
        if ($answer === 'oauth_success') {
            $this->assertSame('oauth_success', $data['type']);
            $this->assertNotEmpty($data['access_token']);
            return;
        }
        $this->assertSame('oauth_error', $data['type']);
        $this->assertSame($answer, $data['error']);
        $this->assertSame(0, $jwt->minted, 'a refusal mints nothing');
        $this->assertArrayNotHasKey('access_token', $data);
        $this->assertArrayNotHasKey('refresh_token', $data);
        $this->assertArrayNotHasKey('user', $data);
    }

    public function testRefusalsAskThePlainQuestion(): void
    {
        $ask = function (string $intent, bool $exists): array {
            $route = new GoogleOAuthCallbackRoute('cid', 'sec', 'https://x/cb', $this->jwt(), $this->resolver($exists));
            return $this->posted($route->withIntent($intent)->resolveAndMintTokens(self::PROFILE)->html);
        };

        $login = $ask('signin', false);
        $this->assertSame("You don't have an account here. Are you trying to register?", $login['message']);
        $this->assertSame(['email' => 'ann@example.com', 'display_name' => 'Ann Lee'], $login['verified_profile']);

        $register = $ask('signup', true);
        $this->assertSame('You already have an account here. Are you trying to log in?', $register['message']);
        $this->assertArrayNotHasKey('verified_profile', $register);
    }

    public function testAnAppWithItsOwnCallbackGetsTheSameRule(): void
    {
        $this->assertSame('ann@example.com', AccountQuestion::resolve($this->resolver(false), 'signup', self::PROFILE)['email']);
        $this->expectException(AccountQuestion::class);
        AccountQuestion::resolve($this->resolver(false), 'signin', self::PROFILE);
    }

    public function testInitiateSignsTheIntentIntoTheState(): void
    {
        foreach (['signup' => 'signup', 'signin' => 'signin', '' => 'signin', 'admin' => 'signin'] as $sent => $signed) {
            $jwt = $this->jwt();
            $route = new GoogleOAuthInitiateRoute('cid', 'sec', 'https://x/cb', $jwt);
            $this->assertArrayHasKey('intent', $route->validation_rules(), 'the router only fills declared inputs');
            $route->intent = (string) $sent;
            $this->assertInstanceOf(RedirectResponse::class, $route->process());
            $this->assertSame($signed, $jwt->last['intent']);
        }
    }

    public function testRoutesTakeEitherResolverAndNameTheOldOne(): void
    {
        $register = fn (object $resolver) => $this->notices(fn () => GoogleOAuthRoutes::register(new Router(), [
            'client_id' => 'cid', 'client_secret' => 'sec', 'redirect_uri' => 'https://x/cb',
            'jwt_handler' => $this->jwt(), 'user_resolver' => $resolver,
        ]));

        $this->assertSame([], $register($this->resolver(false)));

        $old = $register(new class implements GoogleOAuthUserResolver {
            public function resolve(array $profile): array
            {
                return [];
            }
        });
        $this->assertCount(1, $old);
        $this->assertStringContainsString('GoogleOAuthAccountResolver', $old[0]);
    }

    /** @return array<string,mixed> what the page posts to the opener */
    private function posted(string $html): array
    {
        $this->assertSame(1, preg_match('/var data = (\{.*\});/', $html, $m));
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** Runs $f without the (expected) "refresh token is not persisted" notice. */
    private function quietly(callable $f): mixed
    {
        $out = null;
        $this->notices(function () use ($f, &$out): void {
            $out = $f();
        });
        return $out;
    }

    /** @return string[] the deprecation notices $f raised */
    private function notices(callable $f): array
    {
        $seen = [];
        set_error_handler(static function (int $no, string $msg) use (&$seen): bool {
            $seen[] = $msg;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $f();
        } finally {
            restore_error_handler();
        }
        return $seen;
    }

    private function resolver(bool $exists): GoogleOAuthAccountResolver
    {
        $r = new class implements GoogleOAuthAccountResolver {
            /** @var array<string,array<string,mixed>> */
            public array $accounts = [];

            public function find(array $profile): ?array
            {
                return $this->accounts[$profile['email']] ?? null;
            }

            public function create(array $profile): ?array
            {
                if (isset($this->accounts[$profile['email']])) {
                    return null;
                }
                return $this->accounts[$profile['email']] = [
                    'user_id' => 1, 'email' => $profile['email'], 'display_name' => $profile['name'],
                ];
            }
        };
        if ($exists) {
            $r->create(self::PROFILE);
        }
        return $r;
    }

    private function jwt(): JwtHandlerInterface
    {
        return new class implements JwtHandlerInterface {
            public int $minted = 0;
            /** @var array<string,mixed> */
            public array $last = [];

            public function generateToken(array $payload, int $expiryDays = 30, string $type = 'access'): string
            {
                $this->minted++;
                $this->last = $payload;
                return $type . '-token';
            }

            public function verifyToken(string $token): array|false
            {
                return $this->last !== [] ? $this->last : false;
            }
        };
    }
}
