import { useEffect } from 'react';
import { can } from '../api';
import { usePageTitle } from '../pageTitle';
import { goBack, navigate, redirect as redirectTo } from '../router';
import { AdminBack, AdminMenu, adminTabs, setupTabs } from '../adminNav';
import Anwesenheit from './Anwesenheit';
import { Promotions, RankList } from './DienstgradeVerwalten';
import { BulkNewMembers } from './Konten';
import { TitleList } from './TitelVerwalten';
import { OfficeAdmin } from './AemterVerwalten';
import { SponsorAdmin } from './SponsorenVerwalten';
import { PageAdmin } from './SeitenVerwalten';
import { WebsiteAdmin } from './WebseiteVerwalten';
import { PassiveAdmin, PassiveDetail } from './Passive';
import { PassiveImport } from './PassiveImport';
import { Bericht } from './Bericht';
import { CompanyAdmin } from './KompanienVerwalten';
import { ListAdmin } from './ListenVerwalten';
import { MailAdmin } from './EmailsVerwalten';
import { FormerImport, FormerList, NewFormer } from './Ehemalige';
import { MemberImport } from './MitgliederImport';
import { AnfrageDetail, Anfragen } from './Anfragen';
import { Meldungen } from './Meldungen';
import { Aenderungen } from './Aenderungen';
import { setReached, useReached } from '../promotionsDue';
import { AdmissionNotice, Admissions } from './Aufnahmen';
import { Jubilees } from './Jubilaeen';
import { WorkDutyAdmin } from './ArbeitsdiensteVerwalten';
import { t } from '../i18n';
import { Catalog } from './verwaltung/Katalog';
import { NewMember } from './verwaltung/Konto';
import { MemberDetailView } from './verwaltung/Mitglied';
import { Members } from './verwaltung/Mitgliederliste';
import { FromAttendance, GivePenalty, GivePoints, OpenPenalties } from './verwaltung/Vergeben';
import { canPoints } from './verwaltung/gemeinsam';

type Sub =
  | 'mitglieder'
  | 'ehemalige'
  | 'passive'
  | 'anfragen'
  | 'meldungen'
  | 'aenderungen'
  | 'bericht'
  | 'punkte'
  | 'strafe'
  | 'katalog'
  | 'dienstgrade'
  | 'befoerderungen'
  | 'aufnahmen'
  | 'jubilaeen'
  | 'titel'
  | 'aemter'
  | 'kompanien'
  | 'sponsoren'
  | 'seiten'
  | 'webseite'
  | 'anwesenheit'
  | 'listen'
  | 'arbeitsdienste'
  | 'mail';

/** Hinweis nach dem Vergeben von Punkten: Diese Mitglieder haben neu die Schwelle für eine Beförderung erreicht. */
function ReachedNotice() {
  const reached = useReached();
  if (reached.length === 0) return null;
  return (
    <div className="card notice-card" role="status">
      <h3 className="section-title">
        {reached.length === 1 ? t('Neue Beförderungsschwelle erreicht') : t('Neue Beförderungsschwellen erreicht')}
      </h3>
      <ul className="notice-list">
        {reached.map((r) => (
          <li key={r.user_id}>
            <strong>{r.name}</strong>: {t('Schwelle für „{rank}“ erreicht', { rank: r.rank })}
          </li>
        ))}
      </ul>
      <div className="button-row">
        <button
          className="btn"
          type="button"
          onClick={() => {
            setReached([]);
            navigate('verwaltung/befoerderungen');
          }}
        >
          {t('Zu den Beförderungen')}
        </button>
        <button className="btn btn-secondary" type="button" onClick={() => setReached([])}>
          {t('Schließen')}
        </button>
      </div>
    </div>
  );
}

