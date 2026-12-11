<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Http\DeviceReset;
use PHPUnit\Framework\TestCase;

/** Daten der App auf dem Gerät zurücksetzen: nur per POST von der eigenen Seite und nur ohne Anmeldung. */
final class DeviceResetTest extends TestCase
{
    public function testOnlyPostFromSameOriginWithoutLogin(): void
    {
        self::assertTrue(DeviceReset::allowed('POST', 'same-origin', false));
        self::assertTrue(DeviceReset::allowed('post', null, false), 'Ältere Browser ohne Sec-Fetch-Site');
        self::assertFalse(DeviceReset::allowed('GET', 'same-origin', false), 'Nur per POST');
        self::assertFalse(DeviceReset::allowed('POST', 'cross-site', false), 'Nicht von fremden Seiten');
        self::assertFalse(DeviceReset::allowed('POST', 'same-site', false), 'Nicht von anderen Subdomains');
        self::assertFalse(DeviceReset::allowed('POST', 'same-origin', true), 'Wer angemeldet ist, wird nicht abgemeldet');
    }

    public function testHeaderClearsCookiesStorageAndCache(): void
    {
        self::assertSame('"cache", "cookies", "storage"', DeviceReset::HEADER_VALUE);
    }
}
