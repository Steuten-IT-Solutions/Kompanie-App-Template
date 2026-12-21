---
titel: "{bereich.documents} verwalten"
reihenfolge: 62
rechte: [member, manage_documents]
bereiche: [documents]
---
Auf dieser Seite stellst du {bereich.documents} für die {rolle.member} bereit: Du lädst Dateien hoch, änderst Titel, Kategorie und Sichtbarkeit, ersetzt eine Datei durch eine neue Fassung und legst Kategorien an.

![Die Seite {bereich.documents} verwalten mit dem Formular Dokument hochladen](bild:dokumente-pflegen)

## So öffnest du die Seite
Tippe unten auf **Intern**, dann auf **{bereich.documents}** und oben auf **{bereich.documents} verwalten**. Den Knopf sieht nur, wer {bereich.documents} pflegen darf (z. B. mit der Rolle „{bereich.documents} verwalten“).

## Was du hier siehst
- **‹ Alle {bereich.documents}**: zurück zur Liste, wie die {rolle.member} sie sehen.
- **Dokument hochladen**: Formular für ein neues Dokument.
- **Dokumente**: alle {bereich.documents}, nach Kategorien geordnet, mit Suchfeld und **Sortierung** wie in der Liste für die {rolle.member} (siehe [{bereich.documents}](seite:dokumente)). Bei jedem stehen Kategorie, Stand, Art und Größe der Datei und für wen es sichtbar ist, dazu **Bearbeiten** (Stift), **Neue Fassung** und **Löschen** (Mülleimer).
- **Kategorien**: Feld **Neue Kategorie** mit dem Knopf **Kategorie hinzufügen** und darunter die Liste der Kategorien mit der Zahl ihrer {bereich.documents}, **Umbenennen** und **Löschen**.

## So gehst du vor
### Ein Dokument hochladen
1. Tippe bei **Datei** auf das Feld und wähle die Datei aus. Die App schlägt den Dateinamen als **Titel** vor.
2. Ändere bei Bedarf den **Titel**.
3. Wähle die **Kategorie** oder **Ohne Kategorie**.
4. Trage bei **Stand** das Datum des Dokuments ein. Vorbelegt ist heute.
5. Wähle bei **Sichtbar für**, wer es sieht: **Alle Mitglieder** oder **Nur wer eingeschränkte {bereich.documents} sehen darf**.
6. Tippe auf **Hochladen**.

![Das ausgefüllte Formular Dokument hochladen](bild:dokumente-pflegen-hochladen)

Danach ist die Kategorie des neuen Dokuments aufgeklappt, und du siehst es in der Liste.

### Titel, Kategorie, Stand oder Sichtbarkeit ändern
1. Klappe die Kategorie auf und tippe beim Dokument auf **Bearbeiten**.
2. Ändere die Felder.
3. Tippe auf **Speichern**. Mit **Abbrechen** bleibt alles, wie es war.

![Ein Dokument wird bearbeitet](bild:dokumente-pflegen-bearbeiten)

### Eine neue Fassung hochladen
1. Tippe beim Dokument auf **Neue Fassung**.
2. Wähle die neue Datei aus. Die App speichert sie sofort; Titel, Kategorie, Stand und Sichtbarkeit bleiben.

Die alte Datei wird dabei gelöscht. Passt der Stand nicht mehr, ändere ihn danach mit **Bearbeiten**.

### Ein Dokument löschen
1. Tippe beim Dokument auf **Löschen**.
2. Bestätige die Nachfrage. Das Dokument und seine Datei sind dann weg.

### Kategorien anlegen, umbenennen und ordnen
1. Trage unten bei **Neue Kategorie** einen Namen ein, z. B. „Protokolle“, und tippe auf **Kategorie hinzufügen**.
2. Zum Umbenennen tippe bei der Kategorie auf **Umbenennen**, trage den neuen Namen ein und bestätige.
3. Zum Ordnen ziehe eine Kategorie am Griff links (sechs Punkte) an die gewünschte Stelle. Am Computer geht das auch mit der Tastatur: Griff mit der Tab-Taste wählen, dann Pfeil hoch oder runter.

