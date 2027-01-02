# Verbindung der App mit WordPress

Stand: im Aufbau. Entscheidung und Gründe: [ADR 0010](adr/0010-app-und-wordpress-sind-getrennte-programme.md).

Die eigenständige App und das WordPress-Plugin „Kompanie-Verbindung“ (`adapters/wordpress-verbindung/`) sind zwei Programme,
die nur über HTTP miteinander reden. In der App gehören dazu `WordPressLink`, `WordPressSync`, `LinkedUsers`,
`WordPressLogin`, `LinkedNews`, `LinkedApi`, `WebsiteContent`, `StandaloneSiteLink` und `PluginPackage` in
`adapters/standalone/src/`.

## Verbinden

1. In der App unter Einstellungen → WordPress das Plugin herunterladen und einen Code erstellen (nur Admins), oder
   `php bin/kompanie.php wordpress-code`. Er gilt 30 Minuten und einmal.
2. In WordPress unter Einstellungen → Kompanie-Verbindung einfügen. Das Plugin gleicht danach alle Benutzer ab.

Der Code enthält die Adresse der App und den künftigen gemeinsamen Schlüssel (`kompanie1.` und Base64Url von
`{"url", "key"}`). Lösen lässt sich die Verbindung im Plugin, in der App oder mit `php bin/kompanie.php wordpress-disconnect`.

## Nachrichten

`POST` mit JSON, im Header `X-Kompanie-Signature` der HMAC-SHA256 über den ganzen Inhalt mit dem gemeinsamen Schlüssel:

```json
{ "to": "app", "action": "accounts", "time": 1798400000, "nonce": "32 Hexzeichen", "data": {} }
```

`to` (`app` oder `wordpress`) verhindert, dass eine Nachricht an die Gegenseite zurückgespielt wird. Angenommen wird sie nur
innerhalb von 300 Sekunden und jede `nonce` nur einmal. Antwort: `{"ok": true, "data": {}}` oder `{"ok": false, "message": "…"}`;
403, wenn die Nachricht nicht echt ist.

An die App (`<App>/wordpress/nachricht`):

| Aktion         | Inhalt                                                               | Wirkung                                                                     |
| -------------- | -------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| `pair`         | `site`, `api`, `login`, `logout`, `editor` (alle auf demselben Host) | verbindet; nur mit dem Schlüssel aus einem gültigen Code                    |
| `ping`         |                                                                      | Version der App                                                             |
| `accounts`     | `accounts`: Liste von Konten                                         | anlegen oder angleichen; Antwort `stored`, `skipped`                        |
| `passwords`    | `ids`                                                                | Passwort geändert: überall abmelden                                         |
| `deleted`      | `ids`                                                                | Benutzer gelöscht: Daten der Person löschen                                 |
| `sessions`     | `id`, `valid`                                                        | Sitzungen der App beenden, deren Anmeldung auf der Webseite nicht mehr gilt |
| `content`      | `block`, `account` (ID oder `null`), `params`                        | Inhalt eines Blocks der Webseite, siehe unten                               |
| `api`          | `account`, `method`, `path`, `body`, `target`                        | Anfrage im Namen des Benutzers, siehe unten                                 |
| `roles`        | `account`, `target`                                                  | Rolle eines Kontos und welche `account` vergeben darf                       |
| `news_changed` |                                                                      | Beiträge der Webseite geändert: Gemerktes vergessen                         |
| `plugin`       | `zip`                                                                | signierte Angaben zum Plugin im Paket der App, mit `zip` auch das Paket     |
| `requests`     | `lines`                                                              | Anfragen der Webseite für das Anfragen-Protokoll                            |
| `well_known`   | `path`                                                               | Angaben für die Anmeldung von KI-Assistenten; leer, wenn nicht für die App  |
| `disconnect`   |                                                                      | Verbindung lösen                                                            |

An WordPress (REST-Route `kompanie-verbindung/v1/nachricht`): `account_create`, `account_update`, `account_password`,
`account_role`, `account_leave`, `account_return`, `password_verify`, `sessions_end`, `redeem`, `news_page`, `news_item`, `versions`, `requests`. Änderungen nennen dazu, wer
handelt (`actor`), ob die App selbst handelt (`system`) und ob die Person das Recht in der App hat (`app_right`). Konten mit
Rechten auf der Webseite (z. B. Redakteure) ändert nur, wer sie auch in WordPress ändern darf; Administratoren ändert die App
nie.

