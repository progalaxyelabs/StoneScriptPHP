<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StoneScriptPHP\Analytics\AnalyticsConfig;
use StoneScriptPHP\Analytics\BrowserCookie;

final class BrowserCookieTest extends TestCase
{
    public function testMintIsAValidRandomV4Uuid(): void
    {
        $a = BrowserCookie::mint();
        $this->assertTrue(BrowserCookie::isValid($a));
        $this->assertNotSame($a, BrowserCookie::mint());
    }

    public function testOnlyWellFormedV4IsValid(): void
    {
        $this->assertFalse(BrowserCookie::isValid(null));
        $this->assertFalse(BrowserCookie::isValid(''));
        $this->assertFalse(BrowserCookie::isValid("1'; DROP TABLE x"));
        $this->assertFalse(BrowserCookie::isValid('11111111-1111-1111-1111-111111111111'));
        $this->assertFalse(BrowserCookie::isValid(str_repeat('a', 300)));
    }

    public function testReadNormalisesCaseAndIgnoresBadValues(): void
    {
        $id = BrowserCookie::mint();
        $this->assertSame($id, BrowserCookie::read(['c' => strtoupper($id)], 'c'));
        $this->assertNull(BrowserCookie::read([], 'c'));
        $this->assertNull(BrowserCookie::read(['c' => 'nope'], 'c'));
        $this->assertNull(BrowserCookie::read(['c' => ['x']], 'c'));
    }

    public function testDoNotTrackAndGlobalPrivacyControlOptOut(): void
    {
        $this->assertTrue(BrowserCookie::optedOut(['HTTP_DNT' => '1']));
        $this->assertTrue(BrowserCookie::optedOut(['HTTP_SEC_GPC' => '1']));
        $this->assertFalse(BrowserCookie::optedOut(['HTTP_DNT' => '0']));
        $this->assertFalse(BrowserCookie::optedOut([]));
    }

    public function testCookieIsSecureHttpOnlyLaxWithSharedDomainAndFourHundredDays(): void
    {
        $o = BrowserCookie::options('.example.com', false, 1000);
        $this->assertTrue($o['secure']);
        $this->assertTrue($o['httponly']);
        $this->assertSame('Lax', $o['samesite']);
        $this->assertSame('.example.com', $o['domain']);
        $this->assertSame(1000 + 400 * 86400, $o['expires']);
    }

    public function testLocalhostCookieIsNotSecureAndHasNoDomain(): void
    {
        $o = BrowserCookie::options('.example.com', true);
        $this->assertFalse($o['secure']);
        $this->assertArrayNotHasKey('domain', $o);
    }

    public function testConfigOffByDefaultAndRejectsOddNames(): void
    {
        $this->assertNull((new AnalyticsConfig())->browserCookie);
        $c = new AnalyticsConfig(['browser_cookie' => 'app_bid', 'browser_cookie_domain' => '.example.com']);
        $this->assertSame('app_bid', $c->browserCookie);
        $this->assertSame('.example.com', $c->browserCookieDomain);
        $bad = new AnalyticsConfig(['browser_cookie' => "x; Domain=evil", 'browser_cookie_domain' => "a;b"]);
        $this->assertNull($bad->browserCookie);
        $this->assertNull($bad->browserCookieDomain);
    }
}
