import { useLayoutEffect, useRef, useState } from 'react';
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
 *
 * Auch die einzelnen Einträge sind anfangs eingeklappt: Sie zeigen nur ihre ersten beiden Zeilen (meist die fett
 * gesetzte Überschrift), ein Tipp auf den Pfeil oder den Text zeigt den ganzen Eintrag. Ein Eintrag aus einem Link
 * steht gleich ganz da. Ein Eintrag, der ohnehin in zwei Zeilen passt, hat keinen Pfeil.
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
          <Abschnitte abschnitte={vorab} flash={flash} linked={target.entry ? segment : undefined} onShare={share} />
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
            <Abschnitte abschnitte={v.abschnitte} flash={flash} linked={target.entry ? segment : undefined} onShare={share} />
          </details>
        );
      })}
    </>
  );
}

/** Unterabschnitte (Neu, Behoben …) mit ihren Einträgen; linked ist der Eintrag aus dem Link (steht aufgeklappt). */
function Abschnitte({
  abschnitte,
  flash,
  linked,
  onShare,
}: {
  abschnitte: ChangelogSection[];
  flash: string | null;
  linked?: string;
  onShare: (id: string) => void;
}) {
  return (
    <div className="hilfe-text changelog-text">
      {abschnitte.map((a) => (
        <div key={a.art}>
          <h4>{a.art}</h4>
          <ul>
            {a.eintraege.map((e) => (
              <Eintrag key={e.id} id={e.id} html={e.html} focused={flash === e.id} initiallyOpen={linked === e.id} onShare={onShare} />
            ))}
          </ul>
        </div>
      ))}
    </div>
  );
}

/**
 * Ein Eintrag, eingeklappt auf zwei Zeilen (CSS line-clamp). Ob er mehr Text hat, misst der Browser: Nur dann gibt es
 * den Pfeil. Der Text bleibt auch eingeklappt ganz im Dokument, Screenreader lesen ihn also vollständig vor.
 */
function Eintrag({
  id,
  html,
  focused,
  initiallyOpen,
  onShare,
}: {
  id: string;
  html: string;
  focused: boolean;
  initiallyOpen: boolean;
  onShare: (id: string) => void;
}) {
  const [open, setOpen] = useState(initiallyOpen);
  // Ein Link auf diesen Eintrag, während die Seite schon offen ist (gleiche Ansicht, neue Adresse), klappt ihn auf
  const [wasLinked, setWasLinked] = useState(initiallyOpen);
  if (initiallyOpen !== wasLinked) {
    setWasLinked(initiallyOpen);
    if (initiallyOpen) setOpen(true);
  }
  const [more, setMore] = useState(false);
  const text = useRef<HTMLSpanElement>(null);
  const textId = `changelog-${id}`;

  // Passt der Text eingeklappt nicht ganz hinein? Neu messen, wenn sich die Breite ändert (Drehen, Fenstergröße) oder
  // die Version aufgeklappt wird (vorher ist der Eintrag unsichtbar und hat keine Höhe).
  useLayoutEffect(() => {
    const el = text.current;
    if (!el || open) return;
    const measure = () => {
      if (el.clientHeight > 0) setMore(el.scrollHeight > el.clientHeight + 1);
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [open, html]);

  const foldable = open || more;
  const label = open ? t('Eintrag einklappen') : t('Ganzen Eintrag zeigen');
  return (
    <li data-focus-id={id} className={`changelog-entry${focused ? ' focused' : ''}`}>
      <div className="changelog-entry-row">
        {/* Maskiert beim Bauen (scripts/changelog.php), nur https-Verweise und Verweise in die App. Ein Tipp auf den
            Text klappt auf und zu, ein Tipp auf einen Verweis darin öffnet nur den Verweis. */}
        <span
          id={textId}
          ref={text}
          className={`changelog-entry-text${open ? '' : ' clamped'}${foldable ? ' foldable' : ''}`}
          onClick={(ev) => {
            if (!foldable || (ev.target as HTMLElement).closest('a')) return;
            if (window.getSelection()?.toString()) return; // Text markieren klappt nicht zu
            setOpen((o) => !o);
          }}
          dangerouslySetInnerHTML={{ __html: html }}
        />
        {foldable && (
          <button
            type="button"
            className="changelog-fold"
            aria-expanded={open}
            aria-controls={textId}
            aria-label={label}
            title={label}
            onClick={() => setOpen((o) => !o)}
          >
            <span className="fold-arrow" aria-hidden="true">
              ›
            </span>
          </button>
        )}
        <button
          type="button"
          className="changelog-link"
          aria-label={t('Link zu diesem Eintrag teilen')}
          title={t('Link zu diesem Eintrag teilen')}
          onClick={() => onShare(id)}
        >
          <Icon name="link" />
        </button>
      </div>
    </li>
  );
}
