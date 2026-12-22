import { expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, adminMenu, STANDALONE, login, shot, smallestStackGap } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Admin richtet Kalender, Galerie und Neuigkeiten in der App ein', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await expect(page.locator('.topbar-title')).toHaveText('Einstellungen');
  const open = async (title: string) => {
    await page.goto('/app/#/einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText(title, { exact: true }) })
      .click();
  };
  // Zwischenspeicher-Dauer (Issue #177): 1441 lehnt schon das Feld ab; eine reine Änderung der Minuten wird gespeichert.
  const cacheMinutes = async () => {
    const cal = page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
    const field = cal.getByLabel('Aktualisieren alle … Minuten');
    await expect(field).toHaveValue('15');
    await field.fill('1441');
    await cal.getByRole('button', { name: 'Speichern' }).click();
    expect(await field.evaluate((el: HTMLInputElement) => el.validity.rangeOverflow && el.validationMessage !== '')).toBe(true);
    await expect(page.locator('.toast')).toHaveCount(0);
    await field.fill('30');
    await cal.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.reload();
    await expect(
      page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' }).getByLabel('Aktualisieren alle … Minuten'),
    ).toHaveValue('30');
    await page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' }).getByLabel('Aktualisieren alle … Minuten').fill('15');
    await page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' }).getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.locator('.toast').waitFor({ state: 'detached' });
  };
  if (!STANDALONE) {
    // WordPress: Neuigkeiten aus den Beiträgen der Seite oder in der App; Kalender und Galerie sind einstellbar.
    // Die Test-Instanz hat keine Attrappen für Google, deshalb nur Speichern und Prüfen der Eingabe.
    await expect(page.locator('.settings-link').filter({ has: page.getByText('Galerie', { exact: true }) })).toBeVisible();
    await open('Neuigkeiten');
    await expect(page.locator('.settings-section', { hasText: 'Neuigkeiten' }).getByLabel('Quelle')).toHaveValue('site');
    await open('Kalender');
    await cacheMinutes();
    const cal = page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
    await cal.locator('input[type=url]').fill('ftp://falsch');
    await cal.getByRole('button', { name: 'Speichern' }).click();
    await expect(cal.locator('.form-error')).toBeVisible();
    return;
  }
  await open('Kalender');
  await expect(page.getByText('✓ Eingerichtet über die iCal-Adresse.')).toBeVisible();
  await expect(page.getByText('https://kalender.test')).toHaveCount(0); // geheime Adresse wird nicht angezeigt

  await page.getByRole('button', { name: 'Kalender testen' }).click();
  await expect(page.getByText(/3 Termine gefunden/)).toBeVisible();
  await cacheMinutes();

  const cal = page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
  // Speichern ohne Änderung ist kein Fehler.
  await cal.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Nichts geändert – der Kalender ist schon eingerichtet.');
  await cal.getByLabel('Neue iCal-Adresse (ersetzt die bisherige)').fill('ftp://falsch');
  await cal.getByRole('button', { name: 'Speichern' }).click();
  await expect(cal.locator('.form-error')).toBeVisible();

  await open('Galerie');
  const gallery = page.locator('.settings-section', { has: page.getByRole('heading', { name: 'Galerie', exact: true }) });
  await expect(gallery.getByText('test@example.iam.gserviceaccount.com')).toBeVisible();
  await gallery.getByRole('button', { name: 'Jetzt abgleichen' }).click();
  await expect(gallery.getByText('Fertig: 3 Alben, 6 Bilder und Videos.')).toBeVisible();

  await open('Neuigkeiten');
  const news = page.locator('.settings-section', { hasText: 'Neuigkeiten' });
  await news.getByRole('button', { name: 'Neuigkeiten testen' }).click();
  await expect(news.getByText('2 Beiträge gefunden.')).toBeVisible();
  await page.goto('/app/#/einstellungen');
  await expect(page.locator('.settings-link').first()).toBeVisible();
  await shot(page, '18-einstellungen');
});

