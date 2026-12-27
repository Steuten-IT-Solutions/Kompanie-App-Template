---
titel: KI-Assistenten
reihenfolge: 117
rechte: [manage_settings]
---
Hier legst du fest, ob Angemeldete einen KI-Assistenten wie Claude mit der App verbinden können. Der KI-Assistent kann dann zum Beispiel Termine nachsehen oder eine Nachricht ans Brett schreiben. Er handelt immer mit den Rechten der Person, die ihn verbunden hat. Ausgeschaltet ist das, bis du es einschaltest.

## So öffnest du die Seite
Tippe unten auf **Verwaltung**, dann auf **Einstellungen** und auf **KI-Assistenten**.

## Was du hier siehst
- **Angemeldete können einen KI-Assistenten (z. B. Claude) mit der App verbinden**: der Schalter. Aus heißt: Kein Zugang gilt, und es wird keiner neu ausgestellt. Die Zugänge bleiben gespeichert und gelten wieder, wenn du einschaltest.
- **Adresse für den KI-Assistenten**: die Adresse, die man im KI-Assistenten einträgt, mit **Adresse kopieren**.
- **Verbundene KI-Assistenten**: alle Zugänge mit Programm, Person, ob er nur lesen oder auch ändern darf, und wann er zuletzt benutzt wurde.

## So gehst du vor
### Den Zugang einschalten
1. Schalte **Angemeldete können einen KI-Assistenten (z. B. Claude) mit der App verbinden** ein.
2. Gib die **Adresse für den KI-Assistenten** an alle weiter, die ihn nutzen wollen. Wie man verbindet, steht unter [Einen KI-Assistenten verbinden](seite:ki-assistent-verbinden).

### Einen Zugang entfernen
1. Tippe bei dem Zugang auf das Symbol zum Entfernen.
2. Bestätige die Rückfrage. Der KI-Assistent kann danach nichts mehr in der App tun, bis die Person ihn neu verbindet.

## Gut zu wissen
- Der KI-Assistent sieht und ändert nur, was die Person auch in der App sieht und ändern darf. Persönliche Angaben anderer sieht er nur mit dem Recht dazu.
- Änderungen stehen im [Änderungsprotokoll](seite:admin-aenderungen) als „Name über Claude“.
- Lesen kann ein KI-Assistent alles, was die Person in der App sieht, auch Konten mit Mailadresse und versendete E-Mails, wenn sie das Recht dazu hat und den Bereich beim Verbinden angehakt hat. Löschen, Rollen ändern, Konten ändern, E-Mails versenden, Einstellungen, Updates und Sicherungen kann er nicht. Nachrichten ans Brett schickt er nie per Mail.
- Für Admins liest ein KI-Assistent auch den Zustand der App (Bereich „Verwaltung und Protokolle“ beim Verbinden angehakt), mit den genauen Versionen von PHP und Datenbank und bei WordPress von WordPress selbst, dem aktiven Theme und allen installierten Plugins (auch inaktiven). So kann er prüfen, ob etwas veraltet ist. Diese Liste steht nur dort, nicht in den Statusmeldungen an die Betreuer der App.
- Wird ein Zugang 30 Tage lang nicht benutzt, endet er. Ändert eine Person ihr Passwort oder bekommt sie ein neues, enden alle ihre Zugänge, bei WordPress auch, wenn das außerhalb der App geschieht.
- Die Anmeldung aus dem KI-Assistenten braucht schöne Adressen: bei WordPress Permalinks, bei der eigenständigen Version Adressen ohne `index.php?r=`. Sonst steht hier ein Hinweis statt der Adresse.

## Siehe auch
- [Einen KI-Assistenten verbinden](seite:ki-assistent-verbinden)
- [Rollen](seite:admin-rollen-und-mitglieder)
