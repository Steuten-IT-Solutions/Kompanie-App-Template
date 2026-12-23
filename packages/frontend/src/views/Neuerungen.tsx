import { Fragment, useEffect, useState } from 'react';
import { api, config } from '../api';
import brand from '../generated/brand';
import changelog from '../generated/changelog.json';
import { focusId, useFocusEntry } from '../focus';
import { Icon } from '../icons';
import { Empty } from '../ui';
import { localeTag, t, tn } from '../i18n';
import { shareLink } from '../share';
import {
  changelogFocus,
  changelogUrl,
  notInstalled,
  type ChangelogSection,
  type ChangelogVersion,
  type NewerChanges,
} from '../changelogFocus';
import { kindCounts, kindKey, sortSections, type ChangelogKind } from '../changelogKinds';

/** Kern-Version (1.4.0) aus der Version der Installation (1.4.0.27). */
function coreVersion(): string | null {
  return /^\d+\.\d+\.\d+/.exec(config?.version ?? '')?.[0] ?? null;
}

function datum(d: string): string {
  return new Date(`${d}T12:00:00`).toLocaleDateString(localeTag(), { dateStyle: 'long' });
}

/** Überschrift einer Art (Neu, Behoben …) in der Sprache der App; eine unbekannte Art so, wie sie im Changelog steht. */
function kindLabel(key: ChangelogKind | null, art: string): string {
  switch (key) {
    case 'neu':
      return t('Neu');
    case 'geaendert':
      return t('Geändert');
    case 'behoben':
      return t('Behoben');
    case 'entfernt':
      return t('Entfernt');
    case 'sicherheit':
      return t('Sicherheit');
    default:
      return art;
  }
}