test('Admin stellt den internen Kalender auf „In der App pflegen“ um, legt einen Termin an, Mitglieder sehen ihn', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const section = () => page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
  const source = async (label: string) => {
    await page.goto('/app/#/einstellungen/kalender');
    await section().getByLabel('Quelle').selectOption({ label });
    await section().getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.locator('.toast').waitFor({ state: 'detached' });
  };
  await source('In der App pflegen');
  await expect(section().getByText('✓ Die Termine werden in der App gepflegt.')).toBeVisible();
  await expect(section().getByLabel('Aktualisieren alle … Minuten')).toHaveCount(0);
  await shot(page, 'kalender-quelle');
  // Zu- und Absagen sind erst nach dem Einschalten da; die Erinnerung steht darunter.
  const responses = page.locator('#einstellungen-zu-und-absagen');
  await expect(responses.getByRole('checkbox', { name: /An Zu- und Absage erinnern/ })).toHaveCount(0);
  await responses.getByRole('checkbox', { name: /Zu- und Absagen bei Terminen/ }).check();
  await expect(responses.getByRole('checkbox', { name: /An Zu- und Absage erinnern/ })).toBeChecked();
  await responses.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.locator('.toast').waitFor({ state: 'detached' });

  await page.goto('/app/#/termine');
  await page.getByRole('button', { name: 'Internen Kalender verwalten' }).click();
  await expect(page.getByRole('heading', { name: 'Kommend im internen Kalender' })).toBeVisible();
  await page.getByRole('button', { name: '+ Internen Termin anlegen' }).click();
  const form = page.locator('.event-form');
  await expect(form.getByRole('heading', { name: 'Neuer interner Termin' })).toBeVisible();
  await form.getByLabel('Titel').fill('E2E Vorstandssitzung');
  await form.getByLabel('Datum').fill(new Date(Date.now() + 5 * 86400_000).toISOString().slice(0, 10));
  await form.getByLabel('Beginn (optional)').fill('19:30');
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Termin angelegt');
  await expect(page.locator('.card-list .row-title', { hasText: 'E2E Vorstandssitzung' })).toBeVisible();
  await shot(page, 'kalender-pflegen');

  // Mitglieder sehen ihn im internen Kalender, Gäste nicht.
  await login(page, 'mitglied1');
  await page.goto('/app/#/termine');
  await expect(page.locator('.event-title', { hasText: 'E2E Vorstandssitzung' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Internen Kalender verwalten' })).toHaveCount(0);
  // Zu- und absagen direkt unter dem Termin; ein zweiter Tipp nimmt die Antwort zurück.
  const card = page.locator('.card.event', { hasText: 'E2E Vorstandssitzung' });
  await card.getByRole('button', { name: 'Zusagen' }).click();
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card.locator('.event-response-counts')).toHaveText('1 Zusage');
  await shot(page, 'termin-zusagen');
  // Aufgeklappt: Kasten „Deine Zusage“; das Feld für den Hinweis erst nach „+ Hinweis hinzufügen“, der Knopf
  // „Speichern“ klebt nicht am Feld darüber. Gespeichert steht der Hinweis als Text da.
  await card.locator('.event-head').click();
  const mine = card.locator('.event-mine');
  await expect(mine.locator('.event-mine-title')).toHaveText('Deine Zusage');
  await expect(mine.getByLabel('Hinweis zu deiner Zusage')).toHaveCount(0);
  await mine.getByRole('button', { name: '+ Hinweis hinzufügen' }).click();
  await mine.getByLabel('Hinweis zu deiner Zusage').fill('komme später');
  const saveNote = mine.getByRole('button', { name: 'Speichern', exact: true });
  await expect(saveNote).toBeVisible();
  expect((await smallestStackGap(mine.locator('.stack'))).gap).toBeGreaterThanOrEqual(12);
  await saveNote.click();
  await expect(mine.locator('.event-mine-note')).toContainText('komme später');
  await expect(mine.getByLabel('Hinweis zu deiner Zusage')).toHaveCount(0);
  // Aktionen gleich breit in einer Reihe, auch auf schmalen Handys (360 px)
  const viewport = page.viewportSize()!;
  await page.setViewportSize({ width: 360, height: 800 });
  const actions = card.locator('.event-action');
  const boxes = await Promise.all((await actions.all()).map((a) => a.boundingBox()));
  expect(boxes.length).toBeGreaterThan(0);
  expect(new Set(boxes.map((b) => Math.round(b!.y))).size).toBe(1);
  expect(new Set(boxes.map((b) => Math.round(b!.width))).size).toBe(1);
  await shot(page, 'termin-aufgeklappt');
  await page.setViewportSize(viewport);
  await card.locator('.event-head').click();
  await card.getByRole('button', { name: 'Zugesagt' }).click();
  await expect(card.getByRole('button', { name: 'Zusagen' })).toHaveAttribute('aria-pressed', 'false');
  await expect(card.locator('.event-response-counts')).toHaveCount(0);
  // Ohne Netz: Die Zusage wird vorgemerkt, übersteht einen Neustart und geht online von selbst raus.
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  await expect(card).toBeVisible();
  await page.context().setOffline(true);
  try {
    await card.getByRole('button', { name: 'Zusagen' }).click();
    await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
    await expect(card.locator('.event-response-counts')).toHaveText('1 Zusage');
    await expect(card.locator('.event-response-pending')).toContainText('Noch nicht übertragen');
    await page.reload();
    await expect(page.locator('.offline')).toBeVisible();
    await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
    await expect(card.locator('.event-response-pending')).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
  await expect(page.locator('.toast')).toHaveText('Offline vorgemerkte Zu- und Absagen übertragen');
  await expect(card.locator('.event-response-pending')).toHaveCount(0);
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
  // Gegenprobe vom Server, dann wieder zurücknehmen
  await page.reload();
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
  await card.getByRole('button', { name: 'Zugesagt' }).click();
  await expect(card.locator('.event-response-counts')).toHaveCount(0);
  // Server gestört (503): Die Absage wird vorgemerkt statt nur gemeldet. Lehnt der Server sie beim Nachsenden ab (hier
  // Frist vorbei, 409), steht oben „Nicht übertragen“, auch nach dem Neuladen, bis man es wegtippt.
  const ownResponse = (url: URL) => /\/calendar\/[^/]+\/response(?:$|[?&])/.test(decodeURIComponent(url.href));
  const answer = (status: number, code: string, message: string) => (route: import('@playwright/test').Route) =>
    route.request().method() === 'GET'
      ? route.continue()
      : route.fulfill({ status, contentType: 'application/json', body: JSON.stringify({ code, message }) });
  await page.route(ownResponse, answer(503, 'unavailable', 'Server gestört'));
  await card.getByRole('button', { name: 'Absagen' }).click();
  await expect(card.getByRole('button', { name: 'Abgesagt' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card.locator('.event-response-pending')).toContainText('Noch nicht übertragen');
  await page.unroute(ownResponse);
  await page.route(ownResponse, answer(409, 'responses_closed', 'Für diesen Termin kannst du nicht mehr zu- oder absagen.'));
  await page.evaluate(() => window.dispatchEvent(new Event('online')));
  const rejected = page.locator('.offline-rejected');
  await expect(rejected).toContainText(
    'Zu- oder Absage zu „E2E Vorstandssitzung“: Für diesen Termin kannst du nicht mehr zu- oder absagen.',
  );
  await expect(card.locator('.event-response-pending')).toHaveCount(0);
  await page.unroute(ownResponse);
  await page.reload();
  await expect(rejected).toBeVisible();
  await rejected.getByRole('button', { name: 'Gelesen' }).click();
  await expect(rejected).toHaveCount(0);
  await page.reload();
  await expect(card).toBeVisible();
  await expect(rejected).toHaveCount(0);
  await expect(card.getByRole('button', { name: 'Absagen' })).toHaveAttribute('aria-pressed', 'false');
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.reload();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toHaveCount(0);
  await page.goto('/app/#/termine');
  await expect(page.locator('.events, .empty').first()).toBeVisible();
  await expect(page.locator('.event-title', { hasText: 'E2E Vorstandssitzung' })).toHaveCount(0);

  // Begleitung und Plätze (Issue #573): 2 Plätze, der Admin kommt mit einer Begleitperson, das Mitglied kommt auf die
  // Warteliste und rückt nach, sobald der Admin allein kommt.
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/termine');
  const adminCard = page.locator('.card.event', { hasText: 'E2E Vorstandssitzung' });
  await adminCard.locator('.event-head').click();
  const settings = adminCard.getByRole('button', { name: 'Termin einstellen' });
  await settings.click();
  await adminCard.getByRole('checkbox', { name: 'Begleitpersonen erlauben' }).check();
  await adminCard.getByRole('checkbox', { name: 'Plätze begrenzen' }).check();
  await adminCard.getByLabel('Anzahl der Plätze (Zusagen und Begleitung)').fill('2');
  await adminCard.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(adminCard.getByRole('checkbox', { name: 'Begleitpersonen erlauben' })).toBeChecked();
  await settings.click();
  await expect(adminCard.locator('.event-settings-summary')).toHaveText('Begleitung erlaubt · 2 Plätze');
  await adminCard.getByRole('button', { name: 'Zusagen' }).click();
  // Begleitung mit + und −, gespeichert kurz nach dem letzten Tipp
  await adminCard.getByRole('button', { name: 'Eine Begleitperson mehr' }).click();
  await expect(adminCard.locator('.event-response-counts')).toHaveText('1 Zusage (+1 Begleitung) · 2 von 2 Plätzen belegt');
  await shot(page, 'termin-plaetze');
  await login(page, 'mitglied1');
  await page.goto('/app/#/termine');
  await card.getByRole('button', { name: 'Zusagen' }).click();
  await expect(card.getByRole('button', { name: 'Warteliste' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card.locator('.event-response-waiting')).toContainText('Du stehst auf Platz 1 der Warteliste');
  await expect(card.locator('.event-response-counts')).toHaveText(
    '1 Zusage (+1 Begleitung) · 2 von 2 Plätzen belegt · 1 auf der Warteliste',
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/termine');
  await adminCard.locator('.event-head').click();
  await adminCard.getByRole('button', { name: 'Eine Begleitperson weniger' }).click();
  await expect(adminCard.locator('.event-response-counts')).toHaveText('2 Zusagen · 2 von 2 Plätzen belegt');
  // Die Namen im Fenster: über die Zahl der Zusagen und über den Knopf „Rückmeldungen“
  const names = page.getByRole('dialog', { name: 'Rückmeldungen' });
  await adminCard.getByRole('button', { name: '2 Zusagen · 2 von 2 Plätzen belegt' }).click();
  await expect(names.locator('.event-response-group', { hasText: 'Zugesagt' }).locator('li')).toHaveCount(2);
  await names.getByRole('button', { name: 'Schließen' }).click();
  await adminCard.getByRole('button', { name: 'Rückmeldungen', exact: true }).click();
  await expect(names.locator('.event-response-group', { hasText: 'Zugesagt' }).locator('li')).toHaveCount(2);
  await names.getByRole('button', { name: 'Schließen' }).click();
  await login(page, 'mitglied1');
  await page.goto('/app/#/termine');
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');

  // Zurück zur bisherigen Quelle (die anderen Tests erwarten den Kalender aus der iCal-Adresse bzw. ohne Kalender).
  await login(page, 'admin', ADMIN_PASSWORD);
  await source('iCal-Adresse');
  await page.goto('/app/#/termine');
  await expect(page.getByRole('button', { name: 'Internen Kalender verwalten' })).toHaveCount(0);
});

test('Admin verbindet die App mit Google (Google simuliert) und trennt wieder', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  // In der Übersicht über Kalender und Galerie (die Übersicht erscheint erst nach dem Laden)
  await expect(page.locator('.settings-link', { hasText: 'Google-Zugang' })).toBeVisible();
  const order = await page.locator('.settings-link .row-title').allTextContents();
  expect(order.indexOf('Google-Zugang')).toBeLessThan(order.indexOf('Kalender'));
  expect(order.indexOf('Google-Zugang')).toBeLessThan(order.indexOf('Galerie'));
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Google-Zugang', { exact: true }) })
    .click();
  const google = page.locator('#einstellungen-google');
  await expect(google.getByRole('heading', { name: 'Google-Zugang' })).toBeVisible();
  // Mit dem Dienstkonto als Alternative
  await expect(google.getByText('Alternative: Dienstkonto mit JSON-Schlüssel')).toBeVisible();
  const redirect = await google.getByLabel('Weiterleitungs-URI (im OAuth-Client bei Google eintragen)').inputValue();
  expect(redirect).toMatch(STANDALONE ? /\/google\/callback$/ : /\/wp-admin\/admin-post\.php$/);

  // Google selbst: Anmeldung und Zustimmung überspringen, mit Code zurück an die Weiterleitungs-URI.
  let authorize: URL | null = null;
  await page.route('https://accounts.google.com/**', (route) => {
    authorize = new URL(route.request().url());
    const back = new URL(authorize.searchParams.get('redirect_uri')!);
    back.searchParams.set('state', authorize.searchParams.get('state')!);
    back.searchParams.set('code', 'TESTCODE');
    return route.fulfill({ status: 302, headers: { Location: back.toString() } });
  });
  await google.getByLabel('Client-ID').fill('1-e2e.apps.googleusercontent.com');
  await google.getByLabel('Clientschlüssel (Client-Secret)').fill('GOCSPX-e2e');
  await google.getByRole('button', { name: 'Speichern und mit Google verbinden' }).click();
  await expect(google.getByRole('status')).toContainText('Mit Google verbunden (kompanie@example.org)');
  await expect(page).toHaveURL(/#\/einstellungen\/google$/);
  expect(authorize!.searchParams.get('redirect_uri')).toBe(redirect);
  expect(authorize!.searchParams.get('scope')).toContain('calendar.readonly');
  await expect(google.getByText('Es darf auch den Kalender lesen.')).toBeVisible();
  expect(page.url()).not.toContain('google=1'); // Hinweis nur einmal
  await page.goto('/app/#/einstellungen/galerie');
  await expect(page.locator('.settings-section', { has: page.getByRole('heading', { name: 'Galerie', exact: true }) })).toContainText(
    'die Verbindung mit Google (kompanie@example.org)',
  );
  await page.goto('/app/#/einstellungen/google');
  await shot(page, '18b-google-zugang');

  await google.getByRole('button', { name: 'Verbindung trennen' }).click();
  await askOk(page);
  await expect(google.getByRole('button', { name: 'Speichern und mit Google verbinden' })).toBeVisible();
  await expect(google.getByLabel('Client-ID')).toHaveValue('1-e2e.apps.googleusercontent.com');
});
