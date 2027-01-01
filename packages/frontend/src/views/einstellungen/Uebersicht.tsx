import { t, tc } from '../../i18n';
import { can, config, newsTitle } from '../../api';
import { Empty, Loading, RowOpen, useAsync } from '../../ui';
import { navigate, useEntryState } from '../../router';
import { menuSources, prefetchOnTap, sources, usePrefetchMenu } from '../../viewData';
import { searchSettings } from '../../settingsSearch';
import { TileArrange, TileGrid } from '../../tiles';
import { sec } from './gemeinsam';

/** Seiten der Einstellungen: Adresse (#/einstellungen/<id>), Titel und ein Satz für die Übersicht. */
/** Gruppen der Übersicht (Issue #348): Kacheln je Gruppe statt einer langen Liste. */
const GROUPS = ['App', 'Mitglieder und Zugang', 'Benachrichtigungen', 'Verbindungen', 'Termine und Kalender', 'Betrieb'] as const;

/** Kennung je Gruppe für die persönliche Anordnung der Kacheln (Seite einstellungen/<Kennung>); nie ändern. */
const GROUP_KEYS: Record<(typeof GROUPS)[number], string> = {
  App: 'app',
  'Mitglieder und Zugang': 'mitglieder',
  Benachrichtigungen: 'benachrichtigungen',
  Verbindungen: 'verbindungen',
  'Termine und Kalender': 'termine',
  Betrieb: 'betrieb',
};

/** Überschriften der Gruppen in der Sprache der App. */
const GROUP_TITLES: Record<(typeof GROUPS)[number], string> = {
  App: t('App'),
  'Mitglieder und Zugang': t('Mitglieder und Zugang'),
  Benachrichtigungen: t('Benachrichtigungen'),
  Verbindungen: t('Verbindungen'),
  'Termine und Kalender': t('Termine und Kalender'),
  Betrieb: t('Betrieb'),
};

export const PAGES = [
  { id: 'bereiche', group: 'App', title: t('Bereiche') },
  { id: 'aussehen', group: 'App', title: tc('Einstellungen', 'Aussehen') },
  { id: 'navigation', group: 'App', title: t('Navigation') },
  { id: 'rechtliches', group: 'App', title: t('Impressum und Datenschutz') },
  { id: 'sprachen', group: 'App', title: t('Sprachen') },
  { id: 'rollen', group: 'Mitglieder und Zugang', title: t('Rollen') },
  { id: 'ki-zugang', group: 'Mitglieder und Zugang', title: t('KI-Assistenten') },
  { id: 'aufbewahrung', group: 'Mitglieder und Zugang', title: t('Aufbewahrungsfrist') },
  { id: 'benachrichtigungen', group: 'Benachrichtigungen', title: t('Benachrichtigungen') },
  { id: 'email', group: 'Verbindungen', title: t('E-Mail') },
  { id: 'google', group: 'Verbindungen', title: t('Google-Zugang') },
  { id: 'galerie', group: 'Verbindungen', title: sec.gallery },
  { id: 'news', group: 'Verbindungen', title: newsTitle() },
  { id: 'wordpress', group: 'Verbindungen', title: t('WordPress') },
  { id: 'kalender', group: 'Termine und Kalender', title: t('Kalender') },
  { id: 'zustand', group: 'Betrieb', title: t('Zustand und Updates') },
  { id: 'datensicherung', group: 'Betrieb', title: t('Datensicherung') },
  { id: 'wartung', group: 'Betrieb', title: t('Wartungsmodus') },
  { id: 'testsystem', group: 'Betrieb', title: t('Testsystem') },
  { id: 'aenderungsprotokoll', group: 'Betrieb', title: t('Änderungsprotokoll') },
  { id: 'nutzung', group: 'Betrieb', title: t('Nutzung') },
  { id: 'neuerungen', group: 'Betrieb', title: t('Was ist neu') },
] as const;

/** Frühere eigene Seiten, jetzt Abschnitt einer anderen (Links aus Handbuch, Hinweisen und Lesezeichen gehen weiter). */
export const MOVED: Record<string, string> = { zugang: 'rollen', geburtstage: 'kalender' };

