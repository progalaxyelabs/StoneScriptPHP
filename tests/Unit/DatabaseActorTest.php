<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use StoneScriptPHP\Auth\Actor;
use StoneScriptPHP\Auth\AuthenticatedUser;
use StoneScriptPHP\Database;
use StoneScriptPHP\Db\DbTransport;

/** Every database call carries a verified actor, first on the wire; nothing blank, zero or nil can be one. */
final class DatabaseActorTest extends TestCase
{
    private const A = '11111111-1111-4111-8111-111111111111';
    private const S = '22222222-2222-4222-8222-222222222222';

    /** @var string|false the bootstrap's value, put back after every test so other tests keep a public-reader actor */
    private string|false $publicReaderBefore = false;

    protected function setUp(): void
    {
        $this->publicReaderBefore = getenv('PUBLIC_READER_ACTOR_ID');
    }

    protected function tearDown(): void
    {
        Database::clearFakeMode();
        putenv($this->publicReaderBefore === false
            ? 'PUBLIC_READER_ACTOR_ID'
            : 'PUBLIC_READER_ACTOR_ID=' . $this->publicReaderBefore);
        $p = new ReflectionClass(Database::class);
        $p->getProperty('_instance')->setValue(null, null);
    }

    /** @return list<array{0:mixed}> */
    public static function notAnActor(): array
    {
        return [[null], [''], [' '], ['0'], [0], [false], [true], [[]], ['not-a-uuid'], ['00000000-0000-0000-0000-000000000000'], ['1111111111114111811111111111111']];
    }

    /** @dataProvider notAnActor */
    public function testNothingBlankZeroOrNilIsAnIdentityActor(mixed $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        Actor::identity($id);
    }

    /** @dataProvider notAnActor */
    public function testNothingBlankZeroOrNilIsAServiceActor(mixed $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        Actor::service($id);
    }

    public function testEveryActorCarriesExactlyOneOfThreeScopes(): void
    {
        self::assertSame('user', Actor::identity(self::A)->scope);
        self::assertSame('service', Actor::service(self::A)->scope);
        self::assertSame('system', Actor::system(self::A)->scope);
        putenv('PLATFORM_ACTOR_ID=' . self::S);
        self::assertSame('system', Actor::platform()->scope);
        putenv('PUBLIC_READER_ACTOR_ID=' . self::S);
        self::assertSame('service', Actor::publicReader()->scope);
    }

    public function testIdIsNormalisedToLowerCase(): void
    {
        self::assertSame(self::A, Actor::identity(strtoupper(self::A))->id);
    }

    public function testFromUserUsesTheVerifiedIdentityAsAUserScopeActor(): void
    {
        $a = Actor::fromUser(new AuthenticatedUser(user_id: self::A, role_id: 'cashier'));
        self::assertSame([self::A, 'user'], $a->wireParams());
        self::assertSame(Actor::KIND_IDENTITY, $a->kind);
    }

    public function testCurrentIsTheSignedInPersonOfThisRequest(): void
    {
        \StoneScriptPHP\Auth\AuthContext::setUser(new AuthenticatedUser(user_id: self::A, role_id: 'cashier'));
        try {
            self::assertSame([self::A, 'user'], Actor::current()->wireParams());
        } finally {
            \StoneScriptPHP\Auth\AuthContext::clear();
        }
    }

    public function testCurrentWithNobodySignedInRefusesAndNeverFallsBackToAService(): void
    {
        \StoneScriptPHP\Auth\AuthContext::clear();
        putenv('PUBLIC_READER_ACTOR_ID=' . self::S); // tearDown puts the bootstrap value back; a platform account exists too
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('actor_required');
        Actor::current();
    }

    public function testPublicReaderNeedsServerConfig(): void
    {
        putenv('PUBLIC_READER_ACTOR_ID');
        $this->expectException(InvalidArgumentException::class);
        Actor::publicReader();
    }

    public function testPublicReaderIsAServiceAccountNotNull(): void
    {
        putenv('PUBLIC_READER_ACTOR_ID=' . self::S);
        $a = Actor::publicReader();
        self::assertSame([self::S, 'service'], $a->wireParams());
        self::assertSame(Actor::KIND_PUBLIC_READER, $a->kind);
    }

    public function testActorIsARequiredArgumentOfEveryEntryPoint(): void
    {
        foreach (['fn', 'fnTyped', 'mutate', 'mutateTyped'] as $m) {
            $found = null;
            foreach ((new ReflectionMethod(Database::class, $m))->getParameters() as $p) {
                if ($p->getName() === 'actor') {
                    $found = $p;
                }
            }
            self::assertNotNull($found, "Database::$m has no actor parameter");
            self::assertFalse($found->isOptional(), "Database::$m: the actor must be mandatory");
            self::assertFalse($found->allowsNull(), "Database::$m: the actor must not be nullable");
        }
    }

    public function testActorGoesFirstOnTheWireAheadOfTheFunctionsOwnParams(): void
    {
        $recorder = new class implements DbTransport {
            public array $calls = [];
            public function callFunction(string $function_name, array $params): array
            {
                $this->calls[] = [$function_name, $params];
                return [];
            }
            public function isConnected(): bool
            {
                return true;
            }
        };
        $ref = new ReflectionClass(Database::class);
        $db = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('transport')->setValue($db, $recorder);
        $ref->getProperty('_instance')->setValue(null, $db);

        Database::fn('list_things', ['p1', 2], Actor::identity(self::A));
        Database::fn('run_job', [], Actor::system(self::S));

        self::assertSame(['list_things', [self::A, 'user', 'p1', 2]], $recorder->calls[0]);
        self::assertSame(['run_job', [self::S, 'system']], $recorder->calls[1]);
    }

    public function testFakeModeKeepsFunctionParamsAndRecordsWhoCalled(): void
    {
        $seen = null;
        Database::fake(['f' => function (array $p) use (&$seen) {
            $seen = $p;
            return [];
        }]);
        Database::fn('f', ['x'], Actor::service(self::S));
        self::assertSame(['x'], $seen);
        self::assertSame(self::S, Database::lastActor()?->id);
    }
}
