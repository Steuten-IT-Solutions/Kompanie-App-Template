import { config } from '../api';
import brand from '../generated/brand';
import changelog from '../generated/changelog.json';
import { focusId, useFocusEntry } from '../focus';
import { Icon } from '../icons';
import { Empty } from '../ui';
import { localeTag, t, tn } from '../i18n';
import { shareLink } from '../share';
import { changelogFocus, changelogUrl, type ChangelogSection } from '../changelogFocus';

interface Version {
  version: string;
  /** JJJJ-MM-TT */
  datum: string;
  abschnitte: ChangelogSection[];
}

/** Kern-Version (1.4.0) aus der Version der Installation (1.4.0.27). */
function coreVersion(): string | null {
  return /^\d+\.\d+\.\d+/.exec(config?.version ?? '')?.[0] ?? null;
}

function datum(d: string): string {
  return new Date(`${d}T12:00:00`).toLocaleDateString(localeTag(), { dateStyle: 'long' });
}

/** Anzahl der Einträge einer Version. */
function eintraege(abschnitte: ChangelogSection[]): number {
  return abschnitte.reduce((n, a) => n + a.eintraege.length, 0);
}

/**
 * „Was ist neu“ für Admins (Einstellungen): das Changelog aus CHANGELOG.md (scripts/changelog.php), mit der App gebaut,
 * also passend zur installierten Version und offline verfügbar. Das HTML ist beim Bauen maskiert. Aufgeklappt ist nur
 * die Vorabversion bzw. die installierte (sonst die neueste) Version, ältere stehen eingeklappt mit Datum und Anzahl
 * der Änderungen darunter (Issue #352). Wege wie „Einstellungen → Rollen“ sind Verweise auf die Seite der App
 * (app:einstellungen/rollen im Changelog, hier #/einstellungen/rollen).
 *
 * Jeder Eintrag hat einen Knopf „Link zu diesem Eintrag“: #/einstellungen/neuerungen/<Kennung> öffnet die Seite mit
 * der Version dieses Eintrags aufgeklappt, scrollt hin und hebt ihn kurz hervor. #/einstellungen/neuerungen/<Version>
 * klappt eine Version auf.
 */
export default function Neuerungen({ focus: segment, onToast }: { focus?: string; onToast: (msg: string) => void }) {
  const versionen = changelog.versionen as Version[];
  const vorab = changelog.unveroeffentlicht as ChangelogSection[] | null;
  const installiert = coreVersion();
  const target = changelogFocus(segment, versionen, vorab);
  const flash = useFocusEntry(target.entry ? focusId(segment) : undefined, !!target.entry);
  if (versionen.length === 0 && !vorab) return <Empty>{t('Noch keine Einträge.')}</Empty>;
  // Aufgeklappt: die Version aus dem Link, sonst die installierte bzw. neueste (bei einer Vorabversion keine)
  const offen = target.version ?? (vorab ? null : (versionen.find((v) => v.version === installiert) ?? versionen[0])?.version);
  const share = (id: string) =>
    void shareLink(changelogUrl(config?.appUrl ?? window.location.href, id), `${brand.shortName}: ${t('Was ist neu')}`, onToast);
  return (
    <>
      {target.missing && (
        <p className="card hinweis" role="status">
          {t('Den verlinkten Eintrag gibt es so nicht mehr. Er wurde inzwischen geändert oder mit anderen zusammengefasst.')}
        </p>
      )}
      {vorab && (
        <section className="card settings-section changelog-version" aria-labelledby="neu-vorab">
          <h3 id="neu-vorab">
            {t('Vorabversion')} <span className="badge badge-role">{t('noch nicht für alle freigegeben')}</span>
          </h3>
          <Abschnitte abschnitte={vorab} flash={flash} onShare={share} />
        </section>
      )}
      {versionen.map((v) => {
        const n = eintraege(v.abschnitte);
        return (
          <details key={v.version} className="card settings-section changelog-version" open={v.version === offen}>
            <summary>
              <span className="changelog-title">
                {t('Version {version}', { version: v.version })}{' '}
                {v.version === installiert && !vorab && <span className="badge badge-role">{t('installiert')}</span>}
              </span>
              <span className="small muted">
                {datum(v.datum)}
                {n > 0 && ` · ${tn('{count} Änderung', '{count} Änderungen', n)}`}
              </span>
            </summary>
            <Abschnitte abschnitte={v.abschnitte} flash={flash} onShare={share} />
          </details>
        );
      })}
    </>
  );
}

/** Unterabschnitte (Neu, Behoben …) mit ihren Einträgen, jeder mit dem Knopf für den Link auf ihn. */
function Abschnitte({
  abschnitte,
  flash,
  onShare,
}: {
  abschnitte: ChangelogSection[];
  flash: string | null;
  onShare: (id: string) => void;
}) {
  return (
    <div className="hilfe-text changelog-text">
      {abschnitte.map((a) => (
        <div key={a.art}>
          <h4>{a.art}</h4>
          <ul>
            {a.eintraege.map((e) => (
              <li key={e.id} data-focus-id={e.id} className={`changelog-entry${flash === e.id ? ' focused' : ''}`}>
                {/* Maskiert beim Bauen (scripts/changelog.php), nur https-Verweise und Verweise in die App */}
                <div className="changelog-entry-row">
                  <span dangerouslySetInnerHTML={{ __html: e.html }} />
                  <button
                    type="button"
                    className="changelog-link"
                    aria-label={t('Link zu diesem Eintrag teilen')}
                    title={t('Link zu diesem Eintrag teilen')}
                    onClick={() => onShare(e.id)}
                  >
                    <Icon name="link" />
                  </button>
                </div>
              </li>
            ))}
          </ul>
        </div>
      ))}
    </div>
  );
}