## Anmelden und Abmelden

1. Die App legt einen Zufallswert (`state`) für einen Tag in ein Cookie und leitet zu `<Webseite>/?kompanie-verbindung=anmelden` weiter.
2. WordPress meldet an, falls nötig über die gewohnte Anmeldeseite, und leitet mit einem Einmalcode (120 Sekunden) zurück.
3. Die App prüft `state` gegen das Cookie und löst den Code direkt beim Server der Webseite ein (`redeem`).

Passt der Code nicht zum Cookie oder gilt er nicht mehr, öffnet sich die App mit `?anmeldung=fehlgeschlagen` und bittet, es noch
einmal zu versuchen (`loginRepair.ts`).

Muss sich die Person in Schritt 2 anmelden, merkt sich das Plugin das eine Stunde lang in einem Cookie. So führt auch eine
Anmeldung ohne Ziel zurück in die App, z. B. über den Link „Anmelden“ nach „Passwort vergessen“: über
`?kompanie-verbindung=app` beginnt die App die Anmeldung neu. Ein neu angefordertes Passwort merkt es sich dazu einen Tag am
Konto, weil sich der Link aus der Mail in einem anderen Browser öffnen kann. Andere Plugins, die nach der Anmeldung umleiten,
lenken Anmeldungen für die App nicht um (`Login::redirectAfterLogin`).

Die Sitzung der App merkt sich, zu welcher Sitzung der Webseite sie gehört. Wer sich auf der Webseite abmeldet oder das Passwort
ändert, ist damit auch in der App abgemeldet. Abmelden in der App führt mit einer signierten Adresse über die Webseite.

## Konten

- Zugeordnet wird über die ID des Benutzers in WordPress (`users.external_id`). Beim ersten Abgleich wird ein vorhandenes
  Konto der App nur übernommen, wenn Benutzername **und** E-Mail-Adresse gleich sind. Gehört der Benutzername in der App zu einer
  anderen Person, wird der Benutzer übersprungen und im Plugin genannt.
- Mitglieder bekommen auf der Webseite die WordPress-Rolle `kompanie_member` wie im früheren Plugin (Verwalter und Leitung
  `kompanie_organizer` und `kompanie_manager`), damit die Webseite Inhalte nur für sie zeigen kann.
- Administratoren der Webseite sind Admins der App. Ihre eigene Rolle gilt wieder, sobald sie es nicht mehr sind.
- Änderungen in WordPress merkt sich das Plugin und schickt sie am Ende der Anfrage. Ist die App nicht erreichbar, holt es sie
  mit WP-Cron nach; stündlich gleicht es alle Konten ab. Ein Abgleich löscht nie etwas.
- Eine Testkopie der App ist nie verbunden.

## Blöcke der Webseite

Die Shortcodes `[kompanie_termine]`, `[kompanie_kalender]`, `[kompanie_galerie]`, `[kompanie_aemter]` und
`[kompanie_mitglieder]` gehören dem Plugin. Es fragt die App mit `content` nach den Daten (`events`, `calendar`, `gallery`,
`album`, `offices`, `members`) und baut das HTML selbst; die App liefert nur, was die Person sehen darf, dazu die Farben.

- Termine, Ämter und Mitglieder zeigen immer die Sicht eines Gastes, Kalender und Galerie die der angemeldeten Person.
- Gemerkt wird nur die Sicht eines Gastes: eine Minute lang ohne Nachfrage, und bis zu 24 Stunden, solange die App nicht
  erreichbar ist. Persönliches merkt sich das Plugin nie. Nach einem Fehlschlag fragt es eine Minute lang nicht mehr.
- Uhrzeiten des Kalenders gelten in der Zeitzone der App, nicht in der von WordPress.
- Bilder lädt der Browser direkt von der App. Dort ist er womöglich nicht angemeldet; interne Bilder tragen deshalb einen
  Zugang in der Adresse (`zugang=<Konto>.<Ablauf>.<HMAC>`). Er gilt für genau eine Datei und ein bis zwei Tage. Die Rechte
  der Person prüft die App bei jedem Abruf neu. Wer die Adresse weitergibt, gibt bis zum Ablauf auch das Bild weiter.
