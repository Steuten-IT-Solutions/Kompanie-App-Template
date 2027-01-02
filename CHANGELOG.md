# Changelog

Was sich in der Kompanie-App von Version zu Version ändert, in Worten für Admins. Admins sehen diese Liste auch in der
App unter [Einstellungen → Was ist neu](app:einstellungen/neuerungen), jeweils passend zur installierten Version.

Pflege (siehe [docs/RELEASE.md](docs/RELEASE.md)):

- Jeder Pull Request nach `develop`, der etwas für die Nutzer der App ändert, ergänzt einen Eintrag unter
  `[Unveröffentlicht]`, im passenden Unterabschnitt: `Neu`, `Geändert`, `Behoben`, `Entfernt` oder `Sicherheit`.
  Interne Änderungen (Tests, CI, Werkzeuge zum Veröffentlichen) gehören nicht hierher.
- Ein Pull Request, der ein Thema fortführt (z. B. weitere Blöcke, mehr zum Schwarzen Brett), ändert den bestehenden
  Eintrag zu diesem Thema, statt einen neuen anzulegen. Ein Eintrag beschreibt den Stand für die Admins, nicht die
  einzelnen Schritte dorthin.
- Wer `VERSION` erhöht, fasst vorher die Einträge unter `[Unveröffentlicht]` nach Thema zusammen und macht dann aus
  `[Unveröffentlicht]` den Abschnitt `## [x.y.z] – JJJJ-MM-TT` und legt darüber einen
  neuen, leeren `[Unveröffentlicht]` an. Ein Release `develop → main` ist nur mit diesem Abschnitt möglich
  (`php scripts/changelog.php --check --require-version`).
- Wo ein Eintrag sagt, wo man etwas findet oder einstellt, steht der Weg als Verweis in die App:
  `[Einstellungen → Rollen](app:einstellungen/rollen)`, mit der Adresse der Seite ohne `#/` (in der App z. B.
  `#/einstellungen/rollen`, `#/verwaltung/aemter`). In der App lässt sich der Weg antippen und öffnet die Seite. Ein Weg
  nur als Text (`*Einstellungen → …*`, `*Verwaltung → …*`) lehnt die Prüfung ab, ebenso ein Verweis auf eine Seite, die
  es nicht gibt (`packages/frontend/test/changelogLinks.test.ts`).
- Jeder Eintrag beginnt mit einem fetten Titel und einem Doppelpunkt: `- **Titel**: Beschreibung`. In der App steht
  eingeklappt nur der Titel, er muss also für sich sagen, was sich geändert hat (z. B. „Benachrichtigungen auch per
  E-Mail“ statt nur „Benachrichtigungen“). Ein Eintrag ohne Titel lehnt die Prüfung ab.
- Die Version ist die Kern-Version (`1.4.0`), nicht die einer Kompanie (`1.4.0.27`).

## [Unveröffentlicht]

### Geändert

- **Blöcke übersichtlicher bearbeiten**: Beim Bearbeiten von [Seiten](app:verwaltung/seiten), News und Nachrichten am
  Schwarzen Brett steht jeder Block jetzt als Zeile mit Symbol, Name und Kurzinfo da und klappt zum Bearbeiten auf. Die
  Reihenfolge änderst du durch Ziehen am Griff links, und mit dem kleinen + fügst du einen Block an einer beliebigen Stelle
  ein. Die Einstellungen des Countdowns sind in Rubriken geordnet, die Vorschau steht am Computer daneben und am Handy
  darüber.
- **Neue Seite über eine Karte mit Plus anlegen**: Unter [Verwaltung → Einrichtungen → Seiten](app:verwaltung/seiten) steht
  das leere Formular nicht mehr dauernd unter der Liste und auch nicht mehr unter einer Seite, die du gerade bearbeitest. Die
  Karte *Neue Seite* am Ende der Liste öffnet es.

### Behoben

- **Anmeldung über die Webseite führt nach „Passwort vergessen“ zurück in die App**: Meldet ihr euch über eure Webseite mit
  WordPress an, landete man nach dem Festlegen eines neuen Passworts im Profil der Webseite und war in der App nicht
  angemeldet. Auch Plugins, die nach der Anmeldung auf eine andere Seite umleiten, lenken nicht mehr an der App vorbei. Die
  Anmeldeseite darf jetzt bis zu einen Tag offen bleiben, und kommt eine Anmeldung nicht an, sagt die App das. Spiele dazu
  nach dem Update der App in WordPress unter *Plugins* auch das Update von *Kompanie-Verbindung* ein.

### Behoben

- **Abstand zum Rand beim Bearbeiten**: Beim Bearbeiten von Seiten, Sponsoren, Titeln, Dienstgraden, Ämtergruppen und
  Kompanien klebten Felder und Knöpfe am Rand der Karte.
- **Countdown-Vorschau bei ganztägigen Terminen ohne falsche Uhrzeit**: Zählte ein Countdown bis zu einem ganztägigen
  Termin, zeigte die Vorschau beim Bearbeiten „02:00 Uhr“ (im Winter „01:00 Uhr“). Die fertige Seite war nicht betroffen.
- **Testsystem: verständlicher Hinweis zu Benachrichtigungen**: Unter [Einstellungen → Zustand und
  Updates](app:einstellungen/zustand) stand auf einem [Testsystem](app:einstellungen/testsystem), dem Server fehle etwas und
  der Hoster solle helfen. Jetzt steht dort, dass ein Testsystem absichtlich keine Benachrichtigungen verschickt, und die
  Zeile ist grün.

## [0.21.0] – 2027-01-01

### Neu

- **Name, Farben und Logo selbst ändern**: In der eigenständigen Version legst du unter [Einstellungen →
  Aussehen](app:einstellungen/aussehen) fest, wie eure App heißt und aussieht: Name, Begrüßung, Willkommenstext, Farben,
  Schrift für Überschriften und Logo. Eine Vorschau zeigt das Ergebnis hell und dunkel, die App-Symbole entstehen aus dem
  Logo von selbst. Wer die App schon auf dem Handy hat, bekommt nach einem neuen Logo einmal eine kurze Anleitung, wie das
  neue Symbol auf den Startbildschirm kommt. Die Farben der dunklen Darstellung berechnet die App, oder du legst sie selbst
  fest. Das ganze Aussehen lässt sich als Variante speichern und später wieder auswählen, z. B. für ein Jubiläum. Solange du
  nichts einträgst, bleibt alles wie bisher.
- **Weitere Bezeichnungen selbst ändern**: Unter [Einstellungen → Navigation](app:einstellungen/navigation) gibst du jetzt
  auch Bereichen einen eigenen Namen, die nicht unten in der Leiste stehen, z. B. Punkten, Strafen, Titeln, Anwesenheit
  oder Umfragen. Auch das Wort „Dienstgrad“ lässt sich ändern, z. B. in „Rang“. Der Name gilt überall in der App, auch in
  Benachrichtigungen und Mails. Für weitere Sprachen trägst du ihn unter [Einstellungen →
  Sprachen](app:einstellungen/sprachen) ein.
- **Updates mit Update-Schlüssel**: Nach und nach holen die eigenständigen Apps neue Versionen mit einem Schlüssel, den jede
  Kompanie von den Betreuern der App bekommt. Ist eure App so weit, weist sie darauf hin, und ein Admin trägt ihn einmal unter
  [Einstellungen → Zustand und Updates](app:einstellungen/zustand) ein. Aussehen und Daten bleiben, wie sie sind. Ohne Schlüssel
  läuft die App weiter, bekommt aber keine neuen Versionen.

### Behoben

- **Adresse für den Cronjob immer sichtbar**: In der eigenständigen Version steht unter
  [Einstellungen → Zustand und Updates](app:einstellungen/zustand) bei „Hintergrundaufgaben“ jetzt auch dann die Adresse für
  den Cronjob beim Hoster, wenn die Zeile grün ist. Läuft der Cronjob, steht dort stattdessen, wann er zuletzt lief.
- **Logo auf der Anmeldeseite nicht mehr zu groß**: Es ragte in der eigenständigen Version am Rechner über die Karte hinaus.
  Jetzt steht es klein und mittig über dem Namen.
- **Update sofort vollständig wirksam**: In der eigenständigen Version konnte nach einem Update bei manchen Hostern noch
  eine Zeit lang ein Teil des alten Programms weiterlaufen, obwohl die App schon die neue Version anzeigte. So fehlten z. B.
  Name, Farben und Logo in einer Sicherung, die direkt nach dem Update entstand.
- **Grund einer gescheiterten Update-Suche gleich sichtbar**: Klappt „Nach Updates suchen“ unter
  [Einstellungen → Zustand und Updates](app:einstellungen/zustand) nicht, steht der Grund jetzt direkt über dem Knopf statt
  ganz unten.
- **Testsystem: Update ohne Rückfrage zu Google Drive**: Hatte ein [Testsystem](app:einstellungen/testsystem) aus der
  Sicherung der echten App die Sicherungen in Google Drive übernommen, meldete es bei jedem Update, dass die Sicherung in
  Google Drive nicht geklappt hat. Jetzt lässt es diesen Schritt aus; die Sicherung auf dem Server entsteht weiterhin.

## [0.20.0] – 2026-12-30

### Neu

- **Umzug von WordPress in die eigenständige Version**: Die eigenständige Version spielt unter
  [Einstellungen → Datensicherung](app:einstellungen/datensicherung) jetzt auch eine Sicherung der WordPress-Version ein. Alle Benutzer
  von WordPress werden zu Konten der App und melden sich mit ihrem bisherigen Benutzernamen und Passwort an; Rollen und
  Daten bleiben erhalten, auf Wunsch auch das Änderungsprotokoll (Häkchen beim Herunterladen der Sicherung). Der
  Installer richtet die App dafür auf Wunsch auch in einem eigenen Ordner neben WordPress ein, auch als **Testkopie**:
  Sie verschickt keine E-Mails und Benachrichtigungen und ändert nichts in Google Drive. Sie bekommt die neueste Version,
  auch eine Vorabversion.
- **Eigenständige App mit WordPress verbinden**: Ein kleines Plugin verbindet eine WordPress-Webseite mit der eigenständigen
  App. Alle melden sich mit ihrem Benutzer von WordPress an, neue Konten und geänderte Passwörter gleichen sich von selbst ab,
  und WordPress zeigt auf Wunsch Termine, Galerie, Ämter und Mitglieder aus der App. Plugin und Anleitung stehen unter
  [Einstellungen → WordPress](app:einstellungen/wordpress).
- **Schalter für Testsysteme**: Betreibt ihr eine zweite App zum Ausprobieren, macht ihr sie unter
  [Einstellungen → Testsystem](app:einstellungen/testsystem) zum Testsystem. Sie verschickt dann keine E-Mails und
  Benachrichtigungen, ändert nichts in Google Drive, und ihr App-Symbol trägt einen roten Streifen „TEST“. Eine eingespielte
  Sicherung ändert den Schalter nicht. Statusmeldungen an die Betreuer der App gehen weiter, wenn ihr ihnen zugestimmt habt,
  dort steht die App dann als Testsystem. Es gibt den Schalter nur in der eigenständigen Version.
- **Anfragen-Protokoll auch in der eigenständigen App**: Unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand)
  lässt sich jetzt auch dort eine Woche lang aufzeichnen, welche Anfragen beim Webspace ankommen, mit Verbindung auch die von
  WordPress. Vorgabe ist aus.

### Behoben

- **Einrichtungsassistent zeigt nur noch den aktuellen Schritt**: Der Abschnitt „Google-Zugang“ blieb bei der ersten
  Einrichtung auch in allen späteren Schritten stehen.
- **Große Sicherungen lassen sich wieder einspielen**: _Sicherung wiederherstellen_ unter
  [Einstellungen → Datensicherung](app:einstellungen/datensicherung) brach auf manchem Webspace mit „Fehler 413“ ab, weil die
  Datei zu groß für eine Anfrage war. Die App lädt sie jetzt in kleinen Stücken hoch und zeigt den Fortschritt.
- **Kurze Hinweise bleiben lange genug stehen**: Kamen zwei Hinweise wie „Nachricht geändert“ kurz nacheinander,
  verschwand der zweite manchmal sofort wieder.

### Sicherheit

- **Baustein für den Mailversand auf PHPMailer 7.5.3 aktualisiert**: Darin ist eine Schwachstelle behoben, die nur bei
  japanischen Zeichensätzen auftritt. Die App verschickt Mails immer in UTF-8 und war nach unserer Prüfung nicht betroffen.

## [0.19.0] – 2026-12-27

### Neu

- **Eigenes Konto selbst löschen**: Jede Person kann ihr Konto unter [Meins → Konto](app:meins/konto) im Bereich „Konto
  löschen“ mit ihrem Passwort endgültig löschen. Anmeldung, E-Mail-Adresse, Einstellungen und persönliche Angaben fallen weg,
  Mitglieder stehen danach als ausgetreten bei den Ehemaligen. Für die Chronik bleiben Name, Foto, Ein- und Austritt, Ämter,
  Punkte, Dienstgrad und Titel. Der letzte Admin kann sein Konto nicht löschen. In der WordPress-Version bleibt der Benutzer
  in WordPress; ihn löscht dort ein Administrator.
- **Einzelne Personen für Gäste ausblenden**: Möchte jemand nicht öffentlich zu sehen sein, setzt ihr bei der Person unter
  „Konto und Rolle“ den Haken **Für Gäste ausblenden**. Für mehrere auf einmal gibt es den Knopf in
  [Verwaltung → Mitglieder](app:verwaltung/mitglieder) und [Verwaltung → Ehemalige](app:verwaltung/ehemalige), den Haken
  auch beim Anlegen und Freigeben. Wer nicht zur Kompanie gehört, sieht die Person dann weder in den Listen noch ihr Foto;
  bei Ämtern steht „Nicht öffentlich“ statt des Namens. Mitglieder, Anwärter und die Verwaltung
  sehen sie weiter. Ohne Haken ändert sich nichts.
- **Block „Neueste Beiträge“**: Eigene Seiten, Neuigkeiten und Nachrichten am Brett können die letzten Beiträge aus den
  Neuigkeiten zeigen. Er steht beim Einfügen eines Blocks unter „Text und Medien“.
- **Eigene Seiten als Entwurf vorbereiten**: Unter [Verwaltung → Seiten](app:verwaltung/seiten) könnt ihr eine neue Seite
  als Entwurf anlegen oder Änderungen an einer bestehenden als Entwurf speichern. Andere sehen sie erst nach dem
  Veröffentlichen. Veröffentlichte Seiten lassen sich zurückziehen.
- **Benachrichtigung nach einem automatischen Update**: Hat die App selbst eine neue Version eingespielt, bekommen alle,
  die Updates einspielen dürfen, die Nachricht „Version … wurde automatisch installiert.“, auf dem Gerät und, wenn nicht
  abgeschaltet, per E-Mail. Sie öffnet [Einstellungen → Was ist neu](app:einstellungen/neuerungen). Auch wenn die App
  eine zurückgezogene Version ersetzt, kommt eine Nachricht. Für von Hand eingespielte Versionen kommt keine. Die Art
  heißt in den Benachrichtigungen jetzt **Updates: neue Version verfügbar oder installiert**; wer sie abgeschaltet hat,
  bekommt weiterhin nichts.

### Geändert

- **Konten von Ehemaligen bleiben bestehen**: Wer ausscheidet, kann sich weiter anmelden und sieht dann, was Gäste sehen,
  jetzt auch in der eigenständigen Version (auch schon eingetragene Ehemalige). Die
  [Aufbewahrungsfrist](app:einstellungen/aufbewahrung) löscht nur noch persönliche Angaben wie Anschrift, Handynummer,
  Geburtstag, Strafen und Anwesenheiten. Anmeldung, E-Mail-Adresse, Einstellungen und Benachrichtigungen bleiben. Ein neues
  Startpasswort gibt es bei Bedarf auch für Ehemalige, auf ihrer Seite unter _Konto und Rolle_.
- **Aufbewahrungsfrist für Ehemalige steht jetzt in den Einstellungen**: Nach wie vielen Jahren die App die persönlichen
  Angaben von Ehemaligen löscht, stellt ihr unter [Einstellungen → Aufbewahrungsfrist](app:einstellungen/aufbewahrung)
  ein statt in der Verwaltung unten in der Liste der Ehemaligen. Eine schon eingestellte Frist bleibt.
- **Änderungsprotokoll wird jetzt in den Einstellungen ein- und ausgeschaltet**: Der Schalter und die Löschfrist stehen
  unter [Einstellungen → Änderungsprotokoll](app:einstellungen/aenderungsprotokoll). Die Liste der Änderungen bleibt unter
  [Verwaltung → Änderungen](app:verwaltung/aenderungen).
- **Galerie-Meldung unter „Zustand der App“ nennt den Grund**: Konnte die App Bilder oder Videos nicht laden, steht
  unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) jetzt, woran es liegt, z. B. „3 Videos haben
  ein Format, das die App nicht abspielen kann (nur MP4 und WebM)“, und was zu tun ist. Bisher stand dort immer „z. B.
  beschädigte Dateien“. **Betroffene Dateien anzeigen** öffnet gleich die Liste unter
  [Einstellungen → Galerie](app:einstellungen/galerie).
- **Neue Fehlermeldungen werden nicht mehr bei GitHub gespeichert**: Leitet ihr eine Meldung unter
  [Verwaltung → Fehlermeldungen](app:verwaltung/meldungen) an die Betreuer der App weiter, speichern sie die Meldung nur noch
  auf ihrem Server und löschen sie spätestens 30 Tage, nachdem sie erledigt ist. Die Zustimmung unter „Fehler melden“ sagt das
  jetzt auch so. Nennt eure Datenschutzerklärung dafür noch GitHub, passt sie bitte an.

### Behoben

- **Umsortieren springt nicht mehr zurück**: Wer Rollen, Titel oder andere Listen mehrmals schnell hintereinander
  verschob, sah selten wieder eine ältere Reihenfolge. Der nächste Schritt ging dann von dort aus, und eine Verschiebung
  ging verloren.
- **Geplante Aufgaben fallen nicht mehr aus**: In der eigenständigen Version mit MySQL oder MariaDB konnte eine geplante
  Aufgabe, z. B. das Aufräumen am Schwarzen Brett, in seltenen Fällen ausfallen und kam erst beim nächsten Mal wieder
  dran.
- **Gleichzeitige Zu- und Absagen gehen nicht mehr verloren**: Antworteten zwei Personen im selben Augenblick auf
  Termine, konnte unter WordPress (und sonst mit MySQL oder MariaDB) selten eine Antwort mit „Es ist ein Fehler
  aufgetreten“ scheitern. Zu viele Zusagen für begrenzte Plätze gab es dadurch nicht.

### Sicherheit

- **E-Mail-Adresse anderer Personen besser geschützt**: Wer nur **Persönliche Angaben pflegen** darf, ändert die
  E-Mail-Adresse von Personen mit Zugang nicht mehr; dafür braucht es jetzt zusätzlich das Recht, Mitglieder anzulegen.
  Handynummer, Adresse und Mitglieder ohne Zugang pflegt die Rolle wie bisher. Die Rechte stehen unter
  [Einstellungen → Rollen](app:einstellungen/rollen). In der eigenständigen Version bekommt bei einer Änderung außerdem
  die bisherige Adresse einen Hinweis, wenn der Mailversand eingerichtet ist.
- **Neues Passwort beendet alle Zugänge**: Zugänge für KI-Assistenten und das Kalender-Abo enden jetzt auch, wenn das
  Passwort außerhalb der App neu gesetzt wird, z. B. über WordPress oder auf dem Server.
- **Galerie folgt den Rechten von Gast**: Ist die Galerie aus oder hat die Rolle **Gast** sie nicht, liefert die App auch
  öffentliche Bilder und Videos nur noch an Personen aus, die sie sehen dürfen.
- **Benutzername und E-Mail-Adresse eindeutig**: In der eigenständigen Version kann ein Benutzername nicht mehr die
  E-Mail-Adresse einer anderen Person sein und umgekehrt.
- **KI-Assistent verbinden zeigt das Ziel deutlicher**: Hat ein Programm seinen Namen selbst angegeben, steht das jetzt
  dabei, die Adresse, an die der Zugang geht, ist groß zu sehen, und **Nur lesen** ist vorgewählt.

## [0.18.0] – 2026-12-23

### Neu

- **Was ist neu zeigt auch neuere Versionen**: Unter [Einstellungen → Was ist neu](app:einstellungen/neuerungen) stehen
  jetzt auch die Änderungen von Versionen, die es schon gibt, die bei euch aber noch nicht installiert sind. So seht ihr
  vor einem Update, was es bringt. Sie tragen das Zeichen **noch nicht installiert**, die laufende Version das Zeichen
  **installiert**, auch wenn sie eine Vorabversion ist. Vorabversionen erscheinen nur, wenn ihr sie unter
  [Einstellungen → Zustand und Updates](app:einstellungen/zustand) eingeschaltet habt.
- **Hinweis, wenn die Datensicherung veraltet ist oder scheitert**: Wer die Einstellungen verwalten darf, bekommt jetzt
  von selbst eine Benachrichtigung, wenn die letzte Sicherung außerhalb des Servers über 30 Tage alt ist oder eine
  automatische Sicherung nicht klappt. Bisher stand das nur unter
  [Einstellungen → Zustand und Updates](app:einstellungen/zustand).
- **Passwort vergessen per E-Mail**: In der eigenständigen Version können Mitglieder ihr Passwort jetzt selbst neu
  festlegen. Im Anmeldeformular steht dafür **Passwort vergessen?**, der Link kommt per Mail und gilt 60 Minuten. Nötig
  sind ein eingerichteter [Mailversand](app:einstellungen/email) und eine E-Mail-Adresse beim Konto. Ein neues
  Startpasswort durch Admins geht weiterhin.
- **Angemeldete Geräte sehen und abmelden**: In der eigenständigen Version zeigt [Meins → Konto](app:meins/konto) unter
  **Angemeldete Geräte**, auf welchen Geräten man angemeldet ist und wann sie zuletzt benutzt wurden. Einzelne oder alle
  anderen lassen sich dort abmelden, z. B. nach dem Verlust eines Handys.
- **Zweiter Faktor bei der Anmeldung**: In der eigenständigen Version können alle ihre Anmeldung unter
  [Meins → Konto](app:meins/konto) zusätzlich mit einem Code aus einer Authenticator-App schützen. Dazu gibt es zehn
  Ersatzcodes für den Fall, dass das Handy fehlt. Admins können ihn bei anderen zurücksetzen. Er ist freiwillig.
- **Einstellungen durchsuchen**: Die [Einstellungen](app:einstellungen) haben oben ein Suchfeld. Es findet die Seite auch
  über das, was dort einzustellen ist, z. B. „SMTP“, „Backup“ oder „Terminarten“.

### Geändert

- **Meins mit Tabs statt Aufklappmenü**: Oben unter **Meins** stehen jetzt alle eigenen Bereiche als Tabs mit Symbol und
  Name, z. B. Übersicht, Punkte und Konto. Man sieht sie auf einen Blick und wechselt mit einem Tipp, ohne erst ein Menü
  aufzuklappen. Auf dem Handy stehen sie bei vielen Bereichen in zwei Zeilen, am Computer in einer.
- **Eintritt pflegt nur noch die Verwaltung**: Mitglieder können ihren Eintritt nicht mehr selbst eintragen, ändern oder
  ausblenden; sie sehen ihn unter [Meins](app:meins). **Der Eintritt ist damit bei allen
  öffentlich:** Er steht in der Mitgliederliste auf der Seite des Mitglieds, auch ohne Anmeldung und auch, wenn er bisher
  ausgeblendet war. Eintragen und ändern kann ihn, wer Mitglieder anlegen darf, unter
  [Verwaltung → Mitglieder](app:verwaltung/mitglieder) beim jeweiligen Mitglied.

### Behoben

- **Abgemeldete Ansicht nach der Anmeldung**: Sehr selten blieb direkt nach der Anmeldung oder nach geänderten Rechten
  beim nächsten Öffnen die alte Ansicht stehen, bis man die App selbst neu lud. Die App versucht es jetzt von selbst noch
  einmal.
- **Keine Überbuchung bei begrenzten Plätzen**: Sagten bei einem Termin mit begrenzten Plätzen mehrere Personen im selben
  Augenblick zu, konnten mehr Zusagen entstehen als Plätze da waren. Jetzt bekommt jeden Platz nur eine Person, die
  anderen kommen auf die Warteliste.
- **Listen mit der Tastatur bedienen**: Zeilen in Listen, z. B. unter [Verwaltung → Mitglieder](app:verwaltung/mitglieder)
  oder im Handbuch, lassen sich jetzt auch mit der Tabulator- und der Eingabetaste und mit einem Screenreader öffnen.
- **Name der Seite im Browser-Tab**: Tabs, Verlauf und Lesezeichen nennen jetzt die geöffnete Seite, z. B. „Termine“,
  statt überall nur den Namen der Kompanie.
- **Bestätigungslink noch einmal öffnen**: Wer den Link aus der Mail zur Anfrage auf einen Zugang ein zweites Mal öffnet,
  sieht jetzt, dass die Adresse bestätigt ist und die Anfrage wartet. Bisher hieß es, der Link sei ungültig.
- **Hinweis bei falscher Internetadresse**: Eine unvollständige Adresse in den Einstellungen oder an einem Termin meldete
  „Es ist ein Fehler aufgetreten“. Jetzt steht dort, was falsch ist.
- **Inaktive Einträge besser lesbar**: Inaktive Titel, Dienstgrade, Kompanien und Katalogeinträge waren zu blass.

### Sicherheit

- **KI-Zugang besser geschützt**: Fremde konnten mit vielen unbenutzten Einträgen verhindern, dass sich neue
  KI-Assistenten verbinden. Jetzt ist die Zahl je Absender begrenzt, und nie benutzte Einträge weichen, wenn es zu viele
  werden. Außerdem folgt die App keinen Weiterleitungen mehr, wenn sie die Angaben eines KI-Programms lädt.
- **Baustein für den Mailversand aktualisiert**: Die eigenständige Version liefert PHPMailer 7.5.0 mit. Darin ist eine
  Schwachstelle behoben, die die App nach unserer Prüfung nicht betraf.

## [0.17.0] – 2026-12-22

### Neu

- **Genaue Versionen für KI-Assistenten**: Ein verbundener KI-Assistent eines Admins liest im Zustand der App jetzt
  auch die genauen Versionen von PHP und Datenbank (MySQL, MariaDB oder SQLite) und bei WordPress von WordPress, dem
  aktiven Theme und allen installierten Plugins, auch inaktiven. So kann er prüfen, ob etwas veraltet ist. Die Angaben
  sehen nur Admins; sie gehen nicht mit den Statusmeldungen an die Betreuer der App. Siehe
  [Einstellungen → KI-Assistenten](app:einstellungen/ki-zugang).
- **Bilder und Videos aus dem Handy an die App teilen**: Auf Android lassen sich Bilder und Videos in der Galerie des
  Handys über **Teilen** direkt an die installierte App schicken. Die App öffnet dann
  [Galerie → Bilder und Videos einreichen](app:galerie/einreichen) mit den Dateien schon ausgewählt; Album wählen,
  Haken setzen, einreichen. Wer die Galerie verwalten darf, lädt sie dort ohne Prüfung direkt in ein Album hoch (auf
  Wunsch intern). Das geht mit Chrome und Samsung Internet, nicht auf dem iPhone. Schon installierte Apps
  bekommen das, sobald Android ihre Angaben neu abholt (kann ein paar Tage dauern), sofort nach einer Neuinstallation.
- **Hochladen in die Galerie läuft weiter, auch nach dem Schließen**: Beim Einreichen, beim Hochladen in ein Album unter
  [Einstellungen → Galerie](app:einstellungen/galerie) und beim Teilen legt die App die Dateien zuerst auf dem Gerät ab.
  Mit Chrome und Samsung Internet lädt der Browser dann selbst im Hintergrund hoch, auch bei geschlossener App, mit
  Fortschritt in einer Benachrichtigung. Auf dem iPhone, in Safari und Firefox geht das nicht; dort macht die App beim
  nächsten Öffnen oder nach einem Funkloch dort weiter, wo sie stand, ohne Angekommenes doppelt zu schicken. Ein Hinweis
  oben in der App zeigt, wie weit es ist.

### Geändert

- **Konto-Seite mit eingeklappten Bereichen**: Unter [Meins → Konto](app:meins/konto) sind alle Bereiche (Kontakt,
  Geburtstag, Benachrichtigungen, Signatur, Darstellung, Kalender abonnieren, KI-Assistenten, Passwort ändern usw.)
  zunächst eingeklappt; nur Name und Rolle stehen offen da. Ein Tipp auf die Überschrift klappt einen Bereich auf.
  Wer von **Signatur einrichten** am Brett oder bei einer E-Mail kommt, findet die Signatur schon aufgeklappt.

## [0.16.0] – 2026-12-21

### Neu

- **Links in PDFs antippen**: In einer PDF, die die App selbst anzeigt (unter [Dokumente](app:dokumente) und bei Anhängen
  an [Terminen](app:termine)), lassen sich Links jetzt direkt antippen. Webadressen und E-Mail-Adressen öffnen sich
  außerhalb der App, Verweise auf eine andere Seite der PDF springen dorthin. Auch Adressen, die nur als Text dastehen
  („www.…“, „name@…“), sind anklickbar. Die PDF muss dafür nicht mehr extern geöffnet werden.
- **Eintritt im persönlichen Zeitstrahl**: Auf der Seite einer Person unter [Mitglieder](app:mitglieder), in
  [Meins](app:meins) und in den Mitgliedsdetails der Verwaltung steht der Eintritt jetzt als eigener Punkt zwischen den
  Ämtern, an seinem Jahr (mit Datum, wenn eins eingetragen ist). Er erscheint nur, wo man den Eintritt auch oben bei
  den Angaben sieht, also soweit die Person ihn zeigt.
