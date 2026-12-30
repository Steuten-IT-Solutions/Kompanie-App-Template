---
titel: Webseite verwalten
reihenfolge: 58
rechte: [manage_website]
bereiche: [website]
variante: standalone
---
Hier richtest du die Webseite für Besucher ein. Sie liegt unter der Adresse eures Webspace, zum Beispiel `eure-webseite.de`, während die App im Ordner darunter bleibt, zum Beispiel `eure-webseite.de/app/`. Die Webseite braucht keine Anmeldung, setzt keine Cookies und lädt nichts von fremden Servern. Sie besteht aus euren eigenen Seiten aus {bereich.pages}, die für alle sichtbar sind: eine als Startseite, die anderen mit eigener Adresse und, wenn ihr wollt, im Menü. Dazu können eure Neuigkeiten und öffentlichen Termine kommen.

## So öffnest du die Seite
Tippe unten auf **Verwaltung**, dann auf **Einrichtungen** und auf den Knopf **Webseite**. Mit **‹ Einrichtungen** kommst du zurück.

Den Knopf gibt es, sobald unter **Einstellungen → Bereiche** der Bereich **Webseite** an ist. Er braucht den Bereich {bereich.pages}.

## Was du hier siehst
- **Adresse**: ob die Einstiegsdatei schon da ist und unter welcher Adresse die Webseite erreichbar ist. Je nach Lage gibt es dazu den Knopf **Einstiegsdatei anlegen** oder **Webseite öffnen**.
- **Startseite**: welche Seite Besucher zuerst sehen, und das **Kopfbild** darüber.
- **Impressum und Datenschutz**: welche Seiten das sind, oder dass der Link aus den Einstellungen gilt. Fehlt etwas, steht es hier in Rot.
- **Kontaktformular**: an welche E-Mail-Adresse Nachrichten von Besuchern gehen.
- **Weitere Sprachen**: ob die Webseite auch auf Englisch online ist oder was dafür noch fehlt. Den Abschnitt gibt es nur, wenn unter **Einstellungen → Sprachen** eine weitere Sprache an ist.
- **Seiten und Menü**: alle Seiten der Webseite in der Reihenfolge des Menüs, jede mit ihrer **Adresse** und den Häkchen **Im Menü** und **In Suchmaschinen**. Schilder zeigen, welche die Startseite, das Impressum und die Datenschutzerklärung ist.
- Ganz unten **Speichern** für alles zusammen.

## So gehst du vor
### Die Einstiegsdatei anlegen
Die Einstiegsdatei ist eine kleine Datei `index.php` im Ordner über der App. Sie bindet nur die App ein und ändert sich mit Updates nicht.
1. Tippe unter **Adresse** auf **Einstiegsdatei anlegen**.
2. Die App meldet „Einstiegsdatei angelegt“. Danach steht dort die Adresse der Webseite und der Knopf **Webseite öffnen**.

Liegt in diesem Ordner schon eine andere Startseite, zum Beispiel eure bisherige Webseite, ersetzt die App sie nie. Sie nennt dann die Datei. Soll die neue Webseite die alte ablösen, sichere die alte Datei beim Hoster, benenne sie um oder lösche sie, und tippe danach auf **Einstiegsdatei anlegen**.

Darf die App im Ordner keine Dateien anlegen, zeigt sie den Inhalt der Datei. Lege dann im Dateimanager des Hosters im Ordner über der App eine Datei `index.php` mit genau diesem Inhalt an.

### Impressum und Datenschutz angeben
Bevor eure Webseite online geht, braucht sie ein Impressum und eine Datenschutzerklärung. Bis beides da ist, sehen Besucher nur einen kurzen Hinweis mit dem Weg zur App. Für jedes der beiden habt ihr die Wahl:
- Wähle unter **Impressum und Datenschutz** eine eurer Seiten, die für alle sichtbar ist, oder
- lass **Link aus den Einstellungen** stehen. Dann gilt die Adresse aus **Einstellungen → Impressum und Datenschutz**.

Tippe danach unten auf **Speichern**. Die gewählten Seiten sind sofort erreichbar, auch wenn das andere noch fehlt. Ob der Inhalt rechtlich reicht, prüft die App nicht.

