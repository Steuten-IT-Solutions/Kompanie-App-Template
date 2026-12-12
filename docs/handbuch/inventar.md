---
titel: "{bereich.inventory}"
reihenfolge: 66
rechte: []
einrecht: [view_inventory, manage_inventory]
bereiche: [inventory]
---
Im {bereich.inventory} hältst du fest, was die Kompanie besitzt, wie viel davon da ist und wo es liegt. Hier legst du Material an, änderst Mengen und lagerst es an einen anderen Ort um.

![Das {bereich.inventory} mit aufgeklapptem Material und seinen Orten](bild:inventar)

## So öffnest du die Seite
Tippe unten auf **Verwaltung** und dann auf den Knopf **{bereich.inventory}**. Gibt es in der Verwaltung nur diesen einen Knopf, öffnet sich das {bereich.inventory} gleich.

## Was du hier siehst
- **+ Eintrag anlegen**: öffnet das Formular für neues Material.
- **Vormerkungen**: zeigt alle Vormerkungen, sortiert nach „Heute abzuholen“, „Überfällig“, „Kommend“, „Ausgegeben“ und „Nicht abgeholt“ (siehe „Material für ein Mitglied vormerken“ unten).
- **Gesamter Verlauf**: zeigt alle Änderungen im {bereich.inventory} (siehe [Verlauf im {bereich.inventory}](seite:inventar-verlauf)).
- **{bereich.inventory} durchsuchen …**: findet Material nach Bezeichnung, Ort, Kategorie oder Notiz. Bei einer Suche sind alle Treffer aufgeklappt.
- **Die Liste**: Jede Zeile ist ein Material mit der Summe über alle Orte, z. B. „18 Stück“. Darunter steht der Ort, „an 2 Orten“ oder „kein Bestand“, wenn gerade an keinem Ort etwas liegt.
- **Ein Material antippen**: klappt es auf. Du siehst je Ort die Menge, die Kategorie und die Notiz.
- **Vormerken**, **Ort hinzufügen**, **Material bearbeiten** und **Material löschen** (Mülleimer, nur wenn nichts mehr da und nichts ausgegeben ist): Knöpfe für das ganze Material, oben in der aufgeklappten Zeile.
- **−** und **+**: ändern die Menge an diesem Ort um 1.
- **Umlagern**, **Ausgeben**, **Bearbeiten** (Stift), **Verlauf** (Uhr), **Löschen** (Mülleimer): Knöpfe für den Eintrag an diesem Ort.
- **Ausgegeben an**: steht unter den Orten, wenn Mitglieder etwas von diesem Material haben, je Person mit Menge, Datum und Notiz. In der Zeile des Materials steht dann z. B. „3 Stück im Lager · 12 Stück ausgegeben“. Kam es aus einer Vormerkung, steht dabei „zurück bis“ mit dem Datum und, wenn es vorbei ist, **überfällig**.
- **Vorgemerkt für**: steht unter den Orten, wenn für Mitglieder etwas vorgemerkt ist, je Person mit Zeitraum, Menge und Notiz. In der Zeile des Materials steht dann z. B. „an 2 Orten · 1 vorgemerkt“.

## So gehst du vor
### Material anlegen
1. Tippe auf **+ Eintrag anlegen**.
2. Trage die **Bezeichnung** und den **Ort** ein. Beides ist Pflicht.
3. Trage die **Menge** ein. Leer gelassen gilt 0. Kommazahlen gehen auch, z. B. 2,5.
4. Trage bei Bedarf **Einheit** (z. B. Stück, kg, m), **Kategorie (optional)** und **Notiz (optional)** ein.
5. Schreibe bei Bedarf einen **Grund** dazu, z. B. „Spende“. Er steht im Verlauf.
6. Tippe auf **Anlegen**.

![Das Formular für einen neuen Eintrag, ausgefüllt](bild:inventar-anlegen)

Bei Bezeichnung, Ort, Einheit und Kategorie schlägt die App vor, was es schon gibt. Gibt es das Material mit dieser Bezeichnung und Einheit schon, sagt die App das: Der Eintrag kommt dann als weiterer Ort zum vorhandenen Material. Schreibst du einen bekannten Ort nur anders groß oder klein, übernimmt die App die bekannte Schreibweise.

