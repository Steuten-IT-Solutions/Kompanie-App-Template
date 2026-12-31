# ADR 0002: Der Kern bleibt neutral

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `scripts/check-neutral.sh`

## Kontext

Der Kern ist die gemeinsame App vieler Kompanien und Vereine. Jede soll sich in ihrer App wiederfinden. Die Regel gilt
seit Beginn des Projekts und ist hier nur festgehalten.

## Entscheidung

- Im Kern (App, Kern-Code, Adapter, Installer, API, Beispielkonfiguration, Handbuch, Changelog) stehen keine Namen,
  Motive, Farben oder Begriffe einer bestimmten Kompanie.
- Branding (Name, Logo, Farben, Begrüßung, Bezeichnungen) kommt nur aus dem Repo der jeweiligen Kompanie
  (`kompanie.json`, `assets/`). Seit [ADR 0011](0011-aussehen-in-der-installation.md) gehen die Angaben vor, die der Admin
  in der App einträgt.
- Welche Bereiche eine App hat, wählt der Admin in der App; das steht nicht in `kompanie.json`.

## Folgen

- Beispiele in Code, Tests und Handbuch nutzen neutrale Namen.
- Neue Begriffe einer Kompanie, die auffallen, kommen in die Liste von `scripts/check-neutral.sh`.

## Durchsetzung

`scripts/check-neutral.sh` (CI-Job `checks`) sucht nach den bekannten Begriffen. Zusätzlich gibt es den Punkt „Neutral“
in der Pull-Request-Vorlage für das, was die Liste nicht kennt (z. B. Farben).
