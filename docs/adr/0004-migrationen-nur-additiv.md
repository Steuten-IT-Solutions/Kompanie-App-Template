# ADR 0004: Migrationen innerhalb einer Hauptversion nur additiv

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `scripts/check-migrations.sh`

## Kontext

Ein Update lässt sich zurückrollen (Installer, Update in der App). Das geht nur ohne Datenverlust, wenn die ältere
Version mit dem neueren Datenbestand weiterläuft. Die Regel steht schon in `docs/ARCHITEKTUR.md` und
`docs/RELEASE.md` und ist hier festgehalten.

## Entscheidung

- Innerhalb einer Hauptversion fügen Migrationen nur hinzu: Tabellen, Spalten, Indizes. Spalten dürfen höchstens
  größer werden (z. B. `text` → `mediumtext`).
- Nie Tabellen oder Spalten löschen oder umbenennen, nie Tabellen leeren und keine Zeilen löschen.
- Bereits ausgelieferte Migrationen werden nicht geändert; Korrekturen sind neue Migrationen.

## Folgen

- Nicht mehr gebrauchte Spalten bleiben stehen, bis eine neue Hauptversion sie mit einem eigenen ADR aufräumt.

## Durchsetzung

`scripts/check-migrations.sh` (CI-Job `checks`) lehnt in `packages/core/src/Storage/Sql/Migrations.php` die Befehle
zum Löschen, Umbenennen und Leeren ab. Dass ausgelieferte Migrationen unverändert bleiben, prüft der Pull Request
(Punkt in der Vorlage).