### Die Startseite wählen
1. Lege unter **Verwaltung → Einrichtungen → {bereich.pages}** eine Seite an und wähle bei **Für wen?** **Alle, auch ohne Anmeldung**. Dafür brauchst du das Recht, {bereich.pages} zu pflegen.
2. Wähle hier unter **Startseite** bei **Seite** diese Seite.
3. Tippe unten auf **Speichern**.

### Ein Kopfbild zeigen
1. Tippe unter **Startseite** bei **Kopfbild** auf **Bild wählen** und wähle ein Bild (JPG, PNG oder WebP), am besten im Querformat.
2. Tippe unten auf **Speichern**.

Das Bild steht über die ganze Breite oben auf der Startseite, auf anderen Seiten nicht. Je nach Bildschirm ist oben und unten oder an den Seiten etwas abgeschnitten; Wichtiges gehört in die Mitte. Mit **Bild ersetzen** tauschst du es aus, mit **Bild entfernen** nimmst du es weg.

### Weitere Seiten und das Menü einrichten
1. Wähle unter **Seiten und Menü** bei **Seite hinzufügen** eine Seite. Zur Auswahl stehen alle, die veröffentlicht, für alle sichtbar und noch nicht auf der Webseite sind.
2. Trage bei **Adresse** ein, wie die Seite heißen soll, zum Beispiel `geschichte` für `eure-webseite.de/geschichte`. Erlaubt sind Kleinbuchstaben ohne Umlaute, Ziffern und Bindestriche. Lässt du das Feld leer, macht die App die Adresse aus dem Titel, aus „Über uns“ also `ueber-uns`.
3. Setze das Häkchen **Im Menü**, wenn die Seite oben im Menü stehen soll. Ohne Häkchen erreicht man sie über ihre Adresse oder einen **Knopf mit Link** auf einer anderen Seite.
4. Ziehe die Seiten am Griff links in die Reihenfolge, die das Menü haben soll.
5. Tippe unten auf **Speichern**.

Mit dem Mülleimer nimmst du eine Seite von der Webseite. In der App bleibt sie. Startseite, Impressum und Datenschutz lassen sich nicht wegnehmen, solange sie oben gewählt sind.

### Neuigkeiten und Termine auf der Webseite zeigen
1. Wähle unter **Seiten und Menü** bei **Seite hinzufügen** **Aktuelles (Liste der Neuigkeiten)** oder **Termine (Liste der öffentlichen Termine)**.
2. Stelle Adresse, Häkchen und Reihenfolge ein wie bei jeder anderen Seite. Ohne eigene Eingabe heißen sie `/aktuelles` und `/termine`.
3. Tippe unten auf **Speichern**.

Beide Listen halten sich von selbst aktuell. **Aktuelles** zeigt die Beiträge aus {bereich.news}, die neuesten zuerst, zehn je Seite. **Termine** zeigt die kommenden Termine aus {bereich.events}. Jeder Beitrag und jeder Termin hat eine eigene Seite mit eigener Adresse, die ihr verschicken könnt. Auf der Seite eines Termins stehen Zeit, Ort mit Karte, Beschreibung und Anhänge; mit **In den Kalender eintragen** übernehmen Besucher ihn in ihren eigenen Kalender.

Besucher sehen dort nur, was auch Gäste in der App sehen. Interne Termine und Blöcke nur für Mitglieder fehlen. Dürfen Gäste {bereich.news} oder {bereich.events} nicht sehen oder ist der Bereich aus, steht er nicht zur Auswahl. Ändert sich das später, verschwindet die Seite von der Webseite, und hier steht ein Hinweis.

Für die Startseite gibt es in {bereich.pages} die Blöcke **Neueste Beiträge** und **Nächste Termine**.

### Alben auf der Webseite zeigen
Der Block **Album** in {bereich.pages} zeigt einige Bilder eines Albums. Tippen Besucher darauf, öffnet sich das Album auf der Webseite, mit allen öffentlichen Bildern und Videos. Interne Bilder sehen sie nie; ein Album nur mit internen Bildern gibt es dort nicht.

Sollen Besucher alle Alben finden, wähle unter **Seite hinzufügen** **Galerie (Alben mit öffentlichen Bildern)**. Die Seite zeigt alle Alben mit öffentlichen Bildern, nach Jahren geordnet. Ohne eigene Eingabe heißt sie `/galerie`.

