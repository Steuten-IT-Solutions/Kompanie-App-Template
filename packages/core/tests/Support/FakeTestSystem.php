<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests\Support;

use KompanieApp\Core\Port\TestSystem;

final class FakeTestSystem implements TestSystem
{
    public ?string $refuse = null;

    public function __construct(public bool $on = false)
    {
    }

    public function active(): bool
    {
        return $this->on;
    }

    public function set(bool $active): void
    {
        if ($this->refuse !== null) {
            throw new \DomainException($this->refuse);
        }
        $this->on = $active;
    }
}
