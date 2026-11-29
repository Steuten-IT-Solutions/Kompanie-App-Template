import { config, toLogin } from './api';
import { alertAsk, confirmAsk } from './ask';
import { t } from './i18n';
import { previewRole } from './preview';
import {
  AFTER_RESET,
  RESET_KEY,
  afterCheck,
  afterStart,
  readResetAt,
  restore,
  snapshot,
  takeLoginParam,
  withLoginParam,
} from './loginRepair';

/**
 * Beim Start: Kam die Anmeldung auf dem Gerät an? Ablauf und Gründe stehen in loginRepair.ts (dort die reine Logik).
 * Läuft nur, wenn die Adresse `?anmeldung=…` trägt, also direkt nach einer Anmeldung oder einem Zurücksetzen.
 */
export function checkLoginOnStart(): void {
  if (!config) return;
  const { value, rest } = takeLoginParam(window.location.href);
  if (value === null) return;
  // Den Wert gleich aus der Adresse nehmen: Ein Neuladen soll nicht noch einmal prüfen.
  history.replaceState(history.state, '', rest);
  const step = afterStart(value, !!config.user, !!previewRole());
  if (step === 'ask-login') {
    void askLoginAgain();
  } else if (step === 'check') {
    void checkServer();
  }
}

async function checkServer(): Promise<void> {
  let status: number | null;
  try {
    // Gilt nur mit gültigem Anmelde-Cookie (WordPress: /app/csrf, eigenständig: /auth/csrf); am Service Worker vorbei.
    const res = await fetch(config!.csrf.refreshUrl, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { Accept: 'application/json' },
    });
    status = res.status;
  } catch {
    status = null;
  }
  const action = afterCheck(status, readResetAt(storage()), Date.now());
  if (action === 'reload') {
    // Der Server kennt die Anmeldung, nur die gezeigte Seite stammte aus dem Speicher.
    window.location.reload();
  } else if (action === 'reset') {
    await resetDevice();
  } else if (action === 'hint') {
    await alertAsk(
      t(
        'Deine Anmeldung wird auf diesem Gerät nicht gespeichert. Bitte prüfe in den Einstellungen des Handys, ob Datum und Uhrzeit automatisch gestellt werden und ob der Browser Cookies für diese Seite erlaubt. Hilft das nicht, melde dich im Browser an statt in der installierten App.',
      ),
      { title: t('Anmeldung klappt nicht') },
    );
  }
}

/**
 * Service Worker, Zwischenspeicher und (über den Server, Clear-Site-Data) Cookies und Speicher der App auf diesem Gerät
 * zurücksetzen. Was in localStorage steht (Einstellungen, noch nicht gesendete Änderungen), schreibt die App danach
 * zurück: Es hat mit der Anmeldung nichts zu tun.
 */
async function resetDevice(): Promise<void> {
  const local = storage();
  const saved = snapshot(local);
  try {
    const regs = (await navigator.serviceWorker?.getRegistrations?.()) ?? [];
    await Promise.all(regs.map((r) => r.unregister()));
  } catch {
    // ohne Service Worker nichts zu tun
  }
  try {
    const keys = await caches.keys();
    await Promise.all(keys.map((k) => caches.delete(k)));
  } catch {
    // ohne Zwischenspeicher nichts zu tun
  }
  if (config!.resetUrl) {
    try {
      // Der Browser löscht erst, dann kommt die Antwort an.
      await fetch(config!.resetUrl, { method: 'POST', credentials: 'same-origin', cache: 'no-store' });
    } catch {
      // keine Verbindung: Was die App selbst zurücksetzen konnte, ist trotzdem weg.
    }
  }
  restore(local, saved);
  try {
    local?.setItem(RESET_KEY, String(Date.now()));
  } catch {
    // Ohne Speicher gibt es beim nächsten Fehlschlag kein zweites Zurücksetzen-Verbot; harmlos, nur einmal je Anmeldung.
  }
  window.location.replace(withLoginParam(config!.appUrl, AFTER_RESET, window.location.href));
}

async function askLoginAgain(): Promise<void> {
  const ok = await confirmAsk(
    t(
      'Deine Anmeldung kam auf diesem Gerät nicht an. Die App hat ihre gespeicherten Daten hier deshalb erneuert. Bitte melde dich noch einmal an.',
    ),
    { title: t('Bitte noch einmal anmelden'), okLabel: t('Anmelden') },
  );
  if (ok) toLogin();
}

function storage(): Storage | null {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}
