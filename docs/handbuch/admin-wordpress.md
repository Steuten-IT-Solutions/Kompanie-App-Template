---
titel: Webseite mit WordPress verbinden
reihenfolge: 102
rechte: [manage_settings]
variante: standalone
---

Hat euer Verein eine Webseite mit WordPress, verbindest du sie hier mit der App. Dafür gibt es ein kleines Plugin, also eine Erweiterung von WordPress. Danach melden sich alle mit ihrem Benutzer der Webseite an, auch in der App, und die Webseite kann Inhalte der App zeigen.

## So öffnest du die Seite

Tippe unten auf **Verwaltung**, dann auf **Einstellungen** und auf **WordPress**.

## Was du brauchst

- WordPress ab Version 6.2 und PHP ab Version 8.1.
- Ein Konto als {rolle.admin} in der App und eines als Administrator der Webseite. Nur {rolle.admin}s können verbinden und lösen.

## So gehst du vor

### App und Webseite verbinden

1. Tippe auf **Plugin „Kompanie-Verbindung“ herunterladen**. Entpacke die Datei nicht.
2. Öffne in WordPress **Plugins → Neues Plugin hinzufügen → Plugin hochladen**, wähle die Datei, klicke auf **Jetzt installieren** und dann auf **Aktivieren**.
3. Tippe in der App auf **Code erstellen** und dann auf **Code kopieren**. Der Code gilt 30 Minuten und nur einmal. Gib ihn niemandem.
4. Füge ihn in WordPress unter **Einstellungen → Kompanie-Verbindung** ein und klicke auf **Verbinden**.

WordPress überträgt danach alle Benutzer in die App. Wer schon ein Konto in der App hat, behält es, wenn Benutzername **und** E-Mail-Adresse gleich sind. Gehört ein Benutzername in der App zu einer anderen Person, nennt das Plugin ihn und überträgt ihn nicht.

### Inhalte der App auf der Webseite zeigen

Schreibe diese Kurzbefehle (Shortcodes) in den Text einer Seite von WordPress:

- `[kompanie_termine]`: die öffentlichen {bereich.events}
- `[kompanie_kalender]`: der interne {bereich.calendar}, nur für angemeldete Personen, die ihn auch in der App sehen. Mit `[kompanie_kalender anzahl="10"]` begrenzt du die Zahl der Termine.
- `[kompanie_galerie]`: die {bereich.gallery}
- `[kompanie_aemter]`: die {bereich.offices}
- `[kompanie_mitglieder]`: die {bereich.directory} als Bildergalerie

### Die Verbindung lösen

1. Tippe in der App auf **Verbindung lösen** und bestätige die Rückfrage.
2. Die App meldet danach wieder selbst an. Alle Konten bleiben. Wer in der App noch kein eigenes Passwort hat, setzt eines über **Passwort vergessen** oder bekommt eines von einem {rolle.admin}. Kläre das vorher, auch für dich selbst.

## Gut zu wissen

- **Konten:** Neue Benutzer, Namen, E-Mail-Adressen und Passwörter gleichen App und Webseite von selbst ab. Löschst du einen Benutzer in WordPress, löscht die App seine Daten.
- **Konten nur in der App:** Wer keinen Benutzer auf der Webseite hat, kann sich nicht anmelden, solange beide verbunden sind.
- **{rolle.admin}s:** {rolle.admin} in der App ist, wer Administrator der Webseite ist. Die Rolle anderer Personen wählst du in der App oder im WordPress-Benutzerprofil unter **Rolle in der App**.
- **{bereich.news}:** Hatte die App noch keine Quelle, kommen die {bereich.news} nach dem Verbinden aus den Beiträgen der Webseite. Wer **{bereich.news} schreiben** darf, öffnet aus der App den Editor von WordPress. Ändern kannst du das unter [{bereich.news} einrichten](seite:admin-neuigkeiten).
- **Einstellungen:** In WordPress findest du unter **Einstellungen → Kompanie-Verbindung** auch Wartungsmodus, Bereiche, {bereich.calendar} und {bereich.gallery} der App.
- **Updates:** Das Plugin kommt mit der App. Nach einem Update der App bietet WordPress die passende Version unter **Plugins** an.
- **App nicht erreichbar:** Die Webseite läuft weiter und zeigt bis zu einen Tag lang die zuletzt geladenen öffentlichen Inhalte.

## Siehe auch

- [Einstellungen](seite:admin-einstellungen)
- [Rollen](seite:admin-rollen-und-mitglieder)
