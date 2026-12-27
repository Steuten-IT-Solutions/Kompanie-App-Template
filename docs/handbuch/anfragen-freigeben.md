---
titel: Anfragen auf einen Zugang
reihenfolge: 69
rechte: []
einrecht: [view_accounts, create_users]
---
Hier gibst du Anfragen von Personen frei, die selbst einen Zugang zur App beantragt haben, oder lehnst sie ab. Beim Freigeben entsteht das Konto mit dem Passwort, das die Person in der Anfrage gewählt hat. Du musst also kein Startpasswort weitergeben.

## So öffnest du die Seite
Tippe unten auf **Verwaltung** und dann auf **Anfragen**. Warten Anfragen, zeigt die kleine Zahl im roten Kreis an der Ecke des Knopfs, wie viele es sind; warten keine, fehlt sie. Den Knopf gibt es, solange **Zugang beantragen** eingeschaltet ist oder noch Anfragen warten.

## Was du hier siehst
Oben steht, wie viele Anfragen warten. Darunter die Liste mit den Namen, nach Nachnamen sortiert. Mit **Anfragen suchen …** findest du eine Anfrage nach Name, E-Mail-Adresse oder Benutzername. Mit dem Bereich {bereich.companies} kannst du unter **Filter nach Kompanie** nur die Anfragen einer Kompanie zeigen (oder **Keine Kompanie**, **Passiv**, **keine Angabe**); ist ein Filter gesetzt, steht **aktiv** daneben.

Tippe auf einen Namen, um die Anfrage zu öffnen. Oben kommst du mit **‹ Alle Anfragen** zurück zur Liste; mit den Pfeilen daneben oder durch Wischen nach links und rechts blätterst du zur nächsten bzw. vorherigen Anfrage. Auf der Karte stehen:
- **Name** und der Tag der Anfrage.
- **Angaben**: die **E-Mail-Adresse** (mit Mailversand mit **Adresse bestätigt** oder **Adresse nicht bestätigt**, ohne Mailversand **Adresse nicht geprüft**), der **gewünschte Benutzername**, die **Kompanie** und die **Nachricht** der Person, wenn sie eine geschrieben hat. Die Kompanie steht nur mit dem Bereich {bereich.companies} da: was die Person gewählt hat, also ihre Kompanie, **Keine Kompanie** oder **Passiv**. Bei Anfragen von vor dieser Auswahl steht **keine Angabe**.
- **Mitglied ohne Zugang verbinden?**: nur, wenn es Mitglieder ohne Zugang gibt. Die App schlägt vor, wer passen könnte, mit dem Grund (**gleiche E-Mail-Adresse**, **gleicher Name** oder **ähnlicher Name**). Darunter kannst du jedes andere Mitglied ohne Zugang wählen.
- **Kompanie zuordnen**: nur mit dem Bereich {bereich.companies} und dem Recht **Kompanien verwalten**. Vorausgewählt ist die Kompanie aus der Anfrage. Der Abschnitt ist eingeklappt und zeigt nur die ausgewählten Kompanien; hat die Person **Keine Kompanie** oder **Passiv** gewählt, steht dort **keine ausgewählt** mit ihrer Wahl. Tippe auf **Kompanie zuordnen**, um alle Kompanien zu sehen und die Auswahl zu ändern. Ohne dieses Recht steht unter **Freigabe** nur, dass die Person der gewählten Kompanie zugeordnet wird.
- **Freigabe**: der **Benutzername** (du kannst ihn ändern), die **Rolle** (die Rollen, die du beim Anlegen vergeben darfst, wie beim Anlegen eines Mitglieds; vorausgewählt ist die Rolle, die ein {rolle.admin} dafür eingestellt hat; {rolle.admin} lässt sich hier nie vergeben), **Freigeben** und **Ablehnen …**.
- **Für Gäste ausblenden**: anfangs ohne Haken. Mit Haken sehen Gäste und Besucher ohne Anmeldung die Person nach der Freigabe nicht (siehe [Seite eines Mitglieds](seite:mitglied-uebersicht)). Verbindest du die Anfrage mit einem Mitglied, das schon ausgeblendet ist, bleibt es das auch ohne Haken.

## So gehst du vor
### Eine Anfrage freigeben
1. Tippe in der Liste auf den Namen der Person.
2. Prüfe, ob du die Person kennst. Im Zweifel frag lieber nach, bevor du freigibst.
3. Ändere, wenn nötig, den **Benutzername** und wähle die **Rolle**. Mit dem Bereich {bereich.companies} prüfst du die **Kompanie**.
4. Tippe auf **Freigeben**. Das Konto ist sofort da und der gewählten Kompanie zugeordnet, und die Person kann sich mit ihrem Benutzernamen (oder ihrer E-Mail-Adresse) und ihrem Passwort anmelden. Mit Mailversand bekommt sie eine Mail.

