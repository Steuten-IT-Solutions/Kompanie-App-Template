import { useState } from 'react';
import { api, config } from './api';
import { confirmAsk } from './ask';
import { AccountCard } from './accountCard';
import { t } from './i18n';
import { ErrorBox, Loading, Sheet, useAsync } from './ui';

/**
 * Kalender-Abo (Issue #571): die persönliche Adresse, über die Google, Apple oder Outlook die Termine der App laufend
 * übernehmen. Unter Meins → Konto als Karte und bei den Terminen hinter dem Knopf „Kalender abonnieren“.
 *
 * Ohne Zwischenspeicher (kein Schlüssel für useAsync): Die Adresse ist ein Geheimnis und soll nicht im Speicher der App
 * für unterwegs landen.
 */

/** Darf die angemeldete Person ein Abo haben? Der Server prüft Schalter, Konto und Rechte (und sagt in der Vorschau nein). */
export const calendarFeedAvailable = (): boolean => !!config?.calendarFeed;

function FeedLinks({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.myCalendarFeed(), []);
  const [busy, setBusy] = useState(false);
  if (loading && !data) return <Loading />;
  if (error || !data) return <ErrorBox message={error ?? t('Fehler beim Laden')} onRetry={reload} />;

  async function renew() {
    const ok = await confirmAsk(
      t(
        'Neue Adresse erzeugen? Die bisherige gilt danach nicht mehr; überall, wo du sie eingetragen hast, musst du das Abo neu einrichten.',
      ),
      { okLabel: t('Neue Adresse') },
    );
    if (!ok) return;
    setBusy(true);
    try {
      setData(await api.renewCalendarFeed());
      onToast(t('Neue Adresse erzeugt'));
    } catch (err) {
      onToast((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="calendar-feed stack">
      <p className="muted small">
        {t('Die Termine der App erscheinen in deinem Kalender und bleiben dort aktuell. Vergangene Termine bleiben drin.')}
      </p>
      <a className="btn btn-block calendar-feed-webcal" href={data.webcal}>
        {t('In Apple Kalender oder Outlook abonnieren')}
      </a>
      <a className="btn btn-secondary btn-block calendar-feed-google" href={data.google} target="_blank" rel="noopener noreferrer">
        {t('In Google Kalender abonnieren')}
      </a>
      <div className="field calendar-feed-url">
        <span>{t('Adresse zum Eintragen in anderen Kalendern')}</span>
        <code className="settings-link-code">{data.url}</code>
        <button
          type="button"
          className="btn btn-secondary"
          onClick={() =>
            void navigator.clipboard?.writeText(data.url).then(
              () => onToast(t('Adresse kopiert')),
              () => onToast(t('Kopieren hat nicht geklappt')),
            )
          }
        >
          {t('Adresse kopieren')}
        </button>
      </div>
      <p className="muted small">
        {t(
          'Die Adresse gehört nur dir: Wer sie kennt, sieht deine Termine. Google Kalender übernimmt Änderungen oft erst nach einigen Stunden.',
        )}
      </p>
      <button type="button" className="btn btn-secondary btn-block calendar-feed-renew" disabled={busy} onClick={() => void renew()}>
        {t('Neue Adresse erzeugen')}
      </button>
    </div>
  );
}

/** Karte unter Meins → Konto */
export function CalendarFeedCard({ onToast }: { onToast: (msg: string) => void }) {
  if (!calendarFeedAvailable()) return null;
  return (
    <AccountCard title={t('Kalender abonnieren')} className="calendar-feed-card" bodyClassName="stack">
      <FeedLinks onToast={onToast} />
    </AccountCard>
  );
}

/** Knopf bei den Terminen; öffnet ein Fenster mit denselben Möglichkeiten wie die Karte. */
export function CalendarFeedButton({ onToast }: { onToast: (msg: string) => void }) {
  const [open, setOpen] = useState(false);
  if (!calendarFeedAvailable()) return null;
  return (
    <>
      <button type="button" className="btn btn-secondary btn-block calendar-feed-open" onClick={() => setOpen(true)}>
        {t('Kalender abonnieren')}
      </button>
      {open && (
        <Sheet title={t('Kalender abonnieren')} onClose={() => setOpen(false)}>
          <FeedLinks onToast={onToast} />
        </Sheet>
      )}
    </>
  );
}
