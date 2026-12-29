<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\TestSystem;
use KompanieApp\Core\Push\PushService;

/**
 * Einstellungen → Testsystem: schaltet App::$testCopy um. Was wartet, gehört nach dem Wechsel zur falschen Betriebsart und
 * wird verworfen; sonst gingen beim Ausschalten auf einmal alte Mails und Benachrichtigungen hinaus.
 */
final class TestSystemService
{
    public function __construct(private readonly App $app)
    {
    }

    /** @return array{enabled: bool} */
    public function status(): array
    {
        return ['enabled' => $this->system()->active()];
    }

    /** @return array{enabled: bool} */
    public function set(mixed $enabled): array
    {
        if (!is_bool($enabled)) {
            throw ApiError::invalid(I18n::t('Bitte angeben, ob das Testsystem an oder aus sein soll.'));
        }
        $system = $this->system();
        if ($enabled !== $system->active()) {
            // Beim Ausschalten vorher, damit dazwischen nichts hinausgeht; beim Einschalten erst, wenn der Wechsel geklappt hat.
            if (!$enabled) {
                $this->discardWaiting();
            }
            try {
                $system->set($enabled);
            } catch (\DomainException $e) {
                throw ApiError::invalid($e->getMessage());
            }
            if ($enabled) {
                $this->discardWaiting();
            }
        }
        return ['enabled' => $enabled];
    }

    private function discardWaiting(): void
    {
        $this->app->mail()->discardPending();
        $this->app->push()->repository()->clearQueue();
        // Der nächste Abgleich merkt sich Kalender und News nur, statt alles seit dem Einschalten als neu zu melden.
        $this->app->settings->delete(PushService::CALENDAR_SETTING);
        $this->app->settings->delete(PushService::NEWS_SETTING);
    }

    private function system(): TestSystem
    {
        return $this->app->testSystem ?? throw ApiError::notFound(I18n::t('Den Schalter für Testsysteme gibt es nur in der eigenständigen Version.'));
    }
}
