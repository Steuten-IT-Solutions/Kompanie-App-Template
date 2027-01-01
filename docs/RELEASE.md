# Veröffentlichen: Kern, Kompanien, Updates

Wie aus einer Änderung signierte Pakete für jede Kompanie werden und wie Updates verteilt werden.
Hintergrund: [Architektur, Abschnitt 11](ARCHITEKTUR.md#11-updates-und-zurückrollen) und
[Offene Punkte, Abschnitt 1](OFFENE-PUNKTE.md#1-update-verteilung-und-gestaffelte-releases).

## Sicherheitsprinzip

Wer den Signaturschlüssel hat, kann Code auf **allen** Installationen ausführen. Deshalb:

- Der Schlüssel liegt **nur im Kern-Repo**, als Secret der GitHub-Environment `veroeffentlichen`
  (Zugriff nur für den Branch `main`). Workflows im Kern-Repo starten können nur Personen mit Schreibrecht darauf.
- Der Build-Job (npm, Branding aus den Daten der Kompanie, Bildschirmfotos) läuft **ohne Geheimnisse**;
  sein Ergebnis gilt als nicht vertrauenswürdig. Der signierende Job läuft **ohne npm**, übernimmt daraus nur
  die gebaute Oberfläche und Bilder (`scripts/import-build.php`: nur erlaubte Dateitypen, kein PHP, keine
  `.htaccess`, keine Punktdateien, keine Links) und erzeugt **alles, was signiert wird, selbst** aus dem eigenen
  Checkout: PHP-Code, `update.json`, `install.php` (dessen SHA-256 steht in der signierten `release.json`),
  `release.json`. `kompanie.json` holt er selbst aus dem Kompanie-Repo.
- `theme.css` aus dem Build kommt in die Download-Seite nur, wenn sie genau den Aufbau hat, den das
  Branding erzeugt (Farbwerte, Schriftliste); die Seite hat zusätzlich eine CSP ohne Skripte.
- **Restrisiko:** Wird der Build-Job kompromittiert (z. B. über ein npm-Paket oder einen Fehler in der
  Bildverarbeitung des Logos), kann manipuliertes JavaScript in die Oberfläche **dieser einen** Kompanie
  gelangen. Der Schlüssel und der PHP-Code der Pakete bleiben unberührt. **Aber:** Im WordPress-Plugin läuft
  die Oberfläche auf derselben Adresse wie `wp-admin`; öffnet ein WordPress-Administrator die App, könnte
  solches JavaScript in seinem Namen handeln (z. B. ein Plugin hochladen) und so doch Server-Code ausführen.
  Der Weg dahin setzt eine Lücke in npm-Paketen oder in der Bildverarbeitung voraus, dazu ein präpariertes Logo
  von jemandem mit Schreibrecht. Abhilfe für später: die allgemeine Oberfläche in einem vertrauenswürdigen Job
  bauen und das Branding nur als geprüfte Daten anwenden.
- **Schreibrecht auf ein Kompanie-Repo** heißt: bestimmen, was neue Installationen dieser Kompanie laden.
  Die Download-Seite (`gh-pages`) und die Release-Dateien liegen dort; beim ersten Herunterladen prüft niemand
  das Plugin-ZIP oder `install.php` (erst danach prüfen die Installationen alles selbst). Deshalb Schreibrecht
  nur für die Organisation und die GitHub App vergeben und per Ruleset `gh-pages` sowie Tags `v*` nur für die
  App freigeben.
- Die **Kompanie-Repos haben keine Geheimnisse** und keinen Zugriff auf das Kern-Repo. Sie bauen nur
  Vorschauen; das Kern-Repo prüft alle 30 Minuten selbst, ob es etwas zu veröffentlichen gibt
  (`kompanien-abgleichen.yml`).
- Alle Actions sind auf Commits festgeschrieben; Checkouts behalten keine Zugangsdaten.
- Installer und Installationen prüfen die Update-Liste: Signatur, Typ, Kompanie (keine Liste einer anderen
  Kompanie); Installationen zusätzlich die laufende Nummer (keine ältere Liste als die zuletzt gesehene).
  Pakete werden per SHA-256 und Größe aus der signierten Liste geprüft.
- **Bekannte Grenze:** Eine Liste hat kein Ablaufdatum. Wer die Auslieferung von GitHub Pages abfangen
  könnte, könnte eine Installation auf dem zuletzt gesehenen Stand festhalten (nicht zurücksetzen).

## Einmalig einrichten

1. **Signaturschlüssel erzeugen** (lokal, nicht in der CI):
   ```sh
   php scripts/keygen.php
   ```
   - Den **geheimen Schlüssel** als Secret `KOMPANIE_SIGNING_KEY` der Environment `veroeffentlichen` im
     Kern-Repo speichern (*Settings → Environments → New environment*; unter *Deployment branches* nur
     `main`). Eine Kopie gehört in den Passwort-Tresor der Organisation, sonst nirgends hin.
   - Den **öffentlichen Schlüssel** (Zeile `'…' => '…'`) in `packages/core/src/Update/TrustedKeys.php`
     eintragen. Ohne diesen Eintrag verweigert `package.php --require-signature` das Signieren.
2. **GitHub App** der Organisation, installiert für alle Repos, mit den Rechten *Contents*, *Pages*,
   *Pull requests*, *Administration* (Repos anlegen, Topics) und *Workflows* (die Vorlage enthält
   `.github/workflows/build.yml`; ob das Anlegen aus der Vorlage dieses Recht braucht, ist nicht geprüft)
   jeweils Lesen und Schreiben: App-ID als
   Variable `KOMPANIE_APP_ID`, privaten Schlüssel als Secret `KOMPANIE_APP_KEY` derselben Environment.
3. **Repo `Kompanie-App-Vorlage`** mit dem Inhalt von [`vorlage/`](../vorlage) anlegen und als
   *Template repository* markieren.
4. Nach dem ersten Zusammenführen in `main`: Tag **`v1`** setzen (die Kompanie-Repos rufen die Vorschau
   über `preview-kompanie.yml@v1` auf).
5. Im Kern-Repo die Labels `neue-kompanie` und `kompanie-aendern` anlegen (die Formulare setzen sie).
6. Optional als **Variablen des Kern-Repos** (nicht der Environment, sonst sieht sie der Abgleich nicht;
   gleichnamige Variablen der Environment hätten beim Veröffentlichen Vorrang, also dort keine anlegen):
   `KOMPANIE_STATUS_URL` (Empfang der Statusmeldungen im Cockpit, https, siehe [STATUSMELDUNGEN.md](STATUSMELDUNGEN.md)),
   `KOMPANIE_REPORT_URL` (Empfang der Fehlermeldungen im Cockpit, https, siehe [FEHLERMELDUNGEN.md](FEHLERMELDUNGEN.md);
   ohne sie gibt es in der App keinen Knopf „Fehler melden“) und `KOMPANIE_SUPPORT` (E-Mail-Adresse oder https-Adresse für Hilfe; erscheint in der App und im Installer).
   Eine Änderung daran (wie an `TrustedKeys`) ergibt beim nächsten Abgleich für jede Kompanie eine neue
   Version: Die Prüfsumme der Paket-Konfiguration (`configHash`) gehört zum veröffentlichten Stand.
   Ausnahme: Ist die neueste Version einer Kompanie zurückgezogen, wird derselbe Stand nicht neu
   veröffentlicht; dann braucht es eine Korrektur (neuer Commit im Kern- oder Kompanie-Repo).

## Neue Kompanie, Kompanie ändern

Schritt für Schritt (Angaben, Formular, Installation): [Neue Kompanie anlegen](NEUE-KOMPANIE.md).

Im Kern-Repo *Issues → New issue*:

- **„Neue Kompanie“**: Name, Repo-Name, Farben, Texte, Logo (ins Feld ziehen). Welche Bereiche die App hat,
  wählt der Admin der Kompanie bei der Ersteinrichtung in der App. Der Workflow
  [`kompanie-formular.yml`](../.github/workflows/kompanie-formular.yml) prüft die Angaben (Schema, Kontrast,
  Logo nur von GitHub, höchstens 5 MB, PNG/JPEG/WebP/SVG), baut eine Vorschau, legt das Repo aus der Vorlage
  an (öffentlich, Topic `kompanie-app`) und veröffentlicht die erste Version. Ergebnis und Link zur
  Download-Seite stehen danach als Kommentar im Issue.
- **„Kompanie ändern“**: nur die zu ändernden Felder ausfüllen (`-` entfernt einen Wert). Der Workflow öffnet
  im Repo der Kompanie einen Pull Request mit Vorschau; nach dem Zusammenführen wird veröffentlicht.
  Bereiche schaltet der Admin der Kompanie in der App (*Einstellungen → Bereiche*), nicht `kompanie.json`.
- Fehler stehen als Kommentar im Issue; nach dem Bearbeiten des Issues läuft die Prüfung erneut.
- Nur wer Schreibrecht auf das Kern-Repo hat, kann die Formulare auslösen: Sowohl wer das Issue angelegt hat
  als auch wer es zuletzt bearbeitet hat, braucht Schreibrecht. Der Text des Issues wird in einem Job ohne
  Geheimnisse verarbeitet. Nach Erfolg wird das Issue geschlossen; für weitere Änderungen ein neues Formular.
- Bricht das Anlegen einer neuen Kompanie ab, setzt das erneute Bearbeiten des (offenen) Issues fort.

## Versionen

| | Beispiel | Woher |
|---|---|---|
| Kern | `1.4.0` | Datei [`VERSION`](../VERSION), Tag `v1.4.0` |
| Kompanie | `1.4.0.27` | Kern-Version plus fortlaufende Nummer, für denselben Programmcode bei allen Kompanien gleich (aus den Update-Listen) |
| geprüfter Kern | `1.4.0 3f2a…` | Datei [`STABLE_CORE`](../STABLE_CORE): Kern-Version und `coreCode` aus der `release.json` der auf der Demo geprüften Version |

**Gleiche Nummern bei allen Kompanien:** Vor dem Veröffentlichen liest der Job die Update-Listen aller Kompanien mit
laufender Wartung (`scripts/fetch-update-lists.sh`). Hat eine andere denselben Programmcode schon unter einer höheren
Nummer, bekommt die Kompanie dieselbe, sonst eins mehr als die höchste Nummer aller. Schlägt der Bau einer Kompanie
fehl oder ändert sich nur ihr Logo, fehlt danach bei einer Kompanie eine Nummer; ab der nächsten Kern-Änderung sind
alle wieder gleich. Lücken in den Nummern sind also normal. Ist eine Liste nicht lesbar, wird mit Warnung ohne sie
veröffentlicht.

`coreCode` ist eine Prüfsumme über alle versionierten Dateien, die in die Pakete eingehen: Kern, Adapter,
Installer, Oberfläche, Branding, Build- und Paket-Skripte, `package.json`/`package-lock.json` und `VERSION` (eine
höhere Kern-Version ergibt also auch ohne andere Änderung eine neue Version in `early`); ohne Daten der
Kompanie, Tests und Doku (`php scripts/package.php --code-hash`, braucht einen Git-Arbeitsbaum).
`STABLE_CORE` gilt nur, wenn beides passt: Ein Commit nach dem Test, der den Code ändert, landet also
wieder zuerst in `early`.

Innerhalb einer Hauptversion (`1.x`) ändern Migrationen nur additiv, damit Zurückrollen ohne Datenverlust geht.
Veröffentlichte Versionen werden nie ersetzt; neue müssen neuer sein als alle bisherigen.

## Wartungsabo

Gepflegt werden die Wartungsverträge im ERP des Cockpits (wiederkehrende Rechnung als *Wartungsvertrag einer
Kompanie-App*): Es schreibt die Variable unten per GitHub App und sagt der App in der Antwort auf ihre Statusmeldung, wann
sich die Wartung für welchen Betrag verlängert ([STATUSMELDUNGEN.md](STATUSMELDUNGEN.md#wartungsvertrag-in-der-antwort)).
Zeilen von Kompanien ohne Vertrag im ERP lässt es stehen; von Hand pflegen geht also weiterhin.

Neue Versionen bekommen nur Kompanien mit laufender Wartung. Die Liste steht in der **Variable `KOMPANIE_WARTUNG`
des Kern-Repos** (*Settings → Secrets and variables → Actions → Variables*, nicht in der Environment), eine Kompanie
je Zeile: Name des Kompanie-Repos, dann das letzte Datum mit Wartung (JJJJ-MM-TT, UTC, einschließlich) oder
`unbefristet`. Leere Zeilen und Zeilen mit `#` am Anfang zählen nicht.

```text
# Repo                     Wartung bis
kompanie-musterstadt       2027-12-31
kompanie-beispieldorf      unbefristet
```

- **Wer beachtet die Liste:** „Kompanien abgleichen“ (auch mit einem einzelnen Repo von Hand), „Kernversion
  freigeben“ und „Versionen steuern“ mit `promote-checked` für alle Kompanien. Die gemeinsame Auswahl ist
  [`scripts/kompanien.sh`](../scripts/kompanien.sh), die Prüfung [`scripts/wartung.php`](../scripts/wartung.php).
- **Nicht beachtet:** „Versionen steuern“ für ein einzelnes Repo (`promote`, `withdraw`), damit sich eine fehlerhafte
  Version auch bei Kompanien ohne Wartung zurückziehen lässt, und „Kompanie veröffentlichen“ von Hand. Die erste
  Version einer neuen Kompanie (Formular) entsteht ebenfalls ohne Liste; für weitere Versionen gehört sie in die Liste.
- **Nach dem Ende:** Die Kompanie bekommt keine neue Version mehr, auch keine Sicherheitsupdates. Installationen laufen
  mit ihrer Version weiter; Zurückrollen auf ältere Versionen und Zurückziehen gehen weiter, weil Update-Liste und
  Releases bleiben. Wird die Wartung verlängert, bekommt die Kompanie beim nächsten Abgleich die aktuelle Version.
- **Leere oder fehlende Variable:** Alle Kompanien bekommen Updates wie vor dem Wartungsabo (mit Warnung im Lauf).
  **Fehler im Aufbau** (fehlendes oder ungültiges Datum, doppelter Name) brechen die Läufe ab, statt still alle oder
  keine Kompanie zu nehmen.
- **In der App:** Beim Veröffentlichen kommt „Wartung bis“ der Kompanie in die signierte Update-Liste (Feld
  `maintenance`, `scripts/updates.php --maintenance`). Admins sehen es unter *Einstellungen → Zustand und Updates*, nach
  dem Ende mit Hinweis. Weil danach keine neue Liste mehr entsteht, bleibt dort das letzte veröffentlichte Datum stehen;
  ohne Eintrag in der Variable steht nichts da.
- Die Läufe nennen übersprungene Kompanien mit Grund in ihrem Protokoll. Weil das Kern-Repo öffentlich ist, sind diese
  Protokolle öffentlich lesbar.

## Gebuchtes Angebot

Was eine Kompanie gebucht hat, steht in der **Variable `KOMPANIE_ANGEBOT`** des Kern-Repos (am selben Ort und mit demselben
Aufbau wie `KOMPANIE_WARTUNG`): Name des Kompanie-Repos, dann `app`, `webseite` oder `kombi`.

```text
kompanie-musterstadt       app
kompanie-beispieldorf      kombi
```

- Beim Veröffentlichen kommt die Angabe ([`scripts/angebot.php`](../scripts/angebot.php)) in das Paket (`offer` in
  `update.json`, gilt ab der Einrichtung) und in die signierte Update-Liste (Feld `offer`, gilt nach der ersten Prüfung).
- **`app`:** Der Bereich _Webseite_ lässt sich nicht einschalten; in _Einstellungen → Bereiche_ steht „Nicht gebucht“ mit
  dem Kontakt aus `KOMPANIE_SUPPORT`. Ist er schon an, bleibt er an.
- **Ohne Eintrag** bleibt alles möglich. Ein Fehler im Aufbau bricht die Läufe ab.
- **Ändern:** Die Prüfsumme der Paket-Konfiguration ändert sich, deshalb baut der nächste Abgleich eine neue Version (bei
  laufender Wartung). Die App übernimmt die Angabe mit der nächsten Prüfung auf Updates, auch vor dem Einspielen.
- Es ist ein Hinweis, kein Kopierschutz: Der Code steht unter der GPL.

## Branches: develop und main

- **develop**: Alle Änderungen kommen per Pull Request nach `develop`. Jeder Merge startet „Kompanien
  abgleichen“ auf `develop`: Alle Kompanien mit Wartungsabo (siehe unten) bekommen eine neue Version mit dem Kern von `develop` im Kanal
  `early` (Vorabversion). Installationen mit dem Schalter **Vorabversionen erhalten** (Einstellungen → Zustand und
  Updates) spielen sie ein; dort wird getestet.
- **main**: Ein Release ist ein Pull Request `develop → main` (als Merge-Commit, nicht zusammengefasst). Jeder
  Push auf `main` startet „Kernversion freigeben“: Die getestete early-Version mit genau diesem Programmcode wird
  bei allen Kompanien `stable`, der Code kommt in `STABLE_CORE`, und Kompanien ohne Version mit diesem Code
  bekommen sie direkt als `stable` gebaut.
- Pull Requests nach `main` von einem anderen Branch als `develop` oder `hotfix/…` (siehe
  [Hotfix](#hotfix-dringende-korrektur-ohne-develop)) macht der Check **Quelle ist develop** rot
  ([`main-nur-aus-develop.yml`](../.github/workflows/main-nur-aus-develop.yml)). Damit er den Merge sperrt, muss er
  im Branch-Schutz von `main` als Pflicht-Check eingetragen sein (Settings → Rules → Rulesets → Ruleset für den
  Default-Branch → Require status checks to pass). „Kernversion freigeben“ pusht `STABLE_CORE` direkt auf `main`,
  und zwar als GitHub App (`KOMPANIE_APP_ID`); diese App unter **Bypass list** des Rulesets eintragen, sonst lehnt
  GitHub den Push ab (die Action meldet es als Warnung, dann `STABLE_CORE` per Pull Request über `develop`). Der
  Commit trägt `[skip ci]`, damit der Push der App keine Workflows startet.
- Pull Requests nach `main` ohne Abschnitt für die Kern-Version in `CHANGELOG.md` (oder mit Einträgen unter
  `[Unveröffentlicht]`) macht der Check **Changelog zur Version** rot (gleicher Workflow; ebenso als Pflicht-Check
  eintragen).
- Nach einem Release `main` zurück nach `develop` mergen (nimmt den `STABLE_CORE`-Eintrag mit).
- Der Zeitplan von „Kompanien abgleichen“ läuft auf `main`: Änderungen eines Kompanie-Repos (Logo, Farben) kommen
  mit dem freigegebenen Kern, also direkt als `stable`.
- „Kompanien abgleichen“ vergleicht je Programmcode mit dessen neuester Version (`find-pending.sh`,
  `updates.php --find`): Versionen von `develop` und `main` stoßen sich so nicht gegenseitig neu an.
- Die Environment `veroeffentlichen` muss Deployments von `main` **und** `develop` erlauben
  (Settings → Environments → veroeffentlichen → Deployment branches).

## Einen Kern veröffentlichen

Laufend: Jeder Pull Request nach `develop`, der für die Nutzer etwas ändert, trägt das in
[`CHANGELOG.md`](../CHANGELOG.md) unter `[Unveröffentlicht]` ein (Aufbau und Regeln stehen oben in der Datei).
Wege in der App stehen dort als Verweis, z. B. `[Einstellungen → Rollen](app:einstellungen/rollen)`; in der App öffnet
ein Antippen die Seite. Admins sehen das Changelog in der App unter *Einstellungen → Was ist neu*; es wird mit der App gebaut
(`scripts/changelog.php`). Wie die Doku zählt es nicht zum `coreCode`: Eine reine Änderung am Changelog ergibt
keine neue Version, sie kommt mit der nächsten. Führt ein Pull Request ein Thema fort, ändert er den bestehenden
Eintrag, statt einen neuen anzulegen; in der App sind ältere Versionen eingeklappt, die Liste soll trotzdem kurz bleiben.

1. Die Einträge unter `[Unveröffentlicht]` nach Thema zusammenfassen (ein Eintrag je Thema, Stand für die Admins).
   Dann `VERSION` erhöhen und im selben Pull Request nach `develop` in `CHANGELOG.md` aus `[Unveröffentlicht]` den Abschnitt
   `## [x.y.z] – JJJJ-MM-TT` machen (darüber ein neues, leeres `[Unveröffentlicht]`). Ohne diesen Abschnitt macht der
   Check **Changelog zur Version** den Release-PR rot (`php scripts/changelog.php --check --require-version`).
2. Jeder Merge nach `develop` baut für jede Kompanie eine neue Version im Kanal `early`.
3. Auf einer Installation mit **Vorabversionen erhalten** testen.
4. Release: Pull Request `develop → main` zusammenführen. „Kernversion freigeben“ läuft dann von selbst (siehe oben),
   ebenso „Tags setzen“ ([`tags-setzen.yml`](../.github/workflows/tags-setzen.yml)): Es legt `v<VERSION>` (z. B. `v1.4.0`)
   an, falls es den Tag noch nicht gibt, und verschiebt `v1` auf den Release-Commit. Das läuft als GitHub App
   (`KOMPANIE_APP_ID`, Environment `veroeffentlichen`); gilt für Tags im Kern-Repo ein Ruleset, gehört die App dort in
   die **Bypass list**. Von Hand: *Actions → Tags setzen → Run workflow* (setzt die Tags auf den Stand von `main`).
   Als Notfall-Knopf: *Actions → Kernversion freigeben → Run workflow* (gibt den Stand von `main` frei). Lässt der
   Branch-Schutz das Eintragen von `STABLE_CORE` nicht zu, meldet die Action es als Warnung; dann per Pull Request.
   Einzelne Kompanie oder bestimmte Version: *Actions → Versionen steuern* (`promote`, `withdraw`,
   `promote-checked` mit der Datei `STABLE_CORE`).

## Hotfix: dringende Korrektur ohne develop

Für einen Fehler in der freigegebenen Version, der nicht auf das nächste Release warten kann. Alles andere geht über
`develop`. Ein Hotfix enthält nur die Korrektur, keine neuen Funktionen.

1. Branch `hotfix/<kurzer-name>` von `main` anlegen (nicht von `develop`) und den Fehler beheben, mit Test.
2. Im selben Branch `VERSION` in der letzten Stelle erhöhen (z. B. `0.16.0` → `0.16.1`) und in `CHANGELOG.md` unter dem
   leeren `[Unveröffentlicht]` den Abschnitt `## [0.16.1] – JJJJ-MM-TT` ergänzen.
3. Pull Request `hotfix/… → main`. Ist die CI grün, als Merge-Commit zusammenführen. „Kernversion freigeben“ trägt den
   Code in `STABLE_CORE` ein, und „Kompanien abgleichen“ baut ihn für alle Kompanien mit laufender Wartung direkt als
   `stable`.
4. Gleich danach `main` zurück nach `develop` mergen (als Merge-Commit). Bei Konflikten in `CHANGELOG.md` bleiben die
   Einträge unter `[Unveröffentlicht]` oben, der Abschnitt des Hotfixes steht darunter.

Zu beachten:

- **Kein Test über `early`:** Der Hotfix geht direkt an alle. Vorher lokal testen; ist er fehlerhaft, die Version
  [zurückziehen](#zurückziehen).
- **Vorabversionen:** Installationen im Kanal `early` bekommen den Hotfix auch, weil er die höchste Nummer hat. Ihnen
  fehlen die neuen Funktionen aus `develop`, bis Schritt 4 eine neue early-Version ergibt.
- **Nur, solange `develop` keine höhere Kern-Version veröffentlicht hat:** Gibt es z. B. schon `0.17.0.1` in `early`,
  lehnt `updates.php` die `0.16.1` als zu alt ab. Dann die Korrektur über `develop` mit dem Release ausliefern. `VERSION`
  auf `develop` deshalb erst unmittelbar vor einem Release erhöhen.

## Was beim Veröffentlichen passiert

[`kompanien-abgleichen.yml`](../.github/workflows/kompanien-abgleichen.yml) findet alle öffentlichen Repos
der Organisation mit dem Topic `kompanie-app` (nicht archiviert) und laufendem Wartungsabo, deren Stand (Commit auf `main` und
`coreCode`) nicht der neuesten Version ihrer Update-Liste entspricht (`scripts/find-pending.sh`; ein Revert
auf einen früheren Stand ist also ein neuer Stand), und ruft für jedes
[`publish-kompanie.yml`](../.github/workflows/publish-kompanie.yml) auf (auch einzeln von Hand startbar):

1. **build** (ohne Geheimnisse): Branding aus `kompanie.json` und Logo, App, Bildschirmfotos mit
   Beispieldaten (`scripts/screenshots.sh`) und die Fotos für das Handbuch (`scripts/handbuch-bilder.sh`, in die
   gebaute Oberfläche unter `handbuch/bilder/`).
2. **publish** (Environment `veroeffentlichen`, ohne npm): Build-Ergebnis prüfen und übernehmen
   (`scripts/import-build.php`), dann `scripts/publish-release.sh`: nächste Versionsnummer, Pakete,
   `install.php` und signierte `release.json` (`scripts/package.php`), GitHub-Release `v<Version>` im
   Kompanie-Repo mit genau diesen vier Dateien, signierte Update-Liste `updates.json`, das ebenso signierte
   Changelog `changelog.json` (für noch nicht installierte Versionen in *Einstellungen → Was ist neu*) und Download-Seite
   auf dessen Branch `gh-pages`.

Kanal: `stable`, wenn der Programmcode schon geprüft ist (`STABLE_CORE`) oder sich nur das Aussehen ändert
(gleiche Kern-Version und gleicher `coreCode` wie die freigegebene Version); sonst `early`, als Vorab-Release.
Kern-Versionen mit einem zurückgezogenen Release gehen nie mehr direkt nach `stable`.
Das Release entsteht als **Entwurf** und wird erst öffentlich, wenn die Update-Liste es enthält. Ein erneuter
Lauf veröffentlicht nichts doppelt; bricht ein Lauf ab, ersetzt der nächste den Entwurf oder macht ihn
öffentlich. Veröffentlichte Releases werden nie geändert oder gelöscht: Gibt es eines, das nicht in der Liste
steht, oder fehlt die Liste, obwohl es Releases gibt, bricht der Lauf ab (siehe „Störungen“).

Pull Requests in einem Kompanie-Repo bauen nur eine Vorschau (`preview-kompanie.yml`): Pakete
(unsigniert) und Bildschirmfotos hängen als Ergebnis am Lauf.

## Gemeinsames Paket (mit Update-Schlüssel)

Neben den Paketen der Kompanien entsteht ein Paket für alle (`config/neutral`, [ADR 0012](adr/0012-gemeinsames-paket.md)). Die
Apps bekommen es nur mit dem Update-Schlüssel ihrer Kompanie aus dem Cockpit ([ADR 0013](adr/0013-updates-mit-schluessel.md));
Schlüssel legt man dort unter *ERP → Update-Schlüssel* an. Bis eine Kompanie umgestellt ist, kommen ihre Updates weiter aus ihrem Repo.

- „Kompanien abgleichen“ prüft mit `scripts/find-shared.sh`, ob der Stand schon im Cockpit ist, und ruft sonst nach den Kompanien
  [`publish-gemeinsam.yml`](../.github/workflows/publish-gemeinsam.yml) auf: gleicher Aufbau wie `publish-kompanie.yml`, im Job
  `publish` läuft `scripts/publish-shared.sh`. Derselbe Programmcode bekommt dieselbe Nummer wie bei den Kompanien.
- Die Adresse des Cockpits ist der Server aus `KOMPANIE_STATUS_URL`, Pfad `/updates/`. Ist die Variable leer, entsteht kein Paket.
- Der Branch `gemeinsam` hält den Stand: `updates.json` (signierte Liste, mit dem Changelog der neuesten Versionen),
  `gesendet.json` (zuletzt vom Cockpit angenommene Liste) und `install.php`. Nie löschen, sonst beginnen die Nummern von vorn.
- Bricht ein Lauf ab, holt der nächste den Rest nach. Kam ein Paket nie an, nimmt er die Version wieder heraus und baut neu.
- „Kernversion freigeben“ gibt auch das gemeinsame Paket frei. Unter *Versionen steuern* steht `gemeinsam` als Repo dafür.
- Fehlt dem Cockpit das Paket einer schon verteilten Version, bricht der Lauf ab: das Paket auf dem Server aus der Sicherung holen.

## Umstieg einer Kompanie auf das gemeinsame Paket

Die Umstiegsversion ([ADR 0014](adr/0014-umstiegsversion.md)) kommt über die alte Liste der Kompanie, übernimmt ihr Aussehen in die
Installation und holt danach alles vom Cockpit. Reihenfolge:

1. Im Cockpit einen Update-Schlüssel für die Kompanie anlegen (Kennung: ihr Repo, wie bisher).
2. Ihr Repo in die **Variable `KOMPANIE_UMSTIEG`** eintragen (am selben Ort wie `KOMPANIE_WARTUNG`, ein Name je Zeile). Der nächste
   Abgleich baut die Umstiegsversion, immer zuerst als `early`. Nennt `kompanie.json` etwas, das das gemeinsame Paket nicht
   kennt, bricht der Lauf ab und sagt, was.
3. Auf einer Installation mit **Vorabversionen erhalten** testen, dann freigeben: mit dem nächsten Release oder über
   *Versionen steuern* (`promote`).
4. Ein Admin trägt den Schlüssel in der App ein: *Einstellungen → Zustand und Updates*. Bis dahin gibt es keine neuen Versionen;
   die App weist darauf hin.
5. Erst wenn im gemeinsamen Paket eine freigegebene Version steht, bekommen Apps ohne Vorabversionen dort etwas Neues.
6. Laufen alle Installationen der Kompanie mit Schlüssel, ihre Zeile aus `KOMPANIE_WARTUNG` nehmen: Die alte Liste bleibt dann
   stehen. Repo, Releases und `gh-pages` bleiben, damit auch sehr alte Installationen noch umsteigen.

Die Zeile aus `KOMPANIE_UMSTIEG` nehmen, bevor jemand umgestiegen ist, macht den Schritt rückgängig: Der nächste Abgleich baut
wieder ein eigenes Paket. Apps, die schon umgestiegen sind, holt es nicht zurück.

## Zurückziehen

Im Kern-Repo *Actions → Versionen steuern → Run workflow*: Kompanie-Repo (oder `gemeinsam`), Aktion `withdraw`, Version.
`stable` fällt auf die letzte schon einmal freigegebene Version derselben Hauptversion zurück;
Installationen auf der zurückgezogenen Version spielen sie automatisch ein (außer dort, wo automatische
Updates gesperrt sind, z. B. in WordPress per `AUTOMATIC_UPDATER_DISABLED`; dann zeigt die Statusseite den
Wechsel an). **Gibt es keine solche Version**
(z. B. die erste Version einer neuen Hauptversion), bleiben die Installationen auf der zurückgezogenen
Version; ihre Statusseite zeigt das rot an. Dann eine korrigierte Version veröffentlichen und freigeben.

## Störungen

- **`gh-pages` oder `updates.json` gelöscht:** Aus dem Git-Verlauf wiederherstellen (z. B. eine lokale Kopie
  zurückpushen). Eine neue Liste wird bewusst nicht angelegt, solange es Releases gibt: Sie begänne mit
  niedrigeren Nummern als die installierten Versionen.
- **Veröffentlichtes Release ohne Listeneintrag:** von Hand prüfen (Dateien gegen eine Sicherung), dann
  Release **und Tag** `v<Version>` löschen (das Tag braucht wegen des Rulesets Ausnahmerechte); der nächste
  Lauf veröffentlicht unter derselben Nummer neu.
- **Entwurf eines abgebrochenen Laufs:** nichts zu tun; der nächste Lauf ersetzt ihn oder veröffentlicht ihn
  (der Abgleich erkennt auch einen Listeneintrag, dessen Release noch nicht öffentlich ist). Freigeben lässt
  sich ein Entwurf nicht.
- **Formel von `coreCode` geändert:** Dann entspricht kein Listeneintrag mehr dem aktuellen Stand, und jede
  Kompanie wird einmal neu veröffentlicht (zuerst `early`). `STABLE_CORE` mit der neuen Prüfsumme eintragen.
- **Kompanie-Repo nie umbenennen:** Name und Adresse der Update-Liste stehen in jeder Installation.
- **Zeitplan steht still:** Bei öffentlichen Repos schaltet GitHub „Kompanien abgleichen“ nach 60 Tagen ohne
  Aktivität im Kern-Repo ab. Dann unter *Actions* wieder einschalten; spätestens bei jedem Kern-Release prüfen,
  ob der letzte Lauf aktuell ist.

## Schlüsselwechsel

Neuen Schlüssel erzeugen, öffentlichen Schlüssel **zusätzlich** in `TrustedKeys` eintragen, als Kern-Version
ausliefern und warten, bis alle Installationen sie haben (Statusseite/Statusmeldungen). Erst dann das Secret
austauschen. Den alten Eintrag entfernen, wenn keine Installation mehr eine ältere Version hat.

## Von Hand (lokal)

```sh
KOMPANIE_CONFIG=pfad/kompanie.json KOMPANIE_ASSETS=pfad/assets scripts/build-frontend.sh
php scripts/package.php --config=pfad/kompanie.json --version=0.1.0.1 --out=dist/release   # unsigniert
KOMPANIE_CONFIG=pfad/kompanie.json scripts/screenshots.sh dist/screenshots
php scripts/download-page.php --out=dist/site --screenshots=dist/screenshots              # Vorschau ohne Downloads
```
