# Verbindung der App mit WordPress

Stand: im Aufbau. Entscheidung und Gründe: [ADR 0010](adr/0010-app-und-wordpress-sind-getrennte-programme.md).

Die eigenständige App und das WordPress-Plugin „Kompanie-Verbindung“ (`adapters/wordpress-verbindung/`) sind zwei Programme,
die nur über HTTP miteinander reden. In der App gehören dazu `WordPressLink`, `WordPressSync`, `LinkedUsers` und
`WordPressLogin` in `adapters/standalone/src/`.

## Verbinden

1. In der App einen Code erzeugen: `php bin/kompanie.php wordpress-code`. Er gilt 30 Minuten und einmal.
2. In WordPress unter Einstellungen → Kompanie-Verbindung einfügen. Das Plugin gleicht danach alle Benutzer ab.

Der Code enthält die Adresse der App und den künftigen gemeinsamen Schlüssel (`kompanie1.` und Base64Url von
`{"url", "key"}`). Lösen lässt sich die Verbindung im Plugin oder mit `php bin/kompanie.php wordpress-disconnect`.

## Nachrichten

`POST` mit JSON, im Header `X-Kompanie-Signature` der HMAC-SHA256 über den ganzen Inhalt mit dem gemeinsamen Schlüssel:

```json
{ "to": "app", "action": "accounts", "time": 1798400000, "nonce": "32 Hexzeichen", "data": {} }
```

`to` (`app` oder `wordpress`) verhindert, dass eine Nachricht an die Gegenseite zurückgespielt wird. Angenommen wird sie nur
innerhalb von 300 Sekunden und jede `nonce` nur einmal. Antwort: `{"ok": true, "data": {}}` oder `{"ok": false, "message": "…"}`;
403, wenn die Nachricht nicht echt ist.

An die App (`<App>/wordpress/nachricht`):

| Aktion       | Inhalt                                                     | Wirkung                                                                     |
| ------------ | ---------------------------------------------------------- | --------------------------------------------------------------------------- |
| `pair`       | `site`, `api`, `login`, `logout` (alle auf demselben Host) | verbindet; nur mit dem Schlüssel aus einem gültigen Code                    |
| `ping`       |                                                            | Version der App                                                             |
| `accounts`   | `accounts`: Liste von Konten                               | anlegen oder angleichen; Antwort `stored`, `skipped`                        |
| `passwords`  | `ids`                                                      | Passwort geändert: überall abmelden                                         |
| `deleted`    | `ids`                                                      | Benutzer gelöscht: Daten der Person löschen                                 |
| `sessions`   | `id`, `valid`                                              | Sitzungen der App beenden, deren Anmeldung auf der Webseite nicht mehr gilt |
| `disconnect` |                                                            | Verbindung lösen                                                            |

An WordPress (REST-Route `kompanie-verbindung/v1/nachricht`): `account_create`, `account_update`, `account_password`,
`account_role`, `account_leave`, `account_return`, `password_verify`, `sessions_end`, `redeem`. Änderungen nennen dazu, wer
handelt (`actor`), ob die App selbst handelt (`system`) und ob die Person das Recht in der App hat (`app_right`). Konten mit
Rechten auf der Webseite (z. B. Redakteure) ändert nur, wer sie auch in WordPress ändern darf; Administratoren ändert die App
nie.

## Anmelden und Abmelden

1. Die App legt einen Zufallswert (`state`) in ein Cookie und leitet zu `<Webseite>/?kompanie-verbindung=anmelden` weiter.
2. WordPress meldet an, falls nötig über die gewohnte Anmeldeseite, und leitet mit einem Einmalcode (120 Sekunden) zurück.
3. Die App prüft `state` gegen das Cookie und löst den Code direkt beim Server der Webseite ein (`redeem`).

Die Sitzung der App merkt sich, zu welcher Sitzung der Webseite sie gehört. Wer sich auf der Webseite abmeldet oder das Passwort
ändert, ist damit auch in der App abgemeldet. Abmelden in der App führt mit einer signierten Adresse über die Webseite.

## Konten

- Zugeordnet wird über die ID des Benutzers in WordPress (`users.external_id`). Beim ersten Abgleich wird ein vorhandenes
  Konto der App nur übernommen, wenn Benutzername **und** E-Mail-Adresse gleich sind. Gehört der Benutzername in der App zu einer
  anderen Person, wird der Benutzer übersprungen und im Plugin genannt.
- Administratoren der Webseite sind Admins der App. Ihre eigene Rolle gilt wieder, sobald sie es nicht mehr sind.
- Änderungen in WordPress merkt sich das Plugin und schickt sie am Ende der Anfrage. Ist die App nicht erreichbar, holt es sie
  mit WP-Cron nach; stündlich gleicht es alle Konten ab. Ein Abgleich löscht nie etwas.
- Eine Testkopie der App ist nie verbunden.

## Grenzen

- Konten, die es nur in der App gibt, können sich bei einer Verbindung nicht anmelden.
- Der Reparaturmodus des Installers fragt nach einem Passwort der App, nicht nach dem der Webseite.
- Wer sein Passwort in der App ändert, muss sich auf der Webseite neu anmelden.

## Testen

```bash
scripts/setup-test-wp.sh && tests/verbindung/run-tests.sh
```
