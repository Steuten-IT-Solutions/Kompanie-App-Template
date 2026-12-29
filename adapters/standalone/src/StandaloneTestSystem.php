<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\TestSystem;

/** Schalter „Testsystem“: steht in data/config.php (test_copy), nicht in der Datenbank. */
final class StandaloneTestSystem implements TestSystem
{
    public function __construct(private readonly string $dataDir, private readonly WordPressLink $link)
    {
    }

    public function active(): bool
    {
        return Config::load($this->dataDir)->testCopy();
    }

    public function set(bool $active): void
    {
        // Ein Testsystem ist nie verbunden: Wer sich nur über die Webseite anmeldet, käme nicht mehr hinein, auch der Admin.
        if ($active && $this->link->active()) {
            throw new \DomainException(I18n::t('Diese App ist mit WordPress verbunden. Bitte zuerst unter „Einstellungen → WordPress“ die Verbindung lösen.'));
        }
        // Frisch lesen: Die Datei kann sich seit dem Beginn der Anfrage geändert haben.
        $data = Config::load($this->dataDir)->toArray();
        unset($data['test_copy']);
        if ($active) {
            $data['test_copy'] = true;
        }
        try {
            Config::write($this->dataDir, $data);
        } catch (\RuntimeException $e) {
            throw new \DomainException($e->getMessage(), 0, $e);
        }
    }
}
