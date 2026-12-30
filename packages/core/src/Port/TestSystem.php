<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/**
 * Schalter „Testsystem“ (App::$testCopy). Der Adapter merkt ihn sich außerhalb der Einstellungen: Eine eingespielte
 * Sicherung darf ihn nicht ändern, und eine Sicherung des Testsystems darf ihn nicht in die echte App tragen.
 */
interface TestSystem
{
    public function active(): bool;

    /**
     * Gilt ab der nächsten Anfrage.
     *
     * @throws \DomainException mit einer Meldung für Menschen, wenn es hier gerade nicht geht
     */
    public function set(bool $active): void;
}
