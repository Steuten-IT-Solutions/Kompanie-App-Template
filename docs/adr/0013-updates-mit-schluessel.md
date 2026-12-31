# ADR 0013: Updates des gemeinsamen Pakets nur mit dem Schlüssel der Kompanie

- Status: angenommen
- Datum: 2026-12-31
- Durchsetzung: `packages/core/tests/UpdateServiceTest.php`, `tests/cockpit/run-tests.sh`

## Kontext

Bisher entschied der Kern beim Bauen, welche Kompanie neue Versionen bekommt: ohne laufendes Wartungsabo entstand keine. Mit
einem Paket für alle (ADR 0012) geht das nicht mehr. Christian hat am 30.12.2026 entschieden, dass jede Kompanie einen Schlüssel
bekommt, mit dem ihre App neue Versionen anfragt, und dass wir festlegen, welche Schlüssel gelten.

## Entscheidung

- Das gemeinsame Paket (`"updateKey": true` in `update.json`) fragt mit dem Schlüssel beim Cockpit nach neuen Versionen und
  lädt sie dort. Das Cockpit entscheidet nach dem Wartungsvertrag, welche Versionen es herausgibt.
- **Vertrauen bleibt beim Kern:** Liste und Paket signiert nur der Kern. Die App prüft Signatur und Prüfsumme wie bisher; das
  Cockpit kann nichts Eigenes unterschieben.
- **Ein fehlender oder gesperrter Schlüssel hält nur Updates an.** Die App läuft weiter, ohne Einschränkung und ohne Frist.
- **Der Schlüssel ist geheim.** Er steht nie in einem Paket, in `kompanie.json` oder in einem Repo, nie in Protokollen oder
  Sicherungen, und die App zeigt nur die letzten Zeichen. Er geht nur an die Adresse der Abfrage, nie über eine Weiterleitung.
- **Gesendet werden** Schlüssel, zufällige Installations-ID, Version und ob es ein Testsystem ist; keine Angaben zu Mitgliedern.
- Zu welcher Kompanie die App gehört (für Status- und Fehlermeldungen), sagt ihr das Cockpit in der Antwort.
- Pakete aus Kompanie-Repos bleiben unverändert und brauchen keinen Schlüssel, bis ihre Kompanie umgestellt ist.

## Folgen

- Ist das Cockpit nicht erreichbar, gibt es so lange keine Updates; die Adresse muss dauerhaft bleiben.
- Der Stand der Veröffentlichung (signierte Liste, `install.php`) liegt im Branch `gemeinsam`, die Pakete nur im Cockpit.

## Durchsetzung

- `packages/core/tests/UpdateServiceTest.php`: nur erlaubte Versionen, Schlüssel nur an die eigene Adresse, falscher Schlüssel
  ersetzt keinen gültigen.
- `tests/cockpit/run-tests.sh`: veröffentlichen, einrichten, aktualisieren, sperren und zurückziehen mit einer Attrappe des Cockpits.
