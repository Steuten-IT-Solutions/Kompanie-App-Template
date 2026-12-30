---
titel: Bereiche
reihenfolge: 112
rechte: [manage_settings]
---
Hier legst du fest, welche Bereiche die App für alle hat, zum Beispiel {bereich.points}, {bereich.documents} oder {bereich.inventory}. Ausgeschaltete Bereiche verschwinden aus der App; ihre Daten bleiben erhalten.

![Die Seite Bereiche mit einem Schalter je Bereich](bild:admin-bereiche)

## So öffnest du die Seite
Tippe unten auf **Verwaltung**, dann auf **Einstellungen** und auf **Bereiche**.

## Was du hier siehst
Je Bereich ein Schalter mit seinem Namen und einem Satz, wofür er da ist: {bereich.events}, {bereich.calendar}, {bereich.news}, {bereich.gallery}, {bereich.points}, {bereich.penalties}, {bereich.ranks}, {bereich.titles}, {bereich.attendance}, {bereich.documents}, {bereich.board}, {bereich.polls}, {bereich.birthdays}, {bereich.inventory}, {bereich.directory}, {bereich.offices}, {bereich.lists}, {bereich.mail}, {bereich.companies}, {bereich.sponsors}, {bereich.pages} und **Passive**, in der eigenständigen Version außerdem **Webseite**.

Unter einem Schalter steht außerdem, falls nötig:
- **Braucht …**: Der Bereich lässt sich erst einschalten, wenn der genannte an ist. Das betrifft {bereich.polls}; sie brauchen das {bereich.board}. Die **Webseite** braucht {bereich.pages}.
- **Noch nicht eingerichtet.** mit **Jetzt einrichten**: Der Bereich ist an, aber noch nicht verbunden (bei {bereich.calendar}, {bereich.gallery} und {bereich.news}; bei {bereich.mail} fehlt der Mailversand unter **E-Mail**). **Jetzt einrichten** öffnet die passende Seite der Einstellungen.
- **Nicht gebucht.**: Der Bereich gehört nicht zu eurem Angebot und lässt sich nicht einschalten. Daneben steht, an wen ihr euch zum Dazubuchen wendet. Das kann nur die **Webseite** betreffen.

## So gehst du vor
### Einen Bereich einschalten
1. Tippe auf den Schalter des Bereichs.
2. Die App speichert sofort und meldet „… eingeschaltet“. Der Bereich erscheint gleich für alle, die ihn sehen dürfen.

### Einen Bereich ausschalten
1. Tippe auf den Schalter des Bereichs.
2. Bestätige die Rückfrage. Der Bereich verschwindet für alle aus der App.

## Gut zu wissen
- Ausgeschaltete Bereiche behalten ihre Daten. Schaltest du sie wieder ein, ist alles wieder da.
- {bereich.calendar}, {bereich.gallery}, {bereich.news} und {bereich.mail} erscheinen für die anderen erst, wenn sie auch eingerichtet sind ({bereich.mail}: Mailversand unter **E-Mail**).
- Bereiche mit eigenen Aufgaben bringen beim Einschalten eine Rolle mit, zum Beispiel „{bereich.points} verwalten“. Gibt es schon eine Rolle mit diesem Namen, legt die App keine zweite an. Schaltest du den Bereich aus und hat niemand die Rolle, verschwindet sie wieder. {bereich.calendar}, {bereich.birthdays} und {bereich.directory} bringen keine eigene Rolle mit, {bereich.news} nur mit der Quelle **In der App schreiben** oder, mit WordPress, **Beiträge dieser WordPress-Seite** („{bereich.news} verwalten“, siehe [{bereich.news} einrichten](seite:admin-neuigkeiten)). Mehr unter [Rollen](seite:admin-rollen-und-mitglieder).
- Schaltest du einen Bereich mit eigenen Benachrichtigungen ein (z. B. {bereich.board}, {bereich.polls}, {bereich.birthdays} oder {bereich.news}), bekommen Geräte, die schon für Benachrichtigungen angemeldet sind, diese Benachrichtigungen dazu. Wer eine Art selbst abgeschaltet hat, bekommt sie nicht wieder.
- Habt ihr nur die Webseite gebucht, stehen hier nur die Bereiche, die auf ihr erscheinen können: {bereich.events}, {bereich.news}, {bereich.gallery}, {bereich.sponsors}, {bereich.pages} und die **Webseite**. Ihr findet sie dann als Kacheln in der **Verwaltung**.
- Mit WordPress kannst du die Bereiche auch im WordPress-Backend auf der Seite der App ein- und ausschalten.

## Siehe auch
- [Einrichtungsassistent](seite:admin-einrichtung)
- [Einstellungen](seite:admin-einstellungen)
