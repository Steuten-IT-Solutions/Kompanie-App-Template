<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Domain\LoginProblemLog;
use KompanieApp\Core\Http\DeviceReset;
use PHPUnit\Framework\TestCase;

/** Grund im Änderungsprotokoll, wenn eine Anmeldung auf einem Gerät nicht ankommt. */
final class LoginProblemLogTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testCookieMissingWithCorrectClock(): void
    {
        $f = LoginProblemLog::fields('reset', ['clientTime' => self::NOW * 1000 + 30_000, 'cookieEnabled' => true, 'standalone' => true, 'controlled' => true], ['sent' => 0, 'other' => 0, 'reason' => null], self::NOW, 'Mozilla/5.0 (Linux; Android 14) SamsungBrowser/25.0');
        self::assertStringContainsString('zurückgesetzt', $f['Ablauf']);
        self::assertStringStartsWith('nicht angekommen', $f['Anmelde-Cookie']);
        self::assertSame('stimmt', $f['Uhr am Gerät']);
        self::assertSame('erlaubt', $f['Cookies im Browser']);
        self::assertSame('installierte App', $f['Geöffnet als']);
        self::assertSame('ja (Service Worker)', $f['Seite aus dem Speicher']);
        self::assertStringContainsString('SamsungBrowser', $f['Browser']);
    }

    public function testInvalidCookieDuplicatesAndClock(): void
    {
        $f = LoginProblemLog::fields('hint', ['clientTime' => (self::NOW - 3 * 86400) * 1000, 'cookieEnabled' => false], ['sent' => 2, 'other' => 1, 'reason' => 'bad_session_token'], self::NOW, '');
        self::assertStringContainsString('Hinweis', $f['Ablauf']);
        self::assertSame('angekommen, Sitzung auf dem Server beendet oder unbekannt; 2-mal mit demselben Namen (ein altes überdeckt evtl. das neue); 1 für eine andere Adresse der Seite', $f['Anmelde-Cookie']);
        self::assertSame('geht 3 Tage nach', $f['Uhr am Gerät']);
        self::assertSame('gesperrt', $f['Cookies im Browser']);
        self::assertSame('unbekannt', $f['Geöffnet als']);
        self::assertArrayNotHasKey('Browser', $f);
    }

    public function testClockAhead(): void
    {
        $f = LoginProblemLog::fields('reset', ['clientTime' => (self::NOW + 5 * 3600) * 1000], ['sent' => 1, 'other' => 0, 'reason' => 'expired'], self::NOW, '');
        self::assertSame('geht 5 Stunden vor', $f['Uhr am Gerät']);
        self::assertSame('angekommen, abgelaufen', $f['Anmelde-Cookie']);
        self::assertSame('geht 10 Minuten nach', LoginProblemLog::fields('reset', ['clientTime' => (self::NOW - 600) * 1000], ['sent' => 0, 'other' => 0, 'reason' => null], self::NOW, '')['Uhr am Gerät']);
    }

    public function testParseKeepsOnlyKnownFields(): void
    {
        self::assertSame(['step' => 'reset', 'client' => []], DeviceReset::parse(''), 'Erste Fassung der App ohne Inhalt');
        self::assertSame(['step' => 'reset', 'client' => []], DeviceReset::parse('{"step":"anders"}'));
        $in = DeviceReset::parse('{"step":"hint","clientTime":1800000000000,"cookieEnabled":true,"standalone":"ja","controlled":false,"x":1}');
        self::assertSame('hint', $in['step']);
        self::assertSame(['clientTime' => 1800000000000, 'cookieEnabled' => true, 'controlled' => false], $in['client']);
    }

    public function testHintNeverResets(): void
    {
        self::assertFalse(DeviceReset::allowed('POST', 'same-origin', false, 'hint'));
        self::assertTrue(DeviceReset::fromOwnPage('POST', 'same-origin'));
        self::assertFalse(DeviceReset::fromOwnPage('POST', 'cross-site'));
    }
}