/** Nur die Webseite gebucht: Diese Seiten betreffen die App und fehlen in der Übersicht. */
const APP_ONLY: string[] = ['navigation', 'wordpress', 'kalender'];

/** Nur in der eigenständigen Version: Als WordPress-Plugin kann die App das nicht. */
const STANDALONE_ONLY: string[] = ['aussehen', 'wordpress', 'testsystem'];

/**
 * Übersicht (Issue #348): Kacheln, nach Gruppen geordnet; Neuigkeiten nur, wenn der Server die Quelle einstellen lässt
 * (ältere WordPress-Server nicht), Nutzung nur mit dem Recht, STANDALONE_ONLY nur in der eigenständigen Version.
 */
export function Overview() {
  // Erst nach dem Laden zeigen (beim nächsten Öffnen sofort aus dem Speicher): Sonst rückt „Neuigkeiten“ nachträglich
  // ein und schiebt die Kacheln darunter weg.
  const { data, loading } = useAsync(sources.settings.load, sources.settings.deps, sources.settings.key);
  // Beim Zurückkommen von einer Seite steht die Suche noch da
  const [query, setQuery] = useEntryState('settings-query', '');
  const pages = PAGES.filter(
    (p) =>
      (p.id !== 'news' || !!data?.news) &&
      (p.id !== 'nutzung' || can('view_activity')) &&
      (!STANDALONE_ONLY.includes(p.id) || config?.variant === 'standalone') &&
      !(config?.websiteOnly && APP_ONLY.includes(p.id)),
  );
  usePrefetchMenu(
    'einstellungen',
    pages.map((p) => p.id),
  );
  if (loading && !data) return <Loading />;
  return (
    <div className="settings-overview">
      <input
        type="search"
        className="search"
        placeholder={t('Einstellungen durchsuchen …')}
        aria-label={t('Einstellungen durchsuchen')}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
      />
      {query.trim() !== '' ? <SettingsHits pages={pages} query={query} /> : <SettingsTiles pages={pages} />}
    </div>
  );
}

type SettingsPage = (typeof PAGES)[number];

/** Treffer der Suche: die Seite, darunter die passenden Einstellungen auf ihr. */
function SettingsHits({ pages, query }: { pages: SettingsPage[]; query: string }) {
  const hits = searchSettings(
    pages.map((p) => ({ id: p.id, title: p.title, group: GROUP_TITLES[p.group] })),
    query,
  );
  if (hits.length === 0) return <Empty>{t('Nichts gefunden.')}</Empty>;
  return (
    <ul className="card-list settings-hits">
      {hits.map((h) => (
        <li key={h.page} className="card row clickable" onClick={() => navigate(`einstellungen/${h.page}`)}>
          <div className="row-main">
            <div className="row-title">
              <RowOpen>{h.title}</RowOpen>
            </div>
            {h.labels.length > 0 && <div className="row-sub">{h.labels.join(' · ')}</div>}
          </div>
        </li>
      ))}
    </ul>
  );
}

function SettingsTiles({ pages }: { pages: SettingsPage[] }) {
  return (
    <TileArrange pages={GROUPS.map((g) => `einstellungen/${GROUP_KEYS[g]}`)}>
      {GROUPS.map((g) => {
        const list = pages.filter((p) => p.group === g);
        if (list.length === 0) return null;
        return (
          <section key={g} className="settings-group" aria-label={GROUP_TITLES[g]}>
            <h3 className="settings-group-title">{GROUP_TITLES[g]}</h3>
            <TileGrid
              page={`einstellungen/${GROUP_KEYS[g]}`}
              className="settings-tiles"
              tiles={list.map((p) => ({
                id: p.id,
                label: p.title,
                node: (
                  <button
                    type="button"
                    className="card settings-link settings-tile"
                    onClick={() => navigate(`einstellungen/${p.id}`)}
                    {...prefetchOnTap(...menuSources('einstellungen', p.id))}
                  >
                    <span className="row-title">{p.title}</span>
                    <span className="settings-chevron" aria-hidden="true">
                      ›
                    </span>
                  </button>
                ),
              }))}
            />
          </section>
        );
      })}
    </TileArrange>
  );
}