Auf Bildern sind oft Personen zu sehen. Deshalb bitten die Galerie und ihre Alben Suchmaschinen von selbst, sie nicht aufzunehmen. Mit dem Häkchen **In Suchmaschinen** an der Galerie änderst du das. Nimm nur Bilder als öffentlich auf, die ihr veröffentlichen dürft.

### Ein Kontaktformular anbieten
Über das Kontaktformular schreiben Besucher euch direkt, ohne dass eure E-Mail-Adresse auf der Webseite steht. Es braucht den Mailversand: Ist er noch nicht eingerichtet, steht hier ein Hinweis auf **Einstellungen → E-Mail**.
1. Trage unter **Kontaktformular** bei **Nachrichten gehen an** die Adresse ein, die ihr regelmäßig lest.
2. Wähle unter **Seiten und Menü** bei **Seite hinzufügen** **Kontakt (Kontaktformular)**. Ohne eigene Eingabe heißt die Seite `/kontakt`.
3. Tippe unten auf **Speichern**.
4. Nennt das Kontaktformular in eurer Datenschutzerklärung: Name, E-Mail-Adresse und Nachricht gehen per E-Mail an euch. Gegen Missbrauch zählt die App außerdem die Nachrichten je Absender und Stunde. Dafür speichert sie kurz einen Wert, den sie aus der IP-Adresse berechnet, nicht die IP-Adresse selbst.
5. Öffne die Seite und schicke euch selbst eine Nachricht. So siehst du, ob sie ankommt.

Die Nachricht kommt als E-Mail vom Absender der App. Antwortest du darauf, geht die Antwort an den Besucher. Ob dessen Adresse stimmt, prüft die App nicht. Sie speichert die Nachricht auch nicht; sie steht nur in eurem Postfach.

Gegen Spam nimmt das Formular nur Nachrichten mit höchstens zwei Links an, je Absender fünf in der Stunde und insgesamt 100 am Tag. Ganz verhindern lässt sich Spam damit nicht.

### Seiten aus Suchmaschinen heraushalten
Mit dem Häkchen **In Suchmaschinen** erlaubst du Suchmaschinen wie Google, eine Seite aufzunehmen. Ohne Häkchen bittet die Seite sie, das nicht zu tun. Das wirkt erst, wenn die Suchmaschine die Seite wieder besucht, und nur, wenn sie sich daran hält; lesen kann die Seite weiter jeder. Seiten mit dem Block **Ansprechpartner** haben das Häkchen von selbst nicht, weil dort Personen stehen. Willst du eine solche Seite trotzdem in Suchmaschinen, setze es.

### Die Webseite auf Englisch anbieten
1. Schalte unter **Einstellungen → Sprachen** **English** ein.
2. Übersetze dort im Abschnitt **Übersetzungen** unter **{bereich.pages}** den Titel und die Texte der Startseite, des Impressums und der Datenschutzerklärung. Gilt für Impressum oder Datenschutz der Link aus den Einstellungen, zählt er auch für die englische Webseite.
3. Übersetze die anderen Seiten, die Besucher auf Englisch lesen sollen.

Beides braucht das Recht für die Einstellungen; ohne es siehst du hier unter **Weitere Sprachen**, was noch fehlt.

Eine Seite gibt es auf Englisch, sobald ihr Titel übersetzt ist, auch wenn der englische Titel gleich lautet. Übersetze deshalb zuerst die Texte oder alles zusammen: Was noch fehlt, sehen Besucher auf Deutsch, mit einem Hinweis oben auf der Seite. Seiten ohne englischen Titel fehlen im englischen Menü; ein Knopf mit Link führt dann zur deutschen Seite.

Sobald Startseite, Impressum und Datenschutzerklärung da sind, geht die englische Webseite von selbst online, zum Beispiel unter `eure-webseite.de/en`. In der Kopfzeile jeder Seite steht dann der Wechsel zwischen **Deutsch** und **English**. Die englische Adresse macht die App aus dem englischen Titel, aus „About us“ also `/en/about-us`. Unter **Seiten und Menü** kannst du sie bei **Adresse auf Englisch** ändern.