/** Anzahl einer Art für die Zeile unter der Version, z. B. „6 neu“, „3 behoben“. */
function kindCount(key: ChangelogKind, n: number): string {
  switch (key) {
    case 'neu':
      return tn('{count} neu', '{count} neu', n);
    case 'geaendert':
      return tn('{count} geändert', '{count} geändert', n);
    case 'behoben':
      return tn('{count} behoben', '{count} behoben', n);
    case 'entfernt':
      return tn('{count} entfernt', '{count} entfernt', n);
    case 'sicherheit':
      return tn('{count} zur Sicherheit', '{count} zur Sicherheit', n);
  }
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
 * Innerhalb einer Version stehen die Einträge getrennt nach Art in fester Reihenfolge: Neu, Geändert, Behoben, Entfernt,
 * Sicherheit. Jede Art hat eine farbige Überschrift mit Anzahl, und unter der Version steht, wie viele es je Art sind
 * („6 neu · 2 geändert · 3 behoben“), damit neue Funktionen und Fehlerbehebungen auf einen Blick getrennt sind.
 *
 * Auch die einzelnen Einträge sind anfangs eingeklappt: Sie zeigen nur ihren Titel (den fetten Anfang des Eintrags),
 * ein Tipp auf den Pfeil oder den Titel zeigt den ganzen Eintrag. Ein Eintrag aus einem Link steht gleich ganz da.
 *
 * Darüber stehen eingeklappt die Versionen, die es schon gibt, hier aber noch nicht installiert sind. Sie kommen vom
 * Server (letzte Prüfung auf Updates); ohne Verbindung fehlen sie einfach. Die installierte Version trägt immer das
 * Schild „installiert“, auch wenn es eine Vorabversion ist.
 */
export default function Neuerungen({ focus: segment, onToast }: { focus?: string; onToast: (msg: string) => void }) {
  const versionen = changelog.versionen as ChangelogVersion[];
  const vorab = changelog.unveroeffentlicht as ChangelogSection[] | null;
  const installiert = coreVersion();
  // null: noch nicht geladen
  const [newer, setNewer] = useState<NewerChanges | null>(null);
  useEffect(() => {
    let active = true;
    void api
      .newerChanges()
      .catch(() => ({ versionen: [], vorab: null }))
      .then((n) => active && setNewer(n));
    return () => {
      active = false;
    };
  }, []);
  const neuer = newer ? notInstalled(newer, versionen, vorab) : [];
  const target = changelogFocus(segment, [...neuer, ...versionen], vorab);
  const flash = useFocusEntry(target.entry ? focusId(segment) : undefined, !!target.entry);
  if (versionen.length === 0 && !vorab && neuer.length === 0) return <Empty>{t('Noch keine Einträge.')}</Empty>;
  // Aufgeklappt: die Version aus dem Link, sonst die installierte bzw. neueste (bei einer Vorabversion keine)
  const offen = target.version ?? (vorab ? null : (versionen.find((v) => v.version === installiert) ?? versionen[0])?.version);
  const share = (id: string) =>
    void shareLink(changelogUrl(config?.appUrl ?? window.location.href, id), `${brand.shortName}: ${t('Was ist neu')}`, onToast);
  const card = { offen, flash, linked: target.entry ? segment : undefined, onShare: share };
  return (
    <>
      {target.missing && newer && (
        <p className="card settings-section changelog-hint" role="status">
          {t('Den verlinkten Eintrag gibt es so nicht mehr. Er wurde inzwischen geändert oder mit anderen zusammengefasst.')}
        </p>
      )}
      {neuer.length > 0 && (
        <p className="card settings-section changelog-hint">
          {t('Es gibt neuere Versionen, die hier noch nicht installiert sind.')}{' '}
          <a href="#/einstellungen/zustand">{t('Zustand und Updates')}</a>
        </p>
      )}
      {neuer.map((v) => (
        <VersionCard key={v.version} v={v} badge="pending" {...card} />
      ))}
      {vorab && (
        <section className="card settings-section changelog-version" aria-labelledby="neu-vorab">
          <h3 id="neu-vorab">
            {t('Vorabversion')} <span className="badge badge-role">{t('installiert')}</span>{' '}
            <span className="badge badge-no-access">{t('noch nicht für alle freigegeben')}</span>
          </h3>
          <Abschnitte abschnitte={vorab} flash={flash} linked={target.entry ? segment : undefined} onShare={share} />
        </section>
      )}
      {versionen.map((v) => (
        <VersionCard key={v.version} v={v} badge={v.version === installiert && !vorab ? 'installed' : undefined} {...card} />
      ))}
    </>
  );
}

/** Eine auf- und zuklappbare Version; pending: gibt es schon, ist hier aber noch nicht installiert. */
function VersionCard({
  v,
  badge,
  offen,
  flash,
  linked,
  onShare,
}: {
  v: ChangelogVersion;
  badge?: 'installed' | 'pending';
  offen?: string | null;
  flash: string | null;
  linked?: string;
  onShare: (id: string) => void;
}) {
  const info = kindCounts(v.abschnitte).map((c) => kindCount(c.key, c.count));
  if (v.datum) info.unshift(datum(v.datum));
  return (
    <details className="card settings-section changelog-version" open={v.version === offen}>
      <summary>
        <span className="changelog-title">
          {v.vorab ? t('Vorabversion {version}', { version: v.version }) : t('Version {version}', { version: v.version })}{' '}
          {badge === 'installed' && <span className="badge badge-role">{t('installiert')}</span>}
          {badge === 'pending' && <span className="badge badge-no-access">{t('noch nicht installiert')}</span>}
        </span>
        <span className="small muted">
          {/* Umbruch nur zwischen den Angaben, nie mitten in „7 behoben“ oder im Datum */}
          {info.map((text, i) => (
            <Fragment key={text}>
              {i > 0 && ' · '}
              <span className="changelog-count">{text}</span>
            </Fragment>
          ))}
        </span>
      </summary>
      <Abschnitte abschnitte={v.abschnitte} flash={flash} linked={linked} onShare={onShare} />
    </details>
  );
}

/** Unterabschnitte (Neu, Behoben …) in fester Reihenfolge, je mit farbiger Überschrift und Anzahl; linked ist der Eintrag aus dem Link (steht aufgeklappt). */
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
      {sortSections(abschnitte).map((a) => {
        const key = kindKey(a.art);
        return (
          <section key={a.art} className={`changelog-kind${key ? ` changelog-kind-${key}` : ''}`}>
            <h4>
              {kindLabel(key, a.art)} <span className="changelog-kind-count">{a.eintraege.length}</span>
            </h4>
            <ul>
              {a.eintraege.map((e) => (
                <Eintrag
                  key={e.id}
                  id={e.id}
                  titel={e.titel}
                  html={e.html}
                  focused={flash === e.id}
                  initiallyOpen={linked === e.id}
                  onShare={onShare}
                />
              ))}
            </ul>
          </section>
        );
      })}
    </div>
  );
}

/**
 * Ein Eintrag, eingeklappt nur mit seinem Titel (dem fetten Anfang „**Titel**: …“ im Changelog), ohne Anfang der
 * Beschreibung. Pfeil oder Tipp auf den Titel zeigt den ganzen Eintrag. Ein Eintrag ohne Titel (scripts/changelog.php
 * lässt das nicht zu, die App kommt aber damit zurecht) steht immer ganz da.
 */
function Eintrag({
  id,
  titel,
  html,
  focused,
  initiallyOpen,
  onShare,
}: {
  id: string;
  titel: string | null;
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
  const textId = `changelog-${id}`;
  const foldable = titel !== null;
  const shown = open || titel === null ? html : titel;
  const label = open ? t('Eintrag einklappen') : t('Ganzen Eintrag zeigen');
  return (
    <li data-focus-id={id} className={`changelog-entry${focused ? ' focused' : ''}`}>
      <div className="changelog-entry-row">
        {/* Maskiert beim Bauen (scripts/changelog.php), nur https-Verweise und Verweise in die App. Ein Tipp auf den
            Text klappt auf und zu, ein Tipp auf einen Verweis darin öffnet nur den Verweis. */}
        <span
          id={textId}
          className={`changelog-entry-text${open || !foldable ? '' : ' collapsed'}${foldable ? ' foldable' : ''}`}
          onClick={(ev) => {
            if (!foldable || (ev.target as HTMLElement).closest('a')) return;
            if (window.getSelection()?.toString()) return; // Text markieren klappt nicht zu
            setOpen((o) => !o);
          }}
          dangerouslySetInnerHTML={{ __html: shown }}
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
