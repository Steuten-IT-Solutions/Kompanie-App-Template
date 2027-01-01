// Neues App-Symbol bei installierter App: Das Symbol auf dem Startbildschirm gehört dem Gerät, die App kann es nicht
// austauschen.
// - Android: Chrome übernimmt ein neues Symbol nur, wenn es weniger als 11 % vom installierten abweicht, sonst bleibt still
//   das alte (WebApkUpdateManager.java, WEB_APK_ICON_UPDATE_BLOCKED_AT_PERCENTAGE, gelesen in Chrome 159, 31.12.2026).
// - iPhone/iPad: Es bleibt das Symbol, das beim Hinzufügen gespeichert wurde.
// Darum merkt sich die App auf dem Gerät, mit welchem Symbol sie installiert wurde, und zeigt nach einem Wechsel einmal, wie
// man das neue bekommt (IconHint.tsx). Ob das Gerät das neue schon zeigt, kann eine Webseite nicht erkennen.

/** Symbol bei der Installation bzw. beim ersten Start der installierten App */
export const ICON_INSTALLED_KEY = 'kompanie-app-icon';
/** Symbol, zu dem der Hinweis schon weggetippt wurde */
export const ICON_SEEN_KEY = 'kompanie-app-icon-seen';

type Store = Pick<Storage, 'getItem' | 'setItem'>;

/**
 * Kennung des jetzigen Symbols: Fassung des eigenen Logos (…?v=…) oder die aus dem Paket, im Testsystem mit Streifen.
 * Endet die Fassung auf 0000, hat die App das Symbol unverändert aus dem Paket übernommen (PackageLook::SAME_ICON): Dann
 * bleibt die Kennung die aus dem Paket, und niemand bekommt einen Hinweis.
 */
export function iconVersion(packaged: string, ownLogoUrl: string | null | undefined, testCopy: boolean): string {
  const own = ownLogoUrl ? /[?&]v=([^&#]+)/.exec(ownLogoUrl)?.[1] : undefined;
  return (own?.replace(/^([0-9a-f]{12})0000$/, '$1') ?? packaged) + (testCopy ? '-test' : '');
}

/** Hat sich das Symbol seit der Installation geändert, und wurde der Hinweis dazu noch nicht weggetippt? */
export function iconHintDue(version: string, store: Store): boolean {
  const installed = store.getItem(ICON_INSTALLED_KEY);
  if (installed === null) {
    store.setItem(ICON_INSTALLED_KEY, version);
    return false;
  }
  return installed !== version && store.getItem(ICON_SEEN_KEY) !== version;
}

/** Gerade installiert: ab jetzt gilt dieses Symbol. Auf Android teilen sich Chrome und die installierte App den Speicher. */
export function iconInstalled(version: string, store: Store): void {
  store.setItem(ICON_INSTALLED_KEY, version);
}

export function iconHintSeen(version: string, store: Store): void {
  store.setItem(ICON_SEEN_KEY, version);
}