![Die Liste der Kategorien mit Griff, Umbenennen und Löschen](bild:dokumente-pflegen-kategorien)

In dieser Reihenfolge stehen die Kategorien auch bei den {rolle.member}n.

### Namen auch auf Englisch
Hat der Admin unter **Einstellungen → Sprachen** Englisch eingeschaltet, trägt ein Admin die englischen Titel der {bereich.documents} und Namen der Kategorien dort im Abschnitt **Übersetzungen** in den Gruppen **{bereich.documents}** und **Kategorien der Dokumente** ein. Hier im Formular steht dazu nur ein Hinweis mit Link dorthin. Wer die App auf Englisch nutzt, sieht diese Namen; ohne Eintrag erscheint der deutsche. Die Datei selbst ist für alle Sprachen dieselbe. Hier bearbeitest du immer die deutschen Namen, auch wenn du die App selbst auf Englisch benutzt.

## Gut zu wissen
- Wer Termine pflegt, kann ein Dokument mit einem Termin verknüpfen. Am Termin sieht es dann jeder, der den Termin sieht, auch wenn es hier eingeschränkt ist. Löschst du das Dokument, verschwindet es auch am Termin.
- Erlaubt sind PDF, Word, Excel, PowerPoint, OpenDocument sowie JPG- und PNG-Bilder, höchstens 20 MB. Nimmt der Server nur kleinere Dateien an, steht die Grenze unter dem Formular.
- Der Titel darf höchstens 191 Zeichen lang sein. Zwei Kategorien dürfen nicht gleich heißen.
- **Nur wer eingeschränkte {bereich.documents} sehen darf** eignet sich z. B. für Kassenberichte. Das sind alle, die {bereich.documents} pflegen, und alle mit dem Recht **Eingeschränkte {bereich.documents} sehen**. Andere {rolle.member} sehen solche {bereich.documents} gar nicht; in der Liste steht bei ihnen **Eingeschränkt**.
- Löschst du eine Kategorie, bleiben ihre {bereich.documents} erhalten und stehen danach unter **Weitere {bereich.documents}**.
- Wer ein Dokument auf dem Gerät gespeichert hatte, bekommt nach einer neuen Fassung beim nächsten Öffnen die neue. Gelöschte {bereich.documents} entfernt die App auch von den Geräten der {rolle.member}, sobald sie dort die Liste der {bereich.documents} öffnen.
- Beim Hochladen liest die App den Text aus PDF-, Word-, Excel-, PowerPoint- und OpenDocument-Dateien, damit die Suche ihn findet. Das passiert auf deinem Gerät und kann bei langen Dateien ein paar Sekunden dauern. Gescannte PDFs und Bilder haben keinen Text.
- Bei Dateien, die hochgeladen wurden, bevor es die Suche gab, holt die App das nach: Öffnest du diese Seite, liest sie im Hintergrund eine Datei nach der anderen. Solange das läuft, steht unter dem Suchfeld „Suche vorbereiten: … von … Dateien gelesen“. Brichst du ab oder hast kein Netz, macht sie beim nächsten Öffnen weiter.
- **Nicht durchsuchbar** steht bei Dateien ohne Text (Scan, Bild, alte Office-Formate .doc, .xls, .ppt). Die Suche findet sie nur über Titel und Kategorie. Lädst du z. B. statt eines Scans eine PDF mit Text als **Neue Fassung** hoch, ist sie durchsuchbar. Den Hinweis sieht nur, wer {bereich.documents} pflegt.
- Beim Hochladen gibt es keine Benachrichtigung.

## Siehe auch
- [{bereich.documents}](seite:dokumente)
