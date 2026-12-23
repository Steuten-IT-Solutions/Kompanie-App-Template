import { useState } from 'react';
import { AccountCard } from './accountCard';
import { api, type Device } from './api';
import { confirmAsk } from './ask';
import { dateFormat } from './format';
import { IconButton } from './icons';
import { t } from './i18n';
import { ErrorBox, Loading, useAsync } from './ui';

const time = dateFormat({ day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });

/** „Chrome auf Android“; solange Browser oder System unbekannt sind, nur der bekannte Teil. */
export function deviceLabel(device: Pick<Device, 'browser' | 'system'>): string {
  if (device.browser && device.system) return t('{browser} auf {system}', { browser: device.browser, system: device.system });
  return device.browser || device.system || t('Unbekanntes Gerät');
}

/** Angemeldete Geräte unter Meins → Konto (eigenständige Version): ansehen und abmelden. */
export function DevicesCard({ onToast }: { onToast: (msg: string) => void }) {
  return (
    <AccountCard title={t('Angemeldete Geräte')} className="devices-card" bodyClassName="stack">
      <DeviceList onToast={onToast} />
    </AccountCard>
  );
}

function DeviceList({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, reload } = useAsync(() => api.myDevices(), []);
  const [busy, setBusy] = useState(false);
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  if (!data) return <Loading />;

  async function run(question: string, action: () => Promise<unknown>, done: string) {
    if (!(await confirmAsk(question, { okLabel: t('Abmelden') }))) return;
    setBusy(true);
    try {
      await action();
      onToast(done);
    } catch (err) {
      onToast((err as Error).message);
    } finally {
      setBusy(false);
      reload();
    }
  }

  return (
    <>
      <p className="muted small">{t('Hier bist du angemeldet. Kennst du ein Gerät nicht, melde es ab und ändere danach dein Passwort.')}</p>
      <ul className="card-list">
        {data.devices.map((d) => (
          <li key={d.id} className="card row">
            <div className="row-main">
              <div className="row-title">{deviceLabel(d)}</div>
              <div className="row-sub">
                {d.current ? t('Dieses Gerät') : t('zuletzt benutzt: {date}', { date: time.format(new Date(d.last_seen_at * 1000)) })} ·{' '}
                {t('angemeldet seit {date}', { date: time.format(new Date(d.created_at * 1000)) })}
              </div>
            </div>
            {!d.current && (
              <IconButton
                icon="delete"
                label={t('{device} abmelden', { device: deviceLabel(d) })}
                variant="danger"
                disabled={busy}
                onClick={() =>
                  void run(
                    t('{device} abmelden? Dort muss man sich danach neu anmelden.', { device: deviceLabel(d) }),
                    () => api.endDevice(d.id),
                    t('Gerät abgemeldet'),
                  )
                }
              />
            )}
          </li>
        ))}
      </ul>
      {data.devices.length > 1 && (
        <button
          type="button"
          className="btn btn-secondary btn-block"
          disabled={busy}
          onClick={() =>
            void run(
              t('Alle anderen Geräte abmelden? Auf diesem Gerät bleibst du angemeldet.'),
              () => api.endOtherDevices(),
              t('Alle anderen Geräte abgemeldet'),
            )
          }
        >
          {t('Alle anderen Geräte abmelden')}
        </button>
      )}
    </>
  );
}
