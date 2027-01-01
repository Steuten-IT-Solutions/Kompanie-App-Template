# ADR 0014: Kompanien mit eigenem Paket steigen über eine Umstiegsversion um

- Status: angenommen
- Datum: 2027-01-01
- Durchsetzung: `tests/cockpit/run-tests.sh`, `tests/release/run-tests.sh`

## Kontext

Bestehende Apps holen ihre Updates aus der Liste ihres Kompanie-Repos, und Name, Farben und Logo stehen zum Teil nur in ihrem
Paket. Auf das gemeinsame Paket (ADR 0012) sollen sie ohne Neuinstallation kommen und ohne ihr Aussehen zu verlieren. Christian
hat diesen Schritt am 01.01.2027 freigegeben.

## Entscheidung

- Jede Kompanie bekommt über ihre alte Liste eine letzte Art von Version, die **Umstiegsversion** (`scripts/package.php --bridge`).
  Sie ist schon das gemeinsame Paket: neutrale `kompanie.json`, Updates mit Schlüssel vom Cockpit. Zusätzlich trägt sie die
  Angaben der Kompanie (`src/lib/look.json`) und ihre fertigen Bilder.
- Beim ersten Start legt sie das Aussehen in der Installation ab (`PackageLook::takeOver`), auch in gespeicherten Varianten. Was
  dort schon eingetragen ist, geht vor. Danach läuft das nicht mehr, damit Admins alles ändern können.
- Kennt das gemeinsame Paket eine Angabe aus `kompanie.json` nicht (z. B. eigene Namen für Rollen), bricht das Bauen ab.
- Der Update-Schlüssel steht nicht im Paket. Ein Admin trägt ihn einmal ein; bis dahin läuft die App ohne neue Versionen und
  weist darauf hin. Die Kennung der Kompanie kennt sie schon (`from`), damit Status- und Fehlermeldungen weitergehen.
- Wer umsteigt, steht in der Variable `KOMPANIE_UMSTIEG`. Ohne Eintrag ändert sich nichts.
- Die Umstiegsversion beginnt immer im Kanal `early`, auch wenn ihr Programmcode schon freigegeben ist.
- Das WordPress-Plugin im selben Release bleibt bei der alten Liste.

## Folgen

- Die alte Liste bleibt auf der letzten Umstiegsversion stehen und wird nie gelöscht, das Kompanie-Repo nie umbenannt: Wer viele
  Versionen überspringt, kommt so zuerst dort an.
- Hinter die Umstiegsversion zurück geht es nicht per Klick, nur mit dem alten Paket und der Sicherung. Solange kein Schlüssel
  eingetragen ist, erreicht auch ein Zurückziehen die App nicht.

## Durchsetzung

- `tests/cockpit/run-tests.sh`: von einem eigenen Paket über die Umstiegsversion bis zur ersten gemeinsamen Version.
- `tests/release/run-tests.sh`: nur mit Eintrag in der Variable, immer zuerst `early`.
