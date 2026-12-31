/* Service Worker der App (Bereich: Adresse der App).
 *
 * - Programmdateien (Hash-Dateinamen, auch die erst bei Bedarf geladenen Teile) und Icons → beim Installieren
 *   vorab gespeichert (Liste setzt der Build ein), danach zuerst aus dem Speicher. Jeder Build hat einen eigenen
 *   Speicher; unveränderte Dateien übernimmt er aus dem der vorigen Version, statt sie neu zu laden. Beim Aktivieren
 *   werden die Speicher der alten Versionen gelöscht.
 * - App-Seite → beim Installieren gespeichert (passt so nach einem Update zu den neuen Programmdateien und ist schon
 *   nach dem ersten Besuch offline da). Beim Öffnen sofort die gespeicherte Fassung, ohne auf den Server zu warten
 *   (appPage); die aktuelle holt der Service Worker im Hintergrund und meldet dem neuen Fenster, was sich an der
 *   Konfiguration geändert hat ({type: 'kompanie-page', ...}, siehe pageChange; die App übernimmt neue Tokens und lädt
 *   neu, wenn sich mehr geändert hat). Aus dem Netz (höchstens NAVIGATION_TIMEOUT_MS warten, wenn eine gespeicherte
 *   Fassung da ist, schlechtes Mobilnetz) kommt sie kurz nach einer eigenen Änderung (z. B. Anmeldung), mit Parametern
 *   in der Adresse und wenn die Seite von außerhalb der App aufgerufen wird (z. B. Rückkehr von der Anmeldeseite von
 *   WordPress); ohne Netz die gespeicherte. Nur HTML gilt als App-Seite (nicht z. B. ein direkt geöffnetes Foto).
 * - API-Antworten → zuerst aus dem Netz; ohne Netz die letzte Version (höchstens DATA_MAX Einträge, die ältesten
 *   fallen zuerst heraus; die App-Seite zählt nicht mit).
 *   Mit dem Header X-Kompanie-Stale-Ok (setzt die App bei GET, Issue #108): Ist eine Version für dieselbe Person
 *   gespeichert (X-Kompanie-User, beim Speichern an der Antwort vermerkt), kommt sie sofort; die Antwort aus dem Netz
 *   holt der Service Worker im Hintergrund. So sieht nach einem Wechsel des Kontos niemand die Daten der Person davor.
 *   Ist die Antwort anders (oder ein Fehler), meldet er das den Fenstern der App ({type: 'kompanie-data', url}), die
 *   die Ansicht dann neu lädt: Dieses Neuladen (bis FRESH_MS danach, nur in den gemeldeten Fenstern) kommt aus dem
 *   Speicher, ohne zweite Anfrage; nach
 *   einem Fehler geht es direkt ans Netz, damit die App ihn sieht. Jede eigene Änderung (API-Anfrage außer GET; nicht
 *   die Abfrage des Push-Status beim Start) beendet das sofort, und was vor ihr gespeichert wurde, kommt erst wieder
 *   sofort, wenn es danach einmal aus dem Netz kam (Zeitpunkt der Änderung bleibt gespeichert, auch über ein Neuladen
 *   hinweg). Schlechtes Netz: Antwortet das Netz nicht binnen API_TIMEOUT_MS (oder gar nicht), kommt die gespeicherte
 *   Version derselben Person, gekennzeichnet mit X-Kompanie-Stale: 1 (die App zeigt dann „Schlechte Verbindung“); kommt
 *   die Antwort aus dem Netz später doch noch, wird sie gespeichert und den Fenstern gemeldet wie oben.
 *   Mit X-Kompanie-Prefetch dazu (Vorabladen im Leerlauf beim Start): Ist eine solche Version gespeichert, kommt nur
 *   sie, ohne Anfrage im Hintergrund; sonst wie oben aus dem Netz. So geht beim Start nur an den Server, was auf dem
 *   Gerät noch fehlt.
 * - Dokumente (<App>/dokument/<id>?v=<Fassung>, Issue #2) → zuerst aus dem Speicher: Die Adresse wechselt mit
 *   jeder neuen Fassung. Was einmal geöffnet wurde, ist so offline verfügbar; gespeichert wird je Dokument nur die
 *   aktuelle Fassung. Direkt aufgerufen (nicht über fetch) nie als App-Seite speichern.
 * - Abzeichen der Dienstgrade (<App>/abzeichen/<id>?v=<Fassung>&s=<Größe>, Issue #17) → zuerst aus dem Speicher,
 *   ebenso versioniert; je Dienstgrad und Größe nur die aktuelle Fassung. Einmal geladen, sind sie offline da.
 * - Bilder der Galerie, die über die App kommen (<App>/foto/<id>/<thumb|large>?v=<Fassung>: interne und noch nicht
 *   aufbereitete) → zuerst aus dem Speicher. Interne Bilder prüft der Server bei jedem Abruf (Anmeldung, Recht) und
 *   startet dafür die ganze App, unter WordPress das ganze WordPress; gespeichert erscheinen sie sofort, auch offline.
 *   Nur fertige Bilder (200, kein Platzhalter), nur mit Fassung in der Adresse; je Bild und Größe nur die aktuelle
 *   Fassung, höchstens PHOTOS_MAX Vorschaubilder und PHOTOS_LARGE_MAX große, die ältesten fallen heraus. Wer gerade
 *   dasselbe Bild lädt (Vorladen und Ansicht), wartet auf diese eine Anfrage. Beim Abmelden gelöscht wie alles.
 * - Weitere Bilder über die App (Offline-Prüfung): Mitgliedsfotos (<App>/mitgliedsfoto/<id>?v=…&s=…), Logos von Sponsoren
 *   und Kompanien (<App>/sponsorlogo/<id>?v=…, <App>/kompanielogo/<id>?v=…) und Bilder in Texten (<App>/bild/<Kennung>,
 *   eine Kennung hat immer denselben Inhalt) → zuerst aus dem Speicher, auch offline; je Bild (und Größe) nur die aktuelle
 *   Fassung, höchstens IMAGES_MAX, die ältesten fallen heraus. Ohne Fassung in der Adresse (außer bild/) durchgereicht.
 * - Bildschirmfotos des Handbuchs (<Programmdateien>/handbuch/bilder/<name>.jpg?v=<Version>) → zuerst aus dem Speicher;
 *   je Foto nur die Fassung der aktuellen Version. Vorab geladen wird nichts (die App bliebe sonst nicht klein); was
 *   einmal in der Hilfe angesehen wurde, ist offline da.
 * - Rückkehr von Google („Mit Google verbinden“, <App>/google/callback bzw. ?r=/google/callback) → durchreichen: Der
 *   Server tauscht dort den Code ein und leitet weiter; eine gespeicherte App-Seite nach dem Zeitlimit wäre falsch.
 * - Vorschau „App als Rolle ansehen“ (Issue #63): Anfragen mit dem Header X-Kompanie-Preview (API) oder dem Parameter
 *   vorschau (Bilder, Dokumente, Abzeichen) → durchreichen, nie speichern und nie aus dem Speicher beantworten: Sie
 *   gelten nur für diese Ansicht und dürfen sich nicht mit den Daten des Admins mischen.
 * - Verwaltung für Admins (/admin/…, z. B. die Datensicherung) und Auskunft über die eigenen Daten (/me/data,
 *   /members/<id>/data) → nie speichern. (Ein no-store der
 *   Server gilt hier nicht: Es soll Zwischenspeicher im Netz verhindern; für den Offline-Betrieb
 *   speichert die App ihre Daten bewusst selbst und löscht sie beim Abmelden.)
 * - Videos der Galerie (<App>/foto/<id>/video und …/einreichung), die der Video-Player abspielt → mehrere Ausschnitte
 *   zugleich (galleryVideo): Jede Anfrage wartet auf langsamem Webspace rund 2 s, bevor Daten kommen, und eine allein
 *   liefert weniger, als ein 4K-Handyvideo braucht. Der Service Worker beantwortet die Anfrage des Players (Range ab einer
 *   Stelle) mit vielen Ausschnitten am Stück, von denen VIDEO_PARALLEL gleichzeitig unterwegs sind. Nichts
 *   wird gespeichert. Nur für den Player (destination video); fetch() der App (Herunterladen) geht direkt.
 * - Teilen an die App (share_target im Manifest, Http\ShareTarget): Teilt jemand Bilder oder Videos an die installierte
 *   App, kommen sie per POST an die Adresse der App mit ?kompanie-teilen=1. Der Service Worker legt sie im Speicher
 *   SHARE_CACHE ab (die vorigen fallen weg) und öffnet #/galerie/geteilt: Wer die Galerie verwaltet, lädt sie dort direkt
 *   in ein Album hoch, alle anderen reichen sie ein (sharedFiles.ts). Zum Server geht dabei nichts.
 * - Hochladen im Hintergrund (Background Fetch, src/uploadQueue.ts): Ist der Browser mit einem Auftrag fertig (oder
 *   gescheitert), schließt der Service Worker die Videos ab, vermerkt im Auftrag (Speicher UPLOAD_CACHE), was angekommen
 *   ist, und meldet es in der Benachrichtigung und den Fenstern der App ({type: 'kompanie-upload', title}). Was fehlt,
 *   lädt die App beim nächsten Öffnen selbst nach. Antippen der Benachrichtigung öffnet die App beim Album bzw. beim
 *   Einreichen.
 * Wo API und Programmdateien liegen, steht in den Parametern ?api=…&assets=…
 * Beim Abmelden löscht die App alle Speicher.
 */