- **Filter in der Nutzungsliste**: In [Einstellungen → Nutzung](app:einstellungen/nutzung) lässt sich die Liste
  **Mitglieder** nach **Kontoart** (aktive Konten, ohne Zugang, Ehemalige) und nach **Rolle**, auch Zusatzrollen,
  filtern. Am Anfang zeigt sie nur aktive Konten: Mitglieder ohne Zugang und Ehemalige können die App nicht nutzen und
  standen bisher bei „Nur, wer seit 30 Tagen nicht aktiv war“ mit drin. Ehemalige fehlten bisher ganz und lassen sich
  jetzt mit ihrer Nutzung von vor dem Ausscheiden ansehen.
- **Dateien und Dokumente an Terminen aus der App**: An Termine, die ihr in der App pflegt, lassen sich jetzt Dateien
  hängen, z. B. ein Flyer oder die Tagesordnung: beim Anlegen oder Bearbeiten unter **Anhänge** mit **Datei anhängen**,
  oder vorhandene [Dokumente](app:dokumente) mit **Dokument wählen** verknüpfen, sowohl bei den
  [öffentlichen Terminen](app:termine/verwalten) als auch im [internen Kalender](app:termine/kalender) (Quelle „In der
  App pflegen“). Die Dateien stehen im aufgeklappten Termin mit 📎, genau wie Anhänge aus Google Kalender: PDFs und
  Bilder öffnen sich in der App, alles andere zum Herunterladen, einmal geöffnet auch offline. Dateien an öffentlichen
  Terminen sieht jeder, der den Termin sieht, auch ohne Anmeldung; an internen Terminen jeder mit dem internen
  Kalender. Das gilt auch für verknüpfte Dokumente, die unter Dokumente nur intern oder eingeschränkt sind; bei
  öffentlichen Terminen warnt das Formular deutlich, dass ein Dokument dadurch öffentlich wird. Erlaubt ist jede Datei bis 20 MB. Das Änderungsprotokoll nennt angehängte und entfernte Dateien und Dokumente.
- **Anhänge an Terminen aus Google Kalender**: Hängt ihr in Google Kalender Dateien an einen Termin (z. B. die
  Tagesordnung), stehen sie in der App unter [Termine](app:termine) im aufgeklappten Termin mit 📎. Wer den Termin sieht,
  kann sie öffnen: PDFs, Bilder sowie Google Docs, Tabellen und Präsentationen (als PDF) in der App, andere Dateien zum
  Herunterladen. Unter jeder geöffneten Datei steht **Herunterladen**. Einmal geöffnet, sind sie auch offline da. Die App holt die Datei selbst über den
  [Google-Zugang](app:einstellungen/google), Mitglieder brauchen also kein Google-Konto und keine Freigabe in Drive.
  Dateien über 20 MB (bei Google Docs über 10 MB) lassen sich nicht über die App öffnen; Google-Formulare und Anhänge ohne
  Google-Zugang (nur Kalender-IDs mit API-Schlüssel) öffnen sich in Google Drive. Bestehende Termine zeigen ihre Anhänge nach der nächsten Aktualisierung des Kalenders.
- **Suche in den Dokumenten**: Über der Liste der [Dokumente](app:dokumente) und in **Dokumente verwalten** steht ein
  Suchfeld. Es findet Titel, Kategorien und den Text in PDF-, Word-, Excel-, PowerPoint- und OpenDocument-Dateien
  schon beim Tippen und zeigt jede Fundstelle in der Datei mit einem Ausschnitt (die ersten drei, weitere auf Tipp). Ein
  Tipp auf eine Fundstelle öffnet die PDF genau dort, das Wort ist markiert; mit ‹ › springst du zur vorigen oder nächsten
  Fundstelle. Die Suche verzeiht einiges: Groß-/Kleinschreibung, „ue“ statt
  „ü“, Wortanfänge („Kasse“ findet „Kassenprüfer“), Teile langer Wörter („Prüfer“) und kleine Tippfehler. Sie läuft auf
  dem Gerät und klappt auch offline. Den Text liest die App beim Hochladen aus; für schon vorhandene Dateien holt sie das
  beim Öffnen von [Dokumente verwalten](app:dokumente/verwalten) im Hintergrund nach. Gescannte PDFs und Bilder findet
  sie nur über Titel und Kategorie; in **Dokumente verwalten** steht bei ihnen **Nicht durchsuchbar**.
- **Designs für den Countdown**: Ein Countdown-Block in [eigenen Seiten](app:verwaltung/seiten), News in der App und am
  Schwarzen Brett hat jetzt ein Design: **Karte** (wie bisher), **Kästen**, **Kalenderblatt**, **Eine Zeile**, **Klappzahlen**,
  **Kreise** (ein Kreis je Angabe oder einer für alles, der sich ab einem wählbaren Startzeitpunkt bis zum Ziel leert) oder
  **Banner mit Foto** (hochgeladen oder aus der Galerie; wer ein internes Foto nicht sehen darf, sieht die Hauptfarbe).
  Im Editor zeigt jede Kachel eine kleine Vorschau; Zahlen springen mit einer kurzen Bewegung um. Unter **Angaben** wählst du außerdem, ob der Countdown wie bisher
  automatisch zwei passende Angaben zeigt oder Tage, Stunden, Minuten und Sekunden, die du einzeln anhakst; Angaben, die
  gerade bei null stehen, blendet er aus. Bestehende Countdowns sehen aus wie bisher.
- **Materialliste im Inventar**: Jedes Material im [Inventar](app:inventar) ist jetzt ein fester Eintrag, zu dem die
  Mengen an den einzelnen Orten und die ausgegebene Ausrüstung gehören. Bezeichnung, Einheit und Kategorie änderst du mit
  **Material bearbeiten** einmal für alle Orte, einen weiteren Ort legst du mit **Ort hinzufügen** an. Umlagern und
  Zurücknehmen finden den Ort über das Material, nicht mehr über die Schreibweise. Ein Material ohne Bestand bleibt in
  der Liste, bis du es löschst. Vorhandene Einträge mit gleicher Bezeichnung und Einheit ordnet die App beim Update
  einmal einem Material zu.
- **Benachrichtigung bei neuer Version**: Findet die tägliche Suche eine neue Version, die die App nicht selbst
  einspielt (automatische Updates aus oder von WordPress gesperrt, neue Hauptversion, Update zurückgestellt), bekommen
  alle, die Updates einspielen dürfen, einmal je Version die Benachrichtigung **Updates: neue Version verfügbar**, auf dem
  Gerät und, wenn nicht abgeschaltet, per E-Mail. Sie öffnet
  [Einstellungen → Zustand und Updates](app:einstellungen/zustand). Bestehende Geräte bekommen die Art von selbst dazu.
- **Material im Inventar für ein Mitglied vormerken**: Wer das [Inventar](app:inventar) pflegt, merkt ein Material mit **Vormerken** für ein
  Mitglied an ganzen Tagen von–bis vor, über alle Orte zusammen. Ist im Zeitraum nicht genug frei, gibt es keine
  Vormerkung, die App sagt, wie viel frei ist. Ab dem ersten Tag gibt **Jetzt ausgeben** das Vorgemerkte von einem oder
  mehreren Orten aus, mit dem letzten Tag als Rückgabedatum; nach dem Datum steht es als überfällig da. **Vormerkungen**
  zeigt alles nach heute abzuholen, überfällig, kommend und nicht abgeholt. Die Person sieht ihre Vormerkungen unter
  **Meins → Meine Ausrüstung**. Benachrichtigungen gibt es dafür keine. Gibst du ein vorgemerktes Material normal aus
  und reicht es danach nicht mehr für die Vormerkungen, warnt die App, sperrt aber nicht.

### Geändert

- **Benachrichtigungen nach erneuter Anmeldung wieder da**: Wird die App auf einem Gerät ohne Anmeldung geöffnet
  (z. B. abgelaufene Anmeldung) oder meldet sich jemand ab, merkt sie sich die Benachrichtigungen des Kontos dort
  30 Tage lang. Meldet sich in der Zeit dasselbe Konto auf dem Gerät wieder an, sind sie mit denselben Arten von
  selbst wieder an; vorher kommt auf dem Gerät nichts an. Meldet sich ein anderes Konto an, sind sie vergessen. Das
  [Änderungsprotokoll](app:verwaltung/aenderungen) zeigt beides.
- **Videos schneller herunter- und hochladen**: Ein Video aus der [Galerie](app:galerie) lädt die App jetzt in drei
  Stücken gleichzeitig herunter statt nacheinander, und beim Hochladen in ein Album oder beim Einreichen schickt sie
  ebenfalls drei Stücke zugleich. Vorher wartete jedes Stück, bis der Server das vorige fertig hatte; auf langsamem
  Webspace kostet schon jede Anfrage rund eine Sekunde. Wie viel schneller es wird, hängt von Server und Leitung ab.
- **Eintritt in der Mitgliederliste der Verwaltung für alle**: In [Verwaltung → Mitglieder](app:verwaltung/mitglieder)
  sehen jetzt alle mit Zugang zur Liste den Eintritt auf der Seite einer Person und können nach **Eintritt** sortieren,
  nicht mehr nur, wer Konten sieht. Ohne das Recht **Konten sehen** steht dort der Eintritt, den die Person auf ihrer
  Seite zeigt, wie in der Mitgliederliste unter Intern.
- **Aufgeräumte Terminkarte**: Ein aufgeklappter Termin unter [Termine](app:termine) hat eine feste Reihenfolge und
  nutzt die volle Breite: erst Beschreibung und Anhänge, dann der Kasten **Deine Zusage** bzw. **Deine Absage**, darunter
  gleich breite Knöpfe mit Symbol (**Kalender**, **Karte**, **Mehr Infos**, **Rückmeldungen**). Den Hinweis schreibt man
  nach **+ Hinweis hinzufügen**, Begleitpersonen stellt man mit − und + ein (gespeichert ohne eigenen Knopf). Die Namen
  der Rückmeldungen öffnen sich in einem Fenster, auch über einen Tipp auf die Zahl der Zusagen. Terminarten sowie
  Begleitung und Plätze stehen für alle, die Termine pflegen, eingeklappt unter **Termin einstellen** am Ende der Karte.
- **Neues und Behobenes in [Was ist neu](app:einstellungen/neuerungen) klar getrennt**: Innerhalb einer Version stehen
  die Änderungen unter farbigen Schildern mit Anzahl, immer in der Reihenfolge Neu, Geändert, Behoben, Entfernt,
  Sicherheit. Unter jeder Version steht statt der Gesamtzahl, wie viele es je Art sind, z. B. „8 neu · 2 geändert ·
  3 behoben“.
- **Einträge in [Was ist neu](app:einstellungen/neuerungen) zeigen eingeklappt nur ihren Titel**: Jede Änderung einer
  Version zeigt zuerst nur ihren Titel, ohne Anfang der Beschreibung. Ein Tipp auf den Pfeil daneben oder auf den Titel
  zeigt den ganzen Eintrag. Ein Eintrag, auf den ein geteilter Link zeigt, steht gleich ganz da. Die Titel sagen jetzt
  auch für sich, was sich geändert hat.

### Behoben

- **Benachrichtigungen bleiben nach 30 Tagen eingeschaltet**: Mit „Angemeldet bleiben“ verlängert die App die
  Anmeldung beim Öffnen alle 30 Tage. Dabei galt die bisherige Anmeldung sofort nicht mehr. Lief beim Öffnen gerade
  noch eine Anfrage mit ihr, konnte die App das Gerät für abgemeldet halten: Sie schaltete dort die
  Benachrichtigungen aus und bat um eine neue Anmeldung. Jetzt bleibt die Anmeldung beim Verlängern dieselbe und gilt
  nur länger.
- **Videos stocken beim Abspielen weniger, auch in 4K**: Videos aus der [Galerie](app:galerie) lädt die App beim
  Abspielen jetzt in mehreren Stücken gleichzeitig und in Stücken bis 16 MB statt 4 MB. Vorher kam jedes Stück erst,
  wenn das vorige fertig war, und jedes kostet auf langsamem Webspace rund 2 Sekunden, bevor überhaupt Daten fließen;
  ein 4K-Handyvideo brauchte mehr, als so ankam. Wie flüssig es läuft, hängt weiter von Server und Leitung ab.
  Solange ein Video beim Start oder zwischendurch auf Daten wartet, dreht sich jetzt mitten im Bild ein Ring.
- **Fotos und Videos nach Aufnahmezeit sortiert**: Bilder, die in der [Galerie](app:galerie) hochgeladen oder
  eingereicht werden, behalten jetzt ihre Aufnahmezeit. Bisher ging sie beim Speichern verloren: Die Bilder standen am
  Ende des Albums, und auch Google Drive kannte nur die Zeit des Hochladens. Weitere Angaben wie der Aufnahmeort werden
  wie bisher entfernt. Videos (MP4) bekommen ihre Aufnahmezeit aus der Datei selbst, ob hochgeladen oder direkt in
  Google Drive abgelegt, und stehen damit zwischen den Bildern statt am Ende. Für Videos, die schon in der Galerie sind,
  trägt die App die Zeit nach dem Update einmal im Hintergrund nach. Schon hochgeladene Bilder haben keine Aufnahmezeit
  mehr; wer sie richtig einsortiert haben möchte, löscht sie und lädt sie erneut hoch. WebM-Videos enthalten keine
  verlässliche Aufnahmezeit und bleiben am Ende.
- **Video herunterladen bricht nicht mehr ab**: Riss beim Herunterladen eines Videos aus der [Galerie](app:galerie)
  die Verbindung mitten in einem Stück ab (z. B. kurz schlechter Empfang oder der Server lieferte das Stück nicht zu
  Ende), hörte der Download mit „Failed to fetch“ auf und alles Geladene war weg. Jetzt lädt die App ab der Stelle weiter,
  an der es abriss, und versucht es bei einer Störung mehrmals mit wachsender Pause. Die Prozentanzeige läuft auch
  innerhalb eines Stücks weiter.
- **Kein Abmelden mehr nach dem Passwortwechsel**: Wer im [Konto](app:meins/konto) sein Passwort änderte, während die
  App im Hintergrund noch Seiten vorlud, landete manchmal auf der Anmeldeseite. Jetzt bleibt man angemeldet.
- **Abstand unter „Kalender abonnieren“**: Unter [Termine](app:termine) klebte der Knopf **Kalender abonnieren** am
  Knopf darunter (z. B. **Öffentliche Termine verwalten**). Jetzt steht er mit demselben Abstand wie die anderen Knöpfe.
- **Aufgeklappter Termin bleibt im Blick**: War unter [Termine](app:termine) ein Termin aufgeklappt und man tippte einen
  Termin darunter an, klappte der obere zu und der gerade geöffnete rutschte nach oben, teils aus dem Bild. Jetzt bleibt
  der angetippte Termin an seiner Stelle und klappt dort auf.
- **Anhänge im dunklen Modus lesbar**: Die Namen von Anhängen (z. B. an Terminen und am Schwarzen Brett) standen im
  dunklen Modus in der Hauptfarbe auf dunklem Grund und waren kaum zu lesen. Sie haben jetzt die Linkfarbe.
- **Zurück an dieselbe Stelle, überall**: Wie schon in der Galerie und bei den Kompanien steht jetzt in allen Bereichen
  eine Seite nach dem Zurückgehen (z. B. aus einem Beitrag der News, einem Dokument oder einer Person) wieder an der
  Stelle, an der man sie verlassen hat, egal ob mit einem Knopf wie „‹ Alle Neuigkeiten“, der Zurück-Taste oder der
  Zurück-Geste des Handys, auch nach dem Neuladen. Nachgeladene Beiträge („Ältere Beiträge“), Suchbegriffe und
  aufgeklappte Abschnitte bleiben dabei erhalten. Über die Leiste unten öffnet ein Bereich dagegen immer mit seiner
  Startseite, oben; auch ein Tippen auf den schon offenen Bereich führt dorthin zurück.
- **Geteilte Bild-Links auf iPhone und iPad**: Ein geteilter Link auf ein Bild der [Galerie](app:galerie) öffnet auf
  Apple-Geräten jetzt das Bild in der Großansicht statt nur das Album.

## [0.15.0] – 2026-12-11

### Neu

- **Link auf einen Eintrag in „Was ist neu“**: Neben jedem Eintrag unter
  [Einstellungen → Was ist neu](app:einstellungen/neuerungen) steht ein Kettensymbol, das einen Link auf genau diesen
  Eintrag teilt oder kopiert. Der Link öffnet die Seite mit der passenden Version aufgeklappt und hebt den Eintrag kurz
  hervor. Wird der Eintrag später umformuliert, zeigt die Seite einen Hinweis statt ins Leere zu führen.
- **Kalender abonnieren**: Jede Person kann die Termine, die sie in der App sieht, mit einer persönlichen Adresse in
  Google Kalender, Apple Kalender oder Outlook abonnieren. Der Knopf steht bei den [Terminen](app:termine) und unter
  [Meins → Konto](app:meins/konto). Termine, bei denen man abgesagt hat, fehlen; die eigene Rückmeldung und ein Link zum
  Termin stehen in der Beschreibung. Vergangene Termine bleiben dauerhaft drin, bei Google Kalender und iCal-Adresse über
  eine Kopie, die die App aufhebt (in der Datensicherung enthalten). Wer sein Passwort ändert oder eine neue Adresse
  erzeugt, macht die alte ungültig. Ein Admin kann das Abo unter
  [Einstellungen → Kalender](app:einstellungen/kalender) für alle ausschalten (anfangs an).
- **Übersicht der Mitgliedsjubiläen**: Unter [Verwaltung → Jubiläen](app:verwaltung/jubilaeen) steht, wer im laufenden oder nächsten Jahr
  wie lange Mitglied ist. Welche Jubiläen ihr ehrt (z. B. 25, 40, 50), tragt ihr dort selbst ein; vorher bleibt die Liste
  leer. Gezählt wird ab dem Eintritt der aktiven Mitglieder, bei nur bekanntem Jahr ab dem 1. Januar. Ein Jubiläum lässt
  sich mit Datum als geehrt abhaken; die Zahl an der Kachel zeigt die noch offenen des laufenden Jahres. In der ersten
  Januarwoche kommt eine Übersicht als Benachrichtigung, und der Bericht hat einen Abschnitt Jubiläen. Dafür gibt es zwei
  neue Rechte, **Jubiläen der Mitglieder sehen** und **Jubiläen: Stufen einstellen und als geehrt abhaken**; anfangs
  haben sie nur Admins, vergeben lassen sie sich unter [Einstellungen → Rollen](app:einstellungen/rollen).
- **Ausrüstung an Mitglieder ausgeben und zurücknehmen**: Im [Inventar](app:inventar) lässt sich Material mit Menge, Datum und Notiz (z. B. Größe
  oder Nummer) an ein Mitglied ausgeben und ganz oder teilweise zurücknehmen. Beim Material steht, wie viel im Lager und
  wie viel ausgegeben ist und wer was hat; auf der Seite eines Mitglieds in der Verwaltung steht seine Ausrüstung, und
  jede Person sieht ihre eigene unter Meins → Meine Ausrüstung. Wird jemand als ehemalig eingetragen, der noch etwas hat,
  weist die App darauf hin. Ausgeben und zurücknehmen darf, wer das Inventar pflegt; ein neues Recht gibt es nicht.
- **Lesebestätigung für Nachrichten am Schwarzen Brett**: Bei jeder neuen Nachricht am [Schwarzen Brett](app:brett) steht für die Person, die sie
  geschrieben hat, und für alle, die ans Brett schreiben dürfen, „Gelesen von 23 von 40“; ein Tipp zeigt, wer gelesen
  hat (mit Zeitpunkt) und wer noch nicht. Gelesen ist eine Nachricht, sobald sie auf der Seite des Bretts ganz zu sehen
  war; ein Tipp auf das Banner führt dorthin. Alle anderen sehen davon nichts. Beim Schreiben lässt sich eine Erinnerung
  nach 1 bis 23 Stunden oder 1 bis 30 Tagen einstellen (nur vor dem Ende der Nachricht): Wer dann noch nicht gelesen hat,
  bekommt einmal eine Benachrichtigung der neuen Art „Erinnerung an ungelesene Nachrichten“ (anfangs an, auch per Mail).
  Nachrichten von vor dem Update haben keine Lesedaten. Für die Datenschutzerklärung: Gespeichert wird je Nachricht, wer
  sie wann gelesen hat; das wird mit der Nachricht und beim Löschen eines Kontos gelöscht.
- **Begleitung und Plätze bei Terminen**: Wer Termine pflegt, kann bei jedem Termin des internen Kalenders unter
  [Termine](app:termine) (Termin aufklappen, **Begleitung und Plätze**) Begleitpersonen erlauben und die Zahl der Plätze
  begrenzen, auch bei Terminen aus Google Kalender oder einer iCal-Adresse. Wer zusagt, trägt die Zahl seiner
  Begleitpersonen ein (ohne Obergrenze je Zusage); jede Zusage und jede Begleitperson belegt einen Platz. Sind alle Plätze
  belegt, kommt eine Zusage auf die Warteliste. Wird etwas frei, rücken die Wartenden der Reihe nach auf (wer mit
  Begleitung nicht ganz passt, bleibt vorn stehen) und bekommen eine Benachrichtigung der neuen Art „von der Warteliste
  nachgerückt“ (anfangs an, auch per Mail). Nachgerückt wird bis zum Ende der Frist für Zu- und Absagen. Weniger Plätze
  lassen bestehende Zusagen stehen. Wartende zählen nicht als Zusage und sehen ihren Platz auf der Warteliste.
- **Listen in der App gemeinsam ausfüllen**: Eine Liste unter [Verwaltung → Listen](app:verwaltung/listen) lässt sich zum Ausfüllen in
  der App freigeben, z. B. „Wer bringt was mit?“ oder eine Fahrgemeinschaft. Leere Spalten bekommen dafür eine Art: Text,
  Haken, Zahl oder Auswahl (bis zu 20 Möglichkeiten); „auf Papier“ bleibt wie bisher. Freigegeben ist die Liste für die
  Personen, die in die Liste kommen. Jede trägt sich unter [Intern → Listen](app:listen) in ihre eigene Zeile ein, wer
  keine hat, in eine freie Zeile. Einstellbar sind, ob alle die ganze Liste oder nur die eigene Zeile sehen, und ein
  Ausfüllschluss. Beim ersten Freigeben und 24 Stunden vor dem Ausfüllschluss kommt eine Benachrichtigung der neuen Art
  „Listen: zum Ausfüllen freigegeben und Erinnerung“ (anfangs an, auch per Mail) an alle, deren Eintrag fehlt; die Zahl
  an der Kachel zeigt die offenen Listen. Die Zeilen anderer ändert nur, wer das neue Recht „Listen: Zeilen anderer
  ändern“ hat (anfangs nur Admins). Die Einträge stehen im Ausdruck, im PDF, in der CSV und im Änderungsprotokoll.
- **Neuer Bereich Arbeitsdienste**: Neuer Bereich, den ein Admin unter [Einstellungen → Bereiche](app:einstellungen/bereiche)
  einschaltet. Unter [Verwaltung → Arbeitsdienste](app:verwaltung/arbeitsdienste) legt ihr Dienste mit Datum, Uhrzeit,
  Ort, Beschreibung und benötigten Personen an, auf Wunsch verknüpft mit einem Termin im Kalender, und teilt Mitglieder
  ein. Mitglieder sehen alle kommenden Dienste unter [Intern → Arbeitsdienste](app:arbeitsdienste), mit der Zahl ihrer
  Dienste an der Kachel, und melden sich selbst, solange Plätze frei sind (je Dienst abschaltbar). Wer sich selbst
  gemeldet hat, trägt sich bis 24 Stunden vor Beginn wieder aus; Eingeteilte sagen mit Grund ab. Die Verwaltung sieht
  Absagen mit Grund und trägt je Person ein, ob sie erschienen, entschuldigt oder nicht erschienen ist. Alle Mitglieder
  sehen, wer auf einem Dienst steht; Gründe und Stand sieht nur die Verwaltung. Dafür gibt es die Rechte „Arbeitsdienste
  sehen“ und „Arbeitsdienste: anlegen, Personen einteilen und Erscheinen eintragen“ (beim Einschalten in der neuen Rolle
  „Arbeitsdienste verwalten“). Alle Änderungen stehen im Änderungsprotokoll. Über die neue Benachrichtigung
  „Arbeitsdienste: Einteilung, Änderung und Erinnerung“ (anfangs an, auch per Mail) erfahren Mitglieder, wenn sie
  eingeteilt oder ausgetragen werden, wenn sich Datum, Uhrzeit oder Ort ändern oder ein Dienst ausfällt, und am Vortag;
  die Verwaltung bekommt jede Absage mit Grund. Im [Kalender-Abo](app:meins/konto) stehen die eigenen Dienste mit drin,
  bei einem verknüpften Termin als Hinweis an diesem Termin. Am Dienst lassen sich Punkte fürs Erscheinen und eine Strafe
  fürs Fehlen eintragen; nach dem Dienst bucht je ein Knopf sie für alle mit „erschienen“ bzw. „fehlt“ (mit den Rechten
  „Punkte vergeben“ bzw. „Strafen vergeben“). Niemand bekommt sie aus einem Dienst doppelt.

### Geändert

- **Abgleich der Galerie mit Google Drive deutlich schneller**: Die App fragt die Ordner einer Ebene (Jahre, Alben,
  „intern“) gesammelt bei Google ab, statt jeden Ordner einzeln. Bei rund 100 Alben sind das etwa 5 statt über 110
  Anfragen je Abgleich; das entlastet auch den Server.
- **KI-Assistent liest alles, was die Person sieht, und kann mehr ändern**: Ein verbundener KI-Assistent kann jetzt alles lesen, was die Person in der App sieht: neben Terminen, Mitgliedern,
  Anwesenheit, Brett und Umfragen auch Geburtstage, Jubiläen, Beförderungen, Passive, News, eigene Seiten, Dokumente,
  Galerie, Listen, Punkte, Strafen, Dienstgrade, Titel, Ämter, Inventar, Arbeitsdienste, Sponsoren, Zugangsanfragen,
  Aufnahmen, Fehlermeldungen, das Änderungsprotokoll, die Nutzung und den Bericht, dazu Konten mit Mailadresse,
  persönliche Angaben und versendete E-Mails, jeweils nur mit den Rechten der Person. Ändern kann er zusätzlich die
  eigene Zu- oder Absage zu einem Termin und die eigene Stimme in einer Umfrage, und mit dem passenden Recht News
  schreiben, Punkte vergeben, Strafen eintragen und als bezahlt markieren, Listen ausfüllen, Inventar ausgeben und
  zurücknehmen, Beiträge der Passiven eintragen sowie Zugangsanfragen annehmen (immer mit der Standardrolle) oder
  ablehnen. Beim Verbinden hakt man an, auf welche Bereiche der KI-Assistent zugreifen darf (z. B. Kalender und Galerie,
  aber nicht die Passiven); angeboten werden nur Bereiche, die in der App an sind und die man mit den eigenen Rechten
  nutzen kann. Bereits verbundene KI-Assistenten behalten alle Bereiche, bis man sie neu verbindet.

### Behoben

- **Lange Wörter ragen am Computer nicht mehr aus der Kachel**: Passte ein langes Wort wie „Fehlermeldungen“ nicht in eine Kachel, etwa in der
  [Verwaltung](app:verwaltung) mit fünf Spalten, ragte die Kachel in die Nachbarkachel. Jetzt bleibt jede Kachel in ihrem
  Feld; kann der Browser das Wort nicht trennen, wird nur in dieser Kachel die Schrift etwas kleiner.
- **„Zuletzt verschickt“ zählt die Geräte aller Sprachen**: Ist neben Deutsch eine weitere Sprache an, geht eine Benachrichtigung
  an viele (z. B. Geburtstage, Passive, Brett, Umfragen, Termine) je Sprache getrennt raus. Unter
  [Einstellungen → Benachrichtigungen](app:einstellungen/benachrichtigungen) stand bisher nur die Zahl der Geräte der
  letzten Sprache, oft „an kein Gerät“, obwohl die Nachricht an die Geräte der anderen Sprachen verschickt worden war.
  Jetzt steht dort die Zahl aller Geräte. Am Versand selbst ändert sich nichts.

## [0.14.0] – 2026-11-30

### Neu

- **Verlängerung oder Ablauf des Wartungsvertrags sichtbar**: Unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) steht jetzt, wann sich der Wartungsvertrag
  verlängert und für welchen Betrag, oder, wenn er nicht verlängert wird, an welchem Tag er ausläuft. Die Angabe kommt
  mit der Antwort auf die stündliche Statusmeldung und ist deshalb nur bei eingeschalteten Statusmeldungen zu sehen;
  sonst steht dort „Ablauf Wartungsvertrag: …“ (ein Datum oder „unbefristet“) statt bisher „Wartung bis …“ bzw.
  „Wartung: unbefristet“.
- **Anfragen-Protokoll für den Webspace (WordPress)**: Mit WordPress lässt sich unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) ein
  Anfragen-Protokoll einschalten (Vorgabe aus). Es zeichnet eine Woche lang auf, welche Anfragen mit PHP beim Webspace
  ankommen, auch von Crawlern, Cronjobs und WordPress selbst, und schaltet sich dann von selbst aus. Die Übersicht zeigt
  die Anfragen nach Art, je Tag und Stunde, die häufigsten und langsamsten Adressen, die User-Agents, woher die
  Aufrufe von wp-cron.php kommen und welche Aufgaben in diesen Läufen wie lange brauchen (Aufgaben der App, anderer
  Plugins und von WordPress, mit Anteil an der Zeit aller Cron-Läufe). Gespeichert werden Adressen ohne Werte der Parameter und gekürzte IP-Adressen, auf dem
  eigenen Server; nach 14 Tagen wird alles gelöscht.
