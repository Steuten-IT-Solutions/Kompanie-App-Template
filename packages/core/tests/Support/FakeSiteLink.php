<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests\Support;

use KompanieApp\Core\Port\SiteLink;

/** Verbindung mit einer Webseite für Tests: anfangs verbunden. */
final class FakeSiteLink implements SiteLink
{
    public bool $connected = true;
    public ?int $until = null;
    /** @var list<array{at: float, kind: string, method: string, uri: string, ms: int, status: int, auth: bool, agent: string, ip: string, hooks: array<string, int>}> */
    public array $requests = [];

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

    public function recordRequests(int $until): void
    {
        $this->until = $until;
    }

    public function takeRequests(): array
    {
        $taken = $this->requests;
        $this->requests = [];
        return $taken;
    }
}