// Beides setzt der Build ein (packages/frontend/vite.config.ts).
const BUILD = 'dev';
const PRECACHE = [];
const STATIC_CACHE = 'kompanie-static-' + BUILD;
// v2: v1 konnte Antworten von /admin/ enthalten (z. B. eine Datensicherung); beim Aktivieren gelöscht.
const DATA_CACHE = 'kompanie-data-v2';
const DOCS_CACHE = 'kompanie-docs-v1';
/**
 * Anhänge an Terminen aus Google Kalender (<App>/terminanhang/…) und Dateien an Terminen der App (<App>/anhang/…, per
 * fetch geladen), offline verfügbar, sobald einmal geöffnet.
 */
const EVENT_FILES_CACHE = 'kompanie-terminanhaenge-v1';
const BADGES_CACHE = 'kompanie-badges-v1';
const HELP_IMAGES_CACHE = 'kompanie-hilfebilder-v1';
const PHOTOS_CACHE = 'kompanie-fotos-v1';
const PHOTOS_MAX = 600;
const PHOTOS_LARGE_MAX = 80;
const IMAGES_CACHE = 'kompanie-bilder-v1';
const IMAGES_MAX = 500;
/** An die App geteilte Bilder und Videos, bis sie eingereicht sind (gleich in src/sharedFiles.ts). */
const SHARE_CACHE = 'kompanie-geteilt-v1';
const SHARE_PARAM = 'kompanie-teilen';
const SHARE_FIELD = 'media';
/** Aufträge zum Hochladen in die Galerie und ihre Dateien (gleich in src/uploadQueue.ts). */
const UPLOAD_CACHE = 'kompanie-hochladen-v1';
// Nummer der Datei und Anfang des Stücks in der Adresse jeder Anfrage (eigene Kopfzeilen fehlen in den Ergebnissen)
const UPLOAD_PART_PARAM = 'kompanie-teil';
const UPLOAD_OFFSET_PARAM = 'kompanie-ab';
// Gerüste der Seiten, von der App selbst gespeichert (src/skeleton.tsx); bleiben bei einem Update.
const VIEWS_CACHE = 'kompanie-ansicht-';
const params = new URL(self.location.href).searchParams;
const API = params.get('api') || '';
const ASSETS = params.get('assets') || '';
const NAVIGATION_TIMEOUT_MS = 2500;
// Je Adresse ein Eintrag (jedes Mitglied, jede Liste, jede Umfrage …): genug für einen Tag in der App.
const DATA_MAX = 300;
const FRESH_MS = 10000;
/** So lange wartet eine Anfrage der App auf das Netz, bevor die gespeicherte Version kommt (schlechtes Netz). */
const API_TIMEOUT_MS = 6000;
const STALE_HEADER = 'X-Kompanie-Stale';
/** Gemeldete Adressen (neue Daten oder Fehler im Hintergrund): Adresse → { at, ok, clients }, für das Neuladen danach
 * in den gemeldeten Fenstern. */
const announced = new Map();
/**
 * Laufende Abfragen im Hintergrund je Adresse: keine zweite gleichzeitig; wer währenddessen fragt, bekommt danach eine
 * weitere ({ done, again }).
 */
const revalidating = new Map();
const USER_HEADER = 'X-Kompanie-User';
const STORED_AT_HEADER = 'X-Kompanie-Stored-At';
/**
 * Letzte eigene Änderung (API-Anfrage außer GET, z. B. Anmeldung); null: noch nicht aus dem Speicher gelesen (nach
 * einem Neustart des Service Workers). Kurz danach kommt die App-Seite nicht aus dem Speicher.
 */
let changedAt = null;
const CHANGE_WAIT_MS = 60000;
const CHANGED_KEY = self.registration.scope + '?kompanie-changed';

async function lastChange() {
  if (changedAt === null) {
    const marker = await (await caches.open(DATA_CACHE)).match(CHANGED_KEY);
    changedAt = Math.max(changedAt ?? -Infinity, marker ? Number(await marker.text()) || 0 : -Infinity);
  }
  return changedAt;
}
// Gespeichert wird je Adresse genau eine Antwort. Manche Hoster schicken „Vary: accept“ auf jeder Antwort; ohne
// ignoreVary passte ein Eintrag nur zu einer Anfrage mit genau denselben Kopfzeilen (die App fragt mal mit, mal ohne).
const MATCH = { ignoreVary: true };

/**
 * Programmdateien dieses Builds vorab speichern. Dateien mit gleichem Namen (Hash) sind unverändert: aus dem Speicher
 * der vorigen Version übernehmen. Einzelne Fehler verhindern das Update nicht.
 */
async function precache() {
  if (ASSETS === '' || PRECACHE.length === 0) return;
  const cache = await caches.open(STATIC_CACHE);
  await Promise.allSettled(
    PRECACHE.map(async (path) => {
      const url = ASSETS + path;
      if (await cache.match(url)) return;
      const previous = path.startsWith('assets/') ? await caches.match(url) : undefined;
      if (previous) return cache.put(url, previous);
      // Icons haben feste Namen: beim Server nachfragen, sonst landet ein Icon der vorigen Version aus dem Zwischenspeicher
      // des Browsers (ein Tag, app/.htaccess) im Speicher dieses Builds und bliebe bis zum nächsten Update.
      const res = await fetch(url, path.startsWith('assets/') ? undefined : { cache: 'no-cache' });
      if (cacheable(res)) await cache.put(url, res);
    }),
  );
}

/** App-Seite in der aktuellen Fassung speichern (mit Anmeldung, wie beim Öffnen). */
async function precachePage() {
  const res = await fetch(self.registration.scope, { credentials: 'same-origin', cache: 'no-store' });
  if (isPage(res)) await store(self.registration.scope, res);
}

/** Daten-Speicher begrenzen: die ältesten Einträge zuerst löschen (Reihenfolge des Speicherns); die App-Seite bleibt. */
async function trimData() {
  const cache = await caches.open(DATA_CACHE);
  const keys = (await cache.keys()).filter((k) => k.url !== self.registration.scope && k.url !== CHANGED_KEY);
  await Promise.all(keys.slice(0, Math.max(0, keys.length - DATA_MAX)).map((k) => cache.delete(k)));
}

self.addEventListener('install', (event) => {
  event.waitUntil(Promise.allSettled([precache(), precachePage()]).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) =>
        Promise.all(
          keys
            .filter(
              (k) =>
                ![
                  STATIC_CACHE,
                  DATA_CACHE,
                  DOCS_CACHE,
                  EVENT_FILES_CACHE,
                  BADGES_CACHE,
                  HELP_IMAGES_CACHE,
                  PHOTOS_CACHE,
                  IMAGES_CACHE,
                  SHARE_CACHE,
                  UPLOAD_CACHE,
                ].includes(k) && !k.startsWith(VIEWS_CACHE),
            )
            .map((k) => caches.delete(k)),
        ),
      )
      .then(() => trimData())
      .then(() => self.clients.claim()),
  );
});

