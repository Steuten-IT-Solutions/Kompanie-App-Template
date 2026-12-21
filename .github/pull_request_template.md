## Was und warum

<!-- Kurz: was ändert sich, welches Issue (Closes #…) -->

## Prüfungen

- [ ] Tests ergänzt oder angepasst (PHPUnit, Contract, E2E, je nach Änderung)
- [ ] `npm run format` ausgeführt (Prettier für TypeScript, JavaScript und CSS)
- [ ] Handbuch angepasst (`docs/handbuch/`), wenn sich etwas für Mitglieder oder Admins ändert
- [ ] API-Spezifikation (`api/openapi.yaml`) angepasst, wenn sich die API ändert
- [ ] Changelog unter `[Unveröffentlicht]` ergänzt, wenn Nutzer etwas merken (ADR 0006), mit fettem Titel, der für sich verständlich ist

## Architekturentscheidungen (`docs/adr/`)

- [ ] Neutral: keine Namen, Motive oder Farben einer bestimmten Kompanie (ADR 0002)
- [ ] Migrationen nur additiv, ausgelieferte Migrationen unverändert (ADR 0004)
- [ ] Persönliche Angaben anderer nur mit `view_personal`/`manage_personal`, auch in neuen Listen, Exporten und Werkzeugen (ADR 0005)
- [ ] MCP-Server aktuell: Neue Routen haben ein Werkzeug in `packages/core/src/Mcp/Tools.php` oder eine Ausnahme mit Grund in `api/mcp-coverage.txt`; geänderte Routen mit Werkzeug haben angepasste Beschreibung, Eingabeschema und Test (ADR 0007)
- [ ] Neue dauerhafte Entscheidung? Dann als ADR festgehalten (ADR 0001)