- **Benachrichtigungen auch per E-Mail**: Alle Benachrichtigungen kommen jetzt auch per E-Mail, nicht nur aufs Gerät: Termine, Erinnerungen, Umfragen,
  Geburtstage, Punkte, Strafen, Dienstgrad, Galerie, Anfragen und Fehlermeldungen. Die Mail enthält Titel und Text der
  Benachrichtigung und einen Link in die App. Voraussetzung ist der Mailversand unter
  [Einstellungen → E-Mail](app:einstellungen/email). Anfangs sind alle Arten für alle Konten mit Mailadresse an; jede
  Person schaltet einzelne Arten unter [Meins → Benachrichtigungen](app:meins/benachrichtigungen) auf der Karte
  „Per E-Mail“ ab. Dort steht jetzt auch der Schalter für die Mails vom Brett (bisher direkt unter Konto). Die Mails
  gehen in denselben Portionen wie die übrigen Mails raus.
- **KI-Assistenten mit der App verbinden**: KI-Assistenten wie Claude lassen sich mit der App verbinden. Ein Admin schaltet das unter
  [Einstellungen → KI-Assistenten](app:einstellungen/ki-zugang) ein (Vorgabe aus); dort steht auch die Adresse, die man
  im KI-Assistenten einträgt, und die Liste aller verbundenen Zugänge zum Entfernen. Beim Verbinden meldet man sich in
  der App an und wählt, ob der KI-Assistent nur lesen oder auch ändern darf. Er handelt mit den Rechten dieser Person;
  Änderungen stehen im Änderungsprotokoll als „Name über Claude“. Die eigenen Zugänge stehen unter
  [Meins → Konto](app:meins/konto). Die Anmeldung aus dem KI-Assistenten braucht schöne Adressen (WordPress: Permalinks;
  eigenständige Version: Adressen ohne `index.php?r=`).
- **Änderungsprotokoll zeigt, warum Benachrichtigungen auf einem Gerät wegfallen**: Das [Änderungsprotokoll](app:verwaltung/aenderungen) zeigt, wenn die Benachrichtigungen einer Person auf einem Gerät
  wegfallen, mit Grund: selbst ausgeschaltet, vom Konto abgemeldet, App ohne Anmeldung geöffnet (z. B. Sitzung
  abgelaufen), anderes Konto auf dem Gerät, mehr als 10 Geräte oder der Push-Dienst kennt das Gerät nicht mehr (z. B.
  nach dem Löschen der Browserdaten). Dazu stehen dort der Push-Dienst (z. B. Google für Chrome und Android), seit wann
  die Benachrichtigungen an waren und wann zuletzt eine ankam. So lässt sich klären, warum jemand plötzlich keine
  Benachrichtigungen mehr bekommt. Auch das Einschalten und Ändern auf einem Gerät steht dort, mit altem und neuem
  Wert: je Art „an“ oder „aus“ (beim Ändern nur die geänderten Arten, z. B. „Geburtstage: am Tag selbst: an → aus“)
  und ob Betrag und Grund in der Nachricht stehen. Neue Arten, die die App von selbst
  einschaltet, stehen mit „System (automatisch)“ da. Benachrichtigungen von Gästen ohne Konto werden nicht aufgezeichnet.
- **Neuer Block „Bild“ mit eigenem Bild**: Für [eigene Seiten](app:verwaltung/seiten), News in der App und das Schwarze
  Brett lässt sich ein eigenes Bild hochladen, das nicht in der Galerie liegen muss, mit Bildunterschrift, Beschreibung für Screenreader und Größe
  (volle Breite, mittel, klein). Es sieht, wer den Block sehen darf; Bildunterschrift und Beschreibung lassen sich
  übersetzen. Entfernt man den Block, wird das Bild gelöscht.

### Geändert

- **Weniger Anfragen an den Server beim Start**: Die App schickt beim Start viel weniger Anfragen an den Server (gemessen: 4 statt 18). Bisher lud sie im Hintergrund
  die Daten aller anderen Bereiche neu; jetzt nur noch, was auf dem Gerät noch nicht gespeichert ist. Öffnet man einen
  Bereich, erscheint er wie bisher sofort mit dem gespeicherten Stand und wird dabei aktualisiert. Das entlastet vor
  allem kleine Webspaces, auf denen viele gleichzeitige Anfragen warten müssen.
- **Weniger Anfragen nach längerer Pause (WordPress)**: War die App länger als etwa einen halben Tag nicht offen, lehnte der Server die ersten Anfragen ab
  (abgelaufenes Sicherheitstoken), und jede holte sich ein eigenes neues Token und fragte noch einmal. Aus drei Anfragen
  an den Server wurden so neun. Jetzt holt die App einmal ein neues Token, bevor sie fragt, meist sogar ohne eigene
  Anfrage aus der ohnehin aktualisierten App-Seite.
- **Schnellerer Start auf Handys**: Die Übersetzungen einer weiteren Sprache (z. B. Englisch) lädt sie nur noch,
  wenn beim Start diese Sprache gilt. Auf Deutsch ist das Startpaket damit etwa halb so groß.
- **Benachrichtigungen und Mails gehen sofort raus (WordPress)**: Benachrichtigungen und Mails (vom Brett, aus dem Bereich E-Mail und Benachrichtigungen per E-Mail) gehen
  direkt nach der Anfrage raus, die sie auslöst, statt auf den nächsten Lauf von WP-Cron zu warten (auf Servern mit
  PHP-FPM oder LiteSpeed, das haben die meisten Hoster). Ein Cronjob beim Hoster alle 15 Minuten zusammen mit
  `define('DISABLE_WP_CRON', true);` in der `wp-config.php` reicht damit; ein Cronjob jede Minute belastet den Webspace
  nur unnötig.
- **„Abgleichen“ der Galerie läuft nicht mehr ins Zeitlimit des Hosters**: Der Knopf **Abgleichen** in den Einstellungen der Galerie hält jede Anfrage an den Server kurz (höchstens etwa 20
  Sekunden für Abgleich und Aufbereiten zusammen) und fragt dafür öfter nach. Bisher konnte die erste Anfrage auf
  kleinen Webspaces in das Zeitlimit des Hosters laufen. Was danach noch aufzubereiten ist, erledigt die App im
  Hintergrund, auch wenn man die Seite schließt.
- **Blöcke beim Einfügen nach Gruppen geordnet**: Das Fenster **+ Block einfügen** ordnet die Blöcke in Gruppen: _Text und Medien_ (Text, Bild, Album, Dokument),
  _Termine und Ablauf_, _Personen und Zahlen_, _Mitmachen und Links_ und _Gestaltung_.

### Behoben

- **Anmeldung klappt wieder nach einem Handywechsel**: Wer sich anmeldete und danach trotzdem nicht angemeldet war (vor allem nach einem Handywechsel, bei dem alle Daten
  samt installierter App kopiert wurden), musste bisher selbst die Websitedaten löschen. Jetzt erkennt die App das: Sie
  setzt ihre gespeicherten Daten auf diesem Gerät zurück (Cookies, Zwischenspeicher; Einstellungen und noch nicht
  gesendete Änderungen bleiben) und bittet, sich noch einmal anzumelden. Klappt es dann immer noch nicht, nennt sie, was
  am Gerät zu prüfen ist (Datum und Uhrzeit, Cookies). Woran es lag, steht im
  [Änderungsprotokoll](app:verwaltung/aenderungen) unter „Anmeldung kam auf einem Gerät nicht an“: ob das
  Anmelde-Cookie ankam (und wenn ja, warum es nicht gilt), ob die Uhr am Gerät stimmt, ob Cookies erlaubt sind, ob als
  installierte App geöffnet und welcher Browser. Mehr unter „Häufige Probleme“ im Handbuch.

## [0.13.0] – 2026-11-22

### Neu

- **App auch auf Englisch**: Unter [Einstellungen → Sprachen](app:einstellungen/sprachen) schaltest du Englisch als weitere
  Sprache ein (anfangs nur Deutsch). Dann steht oben eine Flagge, mit der jede Person Deutsch oder Englisch wählt, auch
  ohne Anmeldung; unter [Meins → Konto](app:meins/konto) gibt es dieselbe Wahl. Angemeldete behalten ihre Sprache auf allen
  Geräten und bekommen Mails und Benachrichtigungen in dieser Sprache. Übersetzt sind die Texte der App und die vorgegebenen Namen
  der Bereiche und Rollen (z. B. „Termine“ → „Events“). Eigene Namen und einfache Inhalte trägst du an einer Stelle auf
  Englisch ein: unter [Einstellungen → Sprachen](app:einstellungen/sprachen) im Abschnitt _Übersetzungen_, je Gruppe
  (Bereiche der Navigation, Untermenüs, Rollen, Dienstgrade, Ämter und ihre Gruppen, Terminarten, kommende Termine,
  laufende Umfragen, Dokumente und ihre Kategorien, Alben der Galerie) mit Zähler, Suche und „Nur fehlende zeigen“; ohne
  Eintrag bleibt der deutsche Text, und Benachrichtigungen gehen in der Sprache der Empfänger. Eigene Seiten und laufende
  Nachrichten am Brett übersetzt du dort Block für Block, je mit Stand („3 von 4 übersetzt“).
  [News](app:news), die ihr in der App schreibt, bekommen ihre englische Fassung beim Bearbeiten; Nachrichten am
  [Schwarzen Brett](app:brett) und [Umfragen](app:umfragen/verwalten) auf Wunsch schon beim Schreiben (_Auf English
  schreiben_; Benachrichtigung und Mail gehen dann in der Sprache der Empfänger); wer
  auf Englisch liest und sie nicht hat, sieht die deutsche mit dem Hinweis „Nur auf Deutsch verfügbar“. Mit WordPress
  zeigen die News aus den Beiträgen der Seite auf Englisch die Übersetzung aus dem Plugin Polylang, wenn es aktiv ist;
  Beiträge einer anderen Webseite oder aus einem Feed bleiben deutsch (mit dem Hinweis). Was ihr sonst eintragt, bleibt,
  wie es ist; neue Listen bekommen die vorgegebenen Spalten (Name, Unterschrift) und beim Kopieren „(Kopie)“ in der
  Sprache dessen, der sie anlegt. Die Hilfe (das Handbuch hinter dem „?“) gibt es vollständig auf Englisch. Eine neue
  Kompanie kann beim Anlegen Englisch als Basissprache wählen (danach fest): Dann ist es umgekehrt, Englisch ist immer an,
  Namen und Inhalte stehen auf Englisch, und Deutsch ist die Übersetzung (Hinweis „Nur auf Englisch verfügbar“).
- **Ende der Wartung sichtbar**: Unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) steht, bis wann eure App neue
  Versionen bekommt (Wartung bis …, oder unbefristet). Nach dem Ende läuft die App mit ihrer Version weiter; neue
  Versionen, auch Sicherheitsupdates, gibt es erst nach einer Verlängerung. Zurückgehen auf ältere Versionen bleibt
  möglich.
- **Beförderung mit Datum, korrigieren und löschen**: Beim Ändern des Dienstgrads eines Mitglieds (z. B. aus
  [Beförderungen](app:verwaltung/befoerderungen)) wählst du jetzt das Datum der Änderung, vorgegeben ist heute. Ein
  früherer Tag geht, ein Tag in der Zukunft oder vor der letzten Änderung dieser Person nicht. Mit Punkten zählen bei
  einem früheren Tag nur die Punkte bis zu diesem Tag, für die Schwelle und für den Stand im Verlauf. Das Datum einer
  schon eingetragenen Änderung korrigierst du nachträglich im Verlauf mit dem Stift (_Datum ändern_), nach denselben
  Regeln; die Korrektur steht im Änderungsprotokoll.
  Mit dem Stift (_Eintrag ändern_) im Verlauf änderst du jetzt neben dem
  Datum auch den neuen Dienstgrad eines eingetragenen Wechsels. Beförderung oder Degradierung ergibt sich neu, mit
  Punkten gilt die Schwelle mit dem Stand des Eintrags; der Eintrag danach beginnt beim neuen Dienstgrad. Beim neuesten
  Eintrag ändert sich auch der aktuelle Dienstgrad. Die Korrektur steht im Änderungsprotokoll.
  Ein falsch eingetragener Wechsel im Verlauf des Dienstgrads eines
  Mitglieds (z. B. aus [Beförderungen](app:verwaltung/befoerderungen)) lässt sich mit dem Papierkorb nach einer Rückfrage
  ganz löschen, mit demselben Recht wie das Ändern des Dienstgrads. Beim neuesten Eintrag gilt danach wieder der
  Dienstgrad davor; ältere Einträge verschwinden nur aus dem Verlauf. Das Löschen steht im Änderungsprotokoll.
- **Bald fällige Beförderungen**: Am Knopf [Beförderungen](app:verwaltung/befoerderungen) zeigt neben der Zahl im roten
  Kreis ein Kreis in der Farbe der Kompanie, wie viele Mitglieder bald die Schwelle für ihren nächsten Dienstgrad
  erreichen (es fehlt höchstens noch ein Punkt); sie stehen in der Übersicht im neuen Abschnitt „Bald erreicht“.
- **Kacheln selbst anordnen**: Jede Person legt auf der Startseite der [Verwaltung](app:verwaltung), unter
  Einrichtungen, in den Untermenüs wie [Intern](app:intern) und in den [Einstellungen](app:einstellungen) selbst fest,
  wo jede Kachel steht und wie breit sie ist (Symbol unten rechts unter den Kacheln: ziehen, am Handy kurz halten; − und +
  für die Breite; Zurücksetzen auf die Vorgabe). Die Anordnung gilt nur für die Person, wird im Konto gespeichert und
  gilt je Bildschirmbreite (2 bis 5 Spalten); ohne Anmeldung merkt sie sich das Gerät. Die Reihenfolge unter
  [Einstellungen → Navigation](app:einstellungen/navigation) bleibt die Vorgabe für alle anderen; fehlt jemandem eine
  Kachel, wird die schmalste Kachel derselben Zeile (bei gleicher Breite die linke) um deren Breite breiter. Am
  Computer und auf dem Handy quer haben die Kachel-Seiten dafür jetzt eine feste Spaltenzahl. Am Computer sind
  Kachel-Seiten breiter als andere Seiten und haben 5 Spalten statt 3 (ab etwa 900 px Fensterbreite).
  Wer die Einstellungen ändern darf, ordnet eine Kachel-Seite an und tippt beim
  Anordnen auf _Als Vorgabe für alle_. Plätze und Breiten gelten dann für jede Person ohne eigene Anordnung, auch ohne
  Anmeldung und in der Vorschau, je Bildschirmbreite; _Vorgabe löschen_ kehrt zur Reihenfolge unter
  [Einstellungen → Navigation](app:einstellungen/navigation) zurück. Die Änderung steht im Änderungsprotokoll.
- **Link auf ein Bild der Galerie teilen**: In der Großansicht eines Bildes oder Videos verschickt ein neues
  Teilen-Symbol einen Link auf genau dieses Bild (Teilen-Menü des Handys, am Computer wird der Link kopiert). Der Link
  öffnet das Album mit dem Bild in der Großansicht. Interne Bilder sieht nur, wer angemeldet ist und sie sehen darf; alle
  anderen bekommen einen Hinweis mit „Anmelden“. Das Teilen-Symbol steht oben neben dem Knopf zum Herunterladen; die
  Knöpfe zum Verwalten (Titelbild, intern, Verschieben, Löschen) stehen jetzt in einer eigenen Zeile unter der Anzahl.
- **Neustart nach einem Update anbieten**: Holt jemand die App aus dem Hintergrund, sucht sie nach einer neuen Version
  (höchstens alle 15 Minuten, bei offener App einmal pro Stunde). Ist eine da, lädt die App sie im Hintergrund und
  zeigt oben _Die App wurde aktualisiert_ mit dem Knopf _Neu starten_. So sieht man Neuerungen sofort, statt erst beim
  nächsten Öffnen. Neu geladen wird nur auf Knopfdruck; nicht gespeicherte Eingaben fragt die App vorher ab.
- **Kompanie beim Zugang beantragen**: Ist der Bereich [Kompanien](app:kompanien) an, wählt die Person beim
  [Zugang beantragen](app:registrieren) ihre Kompanie (nur aktive, auch mehrere) oder „Keine Kompanie“ bzw.
  „Passiv“. Die Wahl ist Pflicht, vorausgewählt ist nichts. Unter
  [Verwaltung → Anfragen](app:verwaltung/anfragen) steht die Wahl auf der Karte, und die Freigabe ordnet die Person
  der Kompanie zu, sofern sie eine Rolle mit dem Recht „Mitglied“ bekommt. Ändern lässt sich die Kompanie beim
  Freigeben mit dem Recht „Kompanien verwalten“.
- **News aus der App in WordPress schreiben**: Läuft die App als WordPress-Plugin und kommen die [News](app:news) aus
  den Beiträgen der Webseite, gibt es dort für alle mit dem Recht _News schreiben_ den Knopf _Neuer Beitrag_ und im
  geöffneten Beitrag _In WordPress bearbeiten_. Beide öffnen den Editor von WordPress mit allen seinen Möglichkeiten;
  zurück in der App ist der Beitrag gleich zu sehen. Das Recht gibt in WordPress die Rechte für alle Beiträge
  (schreiben, ändern, veröffentlichen, löschen, Bilder hochladen), aber keine Seiten; eine Rolle wie Autor oder
  Redakteur in WordPress braucht es nicht. Die Rolle „News verwalten“ gibt es jetzt auch mit dieser Quelle; vergib sie
  unter [Einstellungen → Rollen](app:einstellungen/rollen).
- **Galerie in Google Drive ablegen**: Nutzt die Galerie Google Drive, landen eingereichte und in der App hochgeladene
  Bilder und Videos jetzt in Drive statt auf dem Server. Offene Einreichungen liegen im Ordner „Einreichungen …“ in der
  Ablage des verbundenen Google-Kontos, außerhalb des Galerie-Ordners. Bei der Freigabe verschiebt die App sie in den
  Ordner des Albums (nur für Mitglieder: in dessen Ordner „intern“), beim Ablehnen oder Zurückziehen in den Papierkorb
  von Drive. Hochgeladene Bilder in Alben aus Drive ziehen nach dem Aufbereiten im Hintergrund in den Ordner des
  Albums, auch solche, die schon auf dem Server liegen. Dafür braucht die App vollen Zugriff auf Google Drive: Trenne
  unter [Einstellungen → Google-Zugang](app:einstellungen/google) die Verbindung und verbinde neu, dabei das Häkchen
  für Google Drive setzen. Bis dahin bleibt alles wie bisher auf dem Server. Wo die Dateien landen und ob noch welche
  warten, steht unter [Einstellungen → Galerie](app:einstellungen/galerie). Mit Drive als Ablage gibt es in der
  [Galerie](app:galerie) für Bilder und Alben aus Drive dieselben Knöpfe wie für hochgeladene: Verschieben, Nur für
  Mitglieder bzw. Öffentlich (über den Ordner „intern“), Löschen (in den Papierkorb von Drive), Alben anlegen (als Ordner
  im Jahresordner), umbenennen, in ein anderes Jahr setzen und löschen. Alben, die bisher nur in der App lagen, bekommen
  einmalig einen Ordner im Jahresordner von Drive, ihre Bilder ziehen im Hintergrund dorthin um.
- **Terminarten für Termine**: Unter [Einstellungen → Kalender](app:einstellungen/kalender) richtest du Terminarten ein, z. B.
  Versammlung oder Arbeitsdienst. Wer Termine pflegen darf, klappt im Termin unter [Termine](app:termine) die
  Terminarten auf und hakt eine oder mehrere an (z. B. Versammlung und Arbeitsdienst), bei jeder Quelle des Kalenders, auch bei Google
  Kalender und iCal. Ein Termin mit mehreren Arten zählt für jede, etwa bei den Aufnahmen. Die App speichert die Arten
  selbst und ändert nichts in Google. Steht der Name einer Art im Titel, schlägt die App sie vor. Anwesenheitslisten
  übernehmen die Arten ihres Termins; an der Liste stehen sie wie am Termin eingeklappt und lassen sich dort aufklappen und ändern. Je Art legst du mit
  dem Haken „Als Schild am Termin zeigen“ fest, ob sie neben dem Titel des Termins steht (anfangs an); ohne Schild
  bleibt sie gespeichert und zählt weiter.
- **Übersicht der Anwärter, die aufgenommen werden können**: Unter [Verwaltung → Aufnahmen](app:verwaltung/aufnahmen) siehst du wie bei den Beförderungen, welche
  Anwärter die Voraussetzung für die Aufnahme als Mitglied erfüllen; die Zahl im roten Kreis am Knopf zeigt, wie viele es
  sind. Daneben zeigt ein Kreis in der Farbe der Kompanie, wie viele kurz vor der Aufnahme stehen (noch höchstens eine
  Teilnahme je Bedingung, Mindestdauer in höchstens 30 Tagen); sie stehen in der Übersicht unter „Bald erfüllt“. Unter [Einstellungen → Rollen](app:einstellungen/rollen) setzt du an einer Rolle den Haken „Anwärter-Rolle“
  und legst die Voraussetzung fest: Bedingungen wie Teilnahmen an Terminen einer Terminart (z. B. 6 Versammlungen)
  und eine Mindestdauer als Anwärter, verknüpft mit „Alle müssen erfüllt sein“ (UND) oder „Eine reicht“ (ODER), auch
  in Gruppen innerhalb von Gruppen (z. B. 12 Monate und dazu 6 Versammlungen oder 10 Arbeitsdienste). Die Anwärter-Rolle kann die Rolle der Person sein (beim Aufnehmen wird sie zu Mitglied)
  oder eine Zusatzrolle zu Mitglied (beim Aufnehmen wird sie entfernt). Der Knopf ist da, sobald die Anwesenheit an ist. Auf der Seite eines Anwärters
  stehen „Anwärter seit“ (bei bisherigen Anwärtern nachtragen) und der Stand; aufnehmen geht dort jederzeit, ohne
  erfüllte Voraussetzung mit Hinweis. Ohne Eintritt trägt die App den Tag der Aufnahme ein. Nach dem Speichern einer
  Anwesenheitsliste zeigt die App, wer neu die Voraussetzung erfüllt. Sehen und aufnehmen darf, wer Mitglieder anlegen
  darf. Anwärter sehen ihren eigenen Stand (was noch fehlt) unter [Meins](app:meins) bzw. unter
  [Konto](app:meins/konto), den Stand anderer nicht.
- **Rechte zum Sehen und zum Ändern getrennt**: Unter [Einstellungen → Rollen](app:einstellungen/rollen) gibt es
  jetzt eigene Rechte, um Punkte, Strafen, Dienstgrade mit Beförderungen, Titel und die Anwesenheit der Mitglieder nur
  zu sehen, z. B. „Punkte aller Mitglieder sehen“ neben „Punkte vergeben“. Ebenso gibt es eigene Rechte, um das
  Inventar, die Listen, den Verlauf der E-Mails, die Zu- und Absagen bei Terminen, die Passiven, die Einreichungen der Galerie und die Fehlermeldungen nur zu sehen. Mit „Konten sehen“ siehst du Konto,
  Rolle, Zusatzrollen und Rechte einer Person, den Eintritt, Anfragen auf einen Zugang und Aufnahmen; dieses Recht
  geben wie „Mitglieder anlegen“ nur Admins weiter. Eigene Rechte gibt es auch für eingeschränkte Dokumente, für
  alle Ergebnisse der Umfragen, auch laufender, für alle Nachrichten am Schwarzen Brett mit ihrem Verlauf und für die
  Zuordnung der Mitglieder zu Kompanien. Im Formular einer Rolle und bei den Rechten einer Person stehen solche Bereiche in
  einer Zeile mit den Haken „Lesen“ und „Schreiben“. Wer nur sehen darf,
  sieht die Mitgliederliste bzw. den Bereich und die Angaben, aber keine Knöpfe zum Ändern. Ändern gibt es nur zusammen mit Sehen. Rollen und Personen, die ein
  Recht zum Ändern hatten, haben nach dem Update auch das Recht zum Sehen; es ändert sich also für niemanden etwas,
  bis du es umstellst.
- **Titelbild eines Albums wählen**: Wer die Galerie verwalten darf, öffnet ein Bild in der Großansicht und tippt auf
  _Als Titelbild des Albums verwenden_. Dieses Bild steht dann in der Galerie-Übersicht für das Album, auch bei Alben aus
  Google Drive. Noch einmal getippt, wählt die App das Titelbild wieder selbst. Ist das gewählte Bild nur für Mitglieder,
  sehen Gäste weiter ein öffentliches Bild des Albums; ein internes Bild wird so nie öffentlich.
- **Direkt im Album einreichen**: In einem Album der [Galerie](app:galerie) gibt es oben den Knopf _Bilder und Videos
  in dieses Album einreichen_. Das Album ist im Formular dann schon gewählt, und _‹ Zum Album_ führt zurück. Der Knopf
  erscheint wie in der Übersicht nur mit dem Recht zum Einreichen und mit dem Haken _Einreichen von Bildern und Videos durch Mitglieder erlauben_ unter
  [Einstellungen → Galerie](app:einstellungen/galerie).
- **Bericht als PDF**: Unter [Verwaltung → Bericht](app:verwaltung/bericht) erstellst du eine PDF-Datei mit den Daten
  mehrerer Bereiche für einen Zeitraum, z. B. für die Jahreshauptversammlung. Den Zeitraum wählst du mit _Von_ und _Bis_
  oder der Schnellwahl (dieses Jahr, letztes Jahr, letzte 12 Monate), die Bereiche mit Haken. Enthalten sind die
  Mitglieder (Stand heute; E-Mail, Telefon, Adresse und Geburtsdatum nur für alle, die persönliche Angaben sehen dürfen),
  die Passiven (Stand heute, Kontaktdaten ebenso nur mit diesem Recht), Punkte und Strafen mit Summen je Mitglied und
  allen Einträgen, die Anwesenheit je Mitglied und je Termin, die öffentlichen Termine, der interne Kalender mit den Zu-
  und Absagen je Termin und je Mitglied, Wechsel der Dienstgrade, vergebene Titel, die Amtszeiten der Ämter sowie der
  Bestand und Verlauf des Inventars. Jede
  Person sieht nur die Bereiche, die sie auch sonst verwalten darf; ein eigenes Recht gibt es nicht. Die Schrift ist im
  PDF enthalten, damit auch Buchstaben wie „ł“ oder „č“ stimmen. Wer wann einen Bericht erstellt, steht im
  Änderungsprotokoll (Zeitraum und Bereiche, ohne Inhalt).
- **Eigene Leiste für Gäste**: Unter [Einstellungen → Navigation](app:einstellungen/navigation) wählst du oben
  _Für Angemeldete_ oder _Für Gäste_. Mit _Eigene Leiste für Gäste_ bekommen Gäste ihre eigene Reihenfolge, eigene
  Untermenüs und eigene ausgeblendete Bereiche, z. B. die Mitglieder unten in der Leiste statt unter „Intern“. Die Leiste
  beginnt als Kopie der Leiste für Angemeldete, in der Mitglieder und Dokumente schon unten stehen. Gäste sind alle ohne
  Anmeldung und Angemeldete mit der Grundrolle Gast (z. B. ehemalige Mitglieder); für sie gilt auch die Startseite der
  Gäste, ebenso in der Vorschau als Gast. Ohne eigene Leiste sehen Gäste wie bisher dieselbe Leiste wie Angemeldete.
  Namen und Symbole gelten für beide Leisten. Was jemand sehen darf, regeln weiter die Rechte.
- **Neuer Bereich für passive Mitglieder**: Mit dem neuen Bereich _Passive_ (unter [Einstellungen → Bereiche](app:einstellungen/bereiche)) führt ihr
  unter [Verwaltung → Passive](app:verwaltung/passive) eine interne Liste eurer passiven Mitglieder mit Vorname,
  Nachname, Adresse, Telefon, E-Mail-Adresse, Geburtsdatum, Eintritt und Bemerkung, je optional mit einem Mitglied als
  Betreuer. Eine bisher geführte Liste übernimmst du dort mit „Tabelle importieren“ aus Excel (.xlsx) oder CSV: Die App
  findet die Kopfzeile auch unter einem Titel, erkennt die Spalten an ihren Namen (änderbar), ordnet Betreuer wie
  „A. Beispiel“ einem Mitglied zu, übernimmt auf Wunsch den Beitrag eines Jahres (auch aus Spalten je Zahlungsart),
  zeigt vorher eine Vorschau und überspringt, wer schon eingetragen ist. Die Liste zeigt nur die Namen; Antippen öffnet
  wie bei den Mitgliedern die Karte des Passiven mit allen Angaben und Beiträgen, dort bearbeitest und löschst du ihn
  und blätterst (auch per Wischen) zum nächsten. Passive sind
  keine Konten: Sie bekommen nie einen Zugang zur App, stehen in keiner Mitgliederliste und ihr Geburtstag erscheint nicht
  bei den Geburtstagen. Die Liste sieht und pflegt, wer das neue Recht _Passive verwalten_ (`manage_passive`) hat; beim
  Einschalten entsteht die Rolle „Passive verwalten“. Adresse, Telefon, E-Mail und Geburtsdatum sieht davon nur, wer
  persönliche Angaben sehen darf, und ändert nur, wer sie pflegen darf. Betreuer sehen ihre eigenen Passiven unter
  [Meins → Meine Passiven](app:meins/passive) mit allen Angaben, nur zum Lesen. Die Passiven sind Teil der
  Datensicherung.
  Dort trägst du auch je Passivem und Jahr
  ein, dass der Beitrag bezahlt ist, mit Betrag, Datum und Zahlungsart. Oben wählst du das Jahr, siehst, wie viele
  bezahlt haben, und kannst nur die offenen oder nur die bezahlten zeigen. Vor dem Eintrittsjahr (Feld _Eintritt_,
  z. B. 2027) gilt der Beitrag nicht als offen, sondern als „noch nicht dabei“. Einen Jahresbeitrag stellst du als Vorschlag
  ein, er steht beim Eintragen schon im Feld; die Zahlungsarten zur Auswahl richtest du dort auch ein (vorgegeben
  Bar, SEPA und PayPal). Eintragen darf, wer Passive verwaltet. Betreuer sehen unter
  [Meins → Meine Passiven](app:meins/passive), ob der Beitrag für das laufende Jahr bezahlt ist.
  Bei _Erinnerung an Geburtstage_ richtest du ein, bei welchen Altern erinnert wird (z. B. 50, 60, 70, 75, 80) und wie viele Tage vorher (Vorgabe 7).
  Anfangs ist keine Altersliste eingetragen, die Erinnerung also aus. Erinnert werden alle, die Passive verwalten und
  persönliche Angaben sehen dürfen: per Benachrichtigung (einmal je Geburtstag) und oben in der Liste unter
  _Anstehende Geburtstage_.
