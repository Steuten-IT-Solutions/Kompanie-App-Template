import { useEffect, useState } from 'react';
import { t } from '../i18n';
import { TranslationsHint } from '../language';
import { config } from '../api';
import { ErrorBox, Loading, useAsync } from '../ui';
import Neuerungen from './Neuerungen';
import NavigationEinstellen from './NavigationEinstellen';
import Rollen from './Rollen';
import Wartung from './Wartung';
import Nutzung from './Nutzung';
import Uebersetzungen from './Uebersetzungen';
import GalleryAlbums from './GalerieAlben';
import { MaintenanceCard } from '../maintenance';
import { usePageTitle } from '../pageTitle';
import { goBack, redirect } from '../router';
import { sources } from '../viewData';
import { ChangeLogSection } from './einstellungen/Aenderungsprotokoll';
import { FormerRetentionSection } from './einstellungen/Aufbewahrung';
import { AppearanceSection } from './einstellungen/Aussehen';
import { Bereiche } from './einstellungen/Bereiche';
import { Gallery } from './einstellungen/Galerie';
import { BirthdaySettingsSection } from './einstellungen/Geburtstage';
import { GoogleAccess } from './einstellungen/Google';
import { Languages, Legal, News } from './einstellungen/Inhalte';
import { Calendar, CalendarFeedSetting, CalendarResponses, EventKinds } from './einstellungen/Kalender';
import { MailSection } from './einstellungen/Mail';
import { PushSettings } from './einstellungen/Push';
import { MOVED, Overview, PAGES } from './einstellungen/Uebersicht';
import { TestSystemSection } from './einstellungen/Testsystem';
import { WordPressSection } from './einstellungen/WordPress';
import { AiAccessSection, RegistrationSection } from './einstellungen/Zugang';

/**
 * Einstellungen für Admins (beide Varianten): eine Übersicht, jede Gruppe auf einer eigenen Seite. Geheime Werte zeigt
 * der Server nie an, nur ob sie gesetzt sind. Bei WordPress kommen die Neuigkeiten aus den Beiträgen der Website; dort
 * gibt es keine Seite dafür.
 */
export default function Einstellungen({ path, onToast }: { path: string[]; onToast: (msg: string) => void }) {
  // Rückkehr von Google landet auf #/einstellungen?google=1: gleich zur Seite Google-Zugang (sie liest ?google=1).
  const [fromGoogle] = useState(() => !path[0] && new URLSearchParams(window.location.search).has('google'));
  const moved = path[0] ? MOVED[path[0]] : undefined;
  useEffect(() => {
    if (fromGoogle) redirect('einstellungen/google');
    else if (moved) redirect(`einstellungen/${moved}`);
  }, [fromGoogle, moved]);
  const page = PAGES.find((p) => p.id === path[0]);
  usePageTitle(page?.title ?? '');
  if ((fromGoogle || moved) && !page) return <Loading shape="form" />;
  if (!page) return <Overview />;
  return (
    <div className="settings">
      <button type="button" className="btn btn-link back" onClick={() => goBack('einstellungen')}>
        ‹ {t('Einstellungen')}
      </button>
      {/* Seiten mit eigenen Namen: Hinweis auf die Übersetzungen unter Einstellungen → Sprachen */}
      {(page.id === 'navigation' || page.id === 'rollen') && <TranslationsHint />}
      {page.id === 'bereiche' && <Bereiche onToast={onToast} />}
      {page.id === 'aussehen' && <AppearanceSection onToast={onToast} />}
      {page.id === 'navigation' && <NavigationEinstellen onToast={onToast} />}
      {page.id === 'rollen' && (
        <>
          <Rollen onToast={onToast} />
          <RegistrationSection onToast={onToast} />
        </>
      )}
      {page.id === 'ki-zugang' && <AiAccessSection onToast={onToast} />}
      {page.id === 'wordpress' && <WordPressSection onToast={onToast} />}
      {page.id === 'aufbewahrung' && <FormerRetentionSection onToast={onToast} />}
      {page.id === 'benachrichtigungen' && <PushSettings onToast={onToast} />}
      {page.id === 'email' && <MailSection onToast={onToast} />}
      {page.id === 'aenderungsprotokoll' && <ChangeLogSection onToast={onToast} />}
      {page.id === 'nutzung' && <Nutzung onToast={onToast} />}
      {page.id === 'zustand' && <Wartung part="zustand" onToast={onToast} />}
      {page.id === 'wartung' && <MaintenanceCard onToast={onToast} />}
      {page.id === 'testsystem' && <TestSystemSection onToast={onToast} />}
      {page.id === 'datensicherung' && <Wartung part="datensicherung" onToast={onToast} />}
      {page.id === 'neuerungen' && <Neuerungen focus={path[1]} onToast={onToast} />}
      {(page.id === 'google' ||
        page.id === 'kalender' ||
        page.id === 'galerie' ||
        page.id === 'news' ||
        page.id === 'rechtliches' ||
        page.id === 'sprachen') && <Verbindung page={page.id} target={path[1]} onToast={onToast} />}
      {page.id === 'kalender' && config?.features.birthdays && <BirthdaySettingsSection onToast={onToast} />}
    </div>
  );
}

/** Google-Zugang, Kalender, Galerie, Neuigkeiten oder Rechtliches: alle aus den gemeinsamen Einstellungen (/admin/settings). */
function Verbindung({
  page,
  target,
  onToast,
}: {
  page: 'google' | 'kalender' | 'galerie' | 'news' | 'rechtliches' | 'sprachen';
  /** Teil der Adresse nach der Seite, z. B. galerie/nicht-geladen */
  target?: string;
  onToast: (msg: string) => void;
}) {
  const { data, error, loading, reload, setData, revision } = useAsync(sources.settings.load, sources.settings.deps, sources.settings.key);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const s = data!;
  // key: Die Formulare übernehmen ihre Felder einmal; weicht der frische Stand vom gespeicherten ab, neu aufbauen.
  const props = { settings: s, onSaved: setData, onToast };
  if (page === 'google') return <GoogleAccess key={revision} {...props} />;
  if (page === 'kalender')
    return (
      <>
        <Calendar key={revision} {...props} />
        <CalendarResponses key={`r${revision}`} {...props} />
        <CalendarFeedSetting key={`f${revision}`} {...props} />
        {config?.eventKinds !== undefined && <EventKinds onToast={onToast} />}
      </>
    );
  if (page === 'galerie')
    return (
      <>
        <Gallery key={revision} showFailed={target === 'nicht-geladen'} {...props} />
        {s.gallery.source !== undefined && <GalleryAlbums onToast={onToast} />}
      </>
    );
  if (page === 'rechtliches') return <Legal key={revision} {...props} />;
  if (page === 'sprachen')
    return (
      <>
        <Languages key={revision} {...props} />
        <Uebersetzungen onToast={onToast} />
      </>
    );
  return s.news ? <News key={revision} {...props} /> : null;
}
