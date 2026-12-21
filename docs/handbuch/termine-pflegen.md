---
titel: Öffentliche Termine verwalten
reihenfolge: 60
rechte: [manage_events]
bereiche: [events]
---
Hier legst du die öffentlichen Termine der {kompanie.name} an, änderst und löschst sie. Diese Termine sieht jeder in der App, auch ohne Anmeldung.

![Öffentliche Termine verwalten mit dem Knopf zum Anlegen und der Liste der kommenden Termine](bild:termine-pflegen)

## So öffnest du die Seite
Tippe unten auf **{bereich.events}** und dann oben auf **Öffentliche Termine verwalten**.

## Was du hier siehst
- **‹ Zu den Terminen**: zurück zu **{bereich.events}**.
- **+ Öffentlichen Termin anlegen**: öffnet das Formular für einen neuen Termin.
- **Kommend und öffentlich**: alle kommenden Termine mit Datum, Uhrzeit und Ort, jeder mit den runden Symbolen **Bearbeiten** (Stift) und **Löschen** (Mülleimer).

## So gehst du vor
### Einen Termin anlegen
1. Tippe auf **+ Öffentlichen Termin anlegen**.
2. Trage **Titel** und **Datum** ein. Beides ist Pflicht.
3. Dauert der Termin mehrere Tage, trage unter **Bis (optional)** den letzten Tag ein.
4. Trage bei Bedarf **Beginn (optional)** und **Ende (optional)** ein. Ohne Uhrzeit gilt der Termin als ganztägig. Ein Ende braucht auch einen Beginn.
5. Ergänze **Ort**, **Beschreibung** und einen **Link (optional)**, wenn du magst. Der Link muss mit http:// oder https:// beginnen.
6. Willst du Dateien zum Termin hinterlegen, z. B. einen Flyer oder eine Anfahrtsbeschreibung, tippe unter **Anhänge** auf **Datei anhängen** und wähle eine oder mehrere Dateien aus. Mit **×** nimmst du eine Datei wieder heraus.
7. Liegt das Dokument schon unter **{bereich.documents}**, tippe unter **{bereich.documents}** auf **Dokument wählen**, hake die Dokumente an und tippe auf **Übernehmen**. Mit **×** nimmst du eins wieder heraus. Das Feld gibt es nur, wenn du selbst {bereich.documents} sehen darfst.
8. Tippe auf **Speichern**. Es erscheint „Termin angelegt“.

![Ausgefülltes Formular „Neuer öffentlicher Termin“](bild:termine-pflegen-formular)

### Einen Termin ändern
1. Tippe beim Termin auf **Bearbeiten**. Oben öffnet sich das Formular **Termin bearbeiten**.
2. Ändere die Angaben. Unter **Anhänge** fügst du Dateien hinzu, unter **{bereich.documents}** verknüpfte Dokumente; mit **×** nimmst du sie heraus.
3. Tippe auf **Speichern**. Mit **Abbrechen** bleibt alles, wie es war, auch bei den Dateien.

### Einen Termin auch auf Englisch eintragen
Hat der Admin unter **Einstellungen → Sprachen** Englisch eingeschaltet, trägt ein Admin Titel, Ort und Beschreibung auf Englisch dort im Abschnitt **Übersetzungen** in der Gruppe **Kommende Termine** ein. Im Formular steht dazu nur ein Hinweis mit Link dorthin. Die Gruppe zeigt Termine ab heute; vergangene fallen weg.

Wer die App auf Englisch nutzt, sieht den Termin in dieser Fassung, auch in der Benachrichtigung. Was leer bleibt, erscheint auf Deutsch, mit dem Hinweis *Teilweise nur auf Deutsch verfügbar* beim aufgeklappten Termin. Datum, Uhrzeit und Link gelten für alle Sprachen. Hier im Formular bearbeitest du immer die deutsche Fassung, auch wenn du die App selbst auf Englisch benutzt.

### Einen Termin löschen
1. Tippe beim Termin auf **Löschen**.
2. Bestätige die Rückfrage. Der Termin ist sofort weg.

## Gut zu wissen
- Ein verknüpftes Dokument wird damit öffentlich: Am Termin kann es jeder öffnen, der den Termin sieht, auch ohne Anmeldung, auch wenn es unter **{bereich.documents}** nur intern oder eingeschränkt ist. Davor warnt das Formular mit **Wird öffentlich**, sobald du ein Dokument wählst. Die App zeigt es im Termin vor den angehängten Dateien. Änderst du das Dokument unter **{bereich.documents}** (neue Fassung), zeigt der Termin gleich die neue Fassung. Löschst du es dort, verschwindet es auch am Termin.
- Vergangene Termine verschwinden von selbst aus der Liste.
- Die Dateien eines öffentlichen Termins sieht jeder, der den Termin sieht, auch ohne Anmeldung. Häng hier also nur an, was öffentlich sein darf; Internes gehört an einen Termin im internen Kalender. Erlaubt ist jede Datei bis 20 MB (weniger, wenn der Server kleinere Dateien annimmt). Löschst du den Termin, sind auch seine Dateien weg. Für Dateien gibt es keine Benachrichtigung. Auf der Webseite erscheinen die Dateien nicht, nur in der App.
- Nutzt die {kompanie.name} auch ihren internen Kalender, sehen angemeldete {rolle.member} und Personen mit dem internen Kalender (z. B. Anwärter) unter **{bereich.events}** stattdessen diesen Kalender. Trag öffentliche Termine, die auch sie sehen sollen, deshalb zusätzlich dort ein. Die internen Termine kommen nicht von hier, sondern aus diesem Kalender.
- Wer Benachrichtigungen für {bereich.events} eingeschaltet hat und die öffentlichen Termine sieht (z. B. Gäste), bekommt bei einem neuen Termin „{bereich.events}: neu“. Änderst du später Datum, Uhrzeit oder Ort, kommt „{bereich.events}: geändert“. Änderungen nur am Titel oder an der Beschreibung lösen keine Benachrichtigung aus, und für vergangene Termine kommt nichts.

> **Für Fortgeschrittene:** Läuft die App über eine WordPress-Webseite, zeigt der Shortcode `[kompanie_termine]` die öffentlichen Termine auch auf der Webseite.

## Siehe auch
- [{bereich.events}](seite:termine-und-kalender)
- [Benachrichtigungen](seite:benachrichtigungen)
