# ADR 0005: Persönliche Angaben nur mit `view_personal`/`manage_personal`

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `packages/core/tests/PersonalInfoTest.php`, Punkt in der Pull-Request-Vorlage

## Kontext

E-Mail-Adresse, Handynummer, Adresse und das ganze Geburtsdatum anderer sind persönliche Daten. Sie sollen nur
Personen sehen und ändern, denen der Admin das ausdrücklich erlaubt hat. Die Regel gilt schon und ist hier festgehalten.

## Entscheidung

- Persönliche Angaben anderer zeigt der Server nur mit dem Recht `view_personal`, ändern geht nur mit
  `manage_personal`. Die eigenen sieht und ändert jede Person selbst.
- Rechte prüft immer der Server. Was die App versteckt, ist nur Bedienung, kein Schutz.
- Welche Rechte andere voraussetzen, steht nur in `Capability::requires()` (die App spiegelt das in
  `capabilityRules.ts`).
- Das gilt für jeden Weg zu den Daten: Seiten, Listen, Exporte, Benachrichtigungen und Werkzeuge des MCP-Servers.

## Folgen

- Neue Felder mit persönlichen Angaben und neue Wege, Daten auszugeben, brauchen eine Prüfung auf diese Rechte und
  einen Test mit einer Person ohne das Recht.

## Durchsetzung

Tests prüfen die bestehenden Wege (u. a. `packages/core/tests/PersonalInfoTest.php`, `ListServiceTest`,
`BirthdayServiceTest`). Für neue Wege fragt die Pull-Request-Vorlage danach; eine allgemeine automatische Prüfung gibt
es noch nicht.
