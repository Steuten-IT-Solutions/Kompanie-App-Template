// Zuerst: Desktop-Ansicht im Handy-Browser ausgleichen.
import './viewport';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
// Früh laden: fängt das Android-Installationsangebot ab, bevor React startet.
import { isStandalone } from './install';
import App from './App';
import { config, preparePreview } from './api';
import { dataUpdated } from './dataCache';
import { handlePageMessage } from './pageUpdate';
import { watchForUpdates } from './appUpdate';
import { deviceStore } from './deviceStore';
import { previewRole } from './preview';
import { skeletons } from './skeleton';
import { checkPushOnStart } from './push';
import { takeRememberedRoute } from './share';
import { watchRuntimeErrors } from './lastError';
import { watchSharpS } from './sharpS';
import { watchButtonWords } from './buttonWords';
import { afterBackSync, initBackClose, openBackLayer } from './backClose';
import { beforeLeave, initUnsaved } from './unsaved';
import { setLeaveGuard } from './router';
import { confirmAsk } from './ask';
import { t } from './i18n';
import { initTileLayouts } from './tileStore';
import { afterLoad } from './afterLoad';
import { onServiceWorkerMessage } from './earlyMessages';
import { backgroundUploadFinished } from './uploadQueue';
import { checkLoginOnStart } from './loginCheck';
// Schriften für Überschriften, lokal gebündelt (kein Abruf bei Google).
import './generated/fonts';
import './generated/theme.css';
import './styles.css';
import { applyTheme, loadTheme } from './theme';

// Gewählte Darstellung (hell, dunkel, wie Gerät) vor dem ersten Zeichnen setzen.
applyTheme(loadTheme());
window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', () => applyTheme(loadTheme()));

// Teilbarer Link …/installieren/ (auch ?kompanie_app=installieren oder ?r=/installieren)
// → Anleitung in der App (#/installieren).
function sharedInstallLink(): boolean {
  const { pathname, search } = window.location;
  const q = new URLSearchParams(search);
  const target = q.get('kompanie_app') ?? q.get('r') ?? pathname;
  return /(^|\/)installieren\/?$/.test(target);
}
if (config && sharedInstallLink()) {
  history.replaceState(null, '', config.appUrl + '#/installieren');
}
// Gerade angemeldet oder Daten zurückgesetzt (?anmeldung=…): Kam die Anmeldung auf dem Gerät an? (loginRepair.ts)
checkLoginOnStart();
// Gerade angemeldet: zurück auf die Seite, von der aus es zur Anmeldung ging (z. B. ein geteilter Link).
if (config?.user) {
  const route = takeRememberedRoute();
  if (route) history.replaceState(null, '', config.appUrl + route);
}
// Vom Home-Bildschirm gestartet: nicht auf der Anleitung landen, sondern bei den Terminen.
if (isStandalone() && window.location.hash.startsWith('#/installieren')) {
  history.replaceState(null, '', window.location.pathname);
}

// „Zurück“ schließt offene Fenster; nach dem Neuladen mit offenem Fenster den übrigen Eintrag im Verlauf überspringen.
initBackClose();
// Nicht gespeicherte Eingaben: vor dem Verlassen nachfragen (unsaved.ts).
initUnsaved((message) => confirmAsk(message, { title: t('Nicht gespeichert'), okLabel: t('Verlassen') }), { openBackLayer, afterBackSync });
setLeaveGuard(beforeLeave);

// Letzte Fehlermeldung für „Fehler melden“ (Issue #64)
watchRuntimeErrors();
// Großes ẞ statt „SS“ in Plaketten, Überschriften und Schaltflächen in Großbuchstaben.
watchSharpS();
// Wörter in Knöpfen nur trennen, wenn sie allein nicht hineinpassen.
watchButtonWords();

/**
 * Gerüste der Seiten vom Gerät (skeleton.tsx), getrennt nach Version und Benutzer. Höchstens kurz darauf warten: Ein
 * langsamer Speicher soll den Start nicht aufhalten. In der Vorschau nicht: Sie zeigt die App einer anderen Rolle.
 */
function restoreSkeletons(): Promise<unknown> {
  if (!config || previewRole() || !('caches' in window)) return Promise.resolve();
  const scope = `${config.version}|${config.user?.id ?? 'gast'}`;
  const restoring = skeletons.restore(scope, deviceStore('kompanie-ansicht-geruest-v1', 80)).catch(() => undefined);
  return Promise.race([restoring, new Promise((resolve) => setTimeout(resolve, 300))]);
}

// Vorschau „App als Rolle ansehen“ (Issue #63): erst die Konfiguration der Rolle holen, dann starten.
void Promise.all([preparePreview(), restoreSkeletons()]).then(([notice]) => {
  // Vorgemerkte Anordnungen der Kacheln (ohne Verbindung geändert) gelten sofort und gehen an den Server.
  initTileLayouts();
  createRoot(document.getElementById('root')!).render(
    <StrictMode>
      <App notice={notice} />
    </StrictMode>,
  );
});

const cfg = config;
if ('serviceWorker' in navigator && cfg) {
  // Neue Daten aus dem Hintergrund (public/sw.js, Issue #108): offene Ansichten neu laden.
  onServiceWorkerMessage((e: MessageEvent) => {
    if (e.data?.type === 'kompanie-data') dataUpdated();
    // Aktuelle App-Seite aus dem Hintergrund (Seite kam sofort aus dem Speicher)
    else if (e.data?.type === 'kompanie-page') handlePageMessage(e.data);
    // Hochladen im Hintergrund fertig (uploadQueue.ts)
    else if (e.data?.type === 'kompanie-upload' && typeof e.data.title === 'string')
      backgroundUploadFinished(e.data.title, String(e.data.id ?? ''));
  });
  afterLoad(() => {
    // Der Service Worker erfährt so, wo API und Programmdateien liegen.
    const src = document.querySelector<HTMLScriptElement>('script[type="module"][src]')?.src ?? location.href;
    const assets = src.includes('/assets/') ? src.slice(0, src.lastIndexOf('/assets/') + 1) : new URL('.', src).href;
    const sw = new URL(cfg.swUrl, location.href);
    sw.searchParams.set('api', new URL(cfg.apiBase, location.href).href);
    sw.searchParams.set('assets', assets);
    // Neue Version beim Zurückholen der App erkennen und den Neustart anbieten (appUpdate.ts).
    watchForUpdates(cfg.appUrl);
    navigator.serviceWorker
      .register(sw.toString(), { scope: cfg.appUrl })
      // In der Vorschau nicht: Der Server lehnt dort jede Änderung ab (auch das Freigeben fremder Abos).
      .then(() => (previewRole() ? undefined : checkPushOnStart()))
      .catch(() => {
        /* Ohne Service Worker läuft die App trotzdem, nur nicht offline. */
      });
  });
}