- **Anwesenheit auf der Seite eines Mitglieds**: Unter [Verwaltung → Mitglieder](app:verwaltung/mitglieder) steht bei
  jeder Person, wie oft sie anwesend war, wie oft sie entschuldigt und wie oft sie unentschuldigt gefehlt hat. Vorgegeben
  ist das laufende Jahr; du kannst auf frühere Jahre oder „Gesamt“ umschalten, und ein Tipp öffnet die Termine dazu. Es
  zählt nur, was in einer Anwesenheitsliste gespeichert ist. Das sehen alle mit dem Recht, Anwesenheitslisten zu führen.
- **App als Person ansehen**: Neben der Vorschau als Rolle siehst du die App jetzt auch so, wie eine bestimmte Person
  sie sieht, mit allen ihren Rollen zusammen (Grundrolle, Zusatzrollen und einzeln gegebene oder entzogene Rechte). Du
  startest sie auf der Seite der Person in der [Verwaltung → Mitglieder](app:verwaltung/mitglieder) unter _Konto und
  Rolle_ mit _App als … ansehen_; das Banner zeigt ihren Namen und ihre Rollen. Wie die Vorschau als Rolle ist sie nur
  für Admins und nur zum Ansehen. _Meins_ und andere persönliche Stellen zeigen dabei die Daten der Person (z. B. ihre
  Punkte, Strafen, Anwesenheit, Zu- und Absagen und ihr Konto), nur ihre Antworten in anonymen Umfragen nicht.
- **Zu- und Absagen ohne Internet**: Ohne Verbindung merkt sich die App Zusagen, Absagen, Hinweise und das Zurücknehmen
  auf dem Gerät, zeigt sie gleich an (mit „Noch nicht übertragen“) und sendet sie von selbst, sobald wieder Netz da ist.
  Wie bei der Anwesenheit fragt die App beim Abmelden nach, wenn noch etwas nicht übertragen ist.
  Wer vor dem Ende der Frist zu- oder absagt, aber kein
  Netz hat, dessen Antwort gilt auch dann, wenn die App sie erst nach Beginn des Termins übertragen kann, ohne
  zeitliche Grenze; maßgeblich ist die Uhrzeit des Handys. Bei den Rückmeldungen und in der
  [Anwesenheit](app:verwaltung/anwesenheit) steht dann „nachträglich übertragen“.
- **Punkte und Strafen ohne Internet**: Wer ohne Verbindung Punkte oder Strafen vergibt, verliert die Eingabe nicht mehr:
  Die App speichert die Buchung auf dem Gerät, zeigt im Formular „noch nicht übertragen“ und bucht sie von selbst, sobald
  wieder Netz da ist. Jede Buchung hat eine eigene Kennung; ging nur die Antwort unterwegs verloren, bucht der Server
  beim erneuten Senden nicht doppelt.
- **Anwesenheit für kommende Termine**: Unter [Verwaltung → Anwesenheit](app:verwaltung/anwesenheit) stehen jetzt auch
  die kommenden Termine aus dem Kalender (eigener Abschnitt „Kommende Termine“, der nächste oben). Termine von heute
  stehen ganz oben im Abschnitt „Heute“ statt unter „Vergangene Termine“. So könnt ihr schon vorher eintragen, wer
  entschuldigt ist. Bis zum Tag des Termins lässt sich nur „entschuldigt“ wählen; „anwesend“ und
  „fehlt“, „Alle anwesend“ und das Buchen von Punkten und Strafen gehen erst ab dem Tag selbst. Das gilt auch für freie
  Termine mit einem Datum in der Zukunft.
- **Anwesenheitsliste zählt Offene**: Der Zähler über der Liste nennt zusätzlich, für wie viele Personen noch nichts
  gewählt ist, z. B. „3 anwesend · 1 entschuldigt · 0 fehlt · 5 ohne Auswahl“.
- **Zu- und Absagen bei Terminen**: Erst einschalten unter [Einstellungen → Kalender](app:einstellungen/kalender)
  (Schalter _Zu- und Absagen bei Terminen_, anfangs aus, auch nach dem Update). Dann stehen unter
  [Termine](app:termine) bei jedem Termin des internen Kalenders die Knöpfe _Zusagen_ und _Absagen_, bei jeder Quelle (in der App gepflegt, Google Kalender, iCal-Adresse). Mitglieder
  können einen kurzen Hinweis dazuschreiben und sich bis zum Beginn umentscheiden; bei Terminen aus der App lässt sich
  ein früherer _Anmeldeschluss_ eintragen. Alle sehen, wie viele zu- und abgesagt haben; wer wie geantwortet hat (mit
  Hinweis und wer sich noch nicht gemeldet hat), sehen nur Personen mit dem Recht _Kalender pflegen_. Dafür gibt es das
  neue Recht _Bei Terminen des internen Kalenders zu- und absagen_ unter
  [Einstellungen → Rollen](app:einstellungen/rollen): Nach dem Update hat es jede Rolle mit dem internen Kalender außer
  Gast. Wird ein Termin verschoben, bleiben die Rückmeldungen erhalten; etwa drei Monate nach dem Termin löscht die App
  sie. In der [Anwesenheit](app:verwaltung/anwesenheit) steht bei jeder Person ihre Rückmeldung; wer abgesagt hat,
  ist dort als _entschuldigt_ vorausgewählt (eingetragen erst mit _Speichern_, auf einmal mit _Absagen übernehmen_).
  Wer die Anwesenheit erfasst, kann dort auch für andere zu- oder absagen, z. B. nach einem Anruf; das steht im
  Änderungsprotokoll.
  Wer noch nicht geantwortet hat, bekommt eine Benachrichtigung (neue Art _Termine: Erinnerung an deine Zu- oder
  Absage_), einstellbar unter dem Schalter: an oder aus und wie viele Tage vor dem Termin (anfangs an, 3 Tage; bei
  einem Anmeldeschluss am Tag davor). Die _Erinnerung am Vortag_ nennt keine Termine mehr, bei denen man abgesagt hat.
  Schaltest du Zu- und Absagen wieder aus, verschwinden Knöpfe, Anmeldeschluss, Erinnerung und der Vorschlag in der
  Anwesenheit; die bisherigen Rückmeldungen bleiben gespeichert.

### Geändert

- **Abzeichen des nächsten Dienstgrads**: In der Übersicht [Beförderungen](app:verwaltung/befoerderungen) und beim
  Dienstgrad eines Mitglieds steht jetzt auch vor dem nächsten Dienstgrad („Schwelle für … erreicht“, „noch … bis …“)
  dessen Abzeichen, nicht nur vor dem aktuellen.
- **Android: Installation in jedem Browser erklärt**: Die Anleitung unter [App installieren](app:installieren) erkennt
  den Browser. In Edge, Firefox, Opera, Brave und anderen erklärt ein Hinweis, warum Chrome besser ist (diese Browser
  legen nur eine Verknüpfung an, keine richtige App), mit _In Chrome öffnen_, _Chrome herunterladen_ (Play Store, falls
  Chrome fehlt), _Adresse kopieren_ und den Schritten im eigenen Browser. In Chrome erklärt ein Hinweis, warum der Knopf
  _App installieren_ erst nach etwa 30 Sekunden erscheint (Regel von Chrome), und verweist bis dahin auf die Schritte. Fehlt Chrome, führt auch _In Chrome öffnen_ in
  den Play Store. Der Hinweis im Samsung-Browser nennt den Grund genauer (Google Play Protect blockiert ab Android 14,
  Fehler seit April 2026 gemeldet). Im eingebauten Browser anderer Apps (WhatsApp, Facebook …) erklären Anleitung und
  Benachrichtigungen, dass dort weder Installation noch Benachrichtigungen gehen. Neu ist _Klappt es nicht?_ mit
  Hinweisen zu schon installierter App, Xiaomi, Huawei ohne Google-Dienste, Akku-Sparen und Android 8/9; bei blockierten
  Benachrichtigungen steht der Weg in Chrome dabei.
- **Benachrichtigungen gleich nach der Anmeldung anbieten**: Der Hinweis _Nichts mehr verpassen_ erscheint jetzt als
  Fenster direkt nach der Anmeldung, auf jeder Seite (auch wenn jemand über einen geteilten Link kommt), statt als Karte
  nur auf der Startseite. Er kommt weiterhin nur, solange der Browser auf diesem Gerät noch nie nach Benachrichtigungen
  gefragt hat; _Nicht jetzt_ oder Schließen blendet ihn für 30 Tage aus, nach einer Ablehnung im Browser fragt die App
  nicht wieder. Die Abfrage des Browsers kommt erst nach dem Tippen auf _Benachrichtigungen einschalten_. Nach diesem
  Update fragt das Fenster alle Angemeldeten einmal, auch wer früher _Nicht jetzt_ gewählt oder die Benachrichtigungen
  erlaubt und wieder ausgeschaltet hat; nicht gefragt wird, wer sie auf dem Gerät schon an hat oder im Browser
  blockiert hat. Auf iPhone und iPad im Browser (Safari) führt das Fenster zu _App installieren_, weil es
  Benachrichtigungen dort nur in der installierten App gibt.
- **Installationsanleitung für iPhone und iPad genauer**: Die Anleitung unter [App installieren](app:installieren)
  sagt jetzt, wo das Teilen-Symbol je nach Gerät und Safari-Darstellung steht (iPhone unten, iPad oben, ab iOS 26 bei
  „Kompakt“ hinter „•••“) und dass ab iOS 16.4 auch andere Browser wie Chrome, Edge oder Firefox die App zum
  Home-Bildschirm hinzufügen können, wenn sie den Eintrag anbieten.
- **Volle Breite am Computer**: Auf Tablet und Computer (Fenster ab 900 px breit) nutzen die Ansichten jetzt die ganze
  Breite statt einer schmalen Spalte von 640 px. Listen wie Mitglieder, Termine oder Dokumente stehen in Spalten,
  Formulare zeigen drei oder vier kurze Felder je Zeile, Alben und Bilder der Galerie passen sich der Breite an. Lesetexte
  wie News-Artikel und das Handbuch bleiben höchstens 760 px breit und mittig, Kachel-Seiten 904 px, Listen zum
  Ziehen (z. B. [Rollen](app:einstellungen/rollen) oder Punktekatalog) höchstens 960 px. Listen mit Haken wie
  [Bereiche](app:einstellungen/bereiche), Benachrichtigungen oder die Bereiche im [Bericht](app:verwaltung/bericht)
  stehen in Spalten, die Auswahl über den [Änderungen](app:verwaltung/aenderungen) in einer Zeile, die Kennzahlen unter
  [Nutzung](app:einstellungen/nutzung) in einer Reihe. Die eigene [Übersicht](app:meins) und ein Mitglied in der
  Verwaltung stehen in zwei Spalten. Die Leiste mit den Bereichen steht am Computer wie beim Handy quer senkrecht am
  linken Rand. Handy hochkant bleibt, wie es ist.
- **Gemeinsame Amtszeiten einklappbar**: Bei einer Ämtergruppe mit gemeinsamen Amtszeiten (z. B. Königshaus) unter
  [Ämter](app:mitglieder/aemter) lässt sich jede Amtszeit mit einem Tipp auf ihren Kopf auf- und zuklappen. Die laufende
  Amtszeit ist aufgeklappt (läuft keine, die neueste), alle anderen sind zu und zeigen nur Jahre und Namen; Bild und Ämter erscheinen erst beim
  Aufklappen. _Alle aufklappen_ und _Alle zuklappen_ gelten auch für sie.
- **Vorgemerkte Änderungen gehen nicht mehr verloren**: Zu- und Absagen, Anwesenheit sowie Punkte und Strafen merkt
  die App jetzt nicht nur ohne Internet auf dem Gerät vor, sondern auch, wenn der Server gestört oder im
  Wartungsmodus ist, nicht nach 20 Sekunden antwortet oder die Anmeldung abgelaufen ist; sie sendet sie später von
  selbst. Vorgemerkte Zu- und Absagen kommen auch an, wenn der Termin aus iCal inzwischen verschoben wurde. Lehnt der
  Server eine vorgemerkte Änderung ab (z. B. Anmeldeschluss vorbei), steht oben in der App „Nicht übertragen“ mit dem
  Grund, bis die Person den Hinweis wegtippt; bisher verschwand sie nach einer kurzen Meldung.
- **Anfragen auf einen Zugang übersichtlicher**: Unter [Verwaltung → Anfragen](app:verwaltung/anfragen) steht jetzt wie
  bei den Passiven nur eine Liste mit Namen, mit Suche und (mit dem Bereich Kompanien) Filter nach der gewählten Kompanie.
  Antippen öffnet die Karte der Anfrage mit allen Angaben, Verbinden, Kompanie, Benutzername, Rolle, Freigeben und
  Ablehnen; dort blätterst du (auch per Wischen) zur nächsten Anfrage. _Kompanie zuordnen_ ist eingeklappt und zeigt
  nur die ausgewählten Kompanien; aufgeklappt änderst du die Auswahl. Nach dem Freigeben oder Ablehnen geht es zurück
  zur Liste.
- **Album herunterladen neben Einreichen**: In einem Album der [Galerie](app:galerie) steht der Knopf zum Herunterladen
  als ZIP jetzt in der Reihe der Knöpfe direkt neben _Bilder und Videos in dieses Album einreichen_ statt rechts neben
  dem Titel. Der Hinweis „Mit Videos kann das ZIP groß werden; am besten im WLAN laden.“ entfällt.
- **Navigation nur mit verfügbaren Punkten**: Unter [Einstellungen → Navigation](app:einstellungen/navigation) stehen
  nur noch Bereiche zur Auswahl, die eingeschaltet sind. In der Leiste _Für Gäste_ stehen außerdem nur Bereiche und
  eigene Seiten, die Gäste sehen dürfen (Rechte der Rolle Gast, bei eigenen Seiten deren Zielgruppe). Darunter steht,
  welche Punkte deshalb fehlen. Schon gespeicherte Punkte gehen dabei nicht verloren: Sie behalten ihren Platz und
  erscheinen wieder, sobald der Bereich an ist bzw. Gäste ihn sehen dürfen. Auch bei der Startseite stehen nur Punkte zur
  Wahl, die Gäste bzw. Angemeldete sehen können.
- **Rückfrage vor dem Verwerfen nicht gespeicherter Eingaben**: Wer etwas eingegeben, aber noch nicht gespeichert hat, wird jetzt gefragt, bevor
  die Seite verlassen wird (auch mit „Zurück“ und beim Neuladen); **Verlassen** verwirft die Eingaben. Kommt eine
  Änderung ohne Internetverbindung nicht an, sagt die Meldung jetzt ausdrücklich „Keine Verbindung – nicht gespeichert“.
- **Mehr Seiten und Bilder ohne Internet verfügbar**: Die App behält jetzt dreimal so viele zuletzt geladene Seiten für die Nutzung ohne
  Internet. Mitgliedsfotos, Logos von Sponsoren und Kompanien und Bilder in Texten (z. B. am Schwarzen Brett) sind nach
  dem ersten Ansehen ebenfalls offline da. Beim Abmelden löscht die App alles wie bisher.
- **Bei schlechter Verbindung gleich die zuletzt geladenen Daten**: Antwortet das Netz nicht oder nur sehr langsam, zeigt die App nach einigen Sekunden die
  zuletzt geladenen Daten mit dem Hinweis „Schlechte Verbindung“, statt lange bei „Lädt …“ zu bleiben. Kommt die Antwort
  doch noch, erscheint der neue Stand von selbst. Gespeicherte Daten einer anderen Person zeigt die App dabei nie.
- **Block einfügen übersichtlicher**: Beim Bearbeiten von Seiten, News und Nachrichten am Schwarzen Brett öffnet
  **+ Block einfügen** jetzt ein Fenster statt einer langen Auswahlliste. Jede Blockart steht dort als Kachel mit
  Symbol, Name und kurzer Erklärung (am Computer in zwei Spalten); Antippen fügt den Block ein, ✕ oder „Zurück“
  schließen das Fenster ohne Block.
- **Block „Nächste Einträge“ heißt jetzt „Nächste Termine“**: Der Block, der die nächsten Termine ab heute zeigt, heißt in der Auswahl und beim
  Bearbeiten jetzt _Nächste Termine_ statt _Nächste Einträge_; das Feld heißt _Wie viele Termine_. Bestehende Blöcke
  bleiben, wie sie sind.
- **Eigenes Recht „Ehemalige verwalten“**: Die Kachel [Ehemalige](app:verwaltung/ehemalige) und alles dazu (Ehemalige
  anlegen und importieren, Mitglieder als ehemalig eintragen, die Angaben ändern und wieder aufnehmen) hängt nicht mehr
  an _Mitglieder anlegen_, sondern am neuen Recht _Ehemalige verwalten_. Rollen und Personen, die _Mitglieder anlegen_
  hatten, haben nach dem Update auch dieses Recht; es ändert sich also zunächst nichts. Unter
  [Einstellungen → Rollen](app:einstellungen/rollen) könnt ihr es jetzt auch anderen Rollen geben, z. B. der Rolle, die
  Punkte vergibt. Wer es hat, sieht auch die Mitgliederliste in der Verwaltung. Persönliche Angaben Ehemaliger gibt es
  weiter nur mit _Persönliche Angaben sehen_ bzw. _pflegen_, die Aufbewahrungsfrist stellen weiter nur Admins ein. Wie
  _Mitglieder anlegen_ und _Rollen vergeben_ geben Nicht-Admins dieses Recht nicht weiter.

### Behoben

- **Hochladen nach Google Drive scheiterte mit „HTTP 411“ (WordPress)**: Eingereichte und hochgeladene Dateien einer Galerie mit
  Google Drive blieben auf dem Server liegen, mit dem Hinweis „Das Hochladen ließ sich nicht fortsetzen: HTTP 411“.
  Die App hat bei der Nachfrage, wie weit eine Datei angekommen ist, eine Angabe weggelassen, die Google verlangt. Jetzt
  kommen die wartenden Dateien beim nächsten Lauf im Hintergrund nach Drive. Dasselbe betraf neue Versuche beim
  Hochladen einer Sicherung nach einer Störung.
- **Sicherung in Google Drive versucht es bei kurzen Störungen erneut**: Meldet Google beim Hochladen einer Sicherung einen
  vorübergehenden Fehler (z. B. „HTTP 502“) oder bricht die Verbindung ab, versucht die App es nach kurzer Pause bis zu
  viermal erneut und macht dort weiter, wo die Datei angekommen ist. Vorher scheiterte die Sicherung sofort, und ein
  Update wurde deshalb nicht eingespielt. Wie oft es nötig war, steht unter
  [Einstellungen → Datensicherung](app:einstellungen/datensicherung) bei der Messung des letzten Hochladens.
- **Gründungsjahr einer Kompanie auch vor 1800**: Unter [Verwaltung → Kompanien](app:verwaltung/kompanien) darf das Gründungsjahr
  jetzt auch vor 1800 liegen. Es muss nur eine ganze Zahl sein und darf nicht in der Zukunft liegen.
- **Erinnerung an Zu- und Absagen bleibt ausgeschaltet**: Unter [Einstellungen → Kalender](app:einstellungen/kalender) bleibt
  die Erinnerung an Zu- und Absagen jetzt ausgeschaltet, wenn du den Haken entfernst und speicherst. In der
  WordPress-Version war der Haken nach dem Neuladen wieder gesetzt, weil WordPress beim ersten Ausschalten nichts
  gespeichert hat.
- **Anwesenheit geht ohne Internet nicht mehr verloren**: Wer in einer Anwesenheitsliste unter
  [Verwaltung → Anwesenheit](app:verwaltung/anwesenheit) ohne Internet auf _Speichern_ tippt, verliert die Häkchen nicht
  mehr. Die App merkt sie sich auf dem Gerät, auch über einen Neustart, zeigt sie mit dem Hinweis „Noch nicht
  übertragen“ und überträgt sie von selbst, sobald wieder Netz da ist. Übertragen wird nur, was geändert wurde, Einträge
  anderer bleiben. Bisher waren solche Eingaben nach dem Schließen der Liste weg.
- **Lange Namen von Ämtern linksbündig**: Unter [Verwaltung → Ämter](app:verwaltung/aemter) steht ein langer, zweizeiliger Name eines Amts jetzt
  linksbündig wie die übrigen statt mittig. Unter „Gemeinsame Amtszeiten“ hat der Knopf „Neue gemeinsame Amtszeit“ wieder
  Abstand zur Karte darüber.
- **Benachrichtigung nennt eingereichte Videos „Video“**: Wird ein eingereichtes Video in der Galerie freigegeben oder abgelehnt,
  spricht die Benachrichtigung jetzt vom Video („Video freigegeben“, „Dein Video … ist jetzt im Album …“) statt immer vom
  Bild. Wer prüft, liest bei neuen Einreichungen „Bilder oder Videos“, und die Rückfrage beim Ablehnen ohne Grund nennt
  ebenfalls Bild oder Video. Auch die Namen der beiden Benachrichtigungen unter
  [Meins → Benachrichtigungen](app:meins/benachrichtigungen) nennen jetzt Bilder und Videos.

### Entfernt

- **Anwesenheitsliste ohne zusätzliche Aufteilung nach Gruppen**: Unter dem Zähler einer Anwesenheitsliste steht nicht mehr zusätzlich die
  Aufteilung nach Gruppen (z. B. „entschuldigt: Mitglied 1“); sie wiederholte den Zähler. Die Einstellung
  [„Gruppen im Zähler“](app:einstellungen/rollen) wirkt weiter auf den Zähler über der Mitgliederliste.

## [0.12.0] – 2026-11-13

### Neu

- **Sicherungen in Google Drive gepackt, Dauer des Hochladens**: Die App packt Sicherungen vor dem Hochladen nach
  Google Drive (gzip). Sie werden etwa ein Viertel kleiner, mit wenigen Fotos und Dokumenten deutlich mehr, und sind
  entsprechend schneller oben. Ohne Passwort für Sicherungen heißen sie jetzt `….json.gz`, mit Passwort bleibt es bei
  `….json.enc`. Zum Wiederherstellen unter [Einstellungen → Datensicherung](app:einstellungen/datensicherung) wählst du
  die Datei aus Google Drive wie bisher; die App entpackt sie selbst. Ältere App-Versionen (bis 0.11.0) können gepackte
  Sicherungen nicht einspielen. Außerdem steht dort bei den Sicherungen in Google Drive, wie lange das letzte Hochladen
  gedauert hat: Größe, Zahl der Stücke, Dauer und Rate, dazu Verbindung zu Google, Lesen von der Platte und das
  langsamste Stück.
- **Interner Kalender auf der Webseite (WordPress)**: Der Shortcode `[kompanie_kalender]` zeigt die Termine des
  internen Kalenders auf einer Seite der Webseite, z. B. im Mitgliederbereich. Die Termine sehen nur angemeldete
  Personen, die den Kalender auch in der App sehen; ohne Anmeldung steht dort ein Hinweis. Mit `anzahl="10"` begrenzt
  du die Zahl der Termine, `anzahl="0"` zeigt alle.
- **App schneller laden (WordPress)**: Im WordPress-Backend unter _Einstellungen_ gibt es auf der Seite der App den
  neuen Abschnitt „App schneller laden“. Eingeschaltet lädt WordPress bei Aufrufen der App nur die App selbst und die
  Plugins, die du auswählst, auf Wunsch auch ohne das Theme; die Webseite läuft weiter mit allen Plugins. Je nach Webspace und Plugins wird jeder
  Aufruf der App dadurch deutlich schneller. Ein Knopf misst vorher, was es bei euch bringt. Der Schalter ist zunächst
  aus.

### Geändert

- **Einreichen von Bildern und Videos erst erlauben**: Unter [Einstellungen → Galerie](app:einstellungen/galerie) gibt
  es den Haken _Einreichen von Bildern und Videos durch Mitglieder erlauben_. Ohne Haken fehlt in der Galerie der Knopf
  zum Einreichen, und der Server nimmt keine Einreichungen an; schon eingereichte bleiben und lassen sich weiter
  prüfen. Neue Installationen starten ohne Haken. Bestehende Installationen
  bekommen ihn beim Update gesetzt, dort ändert sich also nichts.

### Behoben

- **Großansicht auf der Webseite zeigt beim Blättern gleich das neue Bild (WordPress)**: Beim Blättern in der Großansicht von `[kompanie_mitglieder]` und
  `[kompanie_galerie]` bleibt nicht mehr das vorherige Bild stehen, während schon der neue Name darunter steht. Bis das
  neue Bild geladen ist, dreht sich ein Ladekreis; das vorherige und das nächste Bild werden vorab geladen.
- **Kein doppelter Punkt beim Wochentag in den Terminen der Webseite (WordPress)**: Im Shortcode `[kompanie_termine]` steht beim Wochentag kein doppelter
  Punkt mehr („So., 6. Dezember 2026“ statt „So.., 6. Dezember 2026“).
- **„ß“ in Großbuchstaben auch auf Kacheln und Knöpfen als „ẞ“**: Namen von Rollen, Bereichen, eigenen Seiten und Dokument-Kategorien stehen auch auf
  Kacheln, Knöpfen und in Feldbeschriftungen in Großbuchstaben mit „ẞ“, z. B. „SPIEẞ“ statt „SPIESS“ unter
  [Einstellungen → Rollen](app:einstellungen/rollen) bei „Gruppen im Zähler“.

## [0.11.0] – 2026-11-12

### Neu

- **Änderungsprotokoll: wer wann was geändert hat**: Unter [Verwaltung → Änderungen](app:verwaltung/aenderungen) siehst du, wer wann was in der
  App angelegt, geändert oder gelöscht hat, mit den alten und neuen Werten, z. B. wer einen Termin gelöscht oder die
  Rolle einer Person geändert hat. Aufgezeichnet werden Mitglieder und Konten (auch Dienstgrad, Titel und Kompanien),
  Rollen und Rechte, Einstellungen, Updates und Sicherungen sowie alles, was in den Bereichen angelegt, geändert oder
  gelöscht wird, z. B. Termine, News, Punkte, Strafen, Listen, Anwesenheit, Ämter und die Galerie. Auch was von selbst
  passiert (automatische Updates und Sicherungen, Löschen nach der Frist für Ehemalige, als „System (automatisch)“),
  was auf dem Server über die Kommandozeile oder `install.php` geschieht und was unter WordPress auf der
  Einstellungsseite der App und in der Benutzerverwaltung geändert wird. Was auf einmal geändert wird (z. B. Punkte für
  mehrere Mitglieder), steht in einer Zeile; beim Antippen siehst du jede einzelne Änderung. Du kannst nach Zeitraum,
  Person und Bereich auswählen und alles als CSV-Datei herunterladen. Sehen dürfen
  es Admins und alle mit dem neuen Recht „Änderungen ansehen“. Werte persönlicher Angaben sieht nur, wer „Persönliches
  sehen“ hat; Passwörter und Zugangsdaten kommen nie ins Protokoll, nur dass sie geändert wurden. Das Protokoll ist eingeschaltet, Einträge werden
  nach 365 Tagen gelöscht; beides stellst du unten auf der Seite ein (30 bis 730 Tage). Es enthält persönliche Angaben:
  Bitte nennt es in eurer Datenschutzerklärung.

### Geändert

- **An- und Abmelden der Benachrichtigungen zählt nicht als Nutzung**: Das An- und Abmelden der Benachrichtigungen auf einem Gerät zählt unter
  [Einstellungen → Nutzung](app:einstellungen/nutzung) nicht mehr als Nutzung (bisher z. B. „Allgemein: gelöscht“
  beim Abmelden).

## [0.10.0] – 2026-11-11

### Neu

- **Automatische Sicherungen auf dem eigenen Server**: Unter [Einstellungen → Datensicherung](app:einstellungen/datensicherung)
  gibt es neben Google Drive jetzt das Ziel „Server“: Mit **Wöchentlich auf dem Server sichern** legt die App einmal pro
  Woche eine Sicherung in einem geschützten Ordner auf dem eigenen Webspace ab und behält die letzten vier. Darunter
  stehen alle Sicherungen auf dem Server, auch die vor Updates: Du kannst sie herunterladen, direkt wiederherstellen
  oder löschen. Sie helfen, wenn Daten versehentlich gelöscht wurden; geht der Server verloren, sind sie mit weg.
  Lade deshalb weiterhin Sicherungen herunter oder nutze Google Drive.

## [0.9.0] – 2026-11-11

### Neu

- **Internen Kalender direkt in der App pflegen, ohne Google**: Unter [Einstellungen → Kalender](app:einstellungen/kalender)
  wählst du jetzt die Quelle des internen Kalenders: **In der App pflegen**, **Google Kalender** oder **iCal-Adresse**.
  Es gilt immer genau eine Quelle. Mit „In der App pflegen“ legt, wer das neue Recht „Kalender pflegen“ hat (z. B. über
  die neue Rolle „Kalender verwalten“), unter [Termine](app:termine) → „Internen Kalender verwalten“ interne Termine an.
  Die sehen nur Angemeldete mit dem internen Kalender, getrennt von den öffentlichen Terminen; Benachrichtigungen und
  Anwesenheitslisten nutzen sie wie bisher die Termine aus Google. Serientermine gibt es dafür noch nicht.

- **Reihenfolge der Knöpfe in der Verwaltung und in „Intern“**: Unter [Einstellungen → Navigation](app:einstellungen/navigation)
  ordnest du im neuen Abschnitt „Verwaltung“ die Knöpfe der Startseite der Verwaltung und unter „Einrichtungen“ per Ziehen,
  für alle gleich. Jede Person sieht weiter nur die Knöpfe, für die sie das Recht hat. Auch die Bereiche in „Intern“ der
  Standardnavigation lassen sich jetzt umordnen, ohne dass daraus eine eigene Navigation wird.

