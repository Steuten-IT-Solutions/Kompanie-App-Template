# Architekturentscheidungen (ADR)

Hier stehen Entscheidungen, die für den Kern dauerhaft gelten. Jede Änderung am Kern hält sich daran, auch wenn die
Entscheidung lange zurückliegt. Wer eine Entscheidung ändern will, schreibt ein neues ADR, das das alte ablöst, statt
das alte still zu übergehen.

## Liste

| Nr. | Entscheidung | Status | Durchsetzung |
| --- | --- | --- | --- |
| [0001](0001-entscheidungen-als-adr.md) | Entscheidungen als ADR festhalten und prüfen | angenommen | `scripts/check-adr.php` |
| [0002](0002-neutraler-kern.md) | Der Kern bleibt neutral | angenommen | `scripts/check-neutral.sh` |
| [0003](0003-kern-ohne-wordpress.md) | Der Kern ruft kein WordPress auf | angenommen | `scripts/check-core-boundary.sh` |
| [0004](0004-migrationen-nur-additiv.md) | Migrationen innerhalb einer Hauptversion nur additiv | angenommen | `scripts/check-migrations.sh` |
| [0005](0005-persoenliche-angaben-nur-mit-recht.md) | Persönliche Angaben nur mit `view_personal`/`manage_personal` | angenommen | Tests, Pull-Request-Vorlage |
| [0006](0006-changelog-fuer-admins.md) | Changelog für jede Änderung, die Nutzer merken | angenommen | `tests/changelog/run-tests.sh`, Pull-Request-Vorlage |
| [0007](0007-mcp-server-aktuell-halten.md) | MCP-Server mit den Funktionen der App aktuell halten | angenommen | `packages/core/tests/McpCoverageTest.php`, `scripts/check-mcp-backlog.sh` |
| [0008](0008-ki-zugang-liest-alles-in-angehakten-bereichen.md) | KI-Zugang liest alles, was die Person sieht, nur in angehakten Bereichen | angenommen | `packages/core/tests/McpServerTest.php`, `packages/core/tests/OAuthTest.php` |
| [0009](0009-konten-loescht-nur-die-person-selbst.md) | Konten löscht nur die Person selbst | angenommen | `packages/core/tests/FormerMembersTest.php` |
| [0010](0010-app-und-wordpress-sind-getrennte-programme.md) | App und WordPress sind getrennte Programme | angenommen | `scripts/check-core-boundary.sh`, `tests/verbindung/run-tests.sh` |
| [0011](0011-aussehen-in-der-installation.md) | Das Aussehen steht in der Installation | angenommen | `packages/core/tests/BrandingTest.php`, `packages/core/tests/ThemeTest.php` |
| [0012](0012-gemeinsames-paket.md) | Ein gemeinsames Paket ohne Angaben einer Kompanie | angenommen | `packages/core/tests/NeutralPackageTest.php`, `scripts/e2e-neutral.sh` |
| [0013](0013-updates-mit-schluessel.md) | Updates des gemeinsamen Pakets nur mit dem Schlüssel der Kompanie | angenommen | `packages/core/tests/UpdateServiceTest.php`, `tests/cockpit/run-tests.sh` |
| [0014](0014-umstiegsversion.md) | Kompanien mit eigenem Paket steigen über eine Umstiegsversion um | angenommen | `tests/cockpit/run-tests.sh`, `tests/release/run-tests.sh` |

## Ein neues ADR anlegen

1. [0000-vorlage.md](0000-vorlage.md) kopieren nach `NNNN-kurzer-titel.md` mit der nächsten freien Nummer.
2. Kontext, Entscheidung, Folgen und Durchsetzung ausfüllen. Status `angenommen`, sobald die Entscheidung getroffen
   ist (`vorgeschlagen`, solange sie noch offen ist).
3. Wo es geht, eine automatische Prüfung ergänzen (Skript in `scripts/` oder Test) und in der CI aufrufen. Ihre
   Fehlermeldung nennt das ADR. Sonst einen Punkt in `.github/pull_request_template.md` ergänzen.
4. Eine Zeile in der Liste oben ergänzen.

Ein ADR ablösen: im alten den Status auf `abgelöst durch ADR NNNN` setzen, das neue nennt das alte im Kontext.
Gelöschte ADRs gibt es nicht; verworfene behalten den Status `verworfen`.

`scripts/check-adr.php` prüft in der CI, dass jedes ADR Titel, Status, Datum und Durchsetzung hat, dass die Liste oben
vollständig ist und dass die genannten Prüfskripte und Tests existieren.
