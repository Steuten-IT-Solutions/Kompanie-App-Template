<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests\Support;

use KompanieApp\Core\Port\SiteLink;

/** Verbindung mit einer Webseite für Tests: anfangs verbunden. */
final class FakeSiteLink implements SiteLink
{
    public bool $connected = true;

    public function __construct(private readonly bool $testCopy = false)
    {
    }

    public function status(): array
    {
        return ['available' => !$this->testCopy, 'connected' => $this->connected, 'site' => $this->connected ? 'https://example.org/' : null, 'since' => null, 'plugin' => null];
    }

    public function createCode(): array
    {
        return $this->testCopy ? throw new \DomainException('Testkopie') : ['code' => 'kompanie1.abc', 'expires' => 1];
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }
}