- **Galerie direkt in der Galerie verwalten: verschieben, löschen, intern stellen**: Wer das neue Recht „Galerie
  verwalten“ hat, wählt in der [Galerie](app:galerie) in einem Album mit langem Drücken auf ein Bild ein oder mehrere hochgeladene
  Bilder und Videos und verschiebt sie in ein anderes Album, löscht sie oder stellt sie intern bzw. öffentlich; ein
  einzelnes geht auch in der Großansicht. Alben der App benennt man mit **Album bearbeiten** um, setzt sie in ein anderes
  Jahr oder löscht sie, in der Übersicht mit langem Drücken auf ein Album auch mehrere auf einmal; die Rückfrage nennt, wie viele
  Bilder und Videos mitgelöscht werden. Über **Alben anlegen und hochladen** legt man Alben an und lädt hoch, ohne an die
  Einstellungen zu müssen. Die bestehende Rolle „Galerie verwalten“ bekommt das Recht einmalig dazu; unter
  [Einstellungen → Rollen](app:einstellungen/rollen) kannst du es anderen Rollen geben oder wegnehmen. Bilder und Alben
  aus Google Drive änderst du weiter in Drive. Alle Knöpfe der Galerie (auch Einreichen und Prüfen) sind jetzt runde
  Symbole; am Rechner zeigt der Mauszeiger ihren Namen.

### Geändert

- **Kleinere Knöpfe auf dem Handy: Symbole statt Text, ganze Breite statt halber**: Wie in der Galerie sind
  **Bearbeiten** (Stift), **Löschen** (Mülleimer), **Verlauf** (Uhr) und **Ansehen** (Auge) jetzt runde Symbole, u. a.
  am [Schwarzen Brett](app:brett), bei [Terminen](app:termine/verwalten), [Umfragen](app:umfragen/verwalten),
  [Ämtern](app:verwaltung/aemter), Kompanien, Sponsoren, Seiten, Dokumenten, im Inventar, bei Neuigkeiten und unter
  [Einstellungen → Rollen](app:einstellungen/rollen); am Rechner zeigt der Mauszeiger ihren Namen. In einer
  [Liste](app:verwaltung/listen) heißen die Ausgabe-Knöpfe kurz **PDF** und **CSV** (mit Pfeil nach unten), **Drucken**
  ist ein Drucker, **+ Leere Zeile** heißt **+ Zeile**. **Adresse kopieren** unter
  [Einstellungen → Google-Zugang](app:einstellungen/google) steht als Symbol direkt neben dem Feld. Steht ein Knopf
  allein in seiner Reihe (z. B. **+ Mitglied anlegen**, **Wartungsmodus einschalten**), nimmt er die ganze Breite ein,
  statt halb breit links zu stehen und auf mehrere Zeilen umzubrechen; Symbolreihen stehen mittig. In einer Umfrage
  führen „‹ Schwarzes Brett“ und „Alle Umfragen ›“ zurück (bisher stand dort „Zum Schwarzes Brett“).

- **„Im Amt“ im hellen Modus leichter**: Unter [Mitglieder → Ämter](app:mitglieder/aemter) steht der Bereich „Im Amt“
  eines aufgeklappten Amts im hellen Modus jetzt auf einer zarten Tönung der Kompaniefarbe statt auf der vollen Farbe. Im
  dunklen Modus bleibt er wie bisher.

- **Zahl im Kreis auch bei Anfragen und Fehlermeldungen**: Wie bei **Beförderungen** zeigen die Knöpfe
  [Anfragen](app:verwaltung/anfragen) und [Fehlermeldungen](app:verwaltung/meldungen) in der Verwaltung die Zahl der
  offenen Einträge jetzt als Zahl im roten Kreis an der Ecke statt in Klammern hinter dem Namen. Die Zahl wird beim
  Öffnen der Verwaltung aufgefrischt und ist nur für die zu sehen, die Anfragen freigeben bzw. Fehlermeldungen
  bearbeiten dürfen.

### Behoben

- **„Zurück“ schließt offene Fenster**: Ist ein Fenster der App offen (z. B. zum Verschieben eines Fotos, eine
  Rückfrage, die vergrößerte Ansicht eines Mitgliedsfotos), schließt die Zurück-Taste bzw. -Geste des Handys oder der
  Zurück-Knopf des Browsers jetzt zuerst dieses Fenster, ohne etwas zu ändern. Bisher ging die App dabei eine Seite
  zurück. Liegen mehrere übereinander (Auswählen in der [Galerie](app:galerie), Großansicht, Fenster, Rückfrage), schließt
  jedes „Zurück“ nur das oberste.
- **Einreichungen prüfen auf dem Handy**: Unter _Zuletzt freigegeben_ hat der Name eines Bilds jetzt die volle Breite
  neben der Vorschau, Haken _intern_ und _Wieder entfernen_ (jetzt ein Mülleimer) stehen darunter. Bisher stand alles in
  einer Zeile und der Name brach Buchstabe für Buchstabe um. Die Karten der Seite haben wieder einen Innenrand.
- **Benachrichtigungen einer Test-App erscheinen nicht mehr unter der Produktiv-App**: Wer eine Sicherung unter
  [Einstellungen → Datensicherung](app:einstellungen/datensicherung) in eine Installation unter einer anderen Adresse
  einspielt (z. B. die Produktiv-App in eine Test-App), übernimmt die Anmeldungen der Geräte für Benachrichtigungen nicht
  mehr. Bisher schickte die Test-App dann ihre Nachrichten auch an die Geräte der Produktiv-App, und dort erschienen sie
  unter deren Namen. Jetzt entfernt das Wiederherstellen in diesem Fall die bisherigen Anmeldungen; schalte die
  Benachrichtigungen auf den Geräten der Test-App danach neu ein. Gilt für Sicherungen, die ab dieser Version erstellt
  wurden (nur ohne WordPress; mit WordPress geht Wiederherstellen ohnehin nur auf derselben Webseite).

- **Ämter, Ansicht „Jahre“: Namen nicht mehr abgeschnitten**: Unter [Mitglieder → Ämter](app:mitglieder/aemter) sind
  die Spalten jetzt so breit, dass Bezeichnungen wie „Könige/Königinnen“ und lange Namen ganz zu lesen sind. Bezeichnungen
  brechen nach „/“ um, ein Jahr mit zweizeiligem Namen wird höher statt die zweite Zeile zu verdecken. Auch in den Karten
  gemeinsamer Amtszeiten (z. B. ein Königshaus) laufen lange Bezeichnungen wie „Ordonnanzoffizier*in“ nicht mehr in die
  Namen daneben: Die Spalte richtet sich nach der längsten Bezeichnung; wird es zu eng, wird vor bekannten Wortteilen
  getrennt („Ordonnanz-offizier*in“, „Kriegs-minister*in“), sonst vor „*in“ oder nach „/“, nicht mitten im Wort. Zwischen
  den Ämtern einer solchen Karte stehen jetzt etwas Abstand und eine feine Linie.
- **Fehlende Abstände in den Einstellungen**: In [Einstellungen → Navigation](app:einstellungen/navigation) klebten die Zwischenüberschrift
  „Einrichtungen“, die Felder der Startseite und die Knöpfe unten („Navigation speichern“, „Standardnavigation
  wiederherstellen“, „Standardreihenfolge der Verwaltung“) an der Karte darüber. Das ist behoben, ebenso unter
  [Einstellungen → Rollen](app:einstellungen/rollen) („+ Neue Rolle“), [Einstellungen → Kalender](app:einstellungen/kalender),
  bei den laufenden Umfragen am Schwarzen Brett, bei den Gruppen der Ämter, bei den Dienstgraden und beim Import aus
  Excel. Alle Einstellungen halten jetzt einheitlich Abstand zwischen ihren Teilen.
- **Knöpfe trennen Wörter nicht mehr mitten im Wort**: Knöpfe trennen Wörter nicht mehr mit Bindestrich, sondern schieben ein Wort, das nicht mehr in die Zeile passt, ganz
  in die nächste (z. B. „Bilder und Videos einreichen“ in der [Galerie](app:galerie) statt „VI-DEOS“). Nur wenn ein
  Wort allein nicht in den Knopf passt (lange Wörter auf schmalen Handys), trennt der Knopf wie bisher.

## [0.8.2] – 2026-11-09

### Geändert

- **Countdown zählt über die Zeitumstellung richtig**: Der Countdown-Block zählt jetzt nach dem Kalender in der Zeitzone der App. Bisher fehlte bei einem Countdown über
  die Umstellung auf Sommerzeit eine Stunde (z. B. 227 Tage 1 Stunde statt 2 Stunden bis zu einem Termin im Juni),
  weil er die tatsächlich vergehende Zeit gezählt hat.
- **Logos der Kompanien ohne abgerundete Ecken**: Die Logos der Kompanien in der Kompanieliste werden nicht mehr mit abgerundeten Ecken angezeigt, sondern so, wie sie
  hochgeladen sind. Logos mit eigenem Hintergrund (z. B. weiß) haben jetzt eckige Ecken.

### Behoben

- **„ß“ in Großbuchstaben als „ẞ“ statt „SS“**: Namen und Inhalte in Großbuchstaben (Plaketten, Überschriften, Leiste unten) zeigen ein „ß“ jetzt als großes „ẞ“
  statt als „SS“, z. B. „NUR FÜR ERIKA GROẞ“ im Verlauf des Schwarzen Bretts. Namen mit „ß“ und „ss“ bleiben so
  unterscheidbar. Feste Beschriftungen von Feldern und Knöpfen bleiben wie bisher („STRASSE“).

## [0.8.1] – 2026-11-09

### Geändert

- **Webadressen ohne https:// eingeben**: Bei [Verwaltung → Einrichtungen → Kompanien](app:verwaltung/kompanien) (Webseite,
  App der Kompanie) und [Verwaltung → Einrichtungen → Sponsoren](app:verwaltung/sponsoren) (Link) reicht jetzt z. B.
  `beispiel.de/app`; die App ergänzt `https://` beim Verlassen des Felds. Eine ungültige Adresse (ohne Endung wie `.de`,
  mit `http://` statt `https://`, kein Weblink) zeigt die App mit einer verständlichen Meldung direkt am Feld, statt
  der knappen Meldung des Browsers „Gib eine URL ein.“.

## [0.8.0] – 2026-11-09

### Neu

- **Update als Datei hochladen**: Unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) lässt sich bei
  _Update-Paket hochladen_ ein Update-Paket (ZIP-Datei) direkt in der App hochladen und einspielen, ohne Zugang zum
  Server. Die App zeigt vorher, welche Version es ist, und spielt nur unveränderte Pakete aus der geprüften Update-Liste
  ein, auch eine Vorabversion oder eine ältere Version. Wie immer wird vorher gesichert.
- **Navigation: Bereiche umbenennen, Symbole wählen, Startseite festlegen**: Unter [Einstellungen → Navigation](app:einstellungen/navigation) gebt
  ihr jedem Bereich, jeder eigenen Seite und dem Untermenü _Intern_ der Standardnavigation einen eigenen Namen und ein
  eigenes Symbol (dazu gibt es zehn neue, allgemeine Symbole). Der Name gilt überall in der App: in der Leiste, in den
  Überschriften, in der Verwaltung, in Benachrichtigungen, Mails und in der Hilfe; bei eigenen Seiten nur in der Leiste.
  Die Startseite beim Öffnen der App wählt ihr getrennt für Gäste und für Angemeldete. Unten in der Leiste dürfen jetzt
  beliebig viele Punkte stehen; Schrift und Symbole werden mit der Zahl kleiner, und auf Wunsch zeigt die Leiste nur
  Symbole. _Standardnavigation wiederherstellen_ setzt all das zusammen zurück. Feste Sätze wie „Keine anstehenden
  Termine“ sind dafür neutral formuliert („Zurzeit steht nichts an.“), Benachrichtigungen heißen z. B. „Termine: neu“.
- **Galerie: Videos hochladen und einreichen**: Unter [Einstellungen → Galerie](app:einstellungen/galerie) lassen sich jetzt neben Bildern auch
  Videos als MP4 oder WebM in jedes Album hochladen, mit höchstens 1 GB je Video. Wer Bilder einreichen darf, reicht
  ebenso Videos ein (_Bilder und Videos einreichen_); beim Prüfen spielt ihr ein Video vor der Freigabe ab. Die App lädt
  Videos in Stücken hoch, damit auch große Handyvideos unter der Grenze des Webspace bleiben, und zeigt den Fortschritt
  in Prozent. Videos liegen auf dem eigenen Server und werden nicht umgewandelt; als Vorschaubild dient ein Standbild
  aus der ersten Sekunde. In der Sicherung sind diese Videos wegen ihrer Größe nicht enthalten.
- **Galerie: hochgeladene Bilder nachträglich intern oder öffentlich stellen**: Bilder, die in der App hochgeladen
  oder über Einreichungen freigegeben wurden, lassen sich jetzt jederzeit umstellen: unter [Einstellungen → Galerie](app:einstellungen/galerie)
  mit dem Haken _intern_ neben dem Bild, beim Prüfen unter _Zuletzt freigegeben_ und in der Großansicht der Galerie
  (_Nur für Mitglieder_ bzw. _Öffentlich zeigen_). Das dürfen alle, die die Einstellungen verwalten oder Einreichungen
  prüfen. Das Bild bekommt dabei eine neue Adresse, die alte liefert nichts mehr. Bilder aus Google Drive stellt
  weiterhin der Unterordner _intern_ in Drive um.
- **Seiten, News und Brett aus Blöcken aufbauen**: Eigene Seiten, Beiträge in den News, die in der App geschrieben werden, und Nachrichten am
  Schwarzen Brett bestehen jetzt aus Blöcken, die ihr mit _+ Block einfügen_ hinzufügt, mit ↑/↓ verschiebt und
  entfernt. Jeder Block hat ein eigenes _Für wen?_: Blöcke _Nur Mitglieder_ samt ihren Bildern fehlen auf öffentlichen
  Seiten und Nachrichten ohne Anmeldung. Bestehende Inhalte bleiben unverändert (ein Textblock). Ohne Titelbild ist
  das Vorschaubild in der Liste der News das erste Bild in einem Text für alle. Die Mail vom Brett enthält alle
  Blöcke, den Countdown als Satz; der Verlauf zeigt Blöcke ebenso.
- **Fertige Blöcke wie Countdown, Knopf mit Link und Nächste Termine**: Neben _Text_ gibt es
  _Countdown_ (bis zu einem Datum oder Termin, verschoben: zählt mit; immer zwei Angaben wie Tage und Stunden, auf
  Wunsch bis zu einem Ende ein Text wie „läuft“ und danach ein eigener Text oder nichts),
  _Knopf mit Link_ (Webseite, E-Mail-Adresse, Telefonnummer oder Seite der App),
  _Nächste Termine_ (1 bis 20 ab heute, immer aktuell),
  _Ansprechpartner_ (wer ausgewählte Ämter gerade innehat, mit Foto; E-Mail-Adresse und Handynummer nur für alle, die
  persönliche Angaben sehen dürfen),
  _Hinweis-Kasten_ (Info, Warnung oder Erfolg), _Trennlinie_ (Linie oder Abstand),
  _Ablauf_ (Zeit und Programmpunkt untereinander, z. B. für ein Fest),
  _Zahlen und Fakten_ (kurze Kennzahlen wie „1848 gegründet“),
  _Umfrage_ (Stand und Weg zum Abstimmen, nur für alle, die an Umfragen teilnehmen dürfen),
  _Album_ (einige Vorschaubilder eines Albums; jeder sieht nur die Bilder, die er in der Galerie sehen darf),
  _Dokument_ (Datei aus den Dokumenten zum Öffnen und Herunterladen, nur für alle, die sie dort sehen dürfen),
  _Sponsoren_ (alle mit Logo und Link) und
  _Karte zur Anfahrt_ (ein Ort mit dem Knopf _Karte_, der ihn in der Karten-App des Geräts öffnet; es wird keine fremde
  Karte eingebettet).
- **Titelbild für Neuigkeiten**: Beim Schreiben eines Beitrags in der App gibt es das Feld _Titelbild (optional)_ mit
  Vorschau im Format der Liste. Das Titelbild steht in der Liste über dem Beitrag und groß oben im Beitrag; ohne
  Titelbild bleibt wie bisher das erste Bild im Text das Vorschaubild. Neuigkeiten von einer Webseite oder einem Feed
  zeigen weiter ihr mitgeliefertes Bild.
- **Mitglieder ohne Zugang anlegen**: Unter _Mitglied anlegen_ gibt es den Haken _Ohne Zugang (meldet sich noch nicht an)_.
  So tragt ihr Personen ein, die noch kein Konto haben, z. B. für Chroniken und Ämter. Sie sind gewöhnliche Mitglieder,
  lassen sich überall auswählen und tragen in der Mitgliederliste der Verwaltung die Marke _ohne Zugang_; ein
  Startpasswort gibt es nicht. Einen Zugang bekommen sie später auf ihrer Seite mit _Zugang einrichten_
  (Startpasswort) oder beim Freigeben ihrer eigenen Anfrage. Beim Import aus Excel oder CSV legt die neue Spalte
  _Zugang_ mit „nein“ Mitglieder ohne Zugang an (leer oder „ja“: wie bisher mit Startpasswort). Unter _Mehrere auf
  einmal anlegen_ gibt es je Person den Haken _Ohne Zugang_.
- **Fehlermeldungen zuerst an die Admins**: Was jemand über _Fehler melden_ schickt, geht nicht mehr gleich an die
  Betreuer der App, sondern landet unter [Verwaltung → Fehlermeldungen](app:verwaltung/meldungen) (mit Zahl der offenen und einer
  Benachrichtigung). Dort schließt ihr eine Meldung mit Begründung, z. B. wenn ihr selbst helfen konntet, oder leitet
  sie an die Betreuer weiter; erst dann wird daraus ein Eintrag bei ihnen. Wer angemeldet meldet, sieht unter
  _Deine Meldungen_ den Stand und eure Begründung und wird benachrichtigt. Die Admins sehen den Namen angemeldeter
  Personen; an die Betreuer geht er weiter nur mit Haken. Neues Recht _Fehlermeldungen bearbeiten_, das ihr an Rollen
  vergeben könnt (Admins haben es immer). _Fehler melden_ gibt es jetzt auch in Apps ohne Empfänger für
  Fehlermeldungen; dort bleiben die Meldungen bei den Admins. Erledigte Meldungen werden nach 30 Tagen gelöscht.
- **Hinweis zum Einschalten der Benachrichtigungen**: Angemeldete Mitglieder sehen auf der Startseite einen Hinweis
  _Nichts mehr verpassen_ mit dem Knopf _Benachrichtigungen einschalten_, solange ihr Browser auf diesem Gerät noch
  nicht nach Benachrichtigungen gefragt hat. Ein Tippen fragt nach der Erlaubnis und schaltet alle Arten ein; _Nicht
  jetzt_ blendet den Hinweis für 30 Tage aus. Ohne Zustimmung der Person im Browser geht es technisch nicht.
- **Neue Arten von Benachrichtigungen kommen von selbst dazu**: Bekommt jemand eine Art neu angeboten, z. B. nach einer
  neuen Rolle (Bilder prüfen, Anfragen freigeben, Mitglied statt Gast) oder weil ihr einen Bereich wie News oder
  Termine einschaltet, schaltet die App sie auf seinen Geräten mit Benachrichtigungen ein (spätestens nach
  15 Minuten). Arten, die jemand selbst abgeschaltet hat, bleiben aus. Bei Geräten, die schon vor diesem Update
  angemeldet waren, gilt das für alles, was ab jetzt neu dazukommt.
- **Rolle und Zusatzrollen gleich beim Anlegen**: Wer Rollen vergeben darf, wählt beim Anlegen eines Mitglieds jetzt
  jede Rolle, die er auch danach unter _Konto und Rolle_ vergeben dürfte (z. B. Vorstand), und hakt Zusatzrollen an.
  Das gilt für _Mitglied anlegen_, _Mehrere auf einmal anlegen_ (Rolle und Zusatzrollen für alle), den Import aus
  Excel oder CSV (Spalte _Status_ mit dem Namen der Rolle, neue Spalte _Zusatzrollen_, mit Komma getrennt) und das
  Freigeben von Anfragen (nur Rolle). Wer nur Mitglieder anlegen darf, wählt wie bisher Mitglied und die Rollen, die
  unter [Einstellungen → Rollen](app:einstellungen/rollen) für neue Konten freigegeben sind. Die Rechte prüft der Server.
- **Ämter: freie Namen mit Mitgliedern verknüpfen**: Unter _Ämter → Namen mit Mitgliedern verknüpfen_ schlägt die App
  vor, welche Personen ohne Profil schon als Mitglied (auch ohne Zugang), in der Mitgliederliste oder als Ehemalige
  angelegt sind, mit denselben toleranten Namensregeln wie bei den Anfragen. Mit _Verknüpfen_ gehören alle Einträge
  mit diesem Namen zur gewählten Person; Titel, die das Amt vergibt, werden abgeglichen.
- **Anfragen mit einem Mitglied ohne Zugang verbinden**: Beim Freigeben einer Anfrage schlägt die App passende
  Mitglieder ohne Zugang vor (gleiche E-Mail-Adresse, gleicher oder ähnlicher Name, auch mit ä/ae oder Bindestrich),
  und ihr könnt jedes Mitglied ohne Zugang wählen. Mit _Freigeben und verbinden_ bekommt das Mitglied Benutzername,
  E-Mail-Adresse und Passwort aus der Anfrage; es entsteht kein zweites Konto, Rolle und Einträge bleiben. E-Mail-Adresse
  und Benutzername eines Mitglieds ohne Zugang gelten im Formular _Zugang beantragen_ als frei.
- **Schwarzes Brett nur für eine Kompanie oder einzelne Personen**: Unter _Sichtbar für_ gibt es neben _intern_ und
  _öffentlich_ jetzt _Kompanie_ (nur, wer einer der angehakten Kompanien zugeordnet ist; nur mit eingeschaltetem
  Bereich Kompanien) und _Einzeln_ (nur die angehakten Personen). Benachrichtigung und E-Mail gehen dann nur an sie.
  Alle, die ans Brett schreiben dürfen, sehen auch diese Nachrichten. Die Auswahl lässt sich beim Bearbeiten ändern
  und steht im Verlauf. Hinweis: Wer danach auf eine ältere Version zurückgeht, zeigt solche Nachrichten wieder allen
  Mitgliedern und Anwärtern.
- **Was ist neu: Wege direkt antippen**: Nennt eine Änderung, wo ihr etwas findet oder einstellt (z. B.
  [Einstellungen → Rollen](app:einstellungen/rollen)), ist dieser Weg unter
  [Einstellungen → Was ist neu](app:einstellungen/neuerungen) jetzt ein Verweis und öffnet gleich die Seite, auch bei
  älteren Versionen. Wege zu Seiten, die inzwischen umgezogen sind, führen auf die heutige Seite.

### Geändert

- **Ämter in der Einzahl auf Karten und in der Jahresansicht**: Auf den Karten gemeinsamer Amtszeiten (z. B. „Königshaus 2026–2028“) und beim Antippen
  eines Balkens in der Jahresansicht steht jetzt die Einzahl des Amts („Prinz“ statt „Prinzen“), wie schon auf der
  Seite einer Person. Ebenso im Block _Ansprechpartner_ über jeder Person und in der Mail vom Brett, wenn das Amt nur
  eine Person hat. Ohne Einzahl bleibt die Bezeichnung.
- **Rollen Mitglied und Gast: auch Rechte zum Verwalten**: Unter [Einstellungen → Rollen](app:einstellungen/rollen) lässt sich den Rollen
  Mitglied und Gast jetzt jedes Recht geben, nicht mehr nur Rechte zum Sehen, z. B. _Bilder und Videos einreichen_.
  Jede Person mit der Rolle bekommt es dann, bei Mitglied auch jedes neue Konto. Gast gehört weiter nie zur Kompanie;
  Rechte, die sonst _Gehört zur Kompanie_ voraussetzen, gehen bei Gast auch ohne. Was Gast darf, darf jeder, der die
  App ohne Anmeldung öffnet; die App weist darauf hin. Wer Mitglieder anlegen darf, kann weiterhin Konten mit der Rolle
  Mitglied anlegen.
- **Kompanien: Mitglieder nur mit dem Bereich Mitglieder**: Die Seiten der Kompanien zeigen ihre Mitglieder jetzt
  nur noch, wenn der Bereich _Mitglieder_ eingeschaltet ist, und dann für die Rollen mit dem Recht _Mitglieder_. So
  schaltest du die Mitgliederlisten unter [Einstellungen → Bereiche](app:einstellungen/bereiche) zentral ein oder aus und legst unter [Einstellungen → Rollen](app:einstellungen/rollen)
  fest, wer sie sieht. Bisher erschienen die Mitglieder auf den Kompanieseiten auch bei ausgeschaltetem Bereich, und
  das Recht ließ sich dann nicht ändern. Die Zuordnungen bleiben erhalten.
- **Album herunterladen als kleiner Knopf**: In einem Album der Galerie steht statt des großen Knopfs _Album
  herunterladen (… Bilder, ZIP)_ jetzt rechts neben dem Titel ein runder Knopf mit Pfeil nach unten, wie beim
  Herunterladen eines einzelnen Bildes. Die Anzahl der Bilder und Videos zeigt er beim Darüberfahren mit der Maus;
  während des Ladens steht darunter „Lädt … von …“ mit _Abbrechen_.
- **Einstellungen neu geordnet**: Die Übersicht zeigt Kacheln in Gruppen (App, Mitglieder und Zugang,
  Benachrichtigungen, Verbindungen, Termine und Kalender, Betrieb) statt einer langen Liste. _Zugang beantragen_ steht
  jetzt als Abschnitt unter _Rollen_, _Geburtstage_ unter _Kalender_, zusammen mit der Benachrichtigung am Geburtstag
  (bisher unter _Benachrichtigungen_). Alte Links auf die beiden Seiten führen an die neue Stelle.
- **Rolle nur für alle, die Rollen vergeben**: Auf der Seite eines Mitglieds stehen Rolle, Zusatzrollen und
  „mit Ausnahmen bei den Rechten“ nur noch für alle mit dem Recht _Rollen vergeben_; ebenso der Filter _nach Rolle_ in
  der Mitgliederliste. Die anderen sehen dort nur „Ehemalig“ oder „Ohne Zugang“, wenn das zutrifft. Die Zusatzrollen
  schickt der Server auf der Seite eines Mitglieds nur noch mit diesem Recht.
- **„Was ist neu“ kürzer**: Aufgeklappt ist nur noch die Vorabversion bzw. die installierte Version; ältere
  Versionen stehen eingeklappt mit Datum und Anzahl der Änderungen darunter und öffnen sich beim Antippen.
- **Erklärungen nur noch in der Hilfe**: Lange Erklärtexte oben auf vielen Seiten (z. B. Import, Ehemalige, Ämter,
  Rollen, E-Mail, Google-Zugang, Datensicherung, Punktekatalog) sind aus der App entfernt; was dort stand, findet ihr
  über den Knopf **?** im Handbuch der jeweiligen Seite. Warnungen und Hinweise auf etwas, das zu tun ist, bleiben.
  Unter _Zustand und Updates_ steht der Text zu einem Punkt nur noch, wenn dort etwas zu tun ist.
- **Schwarzes Brett übersichtlicher**: Das Banner oben zeigt je Eintrag nur noch den Titel, ohne Überschrift,
  Verfasser und Uhrzeit (die stehen am Brett); ein Tipp darauf öffnet die Nachricht, _+1 weitere_ und _Brett öffnen_
  erscheinen erst bei mehreren Einträgen. Auch laufende Umfragen stehen so in einer Zeile. Beim Schreiben ist der Titel
  eine große Eingabe, _Sichtbar für_, _Sichtbar bis_ und die Versandwege stehen im Abschnitt _Sichtbarkeit und
  Versand_. Die Werkzeugleiste des Texteditors (auch bei Neuigkeiten, eigenen Seiten und E-Mails) zeigt nur die
  häufigen Werkzeuge; Schriftart, Größe, Ausrichtung, Einzug, Trennlinie, Tabelle und Weiteres liegen hinter **⋯**.
- **Gleichmäßigere Abstände**: Erklärtexte kleben nicht mehr an der ersten Karte darunter (z. B. bei Dienstgraden,
  Navigation und Rollen), Umfragen stehen mit Abstand untereinander, Karten am Brett, in den Umfragen und unter
  _Umfragen verwalten_ haben einen Innenrand, beim Anlegen mehrerer Mitglieder stehen die Felder je Person mit Abstand
  in einem Rahmen, und die Knöpfe _Ansehen_ und _Bearbeiten_ der Rollen stehen auf dem Handy nebeneinander.
- **Rückfragen im Fenster der App**: Fragen wie „Wirklich löschen?“, Eingaben (z. B. Grund beim Ablehnen eines
  Bildes, Adresse eines Links) und Hinweise erscheinen jetzt in einem eigenen Fenster der App statt im Fenster des
  Browsers. Es sieht auf jedem Gerät gleich aus; Löschen und Entfernen steht auf einem roten Knopf. Hinter einem Fenster ist die Seite
  stärker abgedunkelt und unscharf, das Fenster hat oben eine Linie in der Farbe der Kompanie und einen kräftigeren
  Schatten.
- **Benachrichtigung vom Schwarzen Brett auch an den Verfasser**: Wer eine Nachricht mit _Benachrichtigung senden_
  schreibt, bekommt die Benachrichtigung jetzt selbst auch (auf seinen Geräten, auf denen die Art _Schwarzes Brett:
  dringende Nachrichten_ eingeschaltet ist), wie schon bisher die Mail. Das gilt für intern, öffentlich, Kompanie und
  Einzeln, auch wenn der Verfasser selbst nicht ausgewählt ist.