function isStatic(url) {
  if (ASSETS === '' || !url.href.startsWith(ASSETS)) return false;
  // Programmdateien mit Hash im Namen; Icons (feste Namen) nur aus der Liste dieses Builds (ein neues Logo ist ein
  // neuer Build mit eigenem Speicher).
  const path = url.href.slice(ASSETS.length);
  return (path.startsWith('assets/') && /\.(js|css|png|svg|woff2?|webp|jpg)$/.test(url.pathname)) || PRECACHE.includes(path);
}

function isApi(url) {
  return API !== '' && url.href.startsWith(API);
}

/**
 * Adresse dekodiert: Pfade auch in der Form index.php?r=/api/v1/… (ggf. kodiert) erkennen. Ist sie irgendwo ungültig
 * kodiert (z. B. ein einzelnes %E0), wird jede Stelle für sich dekodiert: Sonst ließe sich %2Fme%2Fdata daneben an der
 * Prüfung vorbeischleusen, während der Server es dekodiert und beantwortet.
 */
function decodedHref(url) {
  try {
    return decodeURIComponent(url.href);
  } catch {
    return url.href.replace(/%[0-9a-f]{2}/gi, (m) => {
      try {
        return decodeURIComponent(m);
      } catch {
        return m;
      }
    });
  }
}