### Material an einem weiteren Ort
1. Klappe das Material auf und tippe auf **Ort hinzufügen**.
2. Trage die **Menge** und den **Ort** ein, bei Bedarf eine Notiz und einen Grund.
3. Tippe auf **Anlegen**.

### Material bearbeiten
**Bezeichnung**, **Einheit** und **Kategorie** gehören zum Material. Änderst du sie, gilt das für alle Orte und für alles, was davon ausgegeben ist.
1. Klappe das Material auf und tippe auf **Material bearbeiten**.
2. Ändere, was nötig ist, und schreibe bei Bedarf einen Grund dazu.
3. Tippe auf **Speichern**.

Gibt es schon ein anderes Material mit derselben Bezeichnung und Einheit, meldet die App das, und nichts ändert sich.

### Die Menge ändern
1. Tippe auf das Material, um es aufzuklappen.
2. Tippe beim richtigen Ort auf **−** oder **+**.

Für größere Änderungen tippst du beim Ort auf **Bearbeiten**, trägst die neue **Menge** ein, schreibst bei Bedarf einen Grund dazu (z. B. „Inventur“) und tippst auf **Speichern**.

### Material umlagern
1. Klappe das Material auf und tippe beim Ort, von dem es weggeht, auf **Umlagern**.
2. Trage die **Menge** ein. Vorgegeben ist alles, was dort liegt.
3. Trage den **Zielort** ein.
4. Schreibe bei Bedarf einen **Grund (optional)** dazu.
5. Tippe auf **Umlagern**.

![Das Formular zum Umlagern, ausgefüllt](bild:inventar-umlagern)

### Ausrüstung an ein Mitglied ausgeben
1. Klappe das Material auf und tippe beim Ort, von dem es kommt, auf **Ausgeben**.
2. Wähle unter **An** die Person.
3. Trage die **Menge** ein und, wenn es nicht heute war, das Datum unter **Ausgegeben am**.
4. Trage bei Bedarf eine Notiz ein, z. B. „Größe 52“ oder „Säbel Nr. 12“.
5. Tippe auf **Ausgeben**.

Die Menge geht von diesem Ort ab. Die Person sieht ihre Ausrüstung unter **Meins → Meine Ausrüstung**.

Ist das Material vorgemerkt und bliebe nach dem Ausgeben nicht mehr genug für die Vormerkungen, zeigt das Formular eine Warnung mit der Menge, die noch frei ist. Ausgeben geht trotzdem.

### Material für ein Mitglied vormerken
Mit einer Vormerkung hältst du Material für ein Mitglied an ganzen Tagen frei, z. B. für ein Fest in drei Wochen. Vorgemerkt wird das Material über alle Orte; den Ort wählst du erst beim Ausgeben.
1. Klappe das Material auf und tippe auf **Vormerken**.
2. Wähle unter **Für** die Person.
3. Trage unter **Von** und **Bis** den ersten und letzten Tag ein. Für einen Tag trägst du zweimal dasselbe Datum ein.
4. Trage die **Menge** ein. Darunter zeigt die App, was im Zeitraum frei ist.
5. Trage bei Bedarf eine Notiz ein, z. B. „Größe 52“ oder „Schützenfest“.
6. Tippe auf **Vormerken**.

Ist im Zeitraum nicht genug frei, meldet die App „Im Zeitraum sind nur … frei.“, und es gibt keine Vormerkung. Frei ist, was an allen Orten zusammen liegt, abzüglich dessen, was an einem Tag des Zeitraums schon vorgemerkt oder aus einer Vormerkung ausgegeben ist. Was ohne Vormerkung ausgegeben ist, liegt nicht mehr am Ort und zählt deshalb ohnehin nicht mit.

Eine Vormerkung änderst du mit **Vormerkung bearbeiten** (Stift) und streichst sie mit **Stornieren** (Mülleimer), beides unter **Vorgemerkt für** oder unter **Vormerkungen**. Die Person sieht ihre Vormerkung unter **Meins → Meine Ausrüstung**. Benachrichtigungen gibt es dafür keine.

### Vorgemerktes ausgeben
Ab dem ersten Tag der Vormerkung steht bei ihr **heute abzuholen** und der Knopf **Jetzt ausgeben**.
1. Tippe bei der Vormerkung auf **Jetzt ausgeben**.
2. Die App schlägt vor, von welchen Orten wie viel kommt. Ändere die Mengen je Ort, wenn es woanders herkommt. Zusammen geht höchstens die vorgemerkte Menge.
3. Tippe auf **Ausgeben**.