- **Datei auswählen auf Deutsch**: Beim Hochladen von Dokumenten, beim Import von Mitgliedern, Ehemaligen und Ämtern,
  beim Einreichen von Bildern und beim Fehlermelden steht jetzt überall ein eigener Knopf _Datei auswählen_ mit dem
  Namen der gewählten Datei, statt des Feldes des Browsers (je nach Gerät z. B. „Choose File“).
- **Knopf „… verwalten“ immer oben**: Bei den eigenen Seiten steht der Knopf jetzt oben wie bei Terminen und Dokumenten;
  bei Sponsoren und Kompanien gibt es ihn neu, für alle, die sie pflegen dürfen.
- **Punktekatalog: Knöpfe in einer Reihe**: _Wert ändern_ und _Deaktivieren_ stehen in einer Reihe, die Punkte neben dem Titel.

### Behoben

- **Haken für Vorabversionen bleibt gesetzt**: Der Haken unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) bleibt nach
  dem Bestätigen der Rückfrage gesetzt, und die Installation bekommt wieder Vorabversionen. Bisher war er danach wieder
  aus, und der Kanal blieb bei den freigegebenen Versionen.
- **„?“ bei Impressum und Datenschutz öffnet die passende Hilfe**: Der Knopf _?_ auf der Seite _Impressum und Datenschutz_ der Einstellungen
  öffnet jetzt deren Anleitung statt der Übersicht der Einstellungen.
- **„Zuletzt verschickt“ nach Zeit sortiert**: Die Liste unter [Einstellungen → Benachrichtigungen](app:einstellungen/benachrichtigungen) ist jetzt nach
  Zeit sortiert, das Neueste oben, statt nach Art.
- **Text eigener Seiten mit Abstand zum Rand**: Der Text einer Seite klebt nicht mehr am Rand ihrer Karte.
- **Lange Wörter richtig getrennt, nichts ragt über den Rand**: Lange Wörter in Kacheln, Überschriften und Knöpfen werden richtig getrennt (z. B. nicht mehr
  „Punktekatalo-g“); _Sicherung wiederherstellen_ ragt nicht mehr über den Rand; Zurück-Knöpfe in Formularen stehen
  links statt mittig; Eingabefelder nebeneinander stehen auf einer Höhe, auch bei zweizeiliger Beschriftung; Foto und
  Knopf beim Anlegen von Mitgliedern und Ehemaligen sind mittig.
- **Alle Eingabefelder sehen gleich aus**: Einige Felder (Titel am Schwarzen Brett, Absendername und Mailserver, Name eines Untermenüs)
  waren grau statt wie alle anderen; Hinweise unter einem Feld sind nicht mehr fett und in Großbuchstaben.

## [0.7.0] – 2026-11-07

### Neu

- **Öffentliche Nachrichten am Schwarzen Brett**: Beim Schreiben wählt ihr unter _Sichtbar für_, ob eine Nachricht
  _intern_ bleibt (wie bisher: Mitglieder und alle mit dem internen Kalender) oder _öffentlich_ ist. Öffentliche
  Nachrichten sehen alle, auch Besucher ohne Anmeldung, im Banner oben auf jeder Seite und auf der Seite des Bretts,
  samt Bildern, Anhängen und dem Namen der Person, die sie geschrieben hat. Die Benachrichtigung geht dann zusätzlich an
  alle Geräte ohne Brett, auch ohne Anmeldung (neue Art _Schwarzes Brett: öffentliche Nachrichten_, bei der ersten
  öffentlichen Nachricht einmalig dazugeschaltet); die E-Mail geht weiter nur an Mitglieder und alle mit dem internen
  Kalender. Die Sichtbarkeit lässt sich beim Bearbeiten ändern und steht im Verlauf. Bisherige Nachrichten bleiben
  intern.
- **Begleitpersonen bei Amtszeiten**: Bei einer Amtszeit kann jede Person eine Begleitung bekommen, die das Amt nicht selbst
  bekleidet, z. B. Partnerin oder Partner. Sie steht im Zeitstrahl abgesetzt darunter („Max Muster“, darunter „mit
  Erika Muster“), als Mitglied, Ehemaliger oder Name ohne Profil, auf Wunsch mit Foto. Einzutragen in der Verwaltung
  der Ämter bei der Amtszeit mit _+ Begleitung_. Begleitpersonen bekommen keinen mit dem Amt verknüpften Titel, und
  ihr Ausscheiden beendet keine Amtszeit. Partner, die bisher als eigene Person im Amt stehen, dort entfernen und als
  Begleitung neu eintragen.
- **Kompanien: Suche und Sortierung**: Über der Liste der Kompanien stehen wie in der Mitgliederliste ein Suchfeld
  (Name oder Kurzname) und die Sortierung: wie festgelegt, nach Name, Gründung oder Mitgliedern, jeweils auch
  umgekehrt. Aufgelöste Kompanien stehen weiter unten; die Wahl merkt sich das Gerät.
- **Ämter: Einzahl für Gruppen**: Eine Gruppe der Ämter kann neben ihrer Bezeichnung (z. B. „Königshäuser“) eine
  Einzahl bekommen (z. B. „Königshaus“). Über einer einzelnen gemeinsamen Amtszeit steht dann „Königshaus 2026–2028“
  statt „Königshäuser 2026–2028“. Einzutragen in der Verwaltung der Ämter unter _Gruppen → Bearbeiten_; ohne Einzahl
  bleibt es wie bisher.
- **News direkt in der App schreiben**: Unter [Einstellungen → Neuigkeiten](app:einstellungen/news) gibt es die Quelle _In der App schreiben_,
  mit WordPress und ohne. Dann steht unter News der Knopf _Neuer Beitrag_: Titel und formatierter Text mit Bildern,
  das erste Bild erscheint auch in der Liste. Beiträge lassen sich später bearbeiten und löschen; wer News abonniert
  hat, bekommt bei einem neuen Beitrag eine Benachrichtigung. Schreiben darf, wer das neue Recht _News schreiben_ hat;
  mit der Quelle legt die App die Rolle „News verwalten“ an. Es gilt immer eine Quelle, Beiträge der Webseite oder
  eines Feeds und der App werden nicht gemischt; beim Wechsel bleibt alles gespeichert. Wer die News von der Webseite
  oder aus einem Feed bezieht, merkt nichts davon.
- **Zugang zur App selbst beantragen**: Personen können ihren Zugang zur App jetzt selbst beantragen, ihr müsst nicht mehr jedes
  Konto selbst anlegen. Eingeschaltet wird das unter [Einstellungen → Zugang beantragen](app:einstellungen/rollen) (bis dahin bleibt es aus).
  Die Person füllt ein Formular mit Name, E-Mail-Adresse, Benutzername und Passwort aus; die Anfrage erscheint unter
  [Verwaltung → Anfragen](app:verwaltung/anfragen). Freigeben oder ablehnen darf, wer Mitglieder anlegen darf, Admins also immer. Erst mit
  der Freigabe entsteht das Konto, mit der dort gewählten Rolle (Admin lässt sich dabei nicht vergeben) und dem
  Passwort aus der Anfrage. Ist der Mailversand eingerichtet, bestätigt die Person zuerst ihre E-Mail-Adresse und
  erfährt das Ergebnis per Mail. Ohne Mailversand sieht sie es bei der Anmeldung oder unter _Stand meiner Anfrage_.
  Unbearbeitete Anfragen löscht die App nach 30 Tagen. Wer Mitglieder anlegen darf, kann sich über neue Anfragen
  benachrichtigen lassen.

### Geändert

- **Seite einer Kompanie ohne Ämter**: Ämter gehören zu den Personen, nicht zu einer Kompanie. Die Seite einer Kompanie zeigt
  deshalb keine Amtszeiten mehr, und beim Anlegen oder Bearbeiten gibt es keine _Gruppe der Ämter_ mehr. Bisher
  gesetzte Verknüpfungen wertet die App nicht mehr aus.
- **Kompanien haben eine eigene Seite**: Ein Tipp auf eine Kompanie klappt die Karte nicht mehr auf, sondern öffnet
  ihre Seite mit Logo, Beschreibung, laufenden Ämtern, Links und der Liste ihrer Mitglieder (wie bisher nur für alle,
  die die Mitgliederliste sehen dürfen). Die Seite hat einen eigenen Link zum Teilen; „‹ Alle Kompanien“ führt zurück
  an dieselbe Stelle der Liste. Auch der Name einer Kompanie auf der Seite einer Person führt jetzt direkt dorthin.
- **Zeitstrahl einer Person nennt nur das Amt**: Im Zeitstrahl einer Person steht nur noch das Amt (bzw. seine Einzahl), nicht mehr
  zusätzlich die Gruppe.
- **Jahreszahl bei Terminen**: Liegt ein Termin nicht im laufenden Jahr, zeigt die App beim Datum jetzt auch das Jahr,
  z. B. „Fr., 8. Jan. 2027“. Das gilt für die internen und öffentlichen Termine, die Termine bei der Anwesenheit, die
  Verwaltung der öffentlichen Termine und die anstehenden Geburtstage.

### Behoben

- **Mitglieder auf der Seite einer Kompanie auch ohne Bereich „Mitglieder“**: Ist der Bereich _Mitglieder_ aus (z. B. in einer Bruderschaft ohne
  eigene Mitgliederliste), fehlten die zugeordneten Personen. Jetzt stehen ihre Namen dort für alle mit dem Recht, die
  Mitgliederliste zu sehen, auch für Gäste mit diesem Recht. Die Liste sieht aus wie die Mitgliederliste (Foto, Titel,
  Dienstgrad); ein Tipp öffnet die Seite der Person, auch ohne Mitgliederliste, wenn ihr _Ämter_ nutzt. Dort blättert
  man in den Mitgliedern dieser Kompanie weiter.
- **Kein Leerraum zum Scrollen auf kurzen Seiten**: Seiten mit wenig Inhalt, etwa die leere Galerie, ließen sich im
  Handy-Browser ein Stück nach unten scrollen, so dass die Knöpfe oben aus dem Bild rutschten. Die Mindesthöhe der App
  richtet sich jetzt nach dem sichtbaren Bildschirm (ohne die Adressleiste des Browsers).
- **Formatierte Texte im dunklen Design lesbar**: Eingefügter Text (z. B. von eurer Webseite) brachte oft eine feste
  Schriftfarbe mit, die im dunklen Design kaum zu lesen war, etwa in der Beschreibung einer Kompanie. Farben mit zu
  wenig Kontrast zum Hintergrund zeigt die App jetzt in ihrer normalen Schriftfarbe, sehr große Zeilenabstände setzt
  sie auf normal. Gespeichert bleibt der Text unverändert. Links in formatierten Texten sind im dunklen Design jetzt
  ebenfalls gut lesbar.
- **Links der Kompanien als Knöpfe**: _Webseite_ und _App der Kompanie_ sind jetzt Knöpfe im Stil der App statt blauer Standard-Links.
- **Kompanien: transparente Logos**: Logos der Kompanien standen in der Liste, auf der Seite der Kompanie und in der
  Verwaltung immer in einem weißen Kasten, auch wenn sie einen durchsichtigen Hintergrund haben. Jetzt stehen sie
  direkt auf der Karte, im hellen wie im dunklen Design. Ein Logo ohne durchsichtigen Hintergrund (z. B. ein JPG)
  zeigt weiter seinen eigenen Hintergrund.
- **Hinweis „Einrichtung starten“ verschwindet nach dem Wiederherstellen**: Wurde in einer frisch installierten, noch nicht
  eingerichteten App eine Sicherung eingespielt, stand der Hinweis „Einrichtung starten“ weiter über jeder Seite. Mit
  der Sicherung gilt die App jetzt als eingerichtet; Bereiche und Verbindungen lassen sich wie gewohnt unter
  _Einstellungen_ ändern.
- **Zurück-Knopf in Untermenüs oben**: Auf _Sponsoren_, _Kompanien_, eigenen Seiten und auf _Termine_, _News_ und
  _Galerie_, wenn sie in einem Untermenü stehen (z. B. _Intern_), stand _‹ Intern_ bzw. _‹ <Untermenü>_ unter dem
  Inhalt. Er steht jetzt wie auf den übrigen Seiten oben.
- **Abstände im Hinweis „Einrichtung starten“**: Die Karte hatte keinen Innenabstand, der Text stand am linken Rand, und die
  Kacheln darunter schlossen ohne Abstand an. Beides ist behoben; dasselbe gilt für den Hinweis „Anmelden“ auf Seiten,
  die erst nach der Anmeldung zu sehen sind.

## [0.6.0] – 2026-11-06

### Neu

- **Bilder und Videos aus der Galerie herunterladen**: Unter [Einstellungen → Galerie](app:einstellungen/galerie) schaltest du mit _Knöpfe zum
  Herunterladen zeigen_ ein, dass alle, die die Galerie sehen, jedes Bild und Video in der Großansicht und jedes Album
  als ZIP-Datei herunterladen können, Bilder in voller Auflösung, Videos unverändert. Große Alben passen auch über
  4 GB in ein ZIP (ZIP64). Vorgabe: aus.
- **Eigene Seiten anlegen**: Mit dem neuen Bereich _Seiten_ (unter [Einstellungen → Bereiche](app:einstellungen/bereiche)) legt ihr unter [Verwaltung →
  Einrichtungen → Seiten](app:verwaltung/seiten) freie Seiten wie Geschichte, Festprogramm oder Anfahrt an, mit formatiertem Text und
  Bildern. Je Seite wählst du, ob sie alle sehen, auch ohne Anmeldung, oder nur Mitglieder. Jede Seite ist ein eigener
  Punkt der Navigation, den du unter [Einstellungen → Navigation](app:einstellungen/navigation) in die Leiste oder ein Untermenü schiebst; ohne eigene
  Navigation stehen die Seiten in der Reihenfolge, die du per Ziehen festlegst, nach den Bereichen. Speichert jemand
  dazwischen, überschreibt die App seine Fassung nicht. Mit dem Bereich gibt es die Rolle _Seiten verwalten_.
- **Bilder für die Galerie einreichen**: Mitglieder mit dem neuen Recht _Bilder einreichen_ schlagen unter _Galerie →
  Bilder einreichen_ Bilder für ein Album vor und bestätigen, dass sie die Rechte haben und die erkennbaren Personen
  einverstanden sind. Wer _Einreichungen prüfen_ hat, bekommt eine Benachrichtigung und gibt sie unter _Galerie →
  Einreichungen prüfen_ öffentlich oder nur für Mitglieder frei oder lehnt sie mit Grund ab; die Person erfährt das
  Ergebnis. Abgelehnte Bilder löscht der Server sofort. Mit der Galerie gibt es die neue Rolle _Galerie verwalten_
  (mit dem Recht zum Prüfen), auch bei Installationen mit schon eingeschalteter Galerie.
- **Galerie ohne Google Drive und eigene Bilder**: Unter [Einstellungen → Galerie](app:einstellungen/galerie) wählst du als Quelle _Google
  Drive_ oder _eigener Server_. Mit beiden Quellen legst du dort Alben nur in der App an und lädst Bilder (JPG, PNG,
  WebP) in jedes Album hoch, auch in eines aus Drive, öffentlich oder nur für Mitglieder. Der Server entfernt beim
  Hochladen Metadaten wie den Aufnahmeort. Der Abgleich mit Drive lässt hochgeladene Bilder in Ruhe, und die Sicherung
  enthält sie. Mit _eigener Server_ braucht die Galerie keinen Google-Zugang.

- **Fotos für Personen ohne Konto in den Ämtern**: Unter [Verwaltung → Einrichtungen → Ämter](app:verwaltung/aemter) lädst du bei einer
  Amtszeit für Personen ohne Profil (z. B. frühere Mitglieder oder Hofdamen) ein Foto hoch. Steht derselbe Name schon
  mit Foto in einer früheren Amtszeit, bietet die App an, es zu übernehmen. Die Fotos sind wie die Ämter für alle
  sichtbar; bei Mitgliedern bleibt das Foto ihres Profils maßgeblich.
- **Gemeinsame Amtszeiten mit Gruppenbild**: Haben alle Ämter einer Gruppe dieselben Jahre, z. B. ein Königshaus oder
  ein Vorstand, schaltest du unter [Verwaltung → Einrichtungen → Ämter](app:verwaltung/aemter) bei der Gruppe _Amtszeiten gemeinsam_ ein.
  Dann trägst du Jahre, Gruppenbild und die Personen aller Ämter in einem Formular ein; vorhandene Amtszeiten mit
  denselben Jahren fasst die App beim Einschalten zusammen. Unter _Ämter_ steht je gemeinsame Amtszeit eine Karte mit
  dem Bild und wer welches Amt hatte, für alle sichtbar wie die Ämter. Ausschalten behält alle Daten.
- **Neuer Bereich Kompanien**: Der neue Bereich _Kompanien_ (unter [Einstellungen → Bereiche](app:einstellungen/bereiche) einschalten) zeigt eure Kompanien mit
  Logo in eurer Reihenfolge, für alle, auch ohne Anmeldung. Jede Karte klappt auf und zeigt Beschreibung (auch mit
  Bildern), Gründungsjahr, Links zur Webseite und zur App der Kompanie, die laufenden Ämter einer verknüpften Gruppe der Ämter
  und die Mitglieder (die nur, wer die Mitgliederliste sieht). Aufgelöste Kompanien stehen unten als „ehemalig“.
  Gepflegt werden sie unter [Verwaltung → Einrichtungen → Kompanien](app:verwaltung/kompanien); Mitglieder ordnest du dort oder auf der Seite
  der Person in der Verwaltung zu, auch zu mehreren Kompanien. In der Mitgliederliste stehen die Kompanien auf der
  Seite der Person, und die Liste lässt sich nach Kompanie filtern. Dazu kommt die Rolle _Kompanien verwalten_. Passen
  in der Standardnavigation nicht alle Punkte in die Leiste, stehen Kompanien und Sponsoren unter _Intern_.
- **Neuer Bereich Sponsoren**: Der neue Bereich _Sponsoren_ (unter [Einstellungen → Bereiche](app:einstellungen/bereiche) einschalten) zeigt eure Sponsoren mit
  Logo und Link in eurer Reihenfolge, für alle, auch ohne Anmeldung. Gepflegt werden sie unter [Verwaltung →
  Einrichtungen → Sponsoren](app:verwaltung/sponsoren): anlegen, Link und Logo (PNG, JPG, WebP oder SVG) hinzufügen, per Ziehen ordnen. Dazu kommt
  die Rolle _Sponsoren verwalten_. Wer die Sponsoren sieht, legst du unter [Einstellungen → Rollen](app:einstellungen/rollen) mit dem Haken
  _Sponsoren_ fest.
- **Navigation einrichten**: Unter [Einstellungen → Navigation](app:einstellungen/navigation) legst du fest, welche Bereiche unten in der Leiste
  stehen und in welcher Reihenfolge, fasst Bereiche zu Untermenüs mit eigenem Namen und Symbol zusammen (wie _Intern_)
  oder blendest sie aus. _Verwaltung_ und _Meins_ stehen immer ganz rechts. Jede Person sieht weiter nur, was sie sehen
  darf. Solange du nichts speicherst, bleibt die Navigation wie bisher; _Standardnavigation wiederherstellen_ führt
  jederzeit dorthin zurück.
- **Links auf Impressum und Datenschutz eintragen**: Unter [Einstellungen → Impressum und Datenschutz](app:einstellungen/rechtliches) (und im Einrichtungsassistenten) trägst
  du die Links auf euer Impressum und eure Datenschutzerklärung ein, z. B. auf eurer Webseite. Die App zeigt sie allen,
  auch ohne Anmeldung: auf der Anmeldeseite, unten im Konto und unten in der Hilfe. Solange einer fehlt, ist die Zeile
  _Impressum und Datenschutz_ unter _Zustand und Updates_ gelb. Die Hilfe listet, welche Daten die App verarbeitet, als
  Hilfe für eure Datenschutzerklärung.
- **Nachvollziehen, was an Benachrichtigungen verschickt wurde**: Unter [Einstellungen → Benachrichtigungen](app:einstellungen/benachrichtigungen) steht
  jetzt für jede Art, wann sie zuletzt verschickt wurde und an wie viele Geräte, dazu wann der Push-Dienst zuletzt eine
  Nachricht angenommen oder abgelehnt hat (mit Grund). So siehst du ohne Blick in die Datenbank, ob eine Benachrichtigung
  verschickt wurde oder ob niemand sie eingeschaltet hatte.

### Geändert

- **Bilder in formatierten Texten werden verkleinert**: Bilder in formatierten Texten (Schwarzes Brett, E-Mails, Signatur, Beschreibung der Kompanien) werden beim
  Hochladen auf höchstens 2048 Pixel an der längeren Kante verkleinert, damit Datenbank und Sicherungen nicht unnötig
  wachsen. Kleinere Bilder bleiben, wie sie sind.
- **Seite eines Mitglieds erscheint schneller**: Öffnest du in der Verwaltung eine Person oder blätterst weiter, stehen
  Dienstgrad, Foto, Rolle, Punkte und Offen sofort da (aus der Mitgliederliste); der Rest der Seite folgt, sobald ihre
  Daten geladen sind. Die übrigen Personen lädt die App jetzt zu zwölft in einer Anfrage vor statt einzeln, und ohne
  dabei auf Fotos und Abzeichen zu warten; so sind auch weiter entfernte Seiten deutlich früher bereit.
- **Listen öffnen schneller**: Öffnest du unter [Verwaltung → Listen](app:verwaltung/listen) eine Liste erneut, steht sie sofort da und wird im
  Hintergrund aktualisiert, wie die übrigen Seiten der App. Hat jemand sie inzwischen geändert, zeigt die App gleich
  danach den neuen Stand.
- **Benachrichtigungen mit hoher Dringlichkeit**: Alle Benachrichtigungen gehen jetzt mit hoher Dringlichkeit an den
  Push-Dienst, wie Google es für sichtbare Benachrichtigungen empfiehlt. Mit normaler Dringlichkeit kann Android sie im
  Ruhezustand zurückhalten, z. B. die Benachrichtigung am Geburtstag am frühen Morgen.

### Behoben

- **Download-Seite mit langem Namen auf dem Handy**: Ein langer Kompaniename lief im Kopf der Download- und
  Installationsseite über den Bildschirmrand, die Seite wurde breiter als das Handy. Der Name bricht jetzt um, Logo und
  Überschrift sind auf schmalen Bildschirmen etwas kleiner.
- **Download-Seite: Abstand unter dem Kopf**: Zwischen dem Kopf der Download- und Installationsseite und der ersten Karte
  fehlte der Abstand, ebenso unten unter dem Fußtext.

## [0.5.0] – 2026-11-01

### Neu

- **Fortschritt beim Update**: Während ein Update läuft, zeigt [Einstellungen → Updates](app:einstellungen/zustand) einen Fortschrittsbalken mit
  dem aktuellen Schritt (Paket laden, Daten sichern, Sicherung in Google Drive, einspielen), beim Sichern und Hochladen
  auch in MB. Die Größe der Sicherung ist dabei aus der letzten geschätzt („ca.“). Läuft beim Öffnen der Seite
  schon ein Update (z. B. das automatische), wird es ebenso angezeigt.
- **Postanschrift im eigenen Konto**: Jedes Mitglied trägt seine Postanschrift (Land, Straße, Hausnummer, Zusatz, PLZ, Ort) unter
  _Meins → Konto_ selbst ein und ändert sie dort. Die App prüft die Eingabe wie bei E-Mail und Handynummer: Die
  Postleitzahl muss zum gewählten Land passen (z. B. fünf Ziffern in Deutschland, „1234 AB“ in den Niederlanden), die
  Hausnummer rückt aus der Straße in ihr Feld, und Hinweise wie „Hausnummer vergessen?“ stehen direkt am Feld.
- **Rechte „Persönliche Angaben sehen“ und „Persönliche Angaben pflegen“**: Adresse, Handynummer, E-Mail-Adresse und
  Geburtsdatum anderer stehen in der Verwaltung auf der Seite der Person unter **Persönliche Angaben**, sichtbar nur mit
  diesem Recht; ändern lassen sie sich mit „Persönliche Angaben pflegen“.
- **Beim Anlegen alles eintragen**: Beim Anlegen einzelner und mehrerer Mitglieder und beim Import lassen sich jetzt
  auch Handynummer und Adresse eintragen (im Import mit den Spalten Handynummer, Straße, Hausnummer, Adresszusatz, PLZ,
  Ort und Land).
- **Adresse, Handynummer und E-Mail in Listen**: Unter [Verwaltung → Listen](app:verwaltung/listen) gibt es die Datenspalten Adresse (die ganze
  Anschrift in einer Spalte), Straße und Nr., PLZ, Ort, Land, Handynummer und E-Mail, auch im CSV-Export. Mit den
  einzelnen Spalten lassen sich aus der CSV Serienbriefe und Adressetiketten erstellen. Die Werte sieht nur, wer das
  Recht „Persönliche Angaben sehen“ hat. Die Handynummer steht in der CSV als „0049 …“, damit Excel sie unverändert
  übernimmt.
- **Vorlauf der anstehenden Geburtstage einstellbar**: Unter [Einstellungen → Geburtstage](app:einstellungen/kalender) legen Admins fest, wie viele
  Tage vorher ein Geburtstag oben bei den Terminen unter „Anstehende Geburtstage“ erscheint (nur am Tag selbst bis 30
  Tage vorher, anfangs wie bisher 7 Tage).
- **Verschlüsselte Sicherungen**: Unter [Einstellungen → Datensicherung](app:einstellungen/datensicherung) lässt sich ein **Passwort für Sicherungen**
  einrichten. Heruntergeladene Sicherungen und alle Sicherungen in Google Drive sind damit verschlüsselt; wer die Datei
  findet, kann ohne das Passwort nichts darin lesen. Die App speichert das Passwort nicht: **Ist es verloren, lässt
  sich keine verschlüsselte Sicherung mehr wiederherstellen.** Beim Wiederherstellen fragt die App danach.
- **Meine Daten herunterladen (Auskunft nach DSGVO)**: Unter _Konto → Meine Daten_ lädt jede Person alles herunter,
  was die App über sie gespeichert hat. Wer jeden darin enthaltenen Bereich auch in der App sehen darf (in der Regel
  Admins), kann das auch für eine Person tun ([Verwaltung → Mitglied → Daten exportieren (Auskunft)](app:verwaltung/mitglieder)), dann ohne
  Antworten in anonymen Umfragen.
- **Aufbewahrungsfrist für Ehemalige**: Admins können unter [Verwaltung → Ehemalige](app:verwaltung/ehemalige) einstellen, nach wie vielen Jahren
  seit dem Ausscheiden die App die persönlichen Angaben von Ehemaligen löscht (Kontaktdaten, Anmeldung, Geburtstag,
  Strafen, Anwesenheiten u. a.). Für die Chronik bleiben Name, Ämter, Punkte, Dienstgrad, Titel, Foto und Eintrittsjahr.
  Voreingestellt ist aus; eine Vorschau zeigt, wen es trifft.
- **Listen als PDF-Datei**: [Verwaltung → Listen → PDF herunterladen](app:verwaltung/listen) speichert die Liste direkt als PDF, ohne
  Druckdialog. _Drucken_ gibt es weiterhin als eigenen Knopf.
- **Listen: Breite „automatisch“**: Eine Spalte kann so breit sein wie ihr längster Inhalt bzw. ihre Überschrift; die
  übrigen Spalten teilen sich den Rest.
- **Listen: Sortieren nach jeder Spalte**: Unter _Zeilen_ sortiert **Sortieren nach** die Liste nach dem Namen oder einer
  beliebigen Datenspalte, auf- oder absteigend (Geburtstage nach Tag im Jahr). Zeilen ohne Wert kommen ans Ende.
- **Listen: auch Anwärter und andere Rollen**: Unter _Zeilen → In die Liste kommen_ wählst du neben den Mitgliedern auch Rollen ohne
  Mitgliederbereich (z. B. Anwärter oder eine Jugendgruppe). „Mitglieder aktualisieren“ holt dann auch sie in die Liste.

### Geändert

- **Interne Bilder der Galerie schneller**: Interne Bilder bleiben geschützt (der Server prüft bei jedem Abruf, ob
  jemand angemeldet ist und sie sehen darf), erscheinen aber nach dem ersten Laden sofort, auch offline: Die App
  speichert sie auf dem Gerät und löscht sie beim Abmelden. Beim Antippen eines Albums lädt sie die ersten
  Vorschaubilder schon vorab. Unter WordPress antwortet die App auf Bildabrufe, bevor Theme und andere Plugins starten.
- **Ladeanzeige in Galeriebildern**: Solange ein Bild der Galerie noch lädt oder aufbereitet wird, dreht sich darin ein
  kleiner Ring (in der Übersicht, im Album und in der Großansicht). Ist das Bild schon auf dem Gerät, erscheint er nicht.
- **Wischen in der Großansicht der Galerie**: Beim Wischen folgt das Bild dem Finger, daneben steht schon das nächste
  bzw. vorherige, und beim Loslassen gleitet es weiter, wie auf den Seiten der Mitglieder. Zu kurz gezogen schnappt es
  zurück. Auch **‹**, **›** und die Pfeiltasten blättern mit dieser Bewegung. Das gilt auch auf Videos; nur in den
  Leisten des Players (Zeitleiste, Ton, Vollbild) bedient Wischen weiter das Video. Tippen auf das Video spielt es ab
  bzw. hält es an.
- **Videos der Galerie starten schneller**: Der Server reicht ein Video jetzt weiter, während es aus Google Drive kommt,
  statt jedes Stück erst ganz zu laden. Unter WordPress antwortet die App auf Videoabrufe wie bei Bildern, bevor Theme
  und andere Plugins starten. In der Großansicht lädt ein Video schon beim Öffnen, nicht erst beim Tippen auf ▶.
  Anmeldung und Rechte prüft der Server wie bisher vor jedem Abruf. Tipp für Admins: „Fürs Web optimiert“
  gespeicherte Videos starten noch schneller (siehe Handbuch, Galerie einrichten).