- Ist das bisherige Plugin „Kompanie-App“ noch aktiv, behält es seine Shortcodes.

## Beiträge der Webseite als News

Mit der Quelle „Beiträge dieser WordPress-Seite“ (`news_source` = `site`, nur mit Verbindung wählbar) holt die App die Beiträge
mit `news_page` und `news_item`, bei Polylang in der Sprache der Person. Beim Verbinden wird sie eingestellt, wenn die App
bisher keine Quelle hatte oder dieselbe Webseite von außen las; nach dem Lösen liest die App die Webseite wieder von außen.

- Zwischengespeichert wird bis zu zehn Minuten; `news_changed` vom Plugin beendet das sofort.
- Geschrieben wird im Editor von WordPress. Wer in der App „News schreiben“ hat, bekommt dort die Rechte für Beiträge und die
  Mediathek, keine für Seiten. Das Plugin fragt mit `content`, Block `rights`, und merkt sich die Antwort je Konto fünf
  Minuten, ohne erreichbare App höchstens eine Stunde. Der Knopf in der App fragt immer neu.

## Einstellungen und Benutzerprofil

Die Einstellungsseite des Plugins (`AppSettings`) und das Feld „Rolle in der App“ im Benutzerprofil (`ProfileField`) arbeiten
mit der API der App: `api` führt eine Anfrage im Namen des angemeldeten Benutzers aus. Rechte, Prüfungen und
Änderungsprotokoll sind damit dieselben wie in der App. Erlaubt sind nur die Adressen in `LinkedApi::ROUTES`. Mit Google
verbinden geht nur in der App, weil die Anmeldung bei Google zur Sitzung dort gehört.

`accounts` und `deleted` nennen in `actors`, wer ein Konto in WordPress geändert hat; die App trägt es unter diesem Namen ins
Änderungsprotokoll ein. Der stündliche Abgleich nennt niemanden und macht keine Einträge.

## Zustand, Anfragen-Protokoll, KI-Assistenten

- `versions` liefert WordPress, Theme und Plugins für „Zustand der App“ (`LinkedPlatformVersions`, fünf Minuten gemerkt).
- Schaltet ein Admin das Anfragen-Protokoll ein, schickt die App `requests` mit `until`. Das Plugin schreibt so lange mit
  (`RequestLog`, geschützter Ordner unter `uploads`, ohne Werte von Parametern und mit gekürzter IP-Adresse). Die App holt
  die Zeilen mit `requests` ohne `until`, wenn jemand die Übersicht öffnet; sonst schickt das Plugin sie stündlich.
- KI-Assistenten suchen die Angaben für die Anmeldung zuerst an der Wurzel der Domain. Dort antwortet WordPress; gehört die
  Adresse zur App, holt das Plugin die Antwort mit `well_known`.

## Plugin ausliefern und aktualisieren

`scripts/package.php` legt das Plugin als `src/lib/verbindung/kompanie-verbindung.zip` in das eigenständige Paket, mit
derselben Versionsnummer. So passen App und Plugin zusammen; ein eigenes Release gibt es nicht. Nach einem Update der App
bietet WordPress das neue Plugin an (`Updates`, Update URI mit eigenem Host).

Der App vertraut das Plugin dabei nicht: Neben dem ZIP liegen Version und SHA-256, signiert mit dem Schlüssel der Releases.
Das Plugin prüft sie mit den Schlüsseln in `update-keys.json` (beim Packen eingetragen) und lehnt alles andere ab. Wer die App
übernimmt, kann so keinen Code auf die Webseite bringen. Ohne `update-keys.json` (Entwicklung) gibt es keine Updates.

## Grenzen

- Den Filter `kompanie_app_members_query_args` des bisherigen Plugins (nirgends dokumentiert) gibt es nicht mehr.
- Konten, die es nur in der App gibt, können sich bei einer Verbindung nicht anmelden.
- Der Reparaturmodus des Installers fragt nach einem Passwort der App, nicht nach dem der Webseite.
- Wer sein Passwort in der App ändert, muss sich auf der Webseite neu anmelden.

## Testen

```bash
scripts/setup-test-wp.sh && tests/verbindung/run-tests.sh
tests/verbindung/vergleich.sh   # Webseite vor und nach dem Umzug vom bisherigen Plugin
```
