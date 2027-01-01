# ADR 0012: Ein gemeinsames Paket ohne Angaben einer Kompanie

- Status: angenommen
- Datum: 2026-12-31
- Durchsetzung: `packages/core/tests/NeutralPackageTest.php`, `scripts/e2e-neutral.sh`

## Kontext

Heute bekommt jede Kompanie ein eigenes Paket, gebaut aus ihrem Repo. Christian hat am 30. und 31.12.2026 entschieden, die
Kompanie-Repos durch ein Paket für alle zu ersetzen. Seit ADR 0011 stehen Name, Farben und Logo in der Installation. Aus dem
Paket kamen noch die Basissprache und die Vorgaben, bis der Admin etwas einträgt.

## Entscheidung

- `config/neutral/` beschreibt ein Paket, das keiner Kompanie gehört (`"neutral": true` in `kompanie.json`).
- Beim neutralen Paket fragt die Ersteinrichtung zuerst Sprache, Name, Logo und Farben ab. Ohne Logo entsteht eines aus den
  Anfangsbuchstaben des Namens, wie beim Bauen.
- Die Basissprache steht dann in der Datenbank (Einstellung `base_language`) und gehört zur Sicherung. Nach der Einrichtung
  ist sie fest, denn alle Inhalte stehen in ihr.
- Was zu einer Kompanie gehört, wird in der Installation festgelegt. Neue Angaben, die es nur in `kompanie.json` gibt, kommen
  nicht mehr dazu.
- Pakete aus Kompanie-Repos bleiben unverändert: Bei ihnen gilt die Sprache aus `kompanie.json`, und die Einrichtung fragt
  nicht nach dem Aussehen. Das gilt, bis die Kompanien auf das gemeinsame Paket umgestellt sind.
- Die Sicherung aus dem Paket einer Kompanie nimmt Name, Texte, Farben, Logo und Basissprache mit, auch was nur im Paket
  steht (Feld `look`). Beim Einspielen übernimmt sie nur das neutrale Paket (`adapters/standalone/src/PackageLook.php`).
- Das neutrale Paket wird noch nicht veröffentlicht. Es gilt nur für die eigenständige Version.

## Folgen

- Die Einzahl `labels.rank` („Dienstgrad“) und Namen von Bereichen, die nicht in der Navigation stehen (z. B. Strafen), lassen
  sich nur über `kompanie.json` ändern. Vor der Umstellung einer Kompanie, die davon abweicht, muss die App das können.
- Im Installer steht der neutrale Name, bis die Einrichtung in der App durchlaufen ist.

## Durchsetzung

- `packages/core/tests/NeutralPackageTest.php`: Sprache nur während der Einrichtung, nur für Admins, nur beim neutralen Paket.
- `scripts/e2e-neutral.sh`: baut und packt das neutrale Paket, richtet es ein und prüft App-Seite, Manifest, Symbole und
  Offline-Start auf Reste aus dem Paket.
