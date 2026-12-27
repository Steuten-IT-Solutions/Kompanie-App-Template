<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/**
 * Versionen der Plattform, auf der die App läuft, für die Sicherheitsprüfung durch Admins (Domain\SoftwareVersions).
 * Die eigenständige Version hat nur dann eine, wenn sie mit einer WordPress-Webseite verbunden ist.
 */
interface PlatformVersions
{
    /**
     * WordPress mit aktivem Theme und allen installierten Plugins (auch inaktiven). Was sich nicht ermitteln lässt, ist
     * null; die Methode wirft keinen Fehler. Null ohne Plattform.
     *
     * @return array{
     *     version: ?string,
     *     theme: ?array{slug: string, name: ?string, version: ?string, parent: ?array{slug: string, name: ?string, version: ?string}},
     *     plugins: ?array<int, array{slug: string, file: string, name: ?string, version: ?string, active: bool}>,
     *     mustUsePlugins: ?array<int, array{slug: string, file: string, name: ?string, version: ?string, active: bool}>,
     *     dropins: ?array<int, array{slug: string, file: string, name: ?string, version: ?string, active: bool}>
     * }|null
     */
    public function wordpress(): ?array;
}