- **Gerüst statt Ladeschnecke**: Auch beim ersten Öffnen einer Seite (und nach jedem Update) erscheint beim Laden
  ein graues Gerüst in der Form der Seite (Liste, News, Galerie, Formular, Beitrag) statt „Lädt …“ mit sich drehendem
  Kreis. Ab dem zweiten Öffnen zeigt es wie bisher genau den Aufbau, den die Seite beim letzten Mal hatte. Ebenso
  zeigt das vergrößerte Foto einer Person beim Laden eine Fläche in seiner Größe.
- **Schnellerer Start**: Die App erscheint beim Öffnen sofort mit dem zuletzt geladenen Stand, statt zuerst auf den
  Webserver zu warten (bisher bis zu 2,5 Sekunden, je nach Hoster). Die aktuelle Fassung holt sie im Hintergrund; hat
  sich etwas Wichtiges geändert (z. B. Rechte, Bereiche oder eine neue Version), lädt sie sich kurz nach dem Start
  einmal neu. Nach dem Anmelden und beim Aufruf über einen Link von der Webseite wartet sie wie bisher auf den Server.
- **Seiten öffnen schneller**: Sobald _Meins_, die Startseite der _Verwaltung_ (auch _Einrichtungen_) oder die
  _Einstellungen_ zu sehen sind, lädt die App die Daten der Seiten dahinter im Hintergrund vor, ebenso die Seite
  _Öffentliche Termine verwalten_ für alle, die Termine pflegen. Diese Seiten erscheinen dann schon beim ersten Öffnen
  ohne Warten auf den Server.
- **Ort eines Termins öffnet die Karten-App des Geräts**: **Karte** bei einem Termin öffnet den Ort jetzt wie die Adresse eines Mitglieds in der Karten-App des Geräts: Auf
  Android wählt man die App aus (z. B. Google Maps oder Waze), auf iPhone, iPad und Mac öffnet sich Apple Karten, am
  PC weiter Google Maps.
- **Persönliche Angaben anderer nur mit eigenem Recht**: Handynummer und Geburtsdatum anderer sieht und ändert nicht mehr jeder, der Mitglieder anlegen darf, sondern nur,
  wer die neuen Rechte für persönliche Angaben hat. Rollen, die bisher „Mitglieder anlegen“ hatten, bekommen beide
  Rechte beim Update automatisch; wer sie nicht braucht, dem nimmt der Admin sie unter [Einstellungen → Rollen](app:einstellungen/rollen) weg.
- **Persönliche Angaben auf der Seite eines Mitglieds gebündelt**: Auf der Seite eines Mitglieds in der Verwaltung steht der Geburtstag jetzt bei **Persönliche Angaben** (ohne das Recht
  dazu weiter bei Eintritt und Austritt), und **Persönliche Angaben** stehen unter den Ämtern, über _Konto und Rolle_.
  Antippen der Adresse zeigt den Ort in der Karten-App: auf Android mit Auswahl der App, auf iPhone und Mac in Apple
  Karten, am PC in Google Maps.
- **Sicherungen in Google Drive verschlüsselt**: Sicherungen in Google Drive sind verschlüsselt, sobald unter [Einstellungen → Datensicherung](app:einstellungen/datensicherung) ein Passwort für
  Sicherungen eingerichtet ist (ohne Passwort wie bisher unverschlüsselt). Ältere, unverschlüsselte Sicherungen im Ordner
  löscht die App, sobald die erste verschlüsselte dort liegt und das Passwort einmal mit _Passwort prüfen_ (oder einer
  Wiederherstellung) bestätigt ist.
- **Zurück aus einem Album an dieselbe Stelle der Galerie**: Zurück aus einem Album (mit **‹ Alle Alben** oder der Zurück-Taste) führt wieder an die Stelle der
  Übersicht, an der man das Album geöffnet hat, statt an den Anfang. Nach dem Schließen der Großansicht steht das
  zuletzt gezeigte Bild im Album im Blick, auch wenn man weit geblättert hat.
  Die Zurück-Taste (oder -Geste) bei offener Großansicht schließt nur das Bild, statt das Album zu verlassen.
- **Listen: Geburtstag in langer Form**: Die Spalte Geburtstag zeigt das Datum ausgeschrieben („9. März“), mit dem
  Recht „Persönliche Angaben sehen“ samt Geburtsjahr („9. März 1990“), auch in CSV und PDF.

### Behoben

- **Gerüst passt zur Seite**: Das graue Gerüst beim Laden ragte auf manchen Seiten über den Rand (z. B.
  _Datensicherung_, _Benachrichtigungen_), zeigte unter _Einstellungen_ die Zeile „‹ Verwaltung“ doppelt und stellte
  manche Knöpfe und Schalter anders dar als die fertige Seite.
- **Kein alter Stand mehr direkt nach einer eigenen Änderung**: Direkt nach einer eigenen Änderung konnte eine Seite den Stand von vorher zeigen, wenn die App ihre Daten gerade im
  Hintergrund lud und die Antwort erst nach der Änderung ankam. Solche Antworten gelten jetzt als veraltet.
- **Neu laden zeigt Änderungen anderer**: Hatte jemand anderes gerade etwas geändert (z. B. eine Nachricht am Brett)
  und lud man die Seite kurz nach einer vorigen Aktualisierung neu, blieb bis zu zehn Sekunden der alte Stand stehen.
  Die App fragt jetzt auch dann im Hintergrund nach und zeigt die Änderung.
- **Logo im Hinweis „App aufs Handy holen“**: Ist das Logo nicht quadratisch, wurde es im Hinweis oben auf der
  Seite in die Breite gezogen. Es erscheint jetzt im richtigen Seitenverhältnis, wie in der Kopfzeile.
- **Update-Knopf nach langer Sicherung wieder aktiv**: Brach die Verbindung während eines langen Updates ab (z. B. durch
  ein Zeitlimit des Hosters), gab die App den Knopf wieder frei, obwohl das Update auf dem Server weiterlief; ein zweiter
  Klick meldete dann „Gerade läuft schon ein Update“. Jetzt wartet die App, bis das Update fertig ist, und lädt danach
  die neue Version.
- **Update mit Passwort für Sicherungen und Google Drive**: Ist ein Passwort für Sicherungen eingerichtet, scheiterte
  das Update bei einer großen Sicherung mit einem kritischen Fehler (zu wenig Arbeitsspeicher beim Verschlüsseln der
  Sicherung für Google Drive). Die Sicherung wird jetzt in kleinen Stücken verschlüsselt. Das wirkt bei Updates, die
  von dieser Version aus eingespielt werden.
- **Plugin lässt sich mit SQLite wieder aktivieren (WordPress)**: Auf WordPress-Seiten, die statt MySQL die SQLite-Integration nutzen, brach das Aktivieren
  oder Aktualisieren des Plugins seit Version 0.3.0 mit einem Datenbankfehler ab (`SUBSTRING_INDEX` beim Umbau des
  Schwarzen Bretts). Der Umbau kommt jetzt ohne diese MySQL-Funktion aus; auf MySQL und MariaDB ändert sich nichts.

### Entfernt

- **Seite „Alle Geburtstage“ entfernt**: Die Seite „Alle Geburtstage“ gibt es nicht mehr. Die Karte „Anstehende Geburtstage“ bei
  den Terminen bleibt; die Benachrichtigung am Geburtstag öffnet jetzt die Termine.

### Sicherheit

- **Mitgliederfotos folgen den Rechten von Gast**: Hat ein Admin unter [Einstellungen → Rollen](app:einstellungen/rollen) der Rolle **Gast** die
  Mitgliederliste bzw. die Ehemaligen weggenommen, waren die Fotos darin trotzdem ohne Anmeldung abrufbar. Jetzt sind
  sie nur noch öffentlich, wenn Gast die Liste sehen darf. Die Originalauflösung gibt es nur noch nach der Anmeldung.
- **Browser öffnet die App nur noch verschlüsselt (eigenständige Version)**: Über HTTPS schickt die App jetzt HSTS mit (der Browser öffnet sie danach nur noch
  verschlüsselt), wenn sie im Hauptverzeichnis ihrer Adresse liegt; in einem Unterordner nur mit `'hsts' => true` in
  `config.php`, weil es sonst auch für die übrigen Seiten unter derselben Adresse gälte. Läuft die App über `http://`, warnen der Installer und [Einstellungen → Zustand und Updates](app:einstellungen/zustand).
- **Schutz vor Einbetten in fremde Seiten (WordPress)**: Die App-Seite lässt sich nicht mehr in fremde Seiten einbetten (Schutz vor Clickjacking).
- **Keine E-Mail-Adressen im Fehlerprotokoll des Servers**: Auch wenn eine Mail nicht zugestellt werden kann, steht ihre Adresse nicht mehr im Fehlerprotokoll.
- **Schlüssel des Cronjobs auch im Header**: Der Schlüssel lässt sich jetzt auch im Header `X-Kompanie-Cron-Key` senden, dann steht er nicht im
  Zugriffsprotokoll des Webservers. Die bisherige Adresse mit `key=` funktioniert weiter.

## [0.4.0] – 2026-10-27

### Neu

- **Wer sieht was, je Knopf einstellbar**: Für jeden Knopf unter **Intern** (Mitglieder, Ämter, Ehemalige,
  Dokumente, Schwarzes Brett, Dienstgrade, Punktekatalog), für die Tabs unten (Termine, News, Galerie, Intern) und für
  jeden Teil des Mitgliederbereichs (eigene Punkte, Strafen, Dienstgrad und Anwesenheit, interner Kalender, interne
  Bilder, Geburtstage, Umfragen) gibt es jetzt ein eigenes Recht. Der Server prüft es: Wer es nicht hat, sieht den
  Knopf nicht und kommt auch über einen Link nicht an die Daten.
- **Übersicht „Wer sieht was“**: Unter [Einstellungen → Rollen](app:einstellungen/rollen) zeigt eine Tabelle alle Rechte für alle Rollen auf
  einen Blick. Die Haken lassen sich dort direkt setzen und gemeinsam speichern.
- **Gast und Mitglied einstellbar**: Bei den festen Rollen **Gast** und **Mitglied** lässt sich jetzt einstellen, was
  sie sehen. **Gast** gilt auch für alle, die die App ohne Anmeldung öffnen, und für die Shortcodes auf der Webseite.
- **E-Mails: Mailgruppen**: Unter [Verwaltung → E-Mails → Mailgruppen verwalten](app:verwaltung/mail/gruppen) lassen sich Empfängergruppen aus
  Rollen, einzelnen Mitgliedern und freien Adressen anlegen (z. B. Vorstand) und beim Schreiben wie eine Rolle auswählen.
  Zwei Standardgruppen pflegt die App selbst: **Alle Mitglieder** (alle, die zur Kompanie gehören, auch Admins und eigene
  Rollen wie Spieß, ohne Anwärter) und **Alle Konten** (alle außer Gästen). Bisher erreichte eine Mail an die Rolle
  „Mitglied“ keine Admins und Spieße. Ehemalige bekommen nie eine Mail, auch wenn sie noch in einer Gruppe stehen.
- **App auch im Querformat**: Die App dreht sich mit dem Handy, auch als installierte App. Quer steht die Leiste mit den Bereichen
  links, Kopfleiste und Hinweise oben sind flacher, und die Inhalte nutzen die ganze Breite: Listen stehen in zwei
  Spalten, in Formularen je zwei Felder nebeneinander, die Kacheln der Verwaltung in vier Spalten. Längere Texte (News,
  Hilfe) bleiben gut lesbar schmal. Hochkant, auf Tablets und am Computer ändert sich nichts. Eine schon installierte
  App übernimmt die Drehung, sobald das Handy die App-Angaben neu einliest (beim Öffnen, spätestens nach einem Tag).

### Geändert

- **Sicherung vor jedem Update, auch in Google Drive**: Die App sichert die Daten jetzt vor jedem Update auf dem
  Server, auch beim Zurückrollen (bisher nur bei Änderungen an der Datenbank und vor einer neuen Hauptversion). Sind
  die Sicherungen in Google Drive eingeschaltet, kommt dieselbe Sicherung zusätzlich in den Ordner dort; die letzten
  fünf bleiben. Klappt nur die Sicherung in Google Drive nicht, fragt die App nach, ob sie trotzdem aktualisieren soll.
  Ein automatisches Update wird in diesem Fall zurückgestellt: Unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand) steht der
  Grund mit **Trotzdem aktualisieren** und **Abbrechen**, die Ampel wird gelb, und am nächsten Tag versucht es die App
  wieder.
- **Rechte in Gruppen**: Die Rechte einer Rolle und einer einzelnen Person stehen jetzt in Gruppen (Tabs und
  Navigation, Mitgliederbereich, Intern, Inhalte verwalten, Kompanie verwalten, Mitglieder und Rollen). Jede Gruppe lässt
  sich auf- und zuklappen; ein Haken vor der Gruppe setzt oder entfernt alle ihre Rechte auf einmal, ein Zähler zeigt,
  wie viele davon gesetzt sind.
- **Mitgliederbereich aufgeteilt**: Das frühere Recht _Mitgliederbereich_ heißt jetzt **Gehört zur Kompanie** und
  bedeutet nur noch, dass die Person Punkte, Strafen, Dienstgrade und Titel bekommt und in Listen steht. Was sie sieht,
  regeln die einzelnen Rechte. Beim Update bekommt jede Rolle und jede Ausnahme genau die Rechte, mit denen alle dasselbe
  sehen wie vorher.
- **Ämter nach Jahren auch auf dem Handy**: Den Schalter „Chronik | Jahre“ im Tab Ämter gibt es jetzt auf jedem
  Bildschirm. Auf dem Handy ist die Übersicht schmaler; quer gedreht nutzt sie die ganze Breite, sodass mehr Ämter
  nebeneinander passen. Nach oben und unten scrollt die ganze Seite, seitlich die Übersicht; dabei bleiben oben die
  Ämter und links die Jahre stehen. Ein Tipp auf einen Balken zeigt unten Jahre, Personen und Zusatz.
- **Benachrichtigung „Termin geändert“ zeigt die Änderung**: Statt noch einmal aller Angaben zum Termin steht in der
  Nachricht nur, was sich geändert hat, mit vorher und jetzt, z. B. „Probe – Uhrzeit: 19:00 Uhr → 20:00 Uhr“ oder
  „Ort: Halle → Sporthalle“. Das gilt für öffentliche Termine und für den internen Kalender.

### Behoben

- **Änderungen am Manifest kamen verzögert bei installierten Apps an**: Neues Logo, Startbildschirm und die freie
  Drehung des Bildschirms übernimmt Chrome in eine installierte App erst, wenn es beim Abgleich das neue Manifest
  bekommt. Bisher durfte das Manifest einen Tag zwischengespeichert werden; jetzt prüft der Browser es jedes Mal beim
  Server nach (meist nur eine kurze Antwort „unverändert“). Wann Chrome die installierte App danach aktualisiert,
  entscheidet weiterhin Chrome (höchstens einmal am Tag).
- **Mitgliederliste öffnet sich auch nur mit dem Recht für die Anwesenheit**: Wer nur die Anwesenheit führt, sah in der Verwaltung den Knopf
  **Mitglieder**, bekam beim Öffnen aber eine Fehlermeldung. Jetzt öffnet sich die Liste mit Namen, Rollen, Fotos und
  Dienstgraden, ohne Punkte und Strafen.
- **Ämter einer Person: Mitinhaber anklickbar**: Hatte jemand ein Amt gemeinsam mit einer anderen Person inne, steht
  diese im Zeitstrahl unter „mit“. Hat sie ein Konto, führt ein Tipp auf sie jetzt zu ihrer Seite, wie im Zeitstrahl
  aller Ämter: auf der Seite einer Person, unter „Meins“ und in der Verwaltung. Aus der Verwaltung geöffnet, landet man
  beim Mitglied in der Verwaltung.
- **Benachrichtigungen über geänderte Kalendertermine kamen spät**: Ob sich im Google Kalender etwas geändert hat,
  prüft die App alle 15 Minuten. Dabei nahm sie bisher die zwischengespeicherten Termine, solange sie nach
  **Aktualisieren alle … Minuten** noch als aktuell galten, und verschickte die Nachricht erst im nächsten Lauf der
  Hintergrundaufgaben. Mit einer langen Aktualisierungszeit oder ohne häufige Seitenaufrufe konnte eine Nachricht so
  weit über eine Stunde brauchen. Jetzt fragt die App bei jeder Prüfung bei Google nach und verschickt die Nachricht
  gleich im selben Lauf.

## [0.3.0] – 2026-10-26

### Neu

- **Schwarzes Brett, Dienstgrade und Punktekatalog unter „Intern“**: Unter **Intern** gibt es drei neue Knöpfe.
  **Schwarzes Brett** öffnet das Brett mit allen aktuellen Nachrichten, ohne den Umweg über das Banner (für Mitglieder
  und Anwärter mit dem Recht **Intern**; wer am Brett schreibt, findet es weiter auch in der Verwaltung).
  **Dienstgrade** zeigt alle Dienstgrade der Reihe nach mit Abzeichen, den eigenen markiert und, wenn die
  Kompanie Punkte nutzt, ab wie vielen Punkten jeder erreichbar ist. **Punktekatalog** zeigt, wofür es wie viele Punkte
  gibt (nur aktive Vorlagen, in der Reihenfolge aus der Verwaltung). Die Knöpfe erscheinen nur, wenn der jeweilige
  Bereich eingeschaltet ist; Dienstgrade und Punktekatalog sehen nur Mitglieder.
- **Schwarzes Brett: Titel, Enddatum, formatierte Nachrichten**: Jede Nachricht hat jetzt einen Titel; das Banner
  oben zeigt nur noch ihn, ein Tipp darauf öffnet die ganze Nachricht. Wie lange sie stehen bleibt, wählt man beim
  Schreiben frei (vorgegeben 24 Stunden) und kann es später verlängern oder verkürzen. Der Text lässt sich wie in einem
  Mailprogramm gestalten: Schrift, Größe, Farben, Ausrichtung, Einzug, Listen, Links, Bilder, Trennlinie und Tabellen.
  Einfügen aus Word und Outlook übernimmt Formatierung, Aufzählungen und, wo möglich, Bilder. Eine Längengrenze gibt
  es nicht mehr.
- **Eigene Signatur für Brett und E-Mails**: Unter _Meins → Konto_ richten Mitglieder und Anwärter eine Signatur mit Text und Bildern ein. Beim
  Schreiben am Brett fügt **Signatur einfügen** sie ans Ende; ohne Signatur führt ein Knopf direkt zur Einrichtung und
  wieder zurück, der begonnene Text bleibt erhalten.
- **Schwarzes Brett: Verlauf**: Wer am Brett schreiben darf, sieht bei jeder Nachricht, wer sie wann erstellt, geändert,
  per Mail verschickt oder gelöscht hat, bei Änderungen mit vorher und nachher. Abgelaufene und gelöschte Nachrichten
  bleiben mit ihrem Verlauf noch 30 Tage einsehbar.
- **Schwarzes Brett per E-Mail**: Neue Nachrichten gehen auf Wunsch (Haken **E-Mail senden**, standardmäßig an) auch als
  Mail an alle Mitglieder und Anwärter mit hinterlegter Adresse, jede einzeln, mit dem Titel als Betreff und den Bildern
  in der Mail. Jede Person kann das unter _Meins → Konto_ abschalten. Absender ist die Kompanieadresse, die Admins
  unter [Einstellungen → E-Mail](app:einstellungen/email) mit dem Mailserver (SMTP) eintragen, prüfen und mit einer Testmail ausprobieren.
- **E-Mails aus der Verwaltung**: Der neue Bereich **E-Mails** (Recht „E-Mails versenden“, Standardrolle „E-Mails
  verwalten“) erscheint unter _Verwaltung_, sobald der Mailversand unter [Einstellungen → E-Mail](app:einstellungen/email) eingerichtet ist.
  Empfänger wählt man wie in einem Mailprogramm in **An**, **Cc** und **Bcc**: ganze Rollen, einzelne Mitglieder oder
  beliebige Adressen. Der Text entsteht im selben Editor wie am Schwarzen Brett, mit **Signatur einfügen**. Jede Adresse
  bekommt die Mail einmal; An und Cc sehen sich gegenseitig, Bcc sieht niemand. Vor dem Senden nennt eine Rückfrage die
  Zahl der Empfänger und wer keine Adresse hat. Versendete Mails stehen ein Jahr im Verlauf, mit dem Stand je Empfänger.
- **Dateianhänge am Schwarzen Brett und an E-Mails**: Beim Schreiben einer Nachricht am Brett oder einer E-Mail aus
  der Verwaltung lassen sich Dateien jeder Art anhängen (je Datei bis 20 MB, bei manchen Servern weniger). Am Brett
  sehen und laden alle sie herunter, die die Nachricht sehen; mit **E-Mail senden** hängen sie auch an der Mail.
  Beim Bearbeiten einer Nachricht kommen Anhänge dazu oder werden entfernt; das steht im Verlauf. Heruntergeladen wird
  immer als Datei, nie im Browser geöffnet.
- **Lizenzen in der Hilfe**: Unter _Hilfe → Lizenzen_ steht, unter welcher Lizenz die App steht (GPL-2.0-or-later), wo es den
  vollständigen Quellcode gibt und welche Bausteine anderer Anbieter in der App enthalten sind, jeweils mit ihrer
  Lizenz. Beide Pakete enthalten dazu die Dateien `LICENSE` und `THIRD-PARTY-NOTICES.txt`.
- **Benachrichtigung öffnet den Eintrag**: Wer auf eine Benachrichtigung zu einem Termin tippt, landet direkt bei
  diesem Termin. Die Terminliste scrollt dorthin, klappt ihn auf und hebt ihn kurz hervor. Das gilt auch für die
  Erinnerung an einen einzelnen Termin am nächsten Tag, für Nachrichten am Schwarzen Brett sowie für eigene Punkte und
  Strafen. Ist der Eintrag nicht mehr da, öffnet sich wie bisher die Liste.
- **Videos in der Galerie**: Videos in den Album-Ordnern in Google Drive erscheinen jetzt im Album, mit ▶ und Dauer,
  in der App und auf der Webseite (`[kompanie_galerie]`). Antippen spielt sie ab. Videos im Ordner `intern` sehen wie
  Bilder nur Mitglieder. Die App spielt sie direkt aus Google Drive ab und speichert sie nicht; der Ordner muss dafür
  nicht freigegeben werden. Unterstützt sind MP4 und WebM; andere Formate (z. B. MOV, AVI) stehen unter
  [Einstellungen → Galerie](app:einstellungen/galerie) in der Liste „ließen sich nicht laden“ als nicht unterstützt.
- **Ämter nach Jahren als Tabelle**: Auf breiten Bildschirmen zeigt der Schalter „Jahre“ im Tab Ämter alle Ämter nebeneinander,
  eine Spalte je Amt und eine Zeile je Jahr. So sieht man auf einen Blick, wer wann welches Amt hatte.
- **Ämter: Einzahl, Hinweis bei Titeln, einzelnes Amt auf der Webseite**: Ein Amt hat jetzt ein Feld für die Einzahl
  („Kapitän“ zu „Kapitäne“), die auf der Seite einer Person bei ihren Amtszeiten steht. Titel, die ein Amt vergibt,
  zeigen in _Titel verwalten_ und in den Mitgliedsdetails „Wird über das Amt … vergeben“ mit einem Link zum Amt. Der
  Shortcode `[kompanie_aemter amt="…"]` zeigt auf der Webseite nur ein Amt.
- **Hilfe als Bedienungsanleitung zu jedem Bildschirm**: Das „?“ oben öffnet jetzt die Anleitung genau zu der Seite,
  auf der man gerade ist – mit Bildschirmfotos aus der eigenen App (in euren Farben und mit euren Bezeichnungen) und
  Schritt für Schritt erklärt: wozu die Seite da ist, wie man sie öffnet, was man dort sieht und wie man vorgeht. Die
  Texte sind neu geschrieben, verständlich und ohne Technik. Dasselbe Handbuch mit Fotos steht auf der Download-Seite.
- **Konten in der Datensicherung (WordPress)**: Die Sicherung enthält jetzt auch die Benutzer der Webseite mit
  Benutzername, E-Mail, Namen, Passwort (als Prüfwert) und Rollen. Ist die Webseite verloren, legt das Wiederherstellen
  auf einer neu installierten WordPress-Seite unter derselben Adresse die Konten mit ihrer bisherigen Nummer wieder an;
  alle melden sich wie gewohnt an. Vorhandene Konten bleiben, wie sie sind, und bekommen nur ihre Rolle in der App
  zurück. Passen Konten nicht zusammen, ändert das Wiederherstellen nichts und sagt, welches Konto stört.
- **Dokumente, Abzeichen und Benachrichtigungen in der Datensicherung**: Die Sicherung enthält jetzt auch die Dateien
  der Dokumente und die Abzeichen der Dienstgrade sowie die Anmeldungen der Geräte für Benachrichtigungen. Nach dem
  Wiederherstellen auf einem neuen Server lassen sich die Dokumente öffnen, und Benachrichtigungen kommen weiter an.
- **Sicherungen in Google Drive**: Unter [Einstellungen → Datensicherung](app:einstellungen/datensicherung) legt die App auf Wunsch einmal pro Woche eine
  Sicherung in einem eigenen Ordner im verbundenen Google-Konto ab und behält die letzten acht. So liegt auch nach dem
  Verlust des Servers eine aktuelle Sicherung woanders. Dafür einmal unter _Google-Zugang_ die Verbindung trennen und
  neu verbinden und dabei das Häkchen für eigene Dateien in Google Drive setzen.
- **Mitglieder aus Excel oder CSV übernehmen**: In der Ersteinrichtung und unter [Verwaltung → Mitglied anlegen →
  Aus Datei importieren](app:verwaltung/import) legt die App alle Personen einer Mitgliederliste auf einmal an, mit Status (Mitglied, eine
  andere Rolle wie Anwärter oder ehemalig), E-Mail, Geburtstag, Eintritt und auf Wunsch Punkten, Dienstgrad und Titeln.
  Die Vorschau zeigt Fehler je Zeile, danach stehen die Zugangsdaten zum Ausdrucken bereit; Ehemalige bekommen ein Konto
  ohne Anmeldung. Wer schon ein Konto mit demselben Namen hat, wird übersprungen.
- **Ehemalige auch aus Excel importieren**: Der Import der Ehemaligen nimmt jetzt auch Excel-Dateien (.xlsx).
- **Wischen auch im Tab „Mitglieder“**: Auf der Seite einer Person blättert Wischen wie in der Verwaltung zur nächsten
  bzw. vorherigen Person der Liste (mit Suche und Sortierung), auch bei den Ehemaligen; am Computer mit den Pfeilen oben
  rechts. **‹ Zurück** führt weiter direkt zur Liste.
- **Alle Personen der Liste vorgeladen**: Auf der Seite einer Person lädt die App jetzt nacheinander alle Personen der Liste vor,
  zuerst die direkten Nachbarn, dann immer weiter nach außen. Ist eine Seite beim Wischen doch noch nicht geladen,
  steht ihr Name schon da, darunter das Gerüst, und man kann gleich weiterwischen.
- **Ehemalige einzeln anlegen**: Unter [Verwaltung → Ehemalige](app:verwaltung/ehemalige) steht jetzt **+ Ehemalige Person anlegen**, aufgebaut wie
  **+ Mitglied anlegen**: Name, Grund, Eintritt, Ausscheiden, Gründungsmitglied und auf Wunsch Geburtstag und Foto. Es
  entsteht ein Konto ohne Anmeldung, das gleich als ehemalig eingetragen ist. **Tabelle importieren (z. B. Chronik)**
  steht jetzt oben in diesem Formular.
- **Zwischen Mitgliedern wischen**: Auf der Seite einer Person in der Verwaltung blättert Wischen nach links bzw.
  rechts zur nächsten bzw. vorherigen Person, auch bei den Ehemaligen; am Computer gibt es dafür Pfeile oben rechts
  mit der Position („3 / 25“). Die Reihenfolge ist die der Liste mit Suche, Filtern und Sortierung. Die Seite folgt
  dabei dem Finger, daneben ist die nächste Person schon zu sehen, und weil die App die Nachbarn vorlädt, steht deren
  Seite nach dem Wechsel sofort da, ohne Laden. Die Liste ist ein Karussell: Nach der letzten Person kommt wieder die
  erste und umgekehrt (auch im Tab „Mitglieder“). Gewischt werden kann überall auf der Seite, auch während sie noch lädt, und gleich weiter: Liegt der Finger schon wieder
  auf, während die Karte noch gleitet, folgt ihr die nächste Seite.
- **Ehemalige nach Austritt sortieren**: Die Liste der Ehemaligen (in der Verwaltung und in der Mitgliederliste) lässt
  sich jetzt auch nach dem Datum des Ausscheidens sortieren, früheste oder neueste zuerst; wer keines hat, steht am Ende.
- **Platzhalterbild für Mitglieder ohne Foto auf der Webseite (WordPress)**: Im WP-Admin unter _Einstellungen_ auf der
  Seite der App lässt sich ein Bild aus der Mediathek wählen, z. B. eine Silhouette oder das Logo. `[kompanie_mitglieder]`
  zeigt es bei Personen ohne Foto statt der Anfangsbuchstaben. In der App bleiben die Anfangsbuchstaben.
- **Nutzung der App auswerten**: Unter [Einstellungen → Nutzung](app:einstellungen/nutzung) sehen Admins, wie viele Konten in den letzten 24
  Stunden, 7 und 30 Tagen aktiv waren, wie viele Personen je Tag die App genutzt haben und welche Bereiche wie oft
  genutzt werden, für einen frei wählbaren Zeitraum. Dazu alle, die im Zeitraum aktiv waren, mit dem Zeitpunkt ihrer
  letzten Nutzung und ihrem Verlauf; ein Schalter zeigt stattdessen, wer seit 30 Tagen nicht da war. Außerdem alles
  als CSV-Datei. Gespeichert werden nur Bereich, Art (z. B.
  angesehen, angelegt) und Uhrzeit, keine Inhalte und keine IP-Adressen. Die Einträge je Person bleiben 90 Tage, nur
  auf eurem Server und nicht in der Datensicherung; mit einem Konto werden auch seine Einträge gelöscht. Die Erfassung
  je Person ist eingeschaltet und lässt sich dort ausschalten; dann zählt die App nur noch ohne Namen. Bitte
  informiert eure Mitglieder darüber, z. B. in der Datenschutzerklärung.
