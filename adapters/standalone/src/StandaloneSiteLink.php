<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Port\SiteLink;

/** Verbindung mit WordPress für die Einstellungen der App (WordPressLink). */
final class StandaloneSiteLink implements SiteLink
{
    public function __construct(
        private readonly WordPressLink $link,
        private readonly StandaloneEnvironment $env,
        private readonly PluginPackage $plugin,
        private readonly bool $testCopy,
    ) {
    }

    public function status(): array
    {
        $link = $this->link->current();
        return [
            'available' => !$this->testCopy,
            'connected' => $link !== null,
            'site' => $link['site'] ?? null,
            'since' => $link['since'] ?? null,
            'plugin' => $this->plugin->file() !== null ? $this->env->wordPressUrl('plugin') : null,
        ];
    }

    public function createCode(): array
    {
        return ['code' => $this->link->createCode($this->env->wordPressUrl('nachricht')), 'expires' => time() + WordPressLink::CODE_LIFETIME];
    }

    public function disconnect(): void
    {
        $this->link->disconnect();
    }
}