Die Menge geht von den Orten ab und steht unter **Ausgegeben an**, mit dem letzten Tag der Vormerkung als „zurück bis“. Bis es zurück ist, bleibt es für andere Vormerkungen vergeben, auch wenn das Datum vorbei ist. Wird eine Vormerkung bis zu ihrem letzten Tag nicht ausgegeben, steht sie unter **Vormerkungen** bei „Nicht abgeholt“ und ist wieder frei.

### Ausrüstung zurücknehmen
1. Klappe das Material auf und tippe unter **Ausgegeben an** bei der Person auf **Zurücknehmen**.
2. Vorgegeben ist alles, was sie hat; für einen Teil änderst du die **Menge**.
3. Unter **Zurück nach** steht der Ort, von dem es kam. Ändere ihn, wenn es woanders hinkommt.
4. Tippe auf **Zurücknehmen**.

Gibt es am Ort schon dasselbe Material, kommt die Menge dort dazu, sonst entsteht ein neuer Eintrag.

### Einen Eintrag löschen
1. Klappe das Material auf und tippe beim Ort auf **Löschen**.
2. Die App fragt nach einem Grund. Du kannst ihn leer lassen.
3. Bestätige mit **OK**.

Das Material selbst bleibt in der Liste, auch wenn an keinem Ort mehr etwas liegt. Soll es ganz weg, tippst du auf **Material löschen** (Mülleimer neben **Material bearbeiten**). Das geht nur, wenn an keinem Ort mehr etwas liegt, nichts davon ausgegeben und nichts vorgemerkt ist.

## Gut zu wissen
- **Nur sehen:** Mit dem Recht **{bereich.inventory} mit Lagerorten und Verlauf sehen** ohne das Recht zum Ändern siehst du die Liste, die Orte und den Verlauf. **+ Eintrag anlegen**, **−**, **+**, **Umlagern**, **Vormerken**, **Bearbeiten** und **Löschen** fehlen dann. Die Vormerkungen siehst du trotzdem.
- Ein Eintrag hat genau einen Ort. Liegt dasselbe Material an zwei Orten, sind das zwei Einträge, die zum selben Material gehören. Verschiedene Einheiten sind verschiedene Materialien, z. B. „Kordel“ in Stück und in Meter.
- Die Menge ist 0 oder mehr, mit höchstens drei Nachkommastellen. Unter 0 geht es nicht; ist weniger als 1 da, ist **−** gesperrt.
- Beim Umlagern: Gibt es am Zielort schon dasselbe Material, kommt die Menge dort dazu. Sonst entsteht am Zielort ein neuer Eintrag.
- Lagerst du alles um, verschwindet der Eintrag am alten Ort. Gibt es am Ziel noch nichts davon, ändert sich nur sein Ort.
- Mehr umlagern, als da ist, geht nicht. Der Zielort muss ein anderer sein. Die App meldet das, und nichts ändert sich.
- Änderst du beim Ort unter **Bearbeiten** den Ort, berichtigst du nur die Angabe. Mit gleichem Material am neuen Ort wird dabei nichts zusammengelegt; dafür nimmst du **Umlagern**.
- Jede Änderung steht im Verlauf, auch bei gelöschten Einträgen. Ausgeben steht beim Eintrag, von dem es kam, Zurücknehmen beim Eintrag, an den es zurückging. Beides steht auch im Änderungsprotokoll.
- Ausgeben kannst du an alle Konten außer Gästen und Ehemaligen. Wird jemand als ehemalig eingetragen, der noch Ausrüstung hat oder für den noch etwas vorgemerkt ist, weist die App darauf hin. Wird ein Konto gelöscht, bleibt die Ausgabe mit dem Namen und „Konto gelöscht“ stehen, damit nichts aus dem Bestand verschwindet.
- Es gibt keine Größen, Stücknummern oder Pfand; schreibe so etwas in die Notiz.
- Das {bereich.inventory} sehen nur Personen mit einem der beiden Rechte zum {bereich.inventory}. Andere {rolle.member} sehen es nicht.

## Siehe auch
- [Verlauf im {bereich.inventory}](seite:inventar-verlauf)
