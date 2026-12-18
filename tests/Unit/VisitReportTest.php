<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Analytics\VisitReport;

final class VisitReportTest extends TestCase
{
    public function testKeepsKnownFieldsOfTheRightType(): void
    {
        $r = VisitReport::clean([
            'model' => 'Pixel 8', 'platform' => 'Android', 'platform_version' => '15.0.0', 'mobile' => true,
            'sw' => 412, 'sh' => 915, 'dpr' => 2.625, 'persisted' => false, 'session' => 'refresh_only',
            'display_mode' => 'standalone', 'nav_type' => 'back_forward', 'discarded' => true, 'ls_seen_before' => false,
        ]);
        $this->assertSame('Pixel 8', $r['model']);
        $this->assertSame(412, $r['sw']);
        $this->assertSame(2.63, $r['dpr']);
        $this->assertFalse($r['persisted']);
        $this->assertTrue($r['mobile']);
        $this->assertSame('refresh_only', $r['session']);
        $this->assertFalse($r['ls_seen_before']);
    }

    public function testAcceptsJsonTextAsWellAsAnArray(): void
    {
        $this->assertSame(['model' => 'X'], VisitReport::clean('{"model":"X","email":"a@b.c"}'));
    }

    public function testDropsEveryUnknownKeySoNoPersonalDataCanRideAlong(): void
    {
        $r = VisitReport::clean([
            'model' => 'X', 'email' => 'a@b.c', 'token' => 'eyJabc', 'phone' => '9848012345', 'name' => 'Ravi', 'location' => '17.4,78.4',
        ]);
        $this->assertSame(['model' => 'X'], $r);
    }

    public function testRejectsWrongTypesRangesAndUnlistedEnumValues(): void
    {
        $r = VisitReport::clean([
            'sw' => 'wide', 'sh' => -5, 'vw' => 999999, 'dpr' => 99, 'mobile' => 'yes', 'persisted' => 1,
            'session' => 'eyJhbGciOi.secret.token', 'display_mode' => 'weird', 'nav_type' => ['x'], 'model' => ['a'],
        ]);
        $this->assertSame([], $r);
    }

    public function testStripsMarkupAndControlCharactersAndCutsLongText(): void
    {
        $r = VisitReport::clean(['model' => "<script>alert(1)</script>\x00Pixel\n8", 'brands' => str_repeat('a', 500)]);
        $this->assertSame('scriptalert(1)/scriptPixel8', $r['model']);
        $this->assertSame(120, mb_strlen($r['brands']));
    }

    public function testNotAnObjectOrTooBigOrEmptyGivesNothing(): void
    {
        $this->assertSame([], VisitReport::clean(null));
        $this->assertSame([], VisitReport::clean(''));
        $this->assertSame([], VisitReport::clean('not json'));
        $this->assertSame([], VisitReport::clean('[1,2,3]'));
        $this->assertSame([], VisitReport::clean([1, 2, 3]));
        $this->assertSame([], VisitReport::clean('"text"'));
        $this->assertSame([], VisitReport::clean(['model' => str_repeat('a', VisitReport::MAX_JSON)]));
    }

    public function testRoutesKeepScreensAndRedactTokenLookingSegments(): void
    {
        $this->assertSame('/auth/login', VisitReport::route('/auth/login'));
        $this->assertSame('/auth/login', VisitReport::route('#/auth/login?next=/home'));
        $this->assertSame('/', VisitReport::route(''));
        $this->assertSame('/reset/:x', VisitReport::route('/reset/9f3a1c7e5b2d4a60'));
        $this->assertSame('/invite/:x', VisitReport::route('#/invite/AbCdEfGhIjKlMnOpQrSt'));
        $this->assertSame('/lr/:x', VisitReport::route('/lr/42'));
        $this->assertSame('/a/b/c', VisitReport::route('/a/b/c/d/e'));
    }

    public function testATokenInAPathOrFragmentIsNeverStored(): void
    {
        $r = VisitReport::clean([
            'landed' => '/reset/9f3a1c7e5b2d4a60c8e1',
            'path' => '#access_token=eyJhbGciOiJSUzI1NiJ9.payload.sig&token_type=bearer',
        ]);
        $this->assertSame('/reset/:x', $r['landed']);
        $this->assertStringNotContainsString('eyJ', $r['path']);
        $this->assertStringNotContainsString('access_token', $r['path']);
        $this->assertSame('/:x', $r['path']);
    }

    public function testOnlyTheVisitEventsAreWhitelisted(): void
    {
        $this->assertTrue(VisitReport::isVisitEvent('visit_load'));
        $this->assertTrue(VisitReport::isVisitEvent('visit_boot'));
        $this->assertFalse(VisitReport::isVisitEvent('page_view'));
        $this->assertFalse(VisitReport::isVisitEvent(''));
    }
}
