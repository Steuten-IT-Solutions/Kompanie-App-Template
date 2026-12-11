# ADR 0003: Der Kern ruft kein WordPress auf

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `scripts/check-core-boundary.sh`

## Kontext

Die App läuft als WordPress-Plugin und als eigenständige Version (SQLite oder MySQL/MariaDB). Beide nutzen denselben
Kern in `packages/core/`. Die Regel gilt seit Beginn des Projekts und ist hier nur festgehalten.

## Entscheidung

- `packages/core/` ruft keine WordPress-Funktionen, -Klassen oder -Konstanten auf.
- Was von der Umgebung abhängt (Benutzer, Einstellungen, Dateien, Mails, Zeitplanung), läuft über Schnittstellen in
  `packages/core/src/Port/`; die Umsetzungen stehen in `adapters/wordpress/` und `adapters/standalone/`.
- Der Kern braucht PHP 8.1 oder neuer und hat als einzige Laufzeit-Abhängigkeit PHPMailer.

## Folgen

- Neue Funktionen, die etwas von WordPress brauchen, bekommen zuerst eine Schnittstelle im Kern und dann je eine
  Umsetzung in beiden Adaptern.

## Durchsetzung

`scripts/check-core-boundary.sh` (CI-Job `checks`) sucht im Kern nach WordPress-Aufrufen. Die Tests der eigenständigen
Version (`tests/standalone/`) laufen ganz ohne WordPress.
