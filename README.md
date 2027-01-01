# Kompanie-App

Gemeinsamer Kern der Kompanie-App: eine installierbare Web-App (PWA) für Kompanien und Vereine mit
- Terminen (öffentlich und Kalender für Mitglieder),
- News,
- Galerie aus Google Drive,
- Punkten und Strafen der Mitglieder.

Die App ist neutral gestaltet: Jede Kompanie bekommt ihr eigenes Logo, ihre Farben, ihren Namen und ihre Bezeichnungen.

Sie läuft auf normalem Webspace mit PHP, wahlweise
- als **WordPress-Plugin** oder
- als **eigenständige Version** ohne WordPress, mit SQLite (legt der Installer selbst an) oder MySQL/MariaDB.

Jede Kompanie hat in unserer Organisation ein eigenes, öffentliches Repo. Darin stehen nur Name, Logo, Farben und ein paar Texte. Build, Icons, Prüfungen, Releases und Updates auf den Servern laufen automatisch. Die Kompanien brauchen dafür kein technisches Wissen.

> **Stand:** Phasen 1–5 umgesetzt (Kern, WordPress-Plugin, neutrale App, eigenständige Version, Branding,
> signierte Releases, Installer, automatische Updates, Wartung in der App). Offen: Phase 6 (Formulare und
> Statusübersicht für uns) und die Punkte in [OFFENE-PUNKTE.md](docs/OFFENE-PUNKTE.md).

## Dokumentation

- [Changelog](CHANGELOG.md): was sich je Version ändert; Admins sehen es in der App unter *Einstellungen → Was ist neu*
- [Architektur, Abläufe und Fahrplan](docs/ARCHITEKTUR.md)
- [Planung der offenen Punkte](docs/OFFENE-PUNKTE.md)
- [Konzept: eigene Seiten und Bruderschaft](docs/KONZEPT-BRUDERSCHAFT.md)
- [Veröffentlichen und Updates](docs/RELEASE.md)
- [Neue Kompanie anlegen](docs/NEUE-KOMPANIE.md): Schritt-für-Schritt-Anleitung vom Formular bis zur Installation
- [Handbuch](docs/handbuch/) für Mitglieder und Admins: in der App hinter „?“ und je Kompanie auf GitHub Pages unter `/handbuch/`
- [Statusmeldungen an das Cockpit (Format 2)](docs/STATUSMELDUNGEN.md)
- [Lizenzen](docs/LIZENZEN.md): GPL-2.0-or-later, erlaubte Lizenzen für Abhängigkeiten, Drittanbieter-Hinweise
- [API-Spezifikation](api/openapi.yaml)
- [Kompanie-Konfiguration: Schema](config/kompanie.schema.json) und [Beispiel](config/kompanie.example.json)

## Aufbau

```
api/                  API-Vertrag (OpenAPI)
config/               Schema und Beispiel für kompanie.json
packages/core/        PHP-Kern ohne WordPress
packages/frontend/    React-PWA
packages/branding/    Farben, Icons und Logo aus kompanie.json
adapters/wordpress/   WordPress-Plugin
adapters/standalone/  eigenständige Version
adapters/wordpress-verbindung/  Plugin, das eine Webseite mit der eigenständigen Version verbindet (steckt in deren Paket)
installer/            Web-Installer install.php
scripts/              Prüf-, Build- und Veröffentlichungs-Skripte
vorlage/              Inhalt eines Kompanie-Repos (Vorlage)
tests/                Tests der Adapter, des Release-Ablaufs, des Installers und der Updates
```

## Prüfungen

Dauerhafte Entscheidungen für den Kern stehen als Architekturentscheidungen (ADR) in [`docs/adr/`](docs/adr/README.md);
die meisten prüft eines der Skripte unten automatisch.

```bash
scripts/check-core-boundary.sh   # Kern enthält keine WordPress-Aufrufe (ADR 0003)
scripts/check-neutral.sh         # keine Namen oder Motive einer bestimmten Kompanie (ADR 0002)
php scripts/check-adr.php        # Architekturentscheidungen vollständig und in der Liste (ADR 0001)
scripts/check-migrations.sh      # Migrationen nur additiv (ADR 0004)
scripts/check-mcp-backlog.sh     # Liste der Routen ohne MCP-Werkzeug wird nicht länger (ADR 0007)
npm run lint                     # ESLint: vergessene Promises, Abhängigkeiten von Hooks (nach npm run typecheck)
npm run format:check             # Formatierung von TypeScript, JavaScript und CSS (Prettier; npm run format korrigiert)
npm run test:frontend            # Service Worker und Zwischenspeicher der App
```

```bash
vendor/bin/phpstan analyse --memory-limit=2G   # statische Prüfung (phpstan.neon)
vendor/bin/phpunit                         # Kern (schneller auf mehreren Kernen: vendor/bin/paratest)
php tests/standalone/run-tests.php         # eigenständige Version (HTTP)
scripts/e2e-standalone.sh                  # E2E (Playwright), eigenständige Version; KOMPANIE_E2E_TEIL=1 bis 4: nur ein Teil
tests/release/run-tests.sh                 # Pakete, Signatur, Update-Liste, Veröffentlichen
tests/update/run-tests.sh                  # install.php, Update, Zurückrollen, Zurückziehen, Reparatur
tests/cockpit/run-tests.sh                 # gemeinsames Paket mit Update-Schlüssel (Attrappe des Cockpits)
tests/handbuch/run-tests.sh                # Handbuch: Aufbau, Platzhalter, Ausgabe für App und Webseite
tests/changelog/run-tests.sh               # Changelog: Aufbau, Prüfung zum Release, Ausgabe für die App
```

GitHub Actions führt alle Prüfungen bei jedem Pull Request und jedem Push auf `develop` und `main` aus, auch die WordPress-Tests, beide Datenbanken und die
OpenAPI-Spezifikation ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)).