function isAdmin(url) {
  // Ohne Unterschied in Groß- und Kleinschreibung (WordPress nimmt REST-Pfade so an), auch mit Schrägstrich am Ende
  const href = decodedHref(url).toLowerCase();
  return href.includes('/admin/') || /\/(?:me|members\/\d+)\/data\/*(?:[?&#]|$)/.test(href);
}

/** Rückkehr von Google nach „Mit Google verbinden“: <App>/google/callback oder ?r=/google/callback */
function isGoogleCallback(url) {
  const scope = new URL(self.registration.scope);
  if (url.pathname.startsWith(scope.pathname) && /^google\/callback\/?$/.test(url.pathname.slice(scope.pathname.length))) return true;
  return /^\/?google\/callback$/.test(url.searchParams.get('r') || '');
}

/** Verbindung mit WordPress (anmelden, zurück, abmelden): <App>/wordpress/… oder ?r=/wordpress/… → immer zum Server */
function isWordPressLink(url) {
  const scope = new URL(self.registration.scope);
  const step = /^wordpress\/(anmelden|zurueck|abmelden)\/?$/;
  if (url.pathname.startsWith(scope.pathname) && step.test(url.pathname.slice(scope.pathname.length))) return true;
  return step.test((url.searchParams.get('r') || '').replace(/^\//, ''));
}

/** Vorschau „App als Rolle ansehen“: Header der App oder Parameter in der Adresse (auch in ?r=… bzw. kodiert). */
function isPreview(request, url) {
  return request.headers.has('X-Kompanie-Preview') || url.searchParams.has('vorschau');
}

/** Video der Galerie: <App>/foto/<id>/video bzw. …/einreichung, auch als ?kompanie_app=… oder ?r=/…. */
const GALLERY_VIDEO = /^foto\/\d+\/(video|einreichung)\/?$/;
function isGalleryVideo(url) {
  const scope = new URL(self.registration.scope);
  if (url.pathname.startsWith(scope.pathname) && GALLERY_VIDEO.test(url.pathname.slice(scope.pathname.length))) return true;
  return GALLERY_VIDEO.test((url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '').replace(/^\//, ''));
}

/**
 * So viele Ausschnitte (je höchstens so groß, wie der Server sie liefert, GalleryService::VIDEO_CHUNK) sind für den
 * Player gleichzeitig unterwegs. Der Server lässt höchstens VIDEO_SLOTS zugleich zu.
 */
const VIDEO_PARALLEL = 4;
/**
 * So viele Ausschnitte umfasst eine Antwort höchstens. Lang, damit zwischen zwei Anfragen des Players keine Pause
 * entsteht (jede neue wartet erst wieder auf den Server); springt der Player, bricht er die Antwort ohnehin ab.
 */
const VIDEO_PIECES = 32;
/** So oft fragt der Service Worker einen Ausschnitt erneut an, wenn der Server gerade ausgelastet ist (502/503). */
const VIDEO_RETRIES = 3;

/** Ausschnitt eines Videos holen; ausgelastet (502/503) oder Netz kurz weg: nach einer Sekunde noch einmal. */
async function videoRange(url, range, signal) {
  for (let attempt = 0; ; attempt++) {
    try {
      // no-store: am Browser-Cache vorbei, sonst warten Anfragen an dieselbe Adresse aufeinander (Cache-Sperre).
      const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Range: range }, signal });
      if ((res.status !== 502 && res.status !== 503) || attempt >= VIDEO_RETRIES) return res;
    } catch (e) {
      if (signal.aborted || attempt >= VIDEO_RETRIES) throw e;
    }
    await new Promise((r) => setTimeout(r, 1000));
  }
}

/** Anfang, Ende und Größe aus Content-Range („bytes a-b/n“), sonst null. */
function contentRange(res) {
  const m = /^bytes (\d+)-(\d+)\/(\d+)$/.exec((res.headers.get('content-range') || '').trim());
  return m ? { from: Number(m[1]), to: Number(m[2]), total: Number(m[3]) } : null;
}

/**
 * Größen der Ausschnitte einer Antwort in MB, danach immer der letzte Wert. Am Anfang klein: Der Player liest der Reihe
 * nach, und solange der erste Ausschnitt über eine einzelne Verbindung kommt, reicht das für ein 4K-Video nicht. Später
 * groß, damit die Wartezeit jeder Anfrage (rund 2 s auf langsamem Webspace) auf viele Daten kommt. Höchstens so groß wie
 * GalleryService::VIDEO_CHUNK (16 MB); liefert der Server weniger, holt der Service Worker den Rest nach.
 */
const VIDEO_PIECE_MB = [2, 2, 4, 4, 8, 8, 16];

/**
 * Bytes at bis to eines Videos, notfalls in mehreren Antworten (liefert der Server weniger als gefragt). Gibt die
 * Antworten in Reihenfolge zurück; passt eine nicht (kein 206, falscher Anfang), ein Fehler.
 */
async function videoPiece(url, at, to, signal) {
  const out = [];
  for (let from = at; from <= to; ) {
    const res = await videoRange(url, `bytes=${from}-${to}`, signal);
    const r = res.status === 206 ? contentRange(res) : null;
    if (!r || r.from !== from || r.to > to) throw new Error('Ausschnitt passt nicht');
    out.push(res);
    from = r.to + 1; // gleich weiter: Die Antwort davor bleibt offen, bis der Player sie liest
  }
  return out;
}

/**
 * Anfrage des Video-Players (Range „bytes=a-“ oder „bytes=a-b“) mit gleichzeitig geholten Ausschnitten beantworten
 * (Größen VIDEO_PIECE_MB). Der erste zeigt, wie groß das Video ist. Danach sind immer VIDEO_PARALLEL Ausschnitte
 * unterwegs: Ist einer weitergegeben, startet der nächste. Die Antwort ist ein Stück am Stück (206 mit Content-Range
 * über alle Ausschnitte, höchstens VIDEO_PIECES). Scheitert ein Ausschnitt, bricht die Antwort ab; der Player fragt
 * dann ab der Stelle neu an, an der er ist. Springt der Player woandershin, bricht er die Antwort ab und alle Anfragen
 * enden.
 */
async function galleryVideo(request) {
  const m = /^bytes=(\d+)-(\d*)$/.exec((request.headers.get('range') || '').trim());
  if (!m) return fetch(request);
  const start = Number(m[1]);
  const askedEnd = m[2] === '' ? null : Number(m[2]);
  const pieceSize = (n) => VIDEO_PIECE_MB[Math.min(n, VIDEO_PIECE_MB.length - 1)] * 1024 * 1024;
  const stop = new AbortController();
  const firstTo = askedEnd === null ? start + pieceSize(0) - 1 : Math.min(askedEnd, start + pieceSize(0) - 1);
  const first = await videoRange(request.url, `bytes=${start}-${firstTo}`, stop.signal);
  const head = first.status === 206 ? contentRange(first) : null;
  if (!head || head.from !== start) return first;
  // Ende der Antwort: wie gefragt, höchstens VIDEO_PIECES Ausschnitte und das Ende des Videos
  let end = head.to;
  const ranges = [];
  for (let n = 1, at = head.to + 1; n < VIDEO_PIECES && at <= Math.min(head.total - 1, askedEnd ?? Infinity); n++) {
    const to = Math.min(at + pieceSize(n) - 1, head.total - 1, askedEnd ?? Infinity);
    ranges.push([at, to]);
    end = to;
    at = to + 1;
  }
  const parts = [Promise.resolve([first])];
  const launch = () => {
    const [at, to] = ranges[parts.length - 1];
    const part = videoPiece(request.url, at, to, stop.signal);
    part.catch(() => undefined); // Fehler erst beim Weitergeben auswerten, sonst „unhandled rejection“
    parts.push(part);
  };
  const fill = (index) => {
    while (parts.length - 1 < ranges.length && parts.length < index + VIDEO_PARALLEL) launch();
  };
  fill(0);
  let index = 0;
  let queue = [];
  let reader = null;
  const body = new ReadableStream({
    async pull(controller) {
      try {
        for (;;) {
          if (!reader) {
            if (queue.length === 0) {
              if (index >= parts.length) {
                controller.close();
                return;
              }
              fill(index);
              queue = await parts[index++];
            }
            reader = queue.shift().body.getReader();
          }
          const { done, value } = await reader.read();
          if (!done) {
            controller.enqueue(value);
            return;
          }
          reader = null;
          fill(index);
        }
      } catch (e) {
        stop.abort();
        controller.error(e);
      }
    },
    cancel() {
      stop.abort();
    },
  });
  // Immer eine eigene Antwort, auch wenn ein Ausschnitt reicht: Chromium bricht das Abspielen ab, wenn Antworten auf
  // dasselbe Video teils vom Server, teils vom Service Worker kommen („data source error“, nachgestellt).
  const headers = new Headers({
    'Content-Type': first.headers.get('content-type') || 'video/mp4',
    'Content-Range': `bytes ${start}-${end}/${head.total}`,
    'Content-Length': String(end - start + 1),
    'Accept-Ranges': 'bytes',
  });
  return new Response(body, { status: 206, headers });
}

/**
 * Downloads: Dateianhang (Schwarzes Brett, E-Mails, <App>/anhang/<Kennung>) und Datensicherung (<App>/sicherung), auch als
 * ?kompanie_app=… oder ?r=/…. Als Navigation immer durchreichen: Ein Download-Link darf nie als App-Seite gespeichert
 * oder durch sie ersetzt werden; die Rechte prüft jedes Mal der Server.
 */
const DOWNLOAD = /^(anhang\/[a-f0-9]{32}|sicherung)\/?$/;
function isAttachment(url) {
  const scope = new URL(self.registration.scope);
  if (url.pathname.startsWith(scope.pathname) && DOWNLOAD.test(url.pathname.slice(scope.pathname.length))) return true;
  return DOWNLOAD.test((url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '').replace(/^\//, ''));
}

/** Anhang eines Termins aus Google Kalender: <App>/terminanhang/<Termin>/<Datei>, auch als ?kompanie_app=… oder ?r=/…. */
const EVENT_FILE = /^terminanhang\/[a-f0-9]{32}\/[A-Za-z0-9_-]{1,200}\/?$/;
function isEventFile(url) {
  const scope = new URL(self.registration.scope);
  if (url.pathname.startsWith(scope.pathname) && EVENT_FILE.test(url.pathname.slice(scope.pathname.length))) return true;
  return EVENT_FILE.test((url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '').replace(/^\//, ''));
}

/**
 * Anhänge an Terminen: zuerst vom Server (die Datei in Google Drive kann sich ändern, die Rechte auch), die Antwort
 * offline aufheben; ohne Verbindung die aufgehobene. Lehnt der Server ab (nicht mehr angehängt, keine Rechte), fällt die
 * aufgehobene weg. Die App räumt Anhänge, die an keinem kommenden Termin mehr hängen, weg (offline.ts).
 */
async function eventFileNetworkFirst(request) {
  const cache = await caches.open(EVENT_FILES_CACHE);
  let res;
  try {
    res = await fetch(request);
  } catch (e) {
    const cached = await cache.match(request, MATCH);
    if (cached) return cached;
    throw e;
  }
  if (cacheable(res)) {
    await cache.put(request, res.clone());
  } else if ([401, 403, 404].includes(res.status)) {
    await cache.delete(request, MATCH);
  }
  return res;
}

/** Kennung eines Dokuments aus seiner Adresse: <App>/dokument/<id>, ?kompanie_app=dokument/<id> oder ?r=/dokument/<id> */
function documentId(url) {
  const scope = new URL(self.registration.scope);
  if (url.pathname.startsWith(scope.pathname)) {
    const m = url.pathname.slice(scope.pathname.length).match(/^dokument\/(\d+)\/?$/);
    if (m) return m[1];
  }
  const param = url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '';
  const m = param.match(/^\/?dokument\/(\d+)$/);
  return m ? m[1] : null;
}

/** Dokumente: gespeicherte Fassung, sonst laden und ältere Fassungen desselben Dokuments ersetzen. */
async function documentFirst(request, id) {
  const cache = await caches.open(DOCS_CACHE);
  const cached = await cache.match(request, MATCH);
  if (cached) return cached;
  const res = await fetch(request);
  if (cacheable(res)) {
    const keys = await cache.keys();
    await Promise.all(keys.filter((k) => documentId(new URL(k.url)) === id).map((k) => cache.delete(k)));
    await cache.put(request, res.clone());
  }
  return res;
}

/**
 * Kennung eines Abzeichens aus seiner Adresse (Dienstgrad und Größe): <App>/abzeichen/<id>, ?kompanie_app=abzeichen/<id>
 * oder ?r=/abzeichen/<id>
 */
function badgeKey(url) {
  const scope = new URL(self.registration.scope);
  let id = null;
  if (url.pathname.startsWith(scope.pathname)) {
    const m = url.pathname.slice(scope.pathname.length).match(/^abzeichen\/(\d+)\/?$/);
    if (m) id = m[1];
  }
  if (id === null) {
    const m = (url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '').match(/^\/?abzeichen\/(\d+)$/);
    if (m) id = m[1];
  }
  return id === null ? null : id + ':' + (url.searchParams.get('s') || '');
}

/** Abzeichen: gespeicherte Fassung, sonst laden und ältere Fassungen desselben Abzeichens (gleiche Größe) ersetzen. */
async function badgeFirst(request, key) {
  const cache = await caches.open(BADGES_CACHE);
  const cached = await cache.match(request, MATCH);
  if (cached) return cached;
  const res = await fetch(request);
  if (cacheable(res)) {
    const keys = await cache.keys();
    await Promise.all(keys.filter((k) => badgeKey(new URL(k.url)) === key).map((k) => cache.delete(k)));
    await cache.put(request, res.clone());
  }
  return res;
}

/**
 * Bild der Galerie über die App, mit Fassung: Kennung und Größe (<App>/foto/<id>/<größe>, ?kompanie_app=foto/<id>/<größe>
 * oder ?r=/foto/<id>/<größe>), sonst null. Originalauflösung und Videos nicht (groß bzw. in Ausschnitten).
 */
function photoKey(url) {
  if (!url.searchParams.get('v')) return null;
  const scope = new URL(self.registration.scope);
  const path = url.pathname.startsWith(scope.pathname) ? url.pathname.slice(scope.pathname.length) : '';
  const param = (url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '').replace(/^\//, '');
  const m = path.match(/^foto\/(\d+)\/(thumb|large)$/) || param.match(/^foto\/(\d+)\/(thumb|large)$/);
  return m ? { id: m[1], size: m[2] } : null;
}

/** Laufende Abrufe von Bildern (Adresse → Antwort), damit Vorladen und Ansicht dasselbe Bild nur einmal holen. */
const photoRequests = new Map();

/** Bilder der Galerie über die App: gespeicherte Fassung, sonst laden, ältere Fassungen ersetzen, Anzahl begrenzen. */
async function photoFirst(request, key) {
  const cache = await caches.open(PHOTOS_CACHE);
  const cached = await cache.match(request, MATCH);
  if (cached) return cached;
  let running = photoRequests.get(request.url);
  if (!running) {
    running = (async () => {
      const res = await fetch(request.url, { credentials: 'same-origin' });
      // Nur das fertige Bild: 202 ist ein Platzhalter, solange es noch aufbereitet wird.
      if (cacheable(res) && res.status === 200) {
        const keys = await cache.keys();
        const same = (k) => {
          const other = photoKey(new URL(k.url));
          return other !== null && other.id === key.id && other.size === key.size;
        };
        await Promise.all(keys.filter(same).map((k) => cache.delete(k)));
        await cache.put(request.url, res.clone());
        const ofSize = (await cache.keys()).filter((k) => photoKey(new URL(k.url))?.size === key.size);
        const max = key.size === 'large' ? PHOTOS_LARGE_MAX : PHOTOS_MAX;
        await Promise.all(ofSize.slice(0, Math.max(0, ofSize.length - max)).map((k) => cache.delete(k)));
      }
      return res;
    })().finally(() => photoRequests.delete(request.url));
    photoRequests.set(request.url, running);
  }
  return (await running).clone();
}

/**
 * Weitere Bilder über die App: Schlüssel für Bild und Größe (ohne Fassung), sonst null. Mitgliedsfotos und Logos nur mit
 * Fassung (v), Bilder in Texten (bild/<Kennung>) immer.
 */
function imageKey(url) {
  const scope = new URL(self.registration.scope);
  const path = url.pathname.startsWith(scope.pathname) ? url.pathname.slice(scope.pathname.length) : '';
  const param = (url.searchParams.get('kompanie_app') || url.searchParams.get('r') || '').replace(/^\//, '');
  const match = (re) => path.match(re) || param.match(re);
  const rich = match(/^bild\/([A-Za-z0-9_-]+)\/?$/);
  if (rich) return 'bild:' + rich[1];
  if (!url.searchParams.get('v')) return null;
  const photo = match(/^mitgliedsfoto\/(\d+)\/?$/);
  if (photo) return 'mitgliedsfoto:' + photo[1] + ':' + (url.searchParams.get('s') || '');
  const brand = match(/^marke\/([a-z0-9-]+)\/?$/);
  if (brand) return 'marke:' + brand[1];
  const logo = match(/^(sponsorlogo|kompanielogo)\/(\d+)\/?$/);
  return logo ? logo[1] + ':' + logo[2] : null;
}

/** Weitere Bilder: gespeicherte Fassung, sonst laden, ältere Fassungen ersetzen, Anzahl begrenzen. */
async function imageFirst(request, key) {
  const cache = await caches.open(IMAGES_CACHE);
  const cached = await cache.match(request, MATCH);
  if (cached) return cached;
  const res = await fetch(request);
  if (cacheable(res) && res.status === 200) {
    const keys = await cache.keys();
    await Promise.all(keys.filter((k) => imageKey(new URL(k.url)) === key).map((k) => cache.delete(k)));
    await cache.put(request, res.clone());
    const all = await cache.keys();
    await Promise.all(all.slice(0, Math.max(0, all.length - IMAGES_MAX)).map((k) => cache.delete(k)));
  }
  return res;
}

function isHelpImage(url) {
  return ASSETS !== '' && url.href.startsWith(ASSETS + 'handbuch/bilder/') && url.pathname.endsWith('.jpg');
}

/** Bildschirmfotos der Hilfe: gespeicherte Fassung, sonst laden und die Fassung einer früheren Version ersetzen. */
async function helpImageFirst(request) {
  const cache = await caches.open(HELP_IMAGES_CACHE);
  const cached = await cache.match(request, MATCH);
  if (cached) return cached;
  const res = await fetch(request);
  if (cacheable(res)) {
    const path = new URL(request.url).pathname;
    const keys = await cache.keys();
    await Promise.all(keys.filter((k) => new URL(k.url).pathname === path).map((k) => cache.delete(k)));
    await cache.put(request, res.clone());
  }
  return res;
}

/** Nur erfolgreiche Antworten: Fehler wie 503 im Wartungsmodus überschreiben nie gespeicherte Daten. */
function cacheable(res) {
  return res && res.ok && !res.redirected && res.type === 'basic';
}

/** Als App-Seite speichern nur HTML (eine direkt geöffnete Adresse in der App kann auch ein Bild sein). */
function isPage(res) {
  return cacheable(res) && (res.headers.get('Content-Type') || '').includes('text/html');
}

async function cacheFirst(request) {
  const cached = await caches.match(request, MATCH);
  if (cached) return cached;
  const res = await fetch(request);
  if (cacheable(res)) {
    const cache = await caches.open(STATIC_CACHE);
    cache.put(request, res.clone());
  }
  return res;
}

let puts = 0;

async function store(key, res) {
  const cache = await caches.open(DATA_CACHE);
  // Neu einfügen statt ersetzen: Dann steht der Eintrag hinten und trimData löscht ihn zuletzt.
  await cache.delete(key);
  await cache.put(key, res);
  if (++puts % 20 === 0) await trimData();
}

/**
 * Zuerst aus dem Netz. Mit timeoutMs: Ist eine gespeicherte Fassung da und antwortet das Netz nicht
 * rechtzeitig, kommt die gespeicherte; die Antwort aus dem Netz aktualisiert den Speicher danach trotzdem.
 */
/**
 * Antwort mit der Person, für die sie gilt (Header der App), zum Speichern. Als Zeitpunkt zählt der Beginn der Anfrage,
 * nicht das Speichern: Eine Antwort auf eine Anfrage, die vor einer eigenen Änderung begann (z. B. Vorabladen im
 * Hintergrund), zeigt den Stand davor und darf danach nicht sofort aus dem Speicher kommen.
 */
function tagged(res, request, startedAt) {
  const headers = new Headers(res.headers);
  headers.set(USER_HEADER, request.headers.get(USER_HEADER) || '');
  headers.set(STORED_AT_HEADER, String(startedAt));
  return new Response(res.body, { status: res.status, statusText: res.statusText, headers });
}

async function networkFirst(request, fallbackUrl, timeoutMs, event) {
  const key = fallbackUrl || request;
  const startedAt = Date.now();
  const network = fetch(request).then((res) => {
    if (fallbackUrl ? isPage(res) : cacheable(res)) {
      const saving = store(key, fallbackUrl ? res.clone() : tagged(res.clone(), request, startedAt));
      try {
        if (event) event.waitUntil(saving);
      } catch {
        // Antwort ist schon raus (Zeitlimit): Speichern läuft trotzdem weiter.
      }
    }
    return res;
  });
  // Daten nur für dieselbe Person (Konto gewechselt, ohne abzumelden): sonst lieber ein Fehler.
  const cached = caches.match(key, MATCH).then((found) => (found && (fallbackUrl || sameUser(found, request)) ? found : undefined));
  if (timeoutMs) {
    const fallback = await cached;
    if (fallback) {
      const timer = new Promise((resolve) => setTimeout(() => resolve(fallback), timeoutMs));
      return Promise.race([network.catch(() => fallback), timer]);
    }
  }
  try {
    return await network;
  } catch (err) {
    const fallback = await cached;
    if (fallback) return fallback;
    throw err;
  }
}

/** Gespeicherte Antwort für die Person der Anfrage (X-Kompanie-User; ohne Angabe gilt sie für Anfragen ohne Angabe)? */
function sameUser(found, request) {
  return (found.headers.get(USER_HEADER) || '') === (request.headers.get(USER_HEADER) || '');
}

/** Gespeicherte Antwort statt der aus dem Netz (schlechtes Netz oder keins): für die App gekennzeichnet. */
function markStale(res) {
  const headers = new Headers(res.headers);
  headers.set(STALE_HEADER, '1');
  return new Response(res.body, { status: res.status, statusText: res.statusText, headers });
}

/**
 * API mit X-Kompanie-Stale-Ok, wenn die gespeicherte Version nicht sofort kommen darf (nach einer eigenen Änderung, nach
 * einem gemeldeten Fehler): zuerst aus dem Netz. Antwortet es nicht binnen API_TIMEOUT_MS oder gar nicht, kommt die
 * gespeicherte Version (fallback, nur dieselbe Person) gekennzeichnet; die Antwort aus dem Netz wird danach trotzdem
 * gespeichert und, wenn sie anders ist, den Fenstern gemeldet.
 */
async function networkOrStale(request, event, fallback) {
  const key = request.url;
  const startedAt = Date.now();
  /** Text der gespeicherten Version, falls sie statt der Antwort aus dem Netz kam */
  let delivered = null;
  const network = fetch(request);
  // Gleich anmelden (nicht erst, wenn die Antwort da ist): Der Service Worker bleibt dann bis zum Speichern wach.
  const saving = network.then(
    async (res) => {
      if (!cacheable(res)) return;
      // Beide Kopien sofort: Danach liest die App den Körper, und eine spätere Kopie schlüge fehl.
      const copy = res.clone();
      const text = res.clone().text();
      await store(key, tagged(copy, request, startedAt));
      if (delivered !== null && (await text) !== (await delivered)) await announce(key, true);
    },
    () => undefined,
  );
  try {
    event.waitUntil(saving);
  } catch {
    // Ereignis schon beendet: Das Speichern läuft trotzdem weiter.
  }
  if (!fallback) return network;
  const timer = new Promise((resolve) => setTimeout(() => resolve(null), API_TIMEOUT_MS));
  const first = await Promise.race([network.catch(() => null), timer]);
  if (first) return first;
  delivered = fallback.clone().text();
  return markStale(fallback);
}

/**
 * App-Seite: sofort die gespeicherte, wenn sie sicher passt, sonst aus dem Netz (siehe oben). Kurz nach einer Änderung
 * (z. B. Anmeldung) auf das Netz warten: Die gespeicherte Seite enthält evtl. die Konfiguration der Person davor, und mit
 * ihr gäbe es deren gespeicherte Daten.
 */
async function appPage(request, url, event) {
  const scope = self.registration.scope;
  const changed = Date.now() - (await lastChange()) < CHANGE_WAIT_MS;
  if (!changed && url.search === '' && !fromOutside(request)) {
    const cached = await caches.match(scope, MATCH);
    if (cached) {
      const refresh = refreshPage(request, cached.clone(), event.resultingClientId).catch(() => undefined);
      try {
        event.waitUntil(refresh);
      } catch {
        // Ereignis schon beendet: Die Abfrage läuft trotzdem weiter.
      }
      return cached;
    }
  }
  return networkFirst(request, scope, changed ? 0 : NAVIGATION_TIMEOUT_MS, event);
}

/**
 * Aufruf von einer Seite außerhalb der App (z. B. Rückkehr von wp-login.php nach der Anmeldung oder ein Link auf der
 * Webseite): Die Anmeldung kann sich dort geändert haben, ohne dass der Service Worker es sah.
 */
function fromOutside(request) {
  const referrer = request.referrer || '';
  return referrer !== '' && referrer !== 'about:client' && !referrer.startsWith(self.registration.scope);
}

/** Aktuelle App-Seite im Hintergrund holen, speichern und dem neuen Fenster melden, was sich geändert hat. */
async function refreshPage(request, shown, clientId) {
  const res = await fetch(request);
  if (!isPage(res)) return;
  const [before, after] = await Promise.all([shown.text(), res.clone().text()]);
  await store(self.registration.scope, res);
  const change = pageChange(before, after);
  if (change) await tellClient(clientId, { type: 'kompanie-page', ...change });
}

const CONFIG_PATTERN = /window\.KOMPANIE_CONFIG=(\{.*?\});<\/script>/s;
const ENTRY_PATTERN = /<script type="module"[^>]*\ssrc="([^"]+)"/;

/**
 * Unterschied zwischen gezeigter und aktueller App-Seite: null, wenn gleich. Sonst die Werte, die sich mit jeder Seite
 * ändern und die die App ohne Neuladen übernimmt (CSRF-Token, Adresse zum Abmelden mit Token von WordPress), und
 * reload: ob sich mehr geändert hat (Rechte, Bereiche, Version, Programmdateien …).
 */
function pageChange(before, after) {
  const parse = (html) => {
    const m = html.match(CONFIG_PATTERN);
    let config = null;
    try {
      config = m ? JSON.parse(m[1]) : null;
    } catch {
      config = null;
    }
    const entry = (html.match(ENTRY_PATTERN) || [])[1] || '';
    return { config, entry };
  };
  const a = parse(before);
  const b = parse(after);
  if (!b.config) return null;
  const tokens = { csrf: b.config.csrf, auth: b.config.auth };
  // Token samt Ablauf (csrf.expiresAt) übernimmt die App still; ein neues Token ist kein Grund zum Neuladen.
  const rest = (c) => JSON.stringify({ ...c, csrf: { ...c.csrf, token: '', expiresAt: null }, auth: { ...c.auth, logoutUrl: '' } });
  const reload = !a.config || a.entry !== b.entry || rest(a.config) !== rest(b.config);
  if (
    !reload &&
    JSON.stringify(a.config.csrf) === JSON.stringify(tokens.csrf) &&
    JSON.stringify(a.config.auth) === JSON.stringify(tokens.auth)
  ) {
    return null;
  }
  return { reload, ...tokens };
}

/** Nachricht an das Fenster, das die Seite geöffnet hat (entsteht evtl. erst kurz danach); sonst an alle der App. */
async function tellClient(clientId, message) {
  for (let i = 0; clientId && i < 30; i++) {
    const client = await self.clients.get(clientId);
    if (client) {
      client.postMessage(message);
      return;
    }
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  const windows = await self.clients.matchAll({ type: 'window' });
  for (const w of windows) w.postMessage(message);
}

/**
 * API mit X-Kompanie-Stale-Ok: gespeicherte Version sofort, aus dem Netz im Hintergrund (siehe oben). Ohne gespeicherte
 * Version oder nach einem Fehler eben im Hintergrund wie networkFirst.
 */
async function staleWhileRevalidate(request, event) {
  const key = request.url;
  const user = request.headers.get(USER_HEADER) || '';
  const found = await caches.match(key, MATCH);
  // Nur für dieselbe Person und nur, was nach der letzten eigenen Änderung gespeichert wurde.
  const stored =
    found && user !== '' && found.headers.get(USER_HEADER) === user && Number(found.headers.get(STORED_AT_HEADER)) > (await lastChange())
      ? found
      : undefined;
  // Nur das Fenster, das die Meldung bekommen hat, lädt danach aus dem Speicher, und nur einmal. Eine neu geladene Seite
  // (anderes Fenster) fragt wie sonst im Hintergrund: Sonst bekäme sie bis FRESH_MS den Stand von vor einer Änderung,
  // die erst nach der Meldung kam, falls die alte Seite die Meldung nicht mehr verarbeitet hat.
  // Vorabladen im Leerlauf (X-Kompanie-Prefetch): Gespeichertes reicht, keine Anfrage an den Server. Die Ansicht fragt
  // beim Öffnen selbst nach.
  if (stored && request.headers.get('X-Kompanie-Prefetch') === '1') return stored;
  const last = announced.get(key);
  const client = event.clientId || '';
  const recent = last && Date.now() - last.at < FRESH_MS && last.clients.has(client);
  if (recent) {
    last.clients.delete(client);
    if (last.clients.size === 0) announced.delete(key);
  }
  if (!stored || (recent && !last.ok)) {
    return networkOrStale(request, event, found && user !== '' && sameUser(found, request) ? found : undefined);
  }
  if (recent) return stored;
  let running = revalidating.get(key);
  if (running) {
    // Die laufende Abfrage kann vor einer Änderung (z. B. auf einem anderen Gerät) gestellt worden sein und den Stand
    // davor liefern (Issue #68): danach noch einmal fragen, einmal für alle Anfragen, die inzwischen kamen.
    running.again = request;
  } else {
    running = { again: null };
    running.done = revalidateUntilCurrent(request, key, stored.clone(), running).finally(() => revalidating.delete(key));
    revalidating.set(key, running);
  }
  try {
    event.waitUntil(running.done);
  } catch {
    // Ereignis schon beendet: Die Abfrage läuft trotzdem weiter.
  }
  return stored;
}

/** Im Hintergrund abfragen, bis keine Anfrage mehr wartet, die nach dem Start der letzten Abfrage kam. */
async function revalidateUntilCurrent(request, key, stored, running) {
  const before = await stored.text();
  await revalidate(request, key, before);
  while (running.again) {
    const next = running.again;
    running.again = null;
    const found = await caches.match(key, MATCH);
    await revalidate(next, key, found ? await found.text() : before);
  }
}

async function revalidate(request, key, before) {
  let res;
  const startedAt = Date.now();
  try {
    res = await fetch(request);
  } catch {
    return; // ohne Netz: Die gespeicherte Version bleibt.
  }
  const ok = cacheable(res);
  if (ok) {
    const text = await res.clone().text();
    await store(key, tagged(res, request, startedAt));
    if (text === before) return;
  }
  await announce(key, ok);
}

/** Den Fenstern der App melden, dass es für key neue Daten (ok) oder einen Fehler gibt; sie laden dann neu. */
async function announce(key, ok) {
  const windows = await self.clients.matchAll({ type: 'window' });
  announced.set(key, { at: Date.now(), ok, clients: new Set(windows.map((w) => w.id || '')) });
  for (const w of windows) w.postMessage({ type: 'kompanie-data', url: key });
}

/**
 * Geteilte Bilder und Videos entgegennehmen: im Speicher ablegen (je Datei eine Antwort mit Name und Änderungszeit in
 * Kopfzeilen, Schlüssel in Reihenfolge) und mit 303 zu #/galerie/geteilt weiterleiten. Die Adresse der App
 * bleibt dabei dieselbe (ohne den Parameter), damit sie als App-Seite gilt.
 */
async function receiveShare(request, url) {
  const target = new URL(url.href);
  target.searchParams.delete(SHARE_PARAM);
  target.hash = '#/galerie/geteilt';
  try {
    const form = await request.formData();
    const files = form.getAll(SHARE_FIELD).filter((f) => typeof f !== 'string');
    await caches.delete(SHARE_CACHE);
    const cache = await caches.open(SHARE_CACHE);
    const stamp = Date.now();
    for (const [i, file] of files.entries()) {
      const headers = new Headers({
        'Content-Type': file.type || 'application/octet-stream',
        'X-Kompanie-Name': encodeURIComponent(file.name || ''),
        'X-Kompanie-Modified': String(file.lastModified || stamp),
      });
      await cache.put(
        self.registration.scope + '?kompanie-geteilt=' + stamp + '-' + String(i).padStart(4, '0'),
        new Response(file, { headers }),
      );
    }
  } catch {
    // Nicht lesbar oder kein Platz: Die App öffnet das Formular trotzdem, dort lassen sich Dateien von Hand wählen.
  }
  return Response.redirect(target.href, 303);
}

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);
  if (request.method === 'POST' && url.origin === self.location.origin && url.searchParams.has(SHARE_PARAM)) {
    event.respondWith(receiveShare(request, url));
    return;
  }
  if (request.method !== 'GET') {
    // Eigene Änderung: Nichts gilt mehr als eben frisch geholt.
    // Ausnahme wie in der App (api.ts): die Abfrage des Push-Status beim Start ändert nichts an den Daten.
    if (isApi(url) && !decodedHref(url).includes('/push/status')) {
      announced.clear();
      changedAt = Date.now();
      const saving = caches.open(DATA_CACHE).then((c) => c.put(CHANGED_KEY, new Response(String(changedAt))));
      event.waitUntil(saving.catch(() => undefined));
    }
    return;
  }
  if (url.origin !== self.location.origin) return;
  if (isGoogleCallback(url) || isWordPressLink(url)) return;
  if (isPreview(request, url)) return;
  if (isGalleryVideo(url)) {
    // Nur der Video-Player; fetch() der App (Herunterladen, eigene Ausschnitte) geht direkt an den Server.
    if (request.destination === 'video' && request.headers.has('range')) event.respondWith(galleryVideo(request));
    return;
  }
  if (isAttachment(url)) {
    // Download-Links (Navigation) durchreichen. Per fetch() lädt die App nur Dateien an Terminen der App
    // (eventAttachments.tsx, PDF-Ansicht): wie die Anhänge aus Google offline aufheben.
    if (request.mode !== 'navigate') event.respondWith(eventFileNetworkFirst(request));
    return;
  }
  if (isEventFile(url)) {
    // Direkt aufgerufen (neuer Tab, Download-Link): durchreichen, nicht als App-Seite speichern.
    if (request.mode !== 'navigate') event.respondWith(eventFileNetworkFirst(request));
    return;
  }

  const doc = documentId(url);
  const badge = doc === null ? badgeKey(url) : null;
  const photo = doc === null && badge === null ? photoKey(url) : null;
  const image = doc === null && badge === null && photo === null ? imageKey(url) : null;
  if (image !== null) {
    if (request.mode !== 'navigate') event.respondWith(imageFirst(request, image));
  } else if (photo !== null) {
    if (request.mode !== 'navigate') event.respondWith(photoFirst(request, photo));
  } else if (badge !== null) {
    if (request.mode !== 'navigate') event.respondWith(badgeFirst(request, badge));
  } else if (doc !== null) {
    // Direkt aufgerufen (neuer Tab, Download-Link): durchreichen, nicht als App-Seite speichern.
    if (request.mode !== 'navigate') event.respondWith(documentFirst(request, doc));
  } else if (isHelpImage(url)) {
    if (request.mode !== 'navigate') event.respondWith(helpImageFirst(request));
  } else if (isStatic(url)) {
    event.respondWith(cacheFirst(request));
  } else if (request.mode === 'navigate' && url.pathname.startsWith(new URL(self.registration.scope).pathname)) {
    event.respondWith(appPage(request, url, event));
  } else if (isApi(url) && !isAdmin(url)) {
    event.respondWith(
      request.headers.get('X-Kompanie-Stale-Ok') === '1'
        ? staleWhileRevalidate(request, event)
        : networkFirst(request, undefined, 0, event),
    );
  }
});

/** Auftrag zum Hochladen mit dieser Kennung: { cache, key, job } oder null (gehört nicht der App). */
async function uploadJob(id) {
  const cache = await caches.open(UPLOAD_CACHE);
  for (const key of await cache.keys()) {
    const url = new URL(key.url);
    if (url.searchParams.get('kompanie-hochladen') === id && !url.searchParams.has('datei')) {
      const res = await cache.match(key);
      const job = res ? await res.json().catch(() => null) : null;
      return job ? { cache, key, job } : null;
    }
  }
  return null;
}

/** POST an die API mit den Angaben aus dem Auftrag; abgelaufenes CSRF-Token: einmal ein neues holen. */
async function uploadApi(job, path, body) {
  const send = (token) =>
    fetch(job.api.apiBase.replace(/\/$/, '') + path, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Kompanie-Lang': job.api.locale,
        [job.api.csrfHeader]: token,
      },
      body: JSON.stringify(body),
    });
  let res = await send(job.api.csrfToken);
  if (res.status === 403) {
    const data = await res
      .clone()
      .json()
      .catch(() => null);
    if (data && ['csrf_invalid', 'rest_cookie_invalid_nonce'].includes(data.code)) {
      const fresh = await fetch(job.api.refreshUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then((r) => r.json())
        .catch(() => null);
      if (fresh && typeof fresh.token === 'string' && fresh.token !== '') {
        job.api.csrfToken = fresh.token;
        res = await send(fresh.token);
      }
    }
  }
  return res;
}

/**
 * Browser ist mit einem Auftrag fertig, gescheitert oder er wurde abgebrochen: festhalten, was angekommen ist, Videos
 * abschließen, Auftrag löschen (alles da) oder für die App liegen lassen, Bescheid geben.
 */
async function finishUploads(event) {
  const reg = event.registration;
  const found = await uploadJob(reg.id);
  if (!found) return;
  const { cache, key, job } = found;
  // Wie eine eigene Änderung: Gespeicherte Daten (Einreichungen, Album) kommen danach zuerst wieder aus dem Netz.
  announced.clear();
  changedAt = Date.now();
  await (await caches.open(DATA_CACHE)).put(CHANGED_KEY, new Response(String(changedAt)));
  const deleteFiles = () => Promise.all([cache.delete(key), ...job.files.map((_, i) => cache.delete(key.url + '&datei=' + i))]);
  if (event.type === 'backgroundfetchabort') {
    // Abgebrochen (in der Benachrichtigung): nichts mehr nachladen, begonnene Videos verwerfen
    await Promise.all(
      job.files
        .filter((f) => f.video && f.upload && f.state === 'open')
        .map((f) => uploadApi(job, '/gallery/video-uploads/cancel', { upload: f.upload }).catch(() => undefined)),
    );
    await deleteFiles();
    return;
  }
  const parts = new Map();
  for (const record of await reg.matchAll()) {
    const sent = new URL(record.request.url);
    const part = Number(sent.searchParams.get(UPLOAD_PART_PARAM));
    const at = sent.searchParams.get(UPLOAD_OFFSET_PARAM);
    let ok = false;
    let message = '';
    try {
      const res = await record.responseReady;
      ok = res.ok;
      if (!ok) message = ((await res.json().catch(() => null)) || {}).message || 'HTTP ' + res.status;
    } catch {
      // kam nicht an: bleibt offen
    }
    const p = parts.get(part) || { ok: 0, bad: 0, message: '' };
    if (ok) p.ok++;
    else p.bad++;
    if (message) p.message = message;
    parts.set(part, p);
    const f = job.files[part];
    if (ok && f && f.video && at !== null) f.sent = [...new Set([...(f.sent || []), Number(at)])];
  }
  // Erfolg heißt: Jede Anfrage bekam eine Antwort mit Status 2xx. Dann gilt alles als angekommen, auch falls die
  // Zuordnung über die Adresse einmal fehlt (sonst lüde die App alles noch einmal hoch).
  const success = event.type === 'backgroundfetchsuccess';
  for (const [i, f] of job.files.entries()) {
    if (f.state !== 'open') continue;
    if (success && !f.video) {
      f.state = 'done';
      continue;
    }
    if (success && f.video) {
      f.sent = [];
      for (let at = 0; at < f.size; at += f.chunkSize) f.sent.push(at);
    }
    const p = parts.get(i) || { ok: 0, bad: 0, message: '' };
    if (!success && !parts.has(i)) continue;
    if (!f.video) {
      // Abgelehnt (z. B. Format): bleibt abgelehnt; nicht angekommen: lädt die App nach
      if (p.ok > 0) f.state = 'done';
      else if (p.message) Object.assign(f, { state: 'failed', error: p.message });
      continue;
    }
    let complete = true;
    for (let at = 0; at < f.size; at += f.chunkSize) if (!(f.sent || []).includes(at)) complete = false;
    if (!complete) continue;
    try {
      const res = await uploadApi(job, '/gallery/video-uploads/finish', {
        upload: f.upload,
        poster: f.poster ?? null,
        width: f.width || 0,
        height: f.height || 0,
        duration: f.duration || 0,
        intern: job.intern,
        consent: job.purpose === 'submission',
      });
      if (res.ok) f.state = 'done';
      else if (res.status < 500) {
        Object.assign(f, { state: 'failed', error: ((await res.json().catch(() => null)) || {}).message || 'HTTP ' + res.status });
      }
    } catch {
      // kein Netz: Die App schließt das Video beim nächsten Öffnen ab
    }
  }
  job.background = false;
  const done = job.files.filter((f) => f.state === 'done').length;
  const title = done === job.files.length ? job.done : job.partly.replace('{done}', String(done));
  if (job.files.some((f) => f.state === 'open')) {
    await cache.put(key, new Response(JSON.stringify(job), { headers: { 'Content-Type': 'application/json' } }));
  } else {
    await deleteFiles();
  }
  // Erst die offenen Fenster, dann die Benachrichtigung: updateUI kann dauern (ohne Anzeige wartet Chromium bis zu einer
  // halben Minute).
  const windows = await self.clients.matchAll({ type: 'window' });
  windows.forEach((c) => c.postMessage({ type: 'kompanie-upload', title, id: reg.id }));
  if (typeof event.updateUI === 'function') await event.updateUI({ title }).catch(() => undefined);
}

self.addEventListener('backgroundfetchsuccess', (event) => event.waitUntil(finishUploads(event)));
self.addEventListener('backgroundfetchfail', (event) => event.waitUntil(finishUploads(event)));
self.addEventListener('backgroundfetchabort', (event) => event.waitUntil(finishUploads(event)));

/** Benachrichtigung des Hochladens angetippt: App beim Album bzw. beim Einreichen öffnen. */
self.addEventListener('backgroundfetchclick', (event) => {
  event.waitUntil(
    (async () => {
      const found = await uploadJob(event.registration.id);
      const route = found ? found.job.route : 'galerie';
      const target = self.registration.scope + '#/' + route;
      const windows = await self.clients.matchAll({ type: 'window' });
      const open = windows.find((c) => c.url.startsWith(self.registration.scope));
      if (open) {
        await open.focus();
        if ('navigate' in open) await open.navigate(target).catch(() => undefined);
      } else {
        await self.clients.openWindow(target);
      }
    })(),
  );
});

/** Bild einer Benachrichtigung: nur Adressen der eigenen Seite, sonst null. */
function ownImage(address) {
  if (typeof address !== 'string' || address === '') return null;
  try {
    const url = new URL(address, self.registration.scope);
    return url.origin === self.location.origin ? url.href : null;
  } catch {
    return null;
  }
}

/* Benachrichtigungen (Web Push, Issue #19). Der Server schickt verschlüsselt {title, body, route, tag, image?, icon?};
 * route ist ein Ziel in der App (z. B. „meins/punkte“), image optional ein Bild (Abzeichen bei Beförderungen, Issue #17). */
self.addEventListener('push', (event) => {
  let msg = {};
  try {
    msg = event.data ? event.data.json() : {};
  } catch {
    msg = { body: event.data ? event.data.text() : '' };
  }
  const title = typeof msg.title === 'string' && msg.title !== '' ? msg.title : 'Neuigkeiten';
  const options = {
    body: typeof msg.body === 'string' ? msg.body : '',
    data: { route: typeof msg.route === 'string' ? msg.route : '' },
  };
  if (ASSETS !== '') options.icon = ASSETS + 'icons/icon-192.png';
  // Eigenes Logo der Installation (Einstellungen → Aussehen)
  const icon = ownImage(msg.icon);
  if (icon) options.icon = icon;
  // Mit Bild (Abzeichen): als großes Bild und als Symbol
  const image = ownImage(msg.image);
  if (image) {
    options.image = image;
    options.icon = image;
  }
  // Gleiche Kennung: Die neue Nachricht ersetzt die alte (z. B. die tägliche Erinnerung).
  if (typeof msg.tag === 'string' && msg.tag !== '') {
    options.tag = msg.tag;
    options.renotify = true;
  }
  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const route = String((event.notification.data && event.notification.data.route) || '').replace(/^[#/]+/, '');
  const target = self.registration.scope + '#/' + route;
  event.waitUntil(
    // Nur Fenster, die dieser Service Worker steuert: Nur die lassen sich per navigate() umleiten.
    self.clients.matchAll({ type: 'window' }).then((list) => {
      // Ein offenes Fenster der App nach vorn holen, sonst ein neues öffnen.
      const open = list.find((c) => c.url.startsWith(self.registration.scope));
      if (!open) return self.clients.openWindow(target);
      return open
        .focus()
        .then((c) => (c || open).navigate(target))
        .catch(() => self.clients.openWindow(target));
    }),
  );
});
