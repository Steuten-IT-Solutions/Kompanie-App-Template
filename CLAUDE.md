# CLAUDE.md

Hinweise für KI-Assistenten, die in diesem Repo arbeiten. Aufbau und Abläufe stehen in `README.md` und `docs/`.

## Architekturentscheidungen

Vor jeder Änderung `docs/adr/README.md` lesen und die dort genannten Entscheidungen einhalten. Kurz:

- Der Kern bleibt neutral, Branding kommt aus dem Kompanie-Repo (ADR 0002). Was der Admin unter Einstellungen → Aussehen
  einträgt, geht vor (ADR 0011): Name, Farben und Logo nur über `KompanieConfig`/`BrandingService` bzw. `generated/brand` und `logo.ts`.
- Das gemeinsame Paket (`config/neutral`) kennt keine Kompanie: Was zu einer Kompanie gehört, steht in der Installation und
  wird in der Ersteinrichtung oder den Einstellungen festgelegt, nie nur in `kompanie.json` (ADR 0012).
- Der Update-Schlüssel ist geheim: nie in Paket, Repo, Protokoll oder Sicherung, gesendet nur an die Adresse der Abfrage. Fehlt
  er, gibt es nur keine Updates; die App läuft weiter (ADR 0013).
- Bestehende Kompanien kommen nur über die Umstiegsversion auf das gemeinsame Paket; ihre alte Liste nie löschen (ADR 0014).
- `packages/core/` ruft kein WordPress auf; Umgebungsabhängiges über `packages/core/src/Port/` (ADR 0003).
- Migrationen innerhalb einer Hauptversion nur additiv (ADR 0004).
- Persönliche Angaben anderer nur mit `view_personal`/`manage_personal`, geprüft im Server (ADR 0005).
- Änderungen, die Nutzer merken, kommen ins `CHANGELOG.md` unter `[Unveröffentlicht]` (ADR 0006).
- Neue oder geänderte API-Routen: Werkzeug des MCP-Servers in `packages/core/src/Mcp/Tools.php` ergänzen bzw.
  anpassen oder die Route mit Grund in `api/mcp-coverage.txt` ausnehmen (ADR 0007).
- KI-Zugang: Lesen von allem, was die Person sieht, nur in den beim Verbinden angehakten Bereichen; der Bereich eines
  Werkzeugs kommt von seiner Route (ADR 0008).
- Konten löscht nur die Person selbst; die App löscht oder sperrt keines von allein, auch nicht bei Ehemaligen (ADR 0009).
- App und WordPress sind getrennte Programme: Das Plugin `adapters/wordpress-verbindung/` enthält keinen Code der App,
  beide reden nur mit signierten Nachrichten über HTTP (ADR 0010, `docs/verbindung-wordpress.md`).

Schlägt eine dieser Prüfungen fehl, die Ursache beheben, nicht die Prüfung abschwächen. Soll eine Entscheidung nicht
mehr gelten, ein neues ADR vorschlagen, das sie ablöst (ADR 0001).
