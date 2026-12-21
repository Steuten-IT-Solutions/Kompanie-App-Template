---
titel: "{bereich.events} mit Kalender"
reihenfolge: 31
rechte: [calendar]
bereiche: [calendar]
---
Bist du angemeldet, siehst du unter **{bereich.events}** alle kommenden Termine aus dem Kalender der {kompanie.name}, auch die internen, nach Monaten geordnet. Du kannst einen Termin in deinen eigenen Kalender übernehmen.

![Termine aus dem Kalender der Kompanie, oben die anstehenden Geburtstage](bild:kalender)

## So öffnest du die Seite
Tippe unten auf **{bereich.events}**. Meist ist das auch die Startseite der App.

## Was du hier siehst
- **Anstehende {bereich.birthdays}** (oben, nur für {rolle.member} und nur, wenn die {kompanie.name} {bereich.birthdays} nutzt): wer heute oder in den nächsten Tagen Geburtstag hat (wie viele Tage vorher, legt ein {rolle.admin} fest; anfangs 7).
- **Kalender abonnieren**: die Termine in deinem eigenen Kalender (Google, Apple, Outlook) abonnieren, siehe [Kalender abonnieren](seite:kalender-abonnieren).
- **Internen Kalender verwalten**: nur, wenn die {kompanie.name} ihren Kalender in der App pflegt und du das darfst.
- **Öffentliche Termine verwalten**: nur, wenn du öffentliche Termine pflegen darfst.
- **Monatsüberschrift**: z. B. „Oktober 2026“; darunter die Termine dieses Monats.
- **Termin**: links das Datum, rechts Titel, Wochentag und Uhrzeit und, falls angegeben, der Ort. Liegt der Termin nicht im laufenden Jahr, steht auch das Jahr dabei. Steht keine Uhrzeit dabei, dauert der Termin den ganzen Tag. Hat der Termin eine Terminart, z. B. **Versammlung**, steht sie als kleines Schild neben dem Titel, bei mehreren Arten je ein Schild.
- **Zusagen** und **Absagen** unter dem Termin, mit der Zahl der Zusagen und Absagen: siehe [Bei Terminen zu- und absagen](seite:zu-und-absagen).

## So gehst du vor
### Einen Termin ansehen
1. Tippe auf den Termin. Er klappt auf und zeigt unter einer dünnen Linie die Beschreibung, falls es eine gibt.
2. Hat der Termin Anhänge, z. B. eine Tagesordnung, stehen sie mit 📎 unter der Beschreibung. Tippe darauf: PDFs, Bilder und Google Docs oder Tabellen (als PDF) öffnen sich in der App, andere Dateien lädst du mit **Herunterladen** herunter. Auch unter einem geöffneten PDF oder Bild steht **Herunterladen**, damit speicherst du die Datei auf deinem Gerät. Einmal geöffnet, steht **offline verfügbar** dabei, und du kannst sie auch ohne Verbindung öffnen.
3. Darunter stehen die Knöpfe nebeneinander, jeweils mit Symbol und kurzem Wort. Tippe auf **Kalender**, um den Termin in deinen eigenen Kalender zu übernehmen: Die App lädt eine Kalenderdatei herunter. Öffne sie, und dein Handy oder Computer bietet die Übernahme an.
4. Ist ein Ort angegeben, zeigt **Karte** ihn in der Karten-App: Auf Android wählst du die App aus (z. B. Google Maps oder Waze), auf iPhone und Mac öffnet sich Apple Karten, am PC Google Maps.
5. Tippe noch einmal auf den Termin, um ihn wieder zuzuklappen.

![Aufgeklappter Termin mit Beschreibung und den Knöpfen „Kalender“ und „Karte“](bild:kalender-termin)

Hast du zu- oder abgesagt, steht im aufgeklappten Termin zusätzlich der Kasten **Deine Zusage** bzw. **Deine Absage**, siehe [Bei Terminen zu- und absagen](seite:zu-und-absagen). Wer Termine pflegt, findet ganz unten **Termin einstellen** mit den Terminarten und den Plätzen.

## Gut zu wissen
- Die Termine kommen aus dem internen Kalender der {kompanie.name}, bis etwa ein Jahr im Voraus. Den pflegt die {kompanie.name} direkt in der App oder z. B. in einem Google Kalender. Termine, die in einem solchen Kalender als privat markiert oder abgesagt sind, erscheinen nicht.
- Anhänge gibt es, wenn die {kompanie.name} ihren Kalender in der App pflegt und dort Dateien an Termine hängt, oder wenn sie ihn in Google Kalender pflegt und dort Dateien an Termine hängt. Lässt sich eine Datei grundsätzlich nicht über die App öffnen (z. B. ein Google-Formular), führt ein Tipp auf den Anhang zu Google; dafür brauchst du dort eine Freigabe. Dateien über 20 MB (bei Google Docs über 10 MB) kann die App nicht öffnen.
- Kommt der Kalender von außen (z. B. aus Google Kalender), erscheinen neue oder geänderte Termine nicht sofort, sondern nach kurzer Zeit. In der App gepflegte Termine erscheinen sofort.
- Die öffentlichen Termine, die Gäste ohne Anmeldung sehen, stehen hier nicht zusätzlich. Du siehst sie nur, wenn sie auch im internen Kalender der {kompanie.name} eingetragen sind.
- Diese Ansicht haben angemeldete {rolle.member} und Personen mit Zugang zum internen Kalender (z. B. Anwärter). Gäste ohne Anmeldung sehen unter **{bereich.events}** nur die öffentlichen Termine.
- Läuft die App über eine WordPress-Webseite, zeigt der Shortcode `[kompanie_kalender]` diese Termine auch auf einer Seite der Webseite, aber nur für angemeldete Personen mit Zugang zum internen Kalender.
- Über neue und geänderte Termine und mit einer Erinnerung am Vortag kann dich die App benachrichtigen, siehe [Benachrichtigungen](seite:benachrichtigungen).

## Siehe auch
- [Kalender abonnieren](seite:kalender-abonnieren)
- [Bei Terminen zu- und absagen](seite:zu-und-absagen)
- [Benachrichtigungen](seite:benachrichtigungen)
- [Die App im Überblick](seite:app-ueberblick)