export default function Verwaltung({ path, onToast }: { path: string[]; onToast: (msg: string) => void }) {
  const [sub, arg] = [path[0] as Sub | 'mitglied' | 'neu' | 'neu-mehrere' | 'import' | 'einrichtungen' | undefined, path[1]];
  const preselect = arg && /^\d+$/.test(arg) ? [Number(arg)] : [];
  // Vorschlag aus einer Anwesenheitsliste: verwaltung/punkte/anwesenheit-<id> bzw. verwaltung/strafe/anwesenheit-<id>
  const fromList = arg && /^anwesenheit-\d+$/.test(arg) ? Number(arg.slice(12)) : null;

  const tabs = adminTabs();
  const subs = tabs.filter((t) => !t.route);
  // Ohne Unterseite die Startseite mit allen Bereichen; gibt es nur einen, öffnet er gleich.
  const only = tabs.length === 1 ? tabs[0] : null;
  const active: Sub | null = subs.some((t) => t.id === sub) ? (sub as Sub) : !sub && only && !only.route ? (only.id as Sub) : null;
  const redirect = !sub && only?.route ? only.route : null;
  usePageTitle(tabs.find((tab) => tab.id === active)?.label ?? '');
  useEffect(() => {
    if (redirect) redirectTo(redirect);
  }, [redirect]);
  if (redirect) return null;
  // „‹ Verwaltung“ auf der ersten Seite eines Bereichs; Unterseiten (Mitglied, Liste, Amt …) haben ihren eigenen Rückweg.
  // Die Liste aller offenen Strafen führt zurück zum Formular („‹ … eintragen“).
  const showBack = !!active && (!arg || ((active === 'punkte' || active === 'strafe') && fromList === null && arg !== 'offen'));
  // „Einrichtungen“: Sammelseite für Katalog, Dienstgrade, Titel und Ämter (adminNav.tsx)
  const setup = !active && sub === 'einrichtungen' && setupTabs().length > 0;

  return (
    <div>
      {(showBack || setup) && <AdminBack from={active ?? undefined} />}
      <ReachedNotice />
      <AdmissionNotice />
      {setup ? (
        <AdminMenu group="einrichtungen" />
      ) : sub === 'mitglied' && arg ? (
        <MemberDetailView base="mitglied" id={Number(arg)} page={path[2]} onToast={onToast} />
      ) : active === 'ehemalige' && arg && /^\d+$/.test(arg) ? (
        <MemberDetailView base="ehemalige" id={Number(arg)} page={path[2]} onToast={onToast} />
      ) : sub === 'neu' && can('create_users') ? (
        <NewMember />
      ) : sub === 'neu-mehrere' && can('create_users') ? (
        <BulkNewMembers canPoints={canPoints()} />
      ) : sub === 'import' && can('create_users') ? (
        <ImportPage />
      ) : active === 'ehemalige' && arg === 'neu' ? (
        <NewFormer />
      ) : active === 'ehemalige' && arg === 'import' ? (
        <FormerImport onToast={onToast} />
      ) : active === 'ehemalige' ? (
        <FormerList onToast={onToast} />
      ) : active === 'passive' && arg === 'import' && can('manage_passive') ? (
        <PassiveImport onToast={onToast} />
      ) : active === 'passive' && arg && /^\d+$/.test(arg) ? (
        <PassiveDetail key="passive-card" id={Number(arg)} onToast={onToast} />
      ) : active === 'passive' ? (
        <PassiveAdmin onToast={onToast} />
      ) : active === 'anfragen' && arg && /^\d+$/.test(arg) ? (
        <AnfrageDetail key="registration-card" id={Number(arg)} onToast={onToast} />
      ) : active === 'anfragen' ? (
        <Anfragen />
      ) : active === 'meldungen' ? (
        <Meldungen onToast={onToast} />
      ) : active === 'aenderungen' ? (
        <Aenderungen onToast={onToast} />
      ) : active === 'bericht' ? (
        <Bericht onToast={onToast} />
      ) : (active === 'punkte' || active === 'strafe') && fromList !== null ? (
        <FromAttendance key={path.join('/')} listId={fromList} kind={active} onToast={onToast} />
      ) : active === 'punkte' ? (
        <GivePoints key={path.join('/')} preselect={preselect} onToast={onToast} />
      ) : active === 'strafe' && arg === 'offen' ? (
        <OpenPenalties onToast={onToast} />
      ) : active === 'strafe' ? (
        <GivePenalty key={path.join('/')} preselect={preselect} onToast={onToast} />
      ) : active === 'katalog' ? (
        <Catalog onToast={onToast} />
      ) : active === 'dienstgrade' ? (
        <RankList onToast={onToast} />
      ) : active === 'befoerderungen' ? (
        <Promotions />
      ) : active === 'aufnahmen' ? (
        <Admissions />
      ) : active === 'jubilaeen' ? (
        <Jubilees onToast={onToast} />
      ) : active === 'titel' ? (
        <TitleList onToast={onToast} />
      ) : active === 'aemter' ? (
        <OfficeAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'kompanien' ? (
        <CompanyAdmin onToast={onToast} />
      ) : active === 'sponsoren' ? (
        <SponsorAdmin onToast={onToast} />
      ) : active === 'seiten' ? (
        <PageAdmin onToast={onToast} />
      ) : active === 'webseite' ? (
        <WebsiteAdmin onToast={onToast} />
      ) : active === 'anwesenheit' ? (
        <Anwesenheit key={arg ?? ''} id={arg && /^\d+$/.test(arg) ? Number(arg) : undefined} onToast={onToast} />
      ) : active === 'listen' ? (
        <ListAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'arbeitsdienste' ? (
        <WorkDutyAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'mail' ? (
        <MailAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'mitglieder' ? (
        <Members onToast={onToast} />
      ) : (
        <AdminMenu />
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */

/** Verwaltung → Mitglied anlegen → Aus Datei importieren (auch Anwärter und Ehemalige). */
function ImportPage() {
  return (
    <div>
      <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung/neu')}>
        ‹ {t('Einzeln anlegen')}
      </button>
      <h2 className="member-name">{t('Mitglieder importieren')}</h2>
      <MemberImport onDone={() => navigate('verwaltung/mitglieder')} />
    </div>
  );
}
