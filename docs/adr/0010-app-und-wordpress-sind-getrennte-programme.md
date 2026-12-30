# ADR 0010: App und WordPress sind getrennte Programme

- Status: angenommen
- Datum: 2026-12-27
- Durchsetzung: `scripts/check-core-boundary.sh`, `tests/verbindung/run-tests.sh`

## Kontext

Bis Version 0.19 gibt es die App zweimal: als WordPress-Plugin, das den ganzen Kern enthält, und als eigenständige Version.
Christian hat am 27.12.2026 entschieden: Die App gibt es künftig nur noch eigenständig. Für WordPress bleibt ein kleines
Plugin, das beide verbindet. Dabei darf auf der WordPress-Seite keine Funktion verloren gehen.

## Entscheidung

- App und Plugin sind zwei Programme. Das Plugin (`adapters/wordpress-verbindung/`, GPL) enthält keinen Code der App, die App
  lädt kein WordPress. Sie reden nur über HTTP miteinander, mit signierten Nachrichten (`docs/verbindung-wordpress.md`).
- Bei einer Verbindung führt WordPress die Anmeldung, Name, Benutzername, E-Mail-Adresse und Passwort. Die App führt die
  Rolle und alle Daten der Kompanie und hält eine Kopie der Konten.
- Änderungen an einem Konto gehen erst an WordPress und nur nach dessen Zusage in die Kopie. WordPress prüft selbst, ob die
  handelnde Person das darf.
- Ohne Verbindung verhält sich die App genau wie bisher.
- Das bisherige Plugin (`adapters/wordpress/`) bleibt, bis alle Kompanien umgezogen sind.

## Folgen

- Jede Änderung an den Nachrichten muss mit einer älteren Gegenseite auskommen: Plugin und App werden getrennt aktualisiert.
  Neue Angaben sind freiwillig, eine unbekannte Aktion wird mit `ok: false` beantwortet.
- Der gemeinsame Schlüssel steht nie in einer Sicherung. Nach dem Einspielen einer Sicherung in eine neue Installation wird
  neu verbunden.
- Ist die Webseite nicht erreichbar, bleibt die App nutzbar; neu anmelden und Konten ändern geht solange nicht.

## Durchsetzung

- `scripts/check-core-boundary.sh`: kein Code der App im Plugin, kein Laden von WordPress in der App.
- `tests/verbindung/run-tests.sh`: App und ein echtes WordPress auf zwei Ports, verbunden nur über das Plugin.