### Eine Anfrage mit einem Mitglied ohne Zugang verbinden
Steht die Person schon als Mitglied ohne Zugang in der App (z. B. für eine Chronik angelegt), verbindest du ihre Anfrage mit diesem Mitglied. So entsteht kein zweites Konto, und alles, was schon eingetragen ist, bleibt bei ihr.
1. Öffne die Anfrage und wähle unter **Mitglied ohne Zugang verbinden?** das passende Mitglied, entweder einen Vorschlag oder unter **Oder ein anderes Mitglied ohne Zugang** ein anderes. **Nein, neues Konto anlegen** legt stattdessen ein neues Konto an.
2. Tippe auf **Freigeben und verbinden** und bestätige die Rückfrage.
3. Das Mitglied bekommt Benutzername, E-Mail-Adresse und Passwort aus der Anfrage. Name, Rolle und alle Einträge, z. B. bei {bereich.offices}, bleiben.

### Eine Anfrage ablehnen
1. Öffne die Anfrage und tippe auf **Ablehnen …**.
2. Schreib, wenn du willst, eine **Begründung**. Mit Mailversand steht sie in der Mail, sonst sieht die Person sie bei der Anmeldung oder unter **Stand meiner Anfrage**.
3. Tippe auf **Ablehnen**. Mit **Abbrechen** bleibt die Anfrage stehen.

Nach dem Freigeben oder Ablehnen bist du wieder in der Liste; die bearbeitete Anfrage steht dort nicht mehr.

## Gut zu wissen
- Es dürfen alle freigeben, die Mitglieder anlegen dürfen, {rolle.admin}s also immer.
- **Nur sehen:** Mit dem Recht **Konten sehen** ohne **Mitglieder anlegen** siehst du die Liste und die Karten mit Name, E-Mail-Adresse, Nachricht und passenden Mitgliedern ohne Zugang (unter **Könnte passen zu**), aber ohne **Freigeben** und **Ablehnen …**.
- Vorgeschlagen werden Mitglieder ohne Zugang mit derselben E-Mail-Adresse oder demselben Namen. Groß- und Kleinschreibung, Leerzeichen, Bindestriche und Umlaute (ä/ae, ö/oe, ü/ue, ß/ss) zählen dabei nicht. Ähnlich heißt: gleicher Nachname, und ein Vorname beginnt mit dem anderen (z. B. „Chris“ und „Christian“). Vorausgewählt ist ein Vorschlag nur bei gleicher E-Mail-Adresse oder gleichem Namen. Verbunden wird erst, wenn du auf **Freigeben und verbinden** tippst.
- Die E-Mail-Adresse und der Benutzername eines Mitglieds ohne Zugang gelten bei einer Anfrage als frei, damit die Person sich selbst registrieren kann.
- Ist der Benutzername inzwischen vergeben, steht das auf der Karte; trag dann einen anderen ein. Gibt es zur E-Mail-Adresse inzwischen ein Konto, lässt sich die Anfrage nicht freigeben, nur ablehnen.
- **Kompanie:** Die Person muss wählen, sobald es aktive Kompanien gibt; sie sieht nur die aktiven, dazu **Keine Kompanie** und **Passiv**. Bei **Keine Kompanie** und **Passiv** ordnet die Freigabe keiner Kompanie zu; **Passiv** trägt die Person auch nicht in die Liste der Passiven ein. Zugeordnet wird beim Freigeben nur, wer eine Rolle mit dem Recht **Mitglied** bekommt (wie sonst auch). Verbindest du die Anfrage mit einem Mitglied ohne Zugang, kommt die Kompanie zu dessen Kompanien dazu.
- Ohne Mailversand prüft die App nicht, ob die E-Mail-Adresse wirklich der Person gehört.
- Unbearbeitete Anfragen löscht die App nach 30 Tagen. Mit Mailversand bekommt die Person dann eine Mail, dass ihre Anfrage nicht bearbeitet wurde.
- Bei neuen Anfragen kann dein Gerät eine Benachrichtigung zeigen. Schalte dazu unter **Benachrichtigungen** die Art **Zugang beantragt: neue Anfragen** ein.
- Nach dem Freigeben findest du die Person in der Mitgliederliste und kannst dort weitere Angaben ergänzen.

## Siehe auch
- [Mitgliederliste](seite:mitgliederliste)