### Kurze Adressen einrichten
Kurze Adressen wie `eure-webseite.de/geschichte` brauchen Regeln für den Webserver. Mit der Einstiegsdatei richtet die App sie von selbst ein und prüft, ob sie wirken. Geht das nicht, haben die Seiten Adressen wie `eure-webseite.de/?page=geschichte`; das klappt auf jedem Server. Unter **Adresse** steht dann ein Hinweis mit dem Knopf **Kurze Adressen prüfen**.

Gibt es im Ordner über der App schon eine Datei `.htaccess`, ändert die App sie nie. Klappe dann **Kurze Adressen von Hand einrichten** auf, trage die gezeigten Zeilen im Dateimanager des Hosters in die Datei ein und tippe auf **Kurze Adressen prüfen**.

## Gut zu wissen
- Besucher sehen zuerst die Sprache der Adresse, die sie aufrufen. Die Webseite leitet niemanden nach der Sprache des Browsers um.
- Die Webseite zeigt die Seiten so, wie Gäste sie in der App sehen. Blöcke nur für Mitglieder fehlen dort, ebenso Umfragen.
- Entwürfe stehen nie auf der Webseite. Soll eine Seite nur dort stehen und nicht in der App, wähle beim Bearbeiten unter {bereich.pages} bei **Wo steht die Seite?** **Nur auf der Webseite**.
- Änderst du eine Seite unter {bereich.pages}, zeigt die Webseite die Änderung sofort.
- Stellst du die Startseite auf **Nur Mitglieder** oder löschst du sie, zeigt die Webseite nur noch einen kurzen Hinweis mit dem Weg zur App. Hier steht dann, dass du eine andere Seite wählen sollst.
- Stellst du eine andere Seite der Webseite auf **Nur Mitglieder** oder ziehst du sie zurück, verschwindet sie von der Webseite und aus dem Menü. Hier steht sie weiter in der Liste, mit einem Hinweis. Eine gelöschte Seite fällt von selbst heraus.
- Ein **Knopf mit Link** zu einer eigenen Seite, zum Beispiel `#/seiten/3`, führt auf der Webseite zur Adresse dieser Seite, wenn sie dort steht, sonst in die App.
- Kommen die Beiträge in {bereich.news} von einer anderen Webseite oder aus einem Feed, zeigt **Aktuelles** nur die Liste ohne Bilder. Jeder Eintrag führt dann zum Original.
- Entfernst du die Adresse für das Kontaktformular oder ist der Mailversand nicht mehr eingerichtet, fehlt die Seite auf der Webseite. Hier steht dann ein Hinweis.
- Auf der englischen Webseite heißen die Listen **News** und **Events**. Was dort nicht übersetzt ist, erscheint auf Deutsch, auf der eigenen Seite mit einem Hinweis.
- Ändert sich der Titel eines Beitrags oder Termins, leitet die alte Adresse zur neuen weiter. Die Seite eines vergangenen Termins bleibt erreichbar, mit einem Hinweis; in der Liste steht er nicht mehr.
- Knöpfe zu `#/news` und `#/termine` führen auf der Webseite zu diesen Listen, wenn sie dort stehen, sonst in die App.
- Änderst du die Adresse einer Seite, gilt die alte nicht mehr. Links von außen gehen dann ins Leere.
- Seiten mit dem Block **Ansprechpartner** zeigen Personen. Suchmaschinen sollen sie deshalb von selbst nicht aufnehmen, siehe oben.
- Im Fuß jeder Seite stehen Impressum, Datenschutz und der Weg zur App.
- Ist der Bereich **Webseite** aus, leitet die Adresse der Webseite zur App weiter.
- Habt ihr nur die Webseite gebucht, ohne die App, fehlt der Weg zur App überall, auch im Hinweis vor dem Start. Knöpfe und Links, die sonst in die App führen, lässt die Webseite weg. Ihr pflegt sie weiter hier; die Adresse der Verwaltung kennt nur, wem ihr sie gebt.
- Die **Statusseite** unter **Einstellungen** zeigt, ob die Webseite erreichbar ist, ob Impressum und Datenschutzerklärung da sind und ob sie eine Startseite hat. Einmal am Tag prüft die App dabei, ob die kurzen Adressen noch gehen.
- Die Webseite gibt es nur in der eigenständigen Version. Unter WordPress pflegt ihr eure Seiten weiter in WordPress.