- **Großansicht in voller Auflösung**: Galerie und Mitgliedsfotos erscheinen beim Antippen erst wie bisher und werden
  nach einem Moment durch die Originalauflösung ersetzt (App und Webseite). In der Galerie entsteht sie aus dem
  Original in Google Drive, wenn jemand das Bild zum ersten Mal öffnet. Mitgliedsfotos lädt die App jetzt bis
  4096 Pixel hoch; vorhandene Fotos haben die volle Auflösung erst, wenn sie neu hochgeladen werden.
- **Kalender: Aktualisierung einstellbar**: Unter [Einstellungen → Kalender](app:einstellungen/kalender) (und mit WordPress auch im Backend) legt
  ihr fest, nach wie vielen Minuten die App neue Termine bei Google holt (1 bis 1440, Standard 15). Kürzere Zeiten
  zeigen Änderungen wie gelöschte Termine schneller; Speichern und „Kalender testen“ laden sofort neu.
- **Punktekatalog und Dienstgrade per Ziehen sortieren**: Wie bei Titeln hat jeder Eintrag links einen Griff. Mit
  Maus, Finger oder Pfeiltasten ändert ihr die Reihenfolge; sie gilt auch für die Vorlagen beim Punkte vergeben. Neue
  Vorlagen kommen ans Ende. Bei Dienstgraden ersetzt das die Knöpfe „niedriger“ und „höher“; passt ein Zug nicht zu den
  Punkteschwellen, springt der Dienstgrad zurück und die App sagt, welche nicht passen.

### Geändert

- **E-Mail-Adressen und Handynummern einfacher eingeben**: Alle Felder dafür öffnen auf dem Handy die passende
  Tastatur (E-Mail mit @, Handynummer als Zahlenblock) und lassen Großschreibung und Autokorrektur weg. Die App glättet
  die Eingabe selbst: Leerzeichen, „mailto:“ oder „Name <adresse>“ aus kopiertem Text verschwinden, „GMX,de“ wird
  „gmx.de“. Was noch nicht stimmt (z. B. fehlendes @ oder fehlende Endung), steht direkt unter dem Feld; bei vertippten
  Anbietern wie „gmial.com“ schlägt sie die richtige Adresse zum Antippen vor. Bei der Handynummer wählt ihr die
  Ländervorwahl (vorgegeben +49) und tippt die Nummer wie gewohnt, z. B. 0171 1234567. Gespeichert wird sie einheitlich
  als +49 171 1234567; vorhandene Nummern wie +491716438655 schreibt das Update in diese Form um.
- **Neuer Bereich „Intern“ mit eigenem Recht**: Mitglieder und Dokumente stehen unten nicht mehr als eigene Knöpfe,
  sondern gesammelt unter **Intern**, für alle mit dem neuen Recht **Intern**. Die Seite zeigt wie die Verwaltung je
  Bereich einen Knopf; **‹ Intern** führt zurück. Mitglieder haben das Recht immer (es gehört zum Mitgliederbereich);
  eigenen Rollen ohne Mitgliederbereich, z. B. Anwärtern, und einzelnen Personen können Admins es unter
  [Einstellungen → Rollen](app:einstellungen/rollen) bzw. bei den Rechten einer Person geben. Wer es nicht hat, z. B. Gäste, behält die Knöpfe
  einzeln. Das Recht ändert nur die Navigation: Dokumente sieht weiter nur, wer den Mitgliederbereich hat. Alte Links
  auf Mitglieder und Dokumente funktionieren weiter.
- **Benachrichtigung zum Schwarzen Brett**: Sie zeigt jetzt den Titel der Nachricht statt des ganzen Texts und wird,
  wenn die Nachricht länger steht, bis zu 28 Tage nachgeliefert (vorher höchstens einen Tag).
- **Mailversand der eigenständigen Version mit PHPMailer**: Das Paket enthält jetzt PHPMailer (LGPL-2.1) für den Mailversand. Mit WordPress nutzt die
  App die Kopie von WordPress.
- **Statusmeldungen mit Nutzungszahlen**: Wenn ihr den Statusmeldungen zugestimmt habt, enthält das stündliche
  Lebenszeichen jetzt auch Zahlen ohne Namen: wie viele Konten es gibt, wie viele in den letzten 24 Stunden, 7 und 30
  Tagen aktiv waren und wie viele Personen welchen Bereich in den letzten 30 Tagen genutzt haben. Was genau gesendet
  wird, steht wie bisher unter [Einstellungen → Zustand und Updates](app:einstellungen/zustand); dort lassen sich die Statusmeldungen auch
  ausschalten.
- **Keine Daten der App in Suchmaschinen**: Alle Antworten der Schnittstelle, auch die öffentliche Mitgliederliste und
  die Ämter, tragen jetzt den Hinweis `noindex` für Suchmaschinen, wie schon die App-Seite und die Fotos.
- **Ämter enden mit dem Ausscheiden**: Wer unter _Austritt_ als ehemalig eingetragen wird, hat danach keine laufenden
  Ämter mehr. Sie enden mit dem Jahr des Ausscheidens (ohne Datum mit dem aktuellen Jahr, nie vor ihrem Beginn); teilt
  die Person ein Amt mit anderen, bleiben die anderen im Amt. Verknüpfte Titel entfallen damit. Das Fenster zeigt vorher,
  welche Ämter enden. Ein später geändertes Austrittsdatum zieht das Ende nach; „Wieder aufnehmen“ öffnet nichts wieder.
- **Ämter: Haken „Ehrung“ an der Amtszeit**: Ob eine Amtszeit eine Ehrung ist (Stern und Hinweis „Ehrung“ im
  Zeitstrahl), entscheidet jetzt ein eigener Haken, bei einem einzelnen Jahr wie bei einem Zeitraum. Ein einzelnes Jahr
  ohne Haken, etwa ein Königsjahr, erscheint als gewöhnliches Jahr. Bisherige einzelne Jahre behalten ihren Stern. Der
  Import kennt dafür die 8. Spalte `ehrung` (`ja`, `nein` oder leer); ältere Tabellen mit 7 Spalten ergeben keine
  Ehrungen mehr.
- **Verwaltung aufgeräumt: Knopf „Einrichtungen“**: Punktekatalog, Dienstgrade, Titel und Ämter – was man einmal
  anlegt und selten ändert – liegen jetzt hinter dem neuen Knopf „Einrichtungen“ ganz unten vor „Einstellungen“.
  „Listen“ steht jetzt nach „Inventar“. Darf jemand nur einen der vier Bereiche pflegen, steht sein Knopf wie bisher
  direkt auf der Startseite.
- **„Meins → Übersicht“ wie die Seite eines Mitglieds in der Verwaltung**: Name, darunter Dienstgradabzeichen und Foto,
  Rolle, die Kacheln Punkte und Offen, die Titel, Geburtstag und Eintritt sowie die Ämter als Zeitstrahl. Antippen
  führt zur passenden Seite (Kacheln, Abzeichen) bzw. zu „Konto“ (Geburtstag, Eintritt); das Foto vergrößert sich.
  Die eigenen Ämter stehen jetzt in der Übersicht statt auf einer eigenen Seite im Menü.
- **Verwaltung mit Startseite**: Statt eines Aufklappmenüs zeigt die Verwaltung zuerst eine Übersicht, in der jeder
  Bereich (Mitglieder, Punkte, Dienstgrade, Einstellungen …) ein eigener Knopf mit Symbol ist. **‹ Verwaltung** führt
  von jeder Seite zurück. Wer nur einen Bereich pflegt, landet wie bisher direkt dort.
- **Anwärter in den Mitgliederlisten erkennbar**: In der Mitgliederliste der Verwaltung und in der öffentlichen Liste
  unter _Mitglieder_ (auch auf der Seite der Person) steht bei Personen, deren Rolle das Häkchen _Als Mitglied
  aufnehmen_ hat (z. B. Anwärter), der Name der Rolle neben dem Namen wie ein Titel. Damit ist öffentlich sichtbar, wer
  Anwärter ist.
- **Geburtstag und Eintritt auf der eigenen Seite**: Unter _Konto_ steht die Auswahl „Auf meiner Seite …“ jetzt
  von Anfang an auf **Mitgliedern anzeigen** (bisher „Nicht anzeigen“); nur angemeldete Mitglieder sehen die Angabe.
  Das gilt auch für alle schon eingetragenen Geburtstage und Eintritte, die auf „Nicht anzeigen“ standen. Wer sie
  nicht zeigen will, stellt unter _Konto_ wieder „Nicht anzeigen“ ein.
- **Eintritt und Austritt mit ganzem Datum**: Auf der Seite eines Mitglieds steht der Eintritt jetzt so, wie er
  eingetragen ist, z. B. „Eintritt 01.04.2005“ (bisher nur das Jahr). Bei den Ehemaligen stehen Eintritt und
  Ausscheiden ebenso mit ganzem Datum, z. B. „01.04.1985 – 03.05.2010“; wer dort nur Jahre eingetragen hat, sieht
  weiter nur die Jahre. Das gilt für alle, die die Angaben sehen dürfen, bei den Ehemaligen also auch ohne Anmeldung.
- **Geburtstag im selben Format wie Eintritt und Austritt**: Auf _Meins_, in der Verwaltung und auf der Seite einer
  Person in der Mitgliederliste steht der Geburtstag jetzt als „02.12.1987“ (bisher „2. Dezember 1987“), ohne Jahr als
  „02.12.“.
- **Filter der Ehemaligen eingeklappt**: _Filter und Sortierung_ ist wie in der Mitgliederliste zunächst eingeklappt und klappt mit
  einem Tipp auf. Ist der Filter nach dem Grund gesetzt, steht am eingeklappten Bereich „aktiv“.
- **Erinnerung an die Datensicherung schon nach 30 Tagen**: Die Erinnerung kommt schon nach 30 statt 90 Tagen ohne Sicherung außerhalb des Servers
  (heruntergeladen oder in Google Drive).
- **Seite eines Mitglieds in der Verwaltung ohne Menü**: Alles steht auf einer Seite, geändert wird durch Antippen.
  Das Abzeichen öffnet Befördern und Degradieren, das Foto die große Ansicht mit „Foto ersetzen“ und „Foto
  entfernen“, die Kacheln Punkte und Offen ein Fenster mit dem Formular nur für diese Person und ihren Einträgen,
  die neue Kachel Titel die Auswahl der Titel. Darunter stehen Geburtstag, Eintritt und Austritt (Austritt trägt als
  ehemalig ein bzw. ändert die Angaben), dann die Ämter als Zeitstrahl und zum Aufklappen „Konto und Rolle“. Die
  Knöpfe unter dem Foto und unter den Kacheln entfallen. Gilt auch für Ehemalige.
- **Seiten zeigen beim Laden gleich ihren Aufbau**: Statt „Lädt …“ steht eine Seite, deren Daten noch nicht da sind, sofort in ihrem gewohnten
  Aufbau da (Karten, Zeilen, Knöpfe als graue Platzhalter), bis die Daten kommen. Die App merkt sich dafür nur den
  Aufbau, keine Inhalte; beim Abmelden wird er gelöscht.
- **Punkte in der Mitgliederliste nur bei Sortierung nach Punkten**: Punkte in der Mitgliederliste der Verwaltung stehen nur noch, wenn die Liste nach Punkten sortiert ist, wie
  schon der Eintritt bei der Sortierung nach Eintritt. Offene Strafen stehen weiter immer da.
- **Mitglieder auf der Webseite als Bildergalerie, schärfere Fotos bei den Ämtern**: `[kompanie_mitglieder]` sieht aus wie eine Bildergalerie: Fotos im Hochformat
  (scharf, auch auf Handys), Name als Balken im Bild, ohne Dienstgrad, nach Namen sortiert, groß beim Antippen. In
  `[kompanie_aemter]` sind die Fotos schärfer und oben ausgerichtet, damit der runde Ausschnitt keine Gesichter
  abschneidet. Schrift steht in der Textfarbe der Webseite, damit sie auch mit dunklem Hintergrund lesbar ist.
- **„Konto und Rolle“ klappt auf wie die Kategorien der Dokumente**: „Konto und Rolle“ in den Mitgliedsdetails sieht beim Auf- und Zuklappen aus wie die Kategorien unter
  Dokumente: Überschrift mit Linien links und rechts und einem Pfeil, der beim Aufklappen nach unten zeigt.
- **`[kompanie_mitglieder]` ohne Anwärter**: Die Galerie auf der Webseite zeigt nur noch Mitglieder. Anwärter und
  andere Personen nur mit dem internen Kalender stehen weiter in der Mitgliederliste der App.
- **Eintritt ohne „am“**: Unter _Meins_ und in den Mitgliedsdetails steht neben „Eintritt“ nur noch das Datum
  („17.04.2023“) bzw. das Jahr. Der Satz beim Bearbeiten lautet weiter „Eingetreten am …“.
- **Beförderungen mit Abschnitt „Unter der Schwelle“**: Wer weniger Punkte hat, als sein jetziger Dienstgrad verlangt
  (Kandidaten zum Degradieren), steht jetzt ganz oben in einem eigenen, rot markierten Abschnitt, zusammen mit der
  übrigen Übersicht. Der Schalter „Nur unter der Schwelle …“ entfällt. Ist niemand darunter, fehlt der Abschnitt.

- **Tabs öffnen schon beim ersten Mal ohne Warten**: Nach dem Start lädt die App, sobald nichts anderes zu tun ist, die
  Daten der übrigen Tabs vorab, und beim Antippen eines Tabs, Albums, einer Umfrage, Anwesenheitsliste oder eines
  Mitglieds in der Verwaltung beginnt das Laden schon beim Berühren. So erscheinen die Seiten meist sofort statt mit
  „Lädt …“. Vorab geladen werden nur Daten, keine Bilder oder Dokumente; im Datensparmodus des Handys, bei langsamem
  Netz, in der Vorschau „App als Rolle ansehen“ und im Wartungsmodus lädt die App nichts im Voraus.
- **Anwesenheitsliste ohne Rollen-Abzeichen**: Hinter den Namen stehen keine Rollen (etwa Admin, Vorstand, Gast) mehr,
  wie überall sonst in der App auch.
- **Eigenes Konto auch in der Verwaltung ändern**: Auf der eigenen Seite unter [Verwaltung → Mitglieder → Konto und
  Rolle](app:verwaltung/mitglieder) gibt es jetzt auch den Bereich „Konto“ mit **Angaben ändern**, etwa für die eigene Handynummer als Admin.
  Löschen lässt sich das eigene Konto dort nicht. Eine neue eigene E-Mail-Adresse verlangt hier wie unter _Meins →
  Konto_ das aktuelle Passwort.
- **Mail vom Schwarzen Brett auch an den Verfasser**: Wer eine Nachricht mit „E-Mail senden“ veröffentlicht, bekommt
  die Mail jetzt selbst auch (sofern eine Adresse hinterlegt ist und die Mails vom Brett nicht abgeschaltet sind). Die
  Zahl am Haken zählt ihn mit. Die Benachrichtigung aufs Handy bekommt der Verfasser weiterhin nicht.

### Behoben

- **Update brach mit „Allowed memory size … exhausted“ ab**: Vor einem Update mit Änderungen an der Datenbank sichert
  die App alle Daten. Diese Sicherung entstand bisher komplett im Arbeitsspeicher; mit vielen Fotos, Dokumenten und
  Bildern war sie größer, als PHP erlaubt (z. B. 256 MB), und das Update wurde nicht eingespielt. Jetzt schreibt die App
  die Sicherung Stück für Stück in die Datei und braucht dafür nur wenige MB, egal wie groß sie ist. Ebenso beim
  wöchentlichen Hochladen nach Google Drive, das große Sicherungen jetzt in Stücken überträgt, und bei
  [Einstellungen → Datensicherung → Sicherung herunterladen](app:einstellungen/datensicherung): Der Server schickt die Datei jetzt direkt Stück für
  Stück an den Browser, statt sie erst ganz zusammenzubauen. Hinweis: Das gilt ab dieser Version; das Update auf
  diese Version führt noch die bisherige aus.
- **Änderungen von anderen Geräten kamen manchmal nicht an**: Fragte die App gerade im Hintergrund nach neuen Daten,
  während z. B. eine Nachricht am Schwarzen Brett auf einem anderen Gerät geändert wurde, blieb sie beim alten Stand,
  auch nach dem Neuladen – eine geänderte, vorher ausgeblendete Nachricht erschien dann nicht wieder. Jetzt fragt die
  App danach noch einmal nach und zeigt den neuen Stand.
- **Shortcodes nicht mehr nach rechts eingerückt**: Manche Themes (z. B. Astra) rückten `[kompanie_mitglieder]`, `[kompanie_termine]` und die
  Inhaber in `[kompanie_aemter]` nach rechts ein; links war mehr Platz als rechts. Die Listen stehen jetzt bündig.
- **Neues Logo erreicht auch bereits installierte Apps**: Wer die App schon auf dem Android-Handy installiert hatte,
  sah nach einer Änderung am Logo (z. B. der neuen Lage im Startbildschirm) weiter das alte Symbol, denn Chrome
  übernimmt neue Icons nur, wenn sich ihre Adresse im Manifest ändert. Die Adressen enthalten jetzt eine Kennung, die
  sich mit dem Bild ändert; Chrome übernimmt das neue Symbol dann beim nächsten Abgleich, bei größeren Änderungen erst
  nach einer Bestätigung. Auf dem iPhone bleibt das Symbol, das beim Hinzufügen gespeichert wurde.
- **Altes Icon nach einem Update**: Hatte das Handy das Icon am Tag vor einem Update schon geladen, speicherte die App
  beim Update manchmal das alte Icon (z. B. für Benachrichtigungen) und zeigte es bis zum nächsten Update. Jetzt fragt
  sie dafür immer beim Server nach.
- **Doppelpunkt bei den Empfängern einer E-Mail**: In der Ansicht einer gesendeten E-Mail ([Verwaltung → E-Mails](app:verwaltung/mail))
  steht jetzt „An:“, „Cc:“ und „Bcc:“ statt „An“, „Cc“ und „Bcc“.

### Behoben

- **Eingabefelder in Umfragen wie überall**: Die Felder _Frage_ und _Antwortmöglichkeiten_ sowie _Ende_ beim Anlegen oder
  Bearbeiten einer Umfrage sehen jetzt aus wie alle anderen Eingabefelder der App (bisher graue, eckige Kästen).
- **Großansicht älterer Mitgliedsfotos auf der Webseite**: In `[kompanie_mitglieder]` öffnete sich bei Fotos, die vor
  der Fassung in 1024 Pixeln hochgeladen wurden, beim Antippen kein Bild. Jetzt zeigt die Großansicht dann das größte
  vorhandene Foto (480 Pixel). Wer volle Auflösung will, lädt das Foto neu hoch.
- **Abstände in der Verwaltung**: Unter _Listen_ stößt die Karte „Neue Liste“ nicht mehr an die letzte Liste, und beim
  Bearbeiten eines Amts hat „Amtszeit eintragen“ (oder das Formular für eine neue Amtszeit) wieder Abstand nach oben
  und unten. Dasselbe gilt überall, wo eine Formular-Karte auf eine Liste, einen Hinweis oder einen breiten Knopf folgt.

### Sicherheit

- **Keine Metadaten in Bildern**: Gespeicherte Bilder enthalten keine EXIF-Daten mehr, auch keinen GPS-Ort, auch
  wenn der Server sie nicht verkleinern musste.

## [0.2.0] – 2026-10-22

### Neu

- **Ämter und Mitglieder auf der Webseite (WordPress)**: Die Shortcodes `[kompanie_aemter]` und
  `[kompanie_mitglieder]` zeigen die Ämter mit Inhabern und Chronik bzw. die Mitgliederliste mit Foto und Dienstgrad,
  in den Farben der Kompanie und mit denselben öffentlichen Angaben wie die App. `[kompanie_aemter gruppe="…"]` zeigt
  nur die Ämter einer Gruppe. So steht alles nur noch an einer Stelle, in der App.
- **Neuer Bereich Listen (anfangs aus)**: Listen zum Ausdrucken, als PDF oder als CSV für Excel, z. B.
  Unterschriften-, Teilnehmer- oder Abhaklisten, unter [Verwaltung → Listen](app:verwaltung/listen) mit dem neuen Recht dafür. Titel und
  Spalten wählt man selbst: Angaben der Mitglieder (Name, Dienstgrad, Titel, Punkte …, jeweils nur, soweit man sie in
  der App sehen darf) oder leere Spalten zum Ausfüllen, auch mit Kästchen. „Mitglieder aktualisieren“ legt Zeilen für
  alle Mitglieder an und entfernt ausgeschiedene; eigene Zeilen kommen von Hand dazu. Der Ausdruck ist gestaltet wie
  die Tabellen der Kompanie, mit schräg gestellten Überschriften schmaler Spalten.
- **Mitgliederliste für alle (Bereich „Mitglieder“, anfangs aus)**: Liste aller Mitglieder und Anwärter mit Name,
  Foto, Dienstgrad und Titeln, mit Suche und Sortierung nach Vor- oder Nachname, ohne Punkte, Strafen oder Rollen.
  Darüber steht die Anzahl je Gruppe. Ein Tipp auf eine Person öffnet ihre Seite mit ihren Ämtern.
- **Neuer Bereich Ämter**: Gruppen, Ämter und Amtszeiten in Jahren mit einem oder mehreren Inhabern, als Konto oder
  freier Name. Die Chronik ist öffentlich und steht im Tab „Mitglieder“ als Ehrentafel. Pflege unter
  [Verwaltung → Ämter](app:verwaltung/aemter) mit dem neuen Recht dafür, mit CSV-Import für die Ersterfassung. Ein Amt kann einen Titel
  automatisch vergeben und wieder entziehen.
- **Ehemalige Mitglieder**: Wer ausscheidet, wird als ehemalig eingetragen statt gelöscht. Das Konto behält alle Daten,
  erscheint aber nicht mehr in Listen, Umfragen, Geburtstagen und Benachrichtigungen; in der eigenständigen Version ist
  die Anmeldung gesperrt. „Wieder aufnehmen“ stellt die Rollen wieder her. Ehemalige lassen sich aus einer Chronik
  (CSV, mit Vorschau) importieren und werden dabei mit gleichnamigen Einträgen in den Ämtern verknüpft. Die Liste steht
  unter [Verwaltung → Ehemalige](app:verwaltung/ehemalige).
- **Ehemalige in der Mitgliederliste**: Neuer Tab „Ehemalige“ rechts neben „Ämter“, für alle sichtbar wie die
  Mitgliederliste: Foto, Name, Dienstgrad und Titel, dazu nur „Gründungsmitglied“ und die Jahre von Eintritt und
  Ausscheiden, nie der Grund. In den Ämtern öffnet der Name einer ehemaligen Person ihre Seite.
- **Geburtstag und Eintritt auf der Seite eines Mitglieds**: Jedes Mitglied wählt unter _Konto_, ob sein Geburtstag
  und sein Eintrittsjahr auf seiner Seite in der Mitgliederliste stehen: nicht (Standard), nur für angemeldete
  Mitglieder oder öffentlich. Beim Geburtstag stehen Jahr und Alter nur mit „Alter anzeigen“. Das Eintrittsjahr trägt
  das Mitglied selbst oder die Verwaltung ein (_Mitglied → Eintritt_); beim Eintragen als ehemalig wird es als
  Eintritt vorgeschlagen.
- **Eigene Übersicht unter Meins**: Foto, Name, Rollen, Dienstgrad, Punkte und offene Strafen auf einen Blick, dazu die eigenen
  Titel als Kachel.
- **Mitgliedsfotos groß ansehen**: Ein Tipp auf ein Mitgliedsfoto zeigt es groß und scharf (auch bei hoher Pixeldichte).
- **Rollen per Ziehen ordnen**: Alle Rollen, auch Gast, Mitglied und Admin, lassen sich unter [Einstellungen → Rollen](app:einstellungen/rollen) per Ziehen
  sortieren, z. B. Anwärter zwischen Gast und Mitglied. Admins haben einen eigenen Punktefaktor.

### Geändert

- **Anwärter als eigene Rolle**: Anwärter ist keine feste Rolle mehr, sondern eine eigene Rolle mit zwei Einstellungen: „Beim Anlegen neuer Konten
  wählbar“ und „Als Mitglied aufnehmen“. Bestehende Installationen behalten ihre Anwärter mit denselben Rechten.
- **Dienstgrad für alle sichtbar, die die Mitgliederliste sehen**: Dienstgrad und Abzeichen stehen in der Mitgliederliste und den Mitgliedsdetails für alle, die die Liste sehen dürfen
  (bisher nur für die, die Dienstgrade verwalten).
- **Mitgliederliste und Mitgliedsdetails neu angeordnet**: Foto links, Dienstgrad rechts, Name und Titel mittig, größere
  Fotos und Abzeichen. Runde Fotos werden von oben zugeschnitten, damit der Kopf sichtbar bleibt.
- **Zähler je Gruppe in umgekehrter Reihenfolge der Rollen**: Zähler je Gruppe über der Mitgliederliste und in der Anwesenheit: in umgekehrter Reihenfolge der Rollen (von unten nach oben), mit Mehrzahl
  („Mitglieder 45“).
  Anwärter werden immer angezeigt und mitgezählt.
- **Gespeicherte Daten sofort, Aktualisierung im Hintergrund**: Die App zeigt gespeicherte Daten sofort und aktualisiert sie im Hintergrund, statt bei schwachem Netz bei
  „Lädt …“ stehen zu bleiben. Wechsel zwischen Unterseiten (Mitglied, Meins, Dokumente, Anwesenheit) ohne Neuladen.
- **Sortierung nach Eintritt**: Die Mitgliederliste der Verwaltung (wer Mitglieder anlegen darf), die Liste der
  Ehemaligen in der Verwaltung und die Mitgliederliste für alle (Tabs „Mitglieder“ und „Ehemalige“) lassen sich nach
  Eintritt sortieren, früheste oder neueste zuerst. Wer keinen Eintritt hat, steht am Ende, Gründungsmitglieder ohne
  Datum vorn. In der Mitgliederliste für alle zählt nur das Jahr, das eine Person auf ihrer Seite zeigt.
- **Eintritt mit Tag und Monat**: Den Eintritt aktiver Mitglieder kann man unter _Konto → Eintritt_ und im Mitglied
  unter _Eintritt_ jetzt als ganzes Datum (TT.MM.JJJJ) oder weiter nur als Jahr eintragen, wie bisher schon bei den
  Ehemaligen. Auf der Seite in der Mitgliederliste steht weiterhin nur das Jahr. Beim Eintragen als ehemalig übernimmt
  die App das ganze Datum.

### Behoben

- **Shortcode `[kompanie_aemter gruppe="…"]` erkennt typografische Anführungszeichen**: erkennt die Gruppe auch mit typografischen Anführungszeichen
  (z. B. `gruppe=„Kompanie“` aus Word oder dem Editor), auch bei Namen mit Leerzeichen.
- **RAW- und TIFF-Bilder in der Galerie**: Kamera-RAW- und TIFF-Bilder erscheinen auch, wenn der Server sie nicht lesen kann (eingebettete Vorschau
  oder Vorschaubild von Google Drive).
- **„ß“ in Titel-Abzeichen bleibt**: Titel-Abzeichen behalten ein „ß“ (keine automatischen Großbuchstaben mehr).
- **Rollen-Abzeichen in der Anwesenheit wie eingegeben**: Rollen-Abzeichen in der Anwesenheit erscheinen so, wie sie eingegeben wurden.

## [0.1.1] – 2026-10-21

### Neu

- **Foto für Mitglieder**: im eigenen Profil und beim Anlegen eines Mitglieds hochladen, ersetzen oder entfernen.
- **Mehr Filter in der Mitgliederliste der Verwaltung**: Gäste und Anwärter im Rollenfilter, zusätzlich Filter nach Titel.

### Geändert

- **Mitgliederliste der Verwaltung ohne Rollen**: Die Mitgliederliste der Verwaltung zeigt keine Rollen mehr je Person.

## [0.1.0] – 2026-10-21

### Neu

- **Erste Version der Kompanie-App**: eine installierbare Web-App (PWA) als WordPress-Plugin oder als eigenständige Version
  mit SQLite oder MySQL/MariaDB, mit Name, Logo, Farben und Bezeichnungen der eigenen Kompanie.
- **Bereiche einzeln einschalten**: Bereiche, die der Admin einzeln einschaltet: Termine, Kalender für Mitglieder (Google Kalender oder iCal), News,
  Galerie aus Google Drive, Punkte, Strafen, Dienstgrade mit Abzeichen, Titel (Ehrentitel und Ämter), Anwesenheit,
  Dokumente, Schwarzes Brett mit dringenden Nachrichten, Umfragen, Geburtstage und Inventar.
- **Eigene Rollen und Rechte**: Rollen frei anlegen und Rechte zuweisen, Punktefaktor je Rolle, Zusatzrollen, Rechte einzelner Personen zusätzlich
  geben oder entziehen, Vorschau der App als eine bestimmte Rolle.
- **Konten verwalten**: mehrere auf einmal anlegen, ändern, löschen, Benutzernamen nachträglich ändern.
- **Benachrichtigungen aufs Gerät**: Benachrichtigungen per Web Push für Mitglieder und Gäste.
- **Werkzeuge für Admins**: Zustand der App mit Ampel, Updates mit Zurückrollen, Vorabversionen zum Testen, Datensicherung,
  Wartungsmodus, Fehlerprotokoll, Statusmeldungen (nur mit Zustimmung) und „Fehler melden“.
- **Handbuch in der App**: Handbuch hinter „?“ auf jeder Seite, passend zu Rechten und Bereichen.
