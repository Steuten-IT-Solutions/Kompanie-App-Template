import { expect } from '@playwright/test';
import { autoAsk } from '../ask';
import { quietPage, test, ADMIN_PASSWORD, adminMenu, openKonto, kontoBereich, login, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Umfragen: anlegen, Mitglied sieht sie im Banner, antwortet, sieht das Ergebnis, ändert; beendet keine Änderung mehr', async ({
  page,
  browser,
}) => {
  const title = `Grillfest ${Date.now().toString(36)}: Samstag oder Sonntag?`;
  // Admin (Recht manage_polls) legt über „Verwaltung“ → „Umfragen“ an.
  const admin = await quietPage(browser);
  autoAsk(admin);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await adminMenu(admin, 'Umfragen');
  await expect(admin.locator('.topbar-title')).toHaveText('Umfragen');
  const form = admin.locator('.poll-form');
  await form.getByLabel('Frage', { exact: true }).fill(title);
  await form.getByLabel('Möglichkeit 1').fill('Samstag');
  await form.getByLabel('Möglichkeit 2').fill('Sonntag');
  await expect(form.getByLabel('Namentlich')).toBeChecked();
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(admin.locator('.toast')).toHaveText('Umfrage veröffentlicht');
  await expect(admin.locator('.poll-managed', { hasText: title })).toBeVisible();

  // Mitglied: Die Umfrage steht im Banner; „Teilnehmen“ öffnet sie.
  await login(page, 'mitglied1');
  const banner = page.locator('.board-banner');
  const entry = banner.locator('.board-entry-poll', { hasText: title });
  await expect(entry).toBeVisible();
  await entry.getByRole('button', { name: 'Teilnehmen' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Umfragen');
  const card = page.locator('.poll-card');
  await expect(card.locator('.poll-title')).toHaveText(title);
  // Vor dem Antworten: namentlich oder anonym und wann die Ergebnisse sichtbar werden.
  await expect(card.locator('.poll-privacy')).toContainText('Namentlich');
  await expect(card.locator('.poll-privacy')).toContainText('sobald du geantwortet hast');
  await expect(card.locator('.poll-results')).toHaveCount(0);

  await card.getByRole('radio', { name: 'Samstag' }).check();
  await card.getByRole('button', { name: 'Antwort senden' }).click();
  await expect(page.locator('.toast')).toHaveText('Antwort gespeichert');
  const results = card.locator('.poll-results');
  await expect(results.locator('.poll-bar', { hasText: 'Samstag' })).toContainText('1 · 100 %');
  await expect(results.locator('.poll-bar', { hasText: 'Samstag' })).toContainText('Mitglied1');
  await expect(results.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('0 · 0 %');
  await shot(page, '34-umfrage');

  // Beantwortet: nicht mehr im Banner, am Brett als „beantwortet“.
  await page.goto('/app/#/termine');
  await expect(page.locator('.topbar-title')).toHaveText('Termine');
  await expect(page.locator('.board-entry-poll', { hasText: title })).toHaveCount(0);
  await page.goto('/app/#/brett');
  const onBoard = page.locator('.board-poll-card', { hasText: title });
  await expect(onBoard).toContainText('beantwortet');

  // Antwort ändern: Summen stimmen.
  await onBoard.getByRole('button', { name: 'Antwort ansehen' }).click();
  await card.getByRole('radio', { name: 'Sonntag' }).check();
  await card.getByRole('button', { name: 'Antwort ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Antwort geändert');
  await expect(results.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('1 · 100 %');
  await expect(results.locator('.poll-bar', { hasText: 'Samstag' })).toContainText('0 · 0 %');

  // Admin beendet die Umfrage vorzeitig.
  await admin.reload();
  const managed = admin.locator('.poll-managed', { hasText: title });
  await expect(managed.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('1 · 100 %');
  await managed.getByRole('button', { name: 'Beenden' }).click();
  await expect(admin.locator('.toast')).toHaveText('Umfrage beendet');

  // Danach keine Änderung mehr möglich; das Ergebnis bleibt sichtbar.
  await page.reload();
  await expect(card.locator('.poll-closed-note')).toContainText('Die Umfrage ist beendet');
  await expect(card.getByRole('button', { name: 'Antwort ändern' })).toHaveCount(0);
  await expect(card.getByRole('radio', { name: 'Samstag' })).toBeDisabled();
  await expect(results.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('1 · 100 %');
  // Beendete Umfragen findet man über das Brett.
  await page.goto('/app/#/brett');
  await expect(page.locator('.board-poll-card', { hasText: title })).toHaveCount(0);
  await page.getByRole('button', { name: 'Beendete Umfragen' }).click();
  await expect(page.locator('.poll-list-item', { hasText: title })).toContainText('beantwortet');

  // Aufräumen
  await admin.locator('.poll-managed', { hasText: title }).getByRole('button', { name: 'Löschen' }).click();
  await expect(admin.locator('.toast')).toHaveText('Umfrage gelöscht');
  await admin.close();
});

test('Geburtstage: Mitglied trägt seinen ein, ein anderes sieht ihn unter „Anstehende Geburtstage“, ausgeblendet verschwindet er', async ({
  page,
  browser,
}) => {
  // In drei Tagen (Zeitzone des Browsers; die der Kompanie verschiebt das höchstens um einen Tag, bleibt also in 7 Tagen).
  const in3 = new Date(Date.now() + 3 * 86400 * 1000);
  const member = await quietPage(browser);
  autoAsk(member);
  await login(member, 'mitglied1');
  await openKonto(member);
  await kontoBereich(member, 'Geburtstag');
  const card = member.locator('.birthday-card');
  await card.getByLabel('Tag').selectOption(String(in3.getDate()));
  await card.getByLabel('Monat').selectOption(String(in3.getMonth() + 1));
  await card.getByLabel('Jahr', { exact: true }).fill(String(in3.getFullYear() - 30));
  await expect(card.getByLabel('Anderen Mitgliedern zeigen')).toBeChecked();
  await expect(card.getByLabel(/Alter anzeigen/)).not.toBeChecked();
  await card.getByLabel(/Alter anzeigen/).check();
  await card.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await card.scrollIntoViewIfNeeded();
  await shot(member, '36-geburtstag-konto');

  // Ein anderes Mitglied sieht ihn oben unter Termine, mit Alter; eine Liste aller Geburtstage gibt es nicht.
  await login(page, 'mitglied2');
  await page.goto('/app/#/termine');
  const upcoming = page.locator('.birthdays-upcoming');
  await expect(upcoming.getByRole('heading', { name: 'Anstehende Geburtstage' })).toBeVisible();
  const entry = upcoming.locator('.birthday-item', { hasText: 'Mitglied1' });
  await expect(entry).toBeVisible();
  await expect(entry).toContainText('wird 30');
  await expect(entry).not.toContainText(String(in3.getFullYear() - 30));
  await shot(page, '35-geburtstage');
  await expect(upcoming.getByRole('button', { name: 'Alle Geburtstage' })).toHaveCount(0);

  // Admins stellen den Vorlauf ein: 1 Tag vorher → der Geburtstag in drei Tagen steht (noch) nicht drin.
  const admin = await quietPage(browser);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await admin.goto('/app/#/einstellungen/geburtstage');
  const days = admin.getByLabel('Anstehende Geburtstage anzeigen');
  await expect(days).toHaveValue('7');
  await days.selectOption('1');
  await expect(admin.locator('.toast')).toHaveText('Gespeichert');
  await page.reload();
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(page.locator('.birthday-item', { hasText: 'Mitglied1' })).toHaveCount(0);
  // Auf die Antwort warten, nicht auf den Toast: Der vom ersten Speichern kann noch zu sehen sein, und admin.close()
  // bräche das Speichern sonst ab (Vorlauf bliebe 1 Tag).
  const saved = admin.waitForResponse((r) => r.request().method() === 'PATCH' && decodeURIComponent(r.url()).includes('/admin/birthdays'));
  await days.selectOption('7');
  expect((await saved).ok()).toBe(true);
  await admin.close();
  await page.reload();
  await expect(page.locator('.birthday-item', { hasText: 'Mitglied1' })).toBeVisible();

  // „Anderen Mitgliedern zeigen“ aus: verschwindet.
  await card.getByLabel('Anderen Mitgliedern zeigen').uncheck();
  await card.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await page.goto('/app/#/termine');
  await page.reload();
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(page.locator('.birthday-item', { hasText: 'Mitglied1' })).toHaveCount(0);

  // Aufräumen
  await card.getByRole('button', { name: 'Entfernen' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag entfernt');
  await member.close();
});

test('Seite in der Mitgliederliste: Geburtstag und Eintrittsjahr nur, wem das Mitglied sie zeigt', async ({ page, browser }) => {
  // Die Verwaltung trägt den Eintritt mit Datum ein; die Anzeige wählt nur die Person, auf der Seite steht nur das Jahr.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await page
    .locator('.member-dates')
    .getByRole('button', { name: /^Eintritt/ })
    .click();
  const adminCard = page.locator('.member-join-year');
  await adminCard.getByLabel('Datum oder Jahr').fill('1.4.2005');
  await adminCard.getByRole('button', { name: 'Eintritt speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintritt gespeichert');
  await expect(adminCard).toContainText('Eingetreten am 01.04.2005');
  // Neben der Beschriftung „Eintritt“ nur das Datum, ohne „am“ (Issue #174)
  await expect(page.locator('.member-dates .member-date', { hasText: 'Eintritt' }).locator('.member-date-value')).toHaveText('01.04.2005');
  await expect(adminCard.getByLabel('Datum oder Jahr')).toHaveValue('01.04.2005');
  await expect(adminCard).toContainText('Mitgliedern anzeigen (wählt nur die Person selbst)');
  await expect(adminCard.getByLabel('Auf meiner Seite', { exact: false })).toHaveCount(0);

  // Mitglied2 zeigt den Geburtstag allen (mit Alter) und das Eintrittsjahr nur Mitgliedern.
  const member = await quietPage(browser);
  autoAsk(member);
  await login(member, 'mitglied2');
  await openKonto(member);
  await kontoBereich(member, 'Geburtstag');
  await kontoBereich(member, 'Eintritt');
  const birthday = member.locator('.birthday-card');
  await birthday.getByLabel('Tag').selectOption('12');
  await birthday.getByLabel('Monat').selectOption('3');
  await birthday.getByLabel('Jahr', { exact: true }).fill('1988');
  await birthday.getByLabel(/Alter anzeigen/).check();
  await expect(birthday.getByLabel(/Auf meiner Seite/)).toHaveValue('members');
  await birthday.getByLabel(/Auf meiner Seite/).selectOption('public');
  await expect(birthday).toContainText('Dort steht das ganze Datum mit deinem Alter.');
  await birthday.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  const joined = member.locator('.join-year-card');
  // Den eigenen Eintritt sieht das Mitglied nur; wählen kann es, wem er erscheint.
  await expect(joined).toContainText('Eingetreten am 01.04.2005');
  await expect(joined.getByLabel('Datum oder Jahr')).toHaveCount(0);
  await expect(joined.getByRole('button', { name: 'Entfernen' })).toHaveCount(0);
  await joined.getByLabel(/Auf meiner Seite/).selectOption('members');
  await joined.getByRole('button', { name: 'Anzeige speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Anzeige gespeichert');
  await joined.scrollIntoViewIfNeeded();
  await shot(member, '36b-eintritt-konto');
  await member.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(member.locator('.member-dates .member-date', { hasText: 'Eintritt' }).locator('.member-date-value')).toHaveText(
    '01.04.2005',
  );
  await openKonto(member);
  await kontoBereich(member, 'Geburtstag');
  await kontoBereich(member, 'Eintritt');

  // Ein anderes Mitglied sieht beides auf der Seite.
  const today = new Date();
  const age = today.getFullYear() - 1988 - (today.getMonth() < 2 || (today.getMonth() === 2 && today.getDate() < 12) ? 1 : 0);
  await login(page, 'mitglied1');
  await page.goto('/app/#/mitglieder/liste');
  await page.locator('.member-row', { hasText: 'Mitglied2' }).locator('.member-row-open').click();
  const facts = page.locator('.member-page .member-page-facts');
  await expect(facts).toHaveText(
    new RegExp(`^Geburtstag 12\\.03\\.1988 \\((${age - 1}|${age}|${age + 1}) Jahre\\) · Eintritt 01\\.04\\.2005$`),
  );
  await shot(page, '1d-mitglied-seite');

  // Ohne Anmeldung nur der Geburtstag.
  await page.context().clearCookies();
  await page.reload();
  await expect(facts).toHaveText(/^Geburtstag 12\.03\.1988 \(\d+ Jahre\)$/);

  // Ohne „Alter anzeigen“ nur Tag und Monat; „Nicht anzeigen“ blendet ihn aus.
  await birthday.getByLabel(/Alter anzeigen/).uncheck();
  await birthday.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await page.reload();
  await expect(facts).toHaveText('Geburtstag 12.03.');
  await birthday.getByLabel(/Auf meiner Seite/).selectOption('none');
  await birthday.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await page.reload();
  await expect(page.locator('.member-page').getByRole('heading', { name: 'Mitglied2' })).toBeVisible();
  await expect(facts).toHaveCount(0);

  // Aufräumen (WordPress behält die Daten zwischen den Läufen)
  await birthday.getByRole('button', { name: 'Entfernen' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag entfernt');
  await member.close();
  autoAsk(page);
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await page
    .locator('.member-dates')
    .getByRole('button', { name: /^Eintritt/ })
    .click();
  await adminCard.getByRole('button', { name: 'Entfernen' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintritt entfernt');
});

test('Inventar: anlegen, umlagern, Menge mit Grund ändern, Verlauf zeigt alle Schritte mit Namen', async ({ page }) => {
  const title = `Bierbank ${Date.now().toString(36)}`;
  autoAsk(page);
  // Mitglieder ohne das Recht sehen das Inventar nicht.
  await login(page, 'mitglied1');
  await page.goto('/app/#/inventar');
  await expect(page.locator('.topbar-title')).not.toHaveText('Inventar');

  // Admin (hat manage_inventory) öffnet es über „Verwaltung“.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Inventar');
  await expect(page.locator('.topbar-title')).toHaveText('Inventar');
  await page.getByRole('button', { name: '+ Eintrag anlegen' }).click();
  const form = page.locator('.inventory-form');
  await form.getByLabel('Bezeichnung').fill(title);
  await form.getByLabel('Menge').fill('10');
  await form.getByLabel('Einheit').fill('Stück');
  await form.getByLabel('Ort').fill('Lager');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintrag angelegt');
  const group = page.locator('.inventory-group', { hasText: title });
  await expect(group.locator('.inventory-sum')).toHaveText('10 Stück');

  // Umlagern: 4 in die Halle → zwei Einträge, die Summe bleibt.
  const lager = group.locator('.inventory-entry[data-location="Lager"]');
  await lager.getByRole('button', { name: 'Umlagern' }).click();
  const move = lager.locator('.inventory-move');
  await move.getByLabel('Menge').fill('4');
  await move.getByLabel('Zielort').fill('Halle');
  await move.getByLabel(/Grund/).fill('Sommerfest');
  await move.getByRole('button', { name: 'Umlagern' }).click();
  await expect(page.locator('.toast')).toHaveText('Umgelagert');
  await expect(group.locator('.inventory-group-places')).toHaveText('an 2 Orten');
  await expect(group.locator('.inventory-sum')).toHaveText('10 Stück');
  await expect(group.locator('.inventory-entry[data-location="Halle"] .inventory-qty-value')).toHaveText('4 Stück');
  await expect(lager.locator('.inventory-qty-value')).toHaveText('6 Stück');

  // Menge mit Grund ändern; −/+ ändern um eins.
  await lager.getByRole('button', { name: 'Bearbeiten' }).click();
  const edit = lager.locator('.inventory-form');
  await edit.getByLabel('Menge').fill('5');
  await edit.getByLabel(/Grund/).fill('Inventur');
  await edit.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintrag gespeichert');
  await expect(group.locator('.inventory-sum')).toHaveText('9 Stück');
  await group
    .locator('.inventory-entry[data-location="Halle"]')
    .getByRole('button', { name: /eins mehr/ })
    .click();
  await expect(group.locator('.inventory-sum')).toHaveText('10 Stück');
  await shot(page, '37-inventar');

  // Verlauf des Eintrags im Lager: angelegt, umgelagert, geändert – mit Namen und Gründen.
  await lager.getByRole('button', { name: 'Verlauf' }).click();
  await expect(page).toHaveURL(/#\/inventar\/verlauf\/\d+$/);
  const log = page.locator('.inventory-log-entry');
  await expect(log).toHaveCount(3);
  await expect(log.nth(0)).toContainText('Menge: 6 Stück → 5 Stück');
  await expect(log.nth(0)).toContainText('Grund: Inventur');
  await expect(log.nth(1)).toContainText('Umgelagert: 4 Stück von Lager nach Halle');
  await expect(log.nth(1)).toContainText('Grund: Sommerfest');
  await expect(log.nth(2)).toContainText('Angelegt mit 10 Stück in Lager');
  for (let i = 0; i < 3; i++) await expect(log.nth(i).locator('.inventory-log-user')).toHaveText(/admin/i);

  // Gesamter Verlauf: auch der neue Eintrag in der Halle (Umlagern und +1).
  await page.getByRole('button', { name: /Zurück zum Inventar/ }).click();
  await page.getByRole('button', { name: 'Gesamter Verlauf' }).click();
  const all = page.locator('.inventory-log-entry', { hasText: title });
  await expect(all).toHaveCount(5);
  await expect(all.filter({ hasText: 'Halle' }).first()).toContainText('Menge: 4 Stück → 5 Stück');

  // Zurück im Inventar ist die Gruppe noch aufgeklappt, wie beim Verlassen.
  await page.getByRole('button', { name: /Zurück zum Inventar/ }).click();
  await expect(group.locator('.inventory-entry[data-location="Halle"]')).toBeVisible();

  // Materialliste: Kategorie am Material gilt für alle Orte; ein weiterer Ort gehört zum selben Material.
  await group.getByRole('button', { name: 'Material bearbeiten' }).click();
  const material = group.locator('.inventory-material-form');
  await material.getByLabel('Kategorie (optional)').fill('Feste');
  await material.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Material gespeichert');
  await expect(group.locator('.inventory-entry[data-location="Halle"] .inventory-entry-meta')).toHaveText('Feste');
  await expect(lager.locator('.inventory-entry-meta')).toHaveText('Feste');
  await group.getByRole('button', { name: 'Ort hinzufügen' }).click();
  const place = group.locator('.inventory-material .inventory-form');
  await place.getByLabel(/Menge/).fill('2');
  await place.getByLabel('Ort').fill('Keller');
  await place.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintrag angelegt');
  await expect(group.locator('.inventory-group-places')).toHaveText('an 3 Orten');
  await expect(group.locator('.inventory-sum')).toHaveText('12 Stück');

  // Vormerken für heute über alle Orte: mehr als frei geht nicht, dann „Jetzt ausgeben“ vom ersten Ort, zurücknehmen.
  // Heute in der Zeitzone des Browsers (Europe/Berlin), nicht der des Testrechners: sonst scheitert der Test kurz nach Mitternacht.
  const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin' }).format(new Date());
  await group.getByRole('button', { name: 'Vormerken' }).click();
  const reserve = group.locator('.inventory-reserve-form');
  await reserve.getByLabel('Für').selectOption({ index: 1 });
  await reserve.getByLabel('Von').fill(today);
  await reserve.getByLabel('Bis').fill(today);
  await expect(reserve.locator('.inventory-free')).toHaveText('Im Zeitraum frei: 12 Stück');
  await reserve.getByLabel(/Menge/).fill('13');
  await reserve.getByRole('button', { name: 'Vormerken' }).click();
  await expect(reserve.locator('.form-error')).toHaveText('Im Zeitraum sind nur 12 Stück frei.');
  await reserve.getByLabel(/Menge/).fill('3');
  await reserve.getByRole('button', { name: 'Vormerken' }).click();
  await expect(page.locator('.toast')).toHaveText('Vorgemerkt');
  await expect(group.locator('.inventory-group-places')).toHaveText('an 3 Orten · 1 vorgemerkt');
  const reservation = group.locator('.inventory-reservation');
  await expect(reservation.locator('.badge')).toHaveText('heute abzuholen');
  // Normales Ausgeben warnt, wenn es danach für die Vormerkung nicht mehr reicht (12 − 3 = 9 frei), sperrt aber nicht.
  await lager.getByRole('button', { name: 'Ausgeben' }).click();
  const plainIssue = lager.locator('.inventory-issue-form');
  await plainIssue.getByLabel('Menge').fill('5');
  await expect(plainIssue.locator('.inventory-issue-warning')).toHaveCount(0);
  await plainIssue.getByLabel('Menge').fill('10');
  await expect(plainIssue.locator('.inventory-issue-warning')).toContainText('nur 9 Stück frei');
  await plainIssue.getByRole('button', { name: 'Abbrechen' }).click();
  await reservation.getByRole('button', { name: 'Jetzt ausgeben' }).click();
  const issueNow = reservation.locator('.inventory-reservation-issue');
  await expect(issueNow.locator('.inventory-issue-place[data-location="Halle"] input')).toHaveValue('3');
  await issueNow.getByRole('button', { name: 'Ausgeben' }).click();
  await expect(page.locator('.toast')).toHaveText('Ausgegeben');
  await expect(group.locator('.inventory-sum')).toHaveText('9 Stück im Lager · 3 Stück ausgegeben');
  const issuedRow = group.locator('.inventory-issued-entry');
  await expect(issuedRow.locator('.inventory-entry-meta')).toContainText('zurück bis');
  await page.getByRole('button', { name: 'Vormerkungen' }).click();
  await expect(page.locator('.inventory-reservation-issued .inventory-reservation', { hasText: title })).toContainText('Halle');
  await page.goBack();
  await issuedRow.getByRole('button', { name: 'Zurücknehmen' }).click();
  await issuedRow.locator('.inventory-return-form').getByRole('button', { name: 'Zurücknehmen' }).click();
  await expect(page.locator('.toast')).toHaveText('Zurückgenommen');
  await expect(group.locator('.inventory-sum')).toHaveText('12 Stück');

  // Aufräumen: Einträge löschen; das Material bleibt ohne Bestand, bis es selbst gelöscht wird.
  for (const where of ['Halle', 'Keller', 'Lager']) {
    await group.locator(`.inventory-entry[data-location="${where}"]`).getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.toast')).toHaveText('Eintrag gelöscht');
    await expect(group.locator(`.inventory-entry[data-location="${where}"]`)).toHaveCount(0);
  }
  await expect(group.locator('.inventory-group-places')).toHaveText('kein Bestand');
  await group.getByRole('button', { name: 'Material löschen' }).click();
  await expect(page.locator('.toast')).toHaveText('Material gelöscht');
  await expect(page.locator('.inventory-group', { hasText: title })).toHaveCount(0);
});
