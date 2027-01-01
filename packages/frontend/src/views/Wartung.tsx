import { useEffect, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import {
  api,
  ApiError,
  config,
  inBackground,
  type AdminStatus,
  type BackupDriveStatus,
  type BackupEncryptionStatus,
  type BackupServerStatus,
  type ServerBackupFile,
  type ErrorLogEntry,
  type UpdateProgress,
  type UpdateStatus,
  type UpdateStep,
} from '../api';
import { isEncryptedFile } from '../backupFile';
import { uploadInChunks } from '../chunkUpload';
import { uploadStatsText } from '../backupUploadStats';
import brand from '../generated/brand';
import { ErrorBox, Loading, useAsync } from '../ui';
import { sources } from '../viewData';
import { confirmAsk } from '../ask';
import { UPDATE_ACCEPT, uploadUpdatePackage } from '../updateUpload';
import { IconButton } from '../icons';
import { backupDownloadUrl, serverBackupLabel, serverBackupUrl } from '../serverBackup';
import { localeTag, t } from '../i18n';
import { contractText, maintenanceText } from '../wartungsabo';
import AnfragenProtokoll from './AnfragenProtokoll';

/**
 * Wartung für Admins: Ampel (Status), Updates mit Zurückrollen, Statusmeldungen (nur mit
 * Zustimmung), Fehlerprotokoll und Datensicherung. Gilt für beide Varianten.
 */
/** Seiten „Zustand und Updates“ und „Datensicherung“ der Einstellungen. */
export default function Wartung({ part, onToast }: { part: 'zustand' | 'datensicherung'; onToast: (msg: string) => void }) {
  const { data, error, loading, reload } = useAsync(sources.status.load, sources.status.deps, sources.status.key);
  if (part === 'datensicherung') return <DatensicherungSeite onToast={onToast} onChanged={reload} />;
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const s = data!;
  return (
    <>
      <StatusCard status={s} />
      {/* key: nach dem Neuladen mit dem neuen Stand neu aufbauen */}
      <Updates key={JSON.stringify([s.updates, s.statusReports.enabled])} status={s} onChanged={reload} onToast={onToast} />
      <Fehlerprotokoll key={JSON.stringify(s.errorLog)} status={s} onToast={onToast} />
      <AnfragenProtokoll />
    </>
  );
}

const LEVEL_TEXT = { ok: t('in Ordnung'), warn: t('bitte ansehen'), error: t('Problem'), off: t('nicht eingerichtet') } as const;

function StatusCard({ status }: { status: AdminStatus }) {
  return (
    <section className="card settings-section" aria-labelledby="status-title">
      <h3 id="status-title">{t('Zustand der App')}</h3>
      <ul className="status-list">
        {status.items.map((i) => (
          <li key={i.key} className={`status-item status-${i.level}`}>
            <span className="status-dot" role="img" aria-label={LEVEL_TEXT[i.level]} />
            <span className="status-text">
              <strong>{i.label}</strong>
              {/* Erklärungen stehen im Handbuch (Issue #343); in der App nur, was bei einem Problem zu tun ist.
                  Ausnahme Hintergrundaufgaben: Der Text nennt die Adresse für den Cronjob und ob er läuft.
                  Ebenso Push auf einem Testsystem: Der Text sagt, dass es absichtlich nichts verschickt. */}
              {(i.level === 'warn' || i.level === 'error' || i.key === 'cron' || (i.key === 'push' && config?.testCopy)) && (
                <>
                  <br />
                  <span className="small">
                    {i.text}
                    {i.link && i.link_label && (
                      <>
                        {' '}
                        <a href={`#/${i.link}`}>{i.link_label}</a>
                      </>
                    )}
                  </span>
                </>
              )}
            </span>
          </li>
        ))}
      </ul>
      {status.support && (
        <p className="muted small">
          {t('Hilfe:')} <a href={supportHref(status.support)}>{status.support}</a>
        </p>
      )}
    </section>
  );
}

/** E-Mail-Adresse oder Webadresse; alles andere nur als Text. */
function supportHref(s: string): string | undefined {
  if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s)) return `mailto:${s}`;
  if (/^https:\/\//i.test(s)) return s;
  return undefined;
}

function date(ts: number | null | undefined): string {
  return ts ? new Date(ts * 1000).toLocaleString(localeTag(), { dateStyle: 'medium', timeStyle: 'short' }) : '–';
}

const STEP_TEXT: Record<UpdateStep, string> = {
  download: t('Paket wird geladen'),
  backup: t('Daten werden gesichert'),
  drive: t('Sicherung wird in Google Drive abgelegt'),
  install: t('Neue Version wird eingespielt'),
};

/** Abfrage des laufenden Updates alle … ms; nach höchstens … ms aufgeben (das Zeitlimit von PHP sind 5 Minuten). */
const POLL_MS = 3000;
const WAIT_MAX_MS = 20 * 60 * 1000;

/**
 * Antwort auf das Einspielen ging verloren, das Update läuft aber auf dem Server weiter: keine Verbindung (Netzwechsel),
 * Zeitlimit des Hosters vor PHP (Gateway-Fehler ohne Code der App) oder es läuft schon eines (z. B. nach erneutem Klick).
 */
function stillRunning(err: unknown): boolean {
  return (
    err instanceof ApiError &&
    (err.code === 'update_running' || err.status === 0 || (!err.code && [502, 503, 504, 520, 522, 524].includes(err.status)))
  );
}

function mb(bytes: number): string {
  return (bytes / 1024 / 1024).toLocaleString(localeTag(), { minimumFractionDigits: 1, maximumFractionDigits: 1 });
}

/**
 * Anzeige je Schritt, innerhalb von Sicherung und Hochladen nach Bytes. Die Größe der Sicherung steht erst am Ende fest
 * (geschätzt aus der letzten): Der Balken bleibt dann vor dem Ende des Schritts stehen, bis der nächste beginnt.
 */
function UpdateProgressBar({ progress }: { progress: UpdateProgress | null }) {
  const index = progress ? progress.steps.indexOf(progress.step) : -1;
  const steps = progress?.steps.length ?? 0;
  const { done = null, total = null, estimate = false } = progress ?? {};
  const part = done !== null && total ? Math.min(done / total, estimate ? 0.95 : 1) : 0;
  const bytes =
    done === null
      ? ''
      : ' ' +
        (total
          ? estimate
            ? t('({done} von ca. {total} MB)', { done: mb(done), total: mb(total) })
            : t('({done} von {total} MB)', { done: mb(done), total: mb(total) })
          : t('({done} MB)', { done: mb(done) }));
  return (
    <div className="small" role="status" aria-live="polite">
      {index >= 0 ? (
        <>
          <progress
            className="progress"
            value={index + part}
            max={steps}
            aria-label={t('Update: Schritt {step} von {steps}', { step: index + 1, steps })}
          />
          <p className="muted">
            {t('Schritt {step} von {steps}: {text}{bytes} … Bitte die Seite offen lassen; das kann einige Minuten dauern.', {
              step: index + 1,
              steps,
              text: STEP_TEXT[progress!.step],
              bytes,
            })}
          </p>
        </>
      ) : (
        <>
          <progress className="progress" aria-label={t('Update läuft')} />
          <p className="muted">{t('Das Update läuft … Bitte die Seite offen lassen; das kann einige Minuten dauern.')}</p>
        </>
      )}
    </div>
  );
}

/** Update-Schlüssel der Kompanie (gemeinsames Paket): eintragen oder ändern. Der Server zeigt nur die letzten Zeichen. */
function UpdateKeyField({
  info,
  disabled,
  onSaved,
  onToast,
}: {
  info: NonNullable<UpdateStatus['key']>;
  disabled: boolean;
  onSaved: (u: UpdateStatus) => void;
  onToast: (msg: string) => void;
}) {
  const [open, setOpen] = useState(!info.set);
  const [key, setKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function save(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      onSaved(await api.setUpdateKey(key));
      setKey('');
      setOpen(false);
      onToast(t('Update-Schlüssel gespeichert.'));
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="small">
      {info.set && (
        <p>
          {info.name
            ? t('Update-Schlüssel: endet auf {hint}, für {name}', { hint: info.hint, name: info.name })
            : t('Update-Schlüssel: endet auf {hint}', { hint: info.hint })}{' '}
          {!open && (
            <button type="button" className="link-button" disabled={disabled} onClick={() => setOpen(true)}>
              {t('Ändern')}
            </button>
          )}
        </p>
      )}
      {open && (
        <form onSubmit={save}>
          <label className="field">
            <span>{t('Update-Schlüssel')}</span>
            <input
              value={key}
              onChange={(e) => setKey(e.target.value)}
              placeholder="KA-…"
              autoComplete="off"
              autoCapitalize="characters"
              spellCheck={false}
              required
            />
          </label>
          <p className="muted">
            {t('Den Schlüssel bekommt ihr von den Betreuern der App. Ohne ihn läuft die App weiter, bekommt aber keine neuen Versionen.')}
          </p>
          {error && <p className="form-error">{error}</p>}
          <div className="button-row">
            <button className="btn" disabled={busy || disabled}>
              {busy ? t('Prüft …') : t('Speichern')}
            </button>
            {info.set && (
              <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setOpen(false)}>
                {t('Abbrechen')}
              </button>
            )}
          </div>
        </form>
      )}
    </div>
  );
}

function Updates({ status, onChanged, onToast }: { status: AdminStatus; onChanged: () => void; onToast: (msg: string) => void }) {
  const [u, setU] = useState<UpdateStatus>(status.updates);
  const [reports, setReports] = useState(status.statusReports.enabled);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [older, setOlder] = useState('');
  const [showPayload, setShowPayload] = useState(false);
  /** Anteil des hochgeladenen Update-Pakets (0 bis 1); null: es wird keins hochgeladen */
  const [uploadShare, setUploadShare] = useState<number | null>(null);
  const packageInput = useRef<HTMLInputElement>(null);
  /** Fortschritt des laufenden Updates; undefined: keins läuft */
  const [progress, setProgress] = useState<UpdateProgress | null | undefined>(status.updates.running ? status.updates.progress : undefined);
  const alive = useRef(true);
  useEffect(
    () => () => {
      alive.current = false;
    },
    [],
  );

  async function run(label: string, fn: () => Promise<void>) {
    setBusy(label);
    setError(null);
    try {
      await fn();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(null);
    }
  }

  /** Scheitert die Suche, steht der Grund im Stand („Letzte Prüfung“, über dem Knopf) statt unten in der Karte. */
  async function check() {
    try {
      setU(await api.checkUpdates());
    } catch (err) {
      const now = await api.updateStatus().catch(() => null);
      if (!now?.error || now.key?.set === false) throw err;
      setU(now);
    }
  }

  /**
   * Fragt den Stand ab, solange auf dem Server ein Update läuft, und zeigt den Fortschritt. Danach: eingespielt → App neu
   * laden; gescheitert → der Stand zeigt „Letztes Update … hat nicht geklappt“.
   *
   * @param version Ziel des Updates; null: nur auf ein schon laufendes warten (z. B. nach dem Neuladen der Seite)
   * @param done Promise der eigenen Anfrage; solange sie läuft, nur den Fortschritt zeigen
   */
  async function follow(version: string | null, done?: Promise<unknown>): Promise<void> {
    let finished = !done;
    let failure = null as Error | null;
    done?.then(
      () => (finished = true),
      (err: Error) => {
        finished = true;
        failure = err;
      },
    );
    const before = u.current;
    const until = Date.now() + WAIT_MAX_MS;
    setProgress((p) => p ?? null);
    try {
      for (;;) {
        await new Promise((r) => setTimeout(r, done && finished ? 0 : POLL_MS));
        if (!alive.current) return;
        if (finished && done) {
          // Antwort auf die eigene Anfrage: eingespielt, oder abgebrochen, während das Update weiterläuft.
          if (!failure) return reloadApp(version!);
          if (!stillRunning(failure)) throw failure;
          done = undefined;
          continue;
        }
        let next: UpdateStatus;
        try {
          next = await inBackground(() => api.updateStatus());
        } catch {
          if (Date.now() > until) throw new Error(t('Der Server antwortet nicht. Bitte in ein paar Minuten den Zustand neu laden.'));
          continue; // kurz nicht erreichbar (z. B. während die Dateien getauscht werden)
        }
        if (next.running) {
          setProgress(next.progress);
          if (Date.now() > until) throw new Error(t('Das Update läuft noch. Bitte in ein paar Minuten den Zustand neu laden.'));
          continue;
        }
        if (done) continue; // Anfrage läuft noch, Sperre noch nicht gesetzt oder schon frei: auf die Antwort warten
        setU(next);
        // Eingespielt (auch ein anderes, das schon lief, z. B. das automatische): die neue App laden.
        if (next.current !== before) return reloadApp(next.current);
        if (version && !(next.last && !next.last.ok && next.last.to === version)) {
          throw new Error(t('Version {version} wurde nicht eingespielt. Bitte den Zustand neu laden und erneut versuchen.', { version }));
        }
        return; // gescheitert: steht unter „Letztes Update … hat nicht geklappt“
      }
    } finally {
      if (alive.current) setProgress(undefined);
    }
  }

  /** Ein Update läuft schon (Seite neu geladen, automatisches Update, anderer Admin): warten und Fortschritt zeigen. */
  useEffect(() => {
    if (status.updates.running) void run('wait', () => follow(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  /** Nach einem Update läuft im Browser noch die alte App: neu laden. */
  function reloadApp(version: string) {
    onToast(t('Version {version} ist eingespielt.', { version }));
    setTimeout(() => window.location.reload(), 1500);
  }

  /**
   * Scheitert nur die Sicherung in Google Drive vor dem Update (die auf dem Server ist da), fragt die App nach:
   * trotzdem einspielen oder abbrechen.
   */
  async function askWithoutDrive(version: string, fn: (withoutDrive: boolean) => Promise<unknown>) {
    try {
      await follow(version, fn(false));
    } catch (err) {
      if (
        !(err instanceof ApiError && err.code === 'drive_backup_failed') ||
        !(await confirmAsk(`${err.message}\n\n${t('Trotzdem aktualisieren?')}`))
      ) {
        throw err;
      }
      await follow(version, fn(true));
    }
  }

  /** Update-Paket hochladen, erkennen (Version aus der signierten Liste), nach Rückfrage einspielen. */
  async function installPackage(e: ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    await run('package', async () => {
      let id: string;
      try {
        id = await uploadUpdatePackage(file, setUploadShare);
      } finally {
        setUploadShare(null);
      }
      try {
        const info = await api.checkUpdateUpload(id);
        const notes = [
          info.older && t('Das ist eine ältere Version als die installierte ({version}).', { version: info.current }),
          !info.released && t('Diese Version ist noch nicht für alle freigegeben (Vorabversion).'),
          info.major && t('Das ist eine neue Hauptversion: Zurück geht es danach nur mit unserer Hilfe.'),
        ].filter(Boolean);
        if (
          !(await confirmAsk(
            [t('Version {version} aus „{file}“ einspielen?', { version: info.version, file: file.name }), ...notes].join('\n\n'),
          ))
        ) {
          void api.cancelUpdateUpload(id).catch(() => undefined);
          return;
        }
        await askWithoutDrive(info.version, (withoutDrive) => api.installUpdateUpload(id, info.major, withoutDrive));
      } catch (err) {
        void api.cancelUpdateUpload(id).catch(() => undefined);
        throw err;
      }
    });
  }

  const install = (version: string, major = false) =>
    run('install', async () => {
      await askWithoutDrive(version, (withoutDrive) => api.installUpdate(version, major, withoutDrive));
    });

  const olderVersions = u.versions.filter((v) => compare(v.version, u.current) < 0);
  // Dateiname als Code mitten im Satz.
  const packageText = t(
    'Statt das Update vom Server laden zu lassen, kannst du das Paket hier hochladen, z. B. {file} aus den Releases deiner App. Eingespielt wird nur ein unverändertes Paket, das in der geprüften Update-Liste steht, auch eine Vorabversion oder eine ältere Version. Vorher wird wie immer gesichert.',
  )
    .split('{file}')
    .concat('');
  // Version fett, der Satz drumherum übersetzt.
  const majorText = t(
    'Neue Hauptversion {version} verfügbar. Sie wird nicht automatisch eingespielt; vorher bitte die Hinweise zur Version lesen. Vor dem Update werden die Daten automatisch gesichert. Zurück auf die bisherige Hauptversion geht es danach nicht per Klick, sondern nur mit unserer Hilfe.',
  )
    .split('{version}')
    .concat('');
  // Der Vertrag laut Cockpit ist aktueller als die Update-Liste und kennt Verlängerung und Betrag.
  const maintenance = contractText(u.contract, u.contractEnded) ?? maintenanceText(u.maintenance, u.maintenanceEnded);
  const maintenanceEnded = u.contract ? !!u.contractEnded : u.maintenanceEnded;

  return (
    <section className="card settings-section" aria-labelledby="updates-title">
      <h3 id="updates-title">{t('Updates')}</h3>
      {!u.configured ? (
        <p className="small">
          {config?.variant === 'wordpress'
            ? t('Diese Installation bekommt keine Updates über die App (Version {version}, z. B. von Hand hochgeladen).', {
                version: u.current,
              })
            : t('Diese Installation bekommt keine Updates über die App (Version {version}).', { version: u.current })}
        </p>
      ) : (
        <>
          <p className="small">
            {t('Installiert:')} <strong>{u.current}</strong>
            {u.channel === 'early' && ' ' + t('(Vorab-Kanal)')} · {t('zuletzt geprüft: {date}', { date: date(u.checked_at) })} ·{' '}
            <a href="#/einstellungen/neuerungen">{t('Was ist neu')}</a>
          </p>
          {u.key && <UpdateKeyField info={u.key} disabled={!!busy} onSaved={setU} onToast={onToast} />}
          {maintenance && (
            <p className={maintenanceEnded ? 'form-error small' : 'small'}>
              {maintenance}
              {maintenanceEnded && status.support && (
                <>
                  {' '}
                  {t('Verlängern:')} <a href={supportHref(status.support)}>{status.support}</a>
                </>
              )}
            </p>
          )}
          {u.withdrawn &&
            (u.fallback ? (
              <>
                <p className="form-error small">
                  {t('Diese Version wurde zurückgezogen.')}{' '}
                  {u.autoAllowed
                    ? t('Version {version} wird beim nächsten Abgleich automatisch eingespielt.', { version: u.fallback })
                    : t('Bitte auf Version {version} wechseln.', { version: u.fallback })}
                </p>
                <button type="button" className="btn btn-block" disabled={!!busy} onClick={() => install(u.fallback!)}>
                  {busy === 'install' ? t('Wird eingespielt …') : t('Jetzt auf {version} wechseln', { version: u.fallback })}
                </button>
              </>
            ) : (
              <p className="form-error small">
                {t(
                  'Diese Version wurde zurückgezogen, aber es gibt noch keine geprüfte Version zum Wechseln. Bitte bei den Betreuern der App melden.',
                )}
              </p>
            ))}
          {u.held && (
            <div className="small" role="alert">
              <p className="form-error">
                {t('Das automatische Update auf {version} wurde zurückgestellt ({date}).', {
                  version: u.held.version,
                  date: date(u.held.at),
                })}{' '}
                {u.held.error}
              </p>
              <p className="muted">
                {t(
                  'Trotzdem aktualisieren: Die Sicherung auf dem Server reicht. Abbrechen: Die App versucht es beim nächsten täglichen Abgleich wieder, mit Sicherung in Google Drive.',
                )}
              </p>
              <div className="button-row">
                <button
                  type="button"
                  className="btn"
                  disabled={!!busy}
                  onClick={() =>
                    run('held', async () => {
                      await follow(u.held!.version, api.installHeldUpdate());
                    })
                  }
                >
                  {busy === 'held' ? t('Wird eingespielt …') : t('Trotzdem aktualisieren')}
                </button>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={!!busy}
                  onClick={() => run('dismiss', async () => setU(await api.dismissHeldUpdate()))}
                >
                  {t('Abbrechen')}
                </button>
              </div>
            </div>
          )}
          {progress !== undefined && <UpdateProgressBar progress={progress} />}
          {u.error && u.key?.set !== false && (
            <p className="form-error small" role="alert">
              {t('Letzte Prüfung: {error}', { error: u.error })}
            </p>
          )}
          {u.last && !u.last.ok && u.last.to !== u.held?.version && (
            <p className="form-error small">
              {t('Letztes Update auf {version} hat nicht geklappt: {error}', { version: u.last.to, error: u.last.error })}
            </p>
          )}
          {u.available && u.latest ? (
            <>
              <p className="small">
                {t('Neue Version:')} <strong>{u.latest}</strong>
                {u.skipped && ' – ' + t('wird nach dem Zurückrollen nicht automatisch eingespielt, nur mit diesem Knopf.')}
              </p>
              {u.problems.map((p) => (
                <p key={p} className="form-error small">
                  {p}
                </p>
              ))}
              <button type="button" className="btn btn-block" disabled={!!busy || u.problems.length > 0} onClick={() => install(u.latest!)}>
                {busy === 'install'
                  ? t('Wird eingespielt … (einige Minuten)')
                  : t('Jetzt auf {version} aktualisieren', { version: u.latest })}
              </button>
            </>
          ) : (
            !u.error &&
            !u.withdrawn &&
            !u.maintenanceEnded &&
            !(u.key && (!u.key.set || u.key.error)) && <p className="small">{t('✓ Die App ist auf dem neuesten Stand.')}</p>
          )}
          {u.major && u.majorVersion && (
            <div className="small">
              <p>
                {majorText[0]}
                <strong>{u.majorVersion}</strong>
                {majorText[1]}
              </p>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={!!busy}
                onClick={async () =>
                  (await confirmAsk(t('Neue Hauptversion {version} jetzt einspielen?', { version: u.majorVersion ?? '' }))) &&
                  install(u.majorVersion!, true)
                }
              >
                {t('Hauptversion einspielen')}
              </button>
            </div>
          )}
          <div className="button-row">
            <button type="button" className="btn btn-secondary" disabled={!!busy} onClick={() => run('check', check)}>
              {busy === 'check' ? t('Prüft …') : t('Nach Updates suchen')}
            </button>
            <button type="button" className="btn btn-secondary" disabled={!!busy} onClick={onChanged}>
              {t('Zustand neu laden')}
            </button>
          </div>
          <label className="toggle">
            <input
              type="checkbox"
              checked={u.auto}
              disabled={!!busy}
              onChange={(e) => run('auto', async () => setU(await api.updateOptions({ auto: e.target.checked })))}
            />
            <span>{t('Updates automatisch einspielen (empfohlen)')}</span>
          </label>
          <label className="toggle">
            <input
              type="checkbox"
              checked={u.channel === 'early'}
              disabled={!!busy}
              onChange={async (e) => {
                // Vor der Rückfrage lesen: Während sie offen ist, setzt React den Haken auf den alten Stand zurück.
                const early = e.target.checked;
                if (
                  early &&
                  !(await confirmAsk(
                    t(
                      'Vorabversionen erhalten? Diese Installation bekommt dann jede neue Version, bevor sie für alle freigegeben ist – zum Testen, kann noch Fehler enthalten.',
                    ),
                  ))
                ) {
                  return;
                }
                await run('channel', async () => setU(await api.updateOptions({ channel: early ? 'early' : 'stable' })));
              }}
            />
            <span>{t('Vorabversionen erhalten (zum Testen)')}</span>
          </label>
          {!u.autoAllowed && (
            <p className="muted small">
              {t(
                'Automatische Updates sind in dieser Installation gesperrt (z. B. in den Einstellungen von WordPress). Neue Versionen bitte hier von Hand einspielen.',
              )}
            </p>
          )}
          {olderVersions.length > 0 && (
            <details className="small">
              <summary>{t('Auf eine ältere Version zurück')}</summary>
              <label className="field">
                <span>{t('Version')}</span>
                <select value={older} onChange={(e) => setOlder(e.target.value)}>
                  <option value="">{t('Bitte wählen')}</option>
                  {olderVersions.map((v) => (
                    <option key={v.version} value={v.version}>
                      {v.version} {v.published && `(${v.published})`}
                    </option>
                  ))}
                </select>
              </label>
              <button
                type="button"
                className="btn btn-danger"
                disabled={!!busy || !older}
                onClick={async () =>
                  (await confirmAsk(t('Auf Version {version} zurückgehen?', { version: older }))) &&
                  run('rollback', async () => {
                    await askWithoutDrive(older, (withoutDrive) => api.rollback(older, withoutDrive));
                  })
                }
              >
                {busy === 'rollback' ? t('Wird eingespielt …') : t('Zurückrollen')}
              </button>
            </details>
          )}
          <details className="small">
            <summary>{t('Update-Paket hochladen')}</summary>
            <p>
              {packageText[0]}
              <code>{`kompanie-app-${config?.variant ?? 'standalone'}.zip`}</code>
              {packageText[1]}
            </p>
            <button type="button" className="btn btn-secondary" disabled={!!busy} onClick={() => packageInput.current?.click()}>
              {busy === 'package'
                ? uploadShare !== null
                  ? t('Wird hochgeladen … {percent} %', { percent: Math.round(uploadShare * 100) })
                  : t('Wird eingespielt …')
                : t('Paket wählen …')}
            </button>
            <input ref={packageInput} type="file" accept={UPDATE_ACCEPT} hidden onChange={(e) => void installPackage(e)} />
          </details>
        </>
      )}
      {status.statusReports.available && (
        <>
          <label className="toggle">
            <input
              type="checkbox"
              checked={reports}
              disabled={!!busy}
              onChange={(e) => {
                const on = e.target.checked;
                void run('reports', async () => {
                  await api.updateOptions({ status_reports: on });
                  setReports(on);
                });
              }}
            />
            <span>
              {t(
                'Statusmeldungen an die Betreuer der App senden: stündlich ein Lebenszeichen mit Nutzungszahlen (Zahl der Konten, aktive Konten, Personen je Bereich), schwere Fehler sofort, jeweils mit Fehlercode und Ursache (z. B. „Kalender: HTTP 404“), ohne Namen, Inhalte oder Fehlertexte',
              )}
            </span>
          </label>
          {reports && (
            <p className="small muted status-last">
              {t('Letzte Meldung:')}{' '}
              {status.statusReports.last
                ? status.statusReports.last.ok
                  ? date(status.statusReports.last.at)
                  : t('{date} (nicht angekommen, wird beim nächsten Mal erneut versucht)', { date: date(status.statusReports.last.at) })
                : t('noch keine')}
            </p>
          )}
          <button type="button" className="btn btn-link small" onClick={() => setShowPayload(!showPayload)}>
            {showPayload ? t('Inhalt ausblenden') : t('Was genau gesendet wird (Beispiel: Lebenszeichen)')}
          </button>
          {showPayload && <pre className="small payload">{JSON.stringify(status.statusReports.payload, null, 2)}</pre>}
        </>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}

const CODE_TEXT: Record<string, string> = {
  UPDATE_FAILED: t('Update gescheitert'),
  ROLLBACK: t('Zurückgerollt'),
  UPDATE_CHECK: t('Update-Liste nicht abrufbar'),
  CALENDAR_FETCH: t('Kalender nicht abrufbar'),
  GALLERY_SYNC: t('Galerie-Abgleich gescheitert'),
  TASK_FAILED: t('Hintergrundaufgabe abgebrochen'),
  SERVER_ERROR: t('Fehler bei einer Anfrage'),
  DB_ERROR: t('Datenbankfehler'),
  PHP_FATAL: t('Schwerer PHP-Fehler'),
  DISK_LOW: t('Wenig Speicherplatz'),
  CHECK_ERROR: t('Ampel auf Rot'),
};

/** Ein Eintrag als Text zum Weitergeben (Zeit, Code, Ursache, Anzahl, Meldung). */
function logLine(e: ErrorLogEntry): string {
  const when = e.count > 1 ? t('{from} bis {to}, {count}×', { from: date(e.first), to: date(e.at), count: e.count }) : date(e.at);
  return `${when} ${e.code}${e.detail ? ` (${e.detail})` : ''}${e.message ? `: ${e.message}` : ''}`;
}

/**
 * Fehlerprotokoll der Installation mit den Fehlertexten. Es bleibt auf dem Server; zum Weitergeben an die
 * Betreuer lässt es sich kopieren.
 */
function Fehlerprotokoll({ status, onToast }: { status: AdminStatus; onToast: (msg: string) => void }) {
  const [log, setLog] = useState<ErrorLogEntry[]>(status.errorLog);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Ohne Zugriff auf die Zwischenablage (z. B. ohne HTTPS): Text zum Markieren zeigen.
  const [showText, setShowText] = useState(false);
  const text = [
    t('{name} {version} ({variant}), Fehlerprotokoll vom {date}', {
      name: brand.name,
      version: status.updates.current,
      variant: config?.variant ?? '',
      date: date(Date.now() / 1000),
    }),
    ...log.map(logLine),
  ].join('\n');

  async function copy() {
    try {
      await navigator.clipboard.writeText(text);
      onToast(t('Fehlerprotokoll kopiert'));
    } catch {
      setShowText(true);
    }
  }

  async function clear() {
    if (!(await confirmAsk(t('Fehlerprotokoll leeren?')))) return;
    setBusy(true);
    setError(null);
    try {
      setLog((await api.clearErrorLog()).errorLog);
      setShowText(false);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card settings-section" aria-labelledby="errorlog-title">
      <h3 id="errorlog-title">{t('Fehlerprotokoll')}</h3>
      {log.length > 0 && (
        <p className="small">
          {t('Vor dem Weitergeben kurz durchsehen: Fehlertexte können Namen enthalten.')}
          {status.support && (
            <>
              {' '}
              {t('Betreuer der App:')} <a href={supportHref(status.support)}>{status.support}</a>
            </>
          )}
        </p>
      )}
      {log.length === 0 ? (
        <p className="small">{t('Keine Fehler in den letzten 14 Tagen.')}</p>
      ) : (
        <>
          <ul className="error-log">
            {log.map((e, i) => (
              <li key={i}>
                <span className="small muted">
                  {e.count > 1 ? t('{from} bis {to} · {count}×', { from: date(e.first), to: date(e.at), count: e.count }) : date(e.at)}
                </span>
                <br />
                <strong>{CODE_TEXT[e.code] ?? e.code}</strong>
                {e.detail && <span className="small muted"> ({e.detail})</span>}
                {e.message && <span className="small error-log-message">{e.message}</span>}
              </li>
            ))}
          </ul>
          <div className="button-row">
            <button type="button" className="btn" onClick={copy}>
              {t('Kopieren')}
            </button>
            <button type="button" className="btn btn-secondary" disabled={busy} onClick={clear}>
              {busy ? t('Wird geleert …') : t('Leeren')}
            </button>
          </div>
          {showText && <textarea className="payload small" readOnly rows={8} value={text} aria-label={t('Fehlerprotokoll als Text')} />}
        </>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}

/** Vergleicht Versionen wie 1.2.3.4 (Teil für Teil als Zahl). */
export function compare(a: string, b: string): number {
  const pa = a.split('.').map(Number);
  const pb = b.split('.').map(Number);
  for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
    const d = (pa[i] ?? 0) - (pb[i] ?? 0);
    if (d !== 0) return d;
  }
  return 0;
}

/** Datensicherung mit Passwort für Sicherungen; das Passwort bestimmt Download und Google Drive. */
function DatensicherungSeite({ onToast, onChanged }: { onToast: (msg: string) => void; onChanged: () => void }) {
  // Änderungen über setData: auch in den Zwischenspeicher, sonst zeigte ein erneutes Öffnen kurz den alten Stand.
  const { data, error, loading, reload, setData } = useAsync(() => api.backupEncryption(), [], 'admin/backup/encryption');
  if (loading && !data) return <Loading shape="form" />;
  const e = data;
  // Ohne den Stand des Passworts bleiben Herunterladen (unverschlüsselt) und Wiederherstellen trotzdem möglich.
  return (
    <>
      {/* Ohne Stand (Fehler): ausdrücklich „unverschlüsselt“, nicht stillschweigend */}
      {/* Verschlüsselt erst mit geprüftem Passwort: Ein vertipptes machte die Sicherung unbrauchbar. */}
      <Datensicherung
        onToast={onToast}
        onChanged={onChanged}
        encrypted={e ? e.configured && e.verified : null}
        unverified={!!e && e.configured && !e.verified}
      />
      {e ? (
        <Verschluesselung
          status={e}
          onChange={(s) => {
            setData(s);
            onChanged(); // Ampel (z. B. „Passwort nicht geprüft“) neu laden
          }}
          onToast={onToast}
        />
      ) : (
        <ErrorBox message={error ?? t('Nicht geladen')} onRetry={reload} />
      )}
      {/* key: nach einer Änderung am Passwort den Zustand von Drive neu laden (verschlüsselt oder nicht) */}
      <DriveSicherung key={String(e?.configured)} onToast={onToast} noSodium={e?.available === false} />
      <ServerSicherung onToast={onToast} onChanged={onChanged} />
    </>
  );
}

function Datensicherung({
  onToast,
  onChanged,
  encrypted,
  unverified = false,
}: {
  onToast: (msg: string) => void;
  onChanged: () => void;
  /** null: Stand des Passworts unbekannt (nicht geladen) */
  encrypted: boolean | null;
  /** Passwort eingerichtet, aber noch nicht geprüft: noch nicht verschlüsselt herunterladen */
  unverified?: boolean;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Verschlüsselte Datei zum Wiederherstellen: wartet auf das Passwort für Sicherungen.
  const [pending, setPending] = useState<File | null>(null);
  const [passphrase, setPassphrase] = useState('');
  const [uploadShare, setUploadShare] = useState<number | null>(null);
  const [restoring, setRestoring] = useState(false);
  /** Änderungsprotokoll mit in die Datei (für einen Umzug) */
  const [changeLog, setChangeLog] = useState(false);
  /** Schon hochgeladene Datei: nach einem falschen Passwort nicht noch einmal hochladen */
  const uploaded = useRef<{ file: File; id: string } | null>(null);
  const fileInput = useRef<HTMLInputElement>(null);

  async function download(plain = false) {
    setError(null);
    // Als Datei über die eigene Adresse: Der Server schreibt die Sicherung Stück für Stück, weder er noch der Browser
    // braucht sie ganz im Arbeitsspeicher (Fotos und Dokumente machen sie schnell groß). Mit Passwort für Sicherungen
    // verschlüsselt, außer auf ausdrücklichen Wunsch.
    if (config?.backupUrl) {
      const a = document.createElement('a');
      a.href = backupDownloadUrl(config.backupUrl, { encrypted: !!encrypted && !plain, changeLog });
      a.download = '';
      document.body.appendChild(a);
      a.click();
      a.remove();
      onToast(t('Sicherung wird heruntergeladen'));
      // Die Ampel zählt die Sicherung, sobald sie ganz geschrieben ist.
      setTimeout(onChanged, 5000);
      return;
    }
    if (encrypted && !plain) {
      setError(t('Verschlüsselt herunterladen geht nur über die Adresse der App; bitte die Seite neu laden.'));
      return;
    }
    setBusy(true);
    try {
      const data = await api.backup(changeLog);
      const blob = new Blob([JSON.stringify(data)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `sicherung-${new Date().toISOString().slice(0, 10)}.json`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 10000);
      onToast(t('Sicherung heruntergeladen'));
      onChanged();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function restore(e: ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (
      !(await confirmAsk(
        t('Alle Daten der App durch die Sicherung „{file}“ ersetzen? Das lässt sich nur mit einer anderen Sicherung rückgängig machen.', {
          file: file.name,
        }),
      ))
    )
      return;
    setError(null);
    if (await isEncryptedFile(file)) {
      setPending(file);
      setPassphrase('');
      return;
    }
    setPending(null); // eine zuvor gewählte verschlüsselte Datei ist damit nicht mehr gemeint
    await send(file, false);
  }

  /** Hochgeladene Datei löschen, wenn sie nicht (mehr) gebraucht wird: Sie enthält alle Daten. */
  function discardUpload() {
    const id = uploaded.current?.id;
    uploaded.current = null;
    if (id) void api.cancelBackupUpload(id).catch(() => undefined);
  }

  async function send(file: File, encrypted: boolean, pass?: string) {
    setBusy(true);
    setRestoring(true);
    setError(null);
    try {
      // In Stücken: Viele Webserver nehmen eine ganze Sicherung nicht in einer Anfrage an (413). Nach einem falschen
      // Passwort liegt die Datei noch auf dem Server.
      if (uploaded.current?.file !== file) {
        discardUpload();
        try {
          const id = await uploadInChunks(
            file,
            { start: api.startBackupUpload, chunk: api.backupUploadChunk, cancel: api.cancelBackupUpload },
            setUploadShare,
          );
          uploaded.current = { file, id };
        } finally {
          setUploadShare(null);
        }
      }
      await api.restoreBackup(uploaded.current!.id, pass);
      uploaded.current = null;
      setPending(null);
      onToast(t('Sicherung wiederhergestellt'));
      setTimeout(() => window.location.reload(), 1500);
    } catch (err) {
      if (!encrypted) discardUpload();
      else if (err instanceof ApiError && err.status === 404) uploaded.current = null; // Sitzung abgelaufen: neu hochladen
      setError((err as Error).message);
    } finally {
      setBusy(false);
      setRestoring(false);
    }
  }

  const progress =
    uploadShare !== null ? t('Wird hochgeladen … {percent} %', { percent: Math.round(uploadShare * 100) }) : t('Stellt wieder her …');

  return (
    <section className="card settings-section" aria-labelledby="backup-title">
      <h3 id="backup-title">{t('Datensicherung')}</h3>
      <p className="muted small">
        {t(
          'Enthält Termine, Punkte, Kasse, Galerie-Verzeichnis, Dokumente, Abzeichen und Einstellungen, die Konten (Passwörter als Prüfwerte, aus denen sich einfache Passwörter erraten lassen) und Zugangsschlüssel. Die Datei bitte wie ein Passwort behandeln und nicht nur auf dem Server aufbewahren. Vor jedem Update sichert die App automatisch auf dem Server und, wenn die Sicherungen in Google Drive eingeschaltet sind, auch dort.',
        )}
      </p>
      <label className="toggle">
        <input type="checkbox" checked={changeLog} disabled={busy} onChange={(e) => setChangeLog(e.target.checked)} />
        <span>{t('Änderungsprotokoll mitnehmen (nur für einen Umzug)')}</span>
      </label>
      <div className="button-row single">
        <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => void download()}>
          {encrypted
            ? t('Sicherung verschlüsselt herunterladen')
            : encrypted === null
              ? t('Sicherung unverschlüsselt herunterladen')
              : t('Sicherung herunterladen')}
        </button>
        {encrypted && (
          <button type="button" className="btn btn-link" disabled={busy} onClick={() => void download(true)}>
            {t('unverschlüsselt herunterladen')}
          </button>
        )}
        <button type="button" className="btn btn-link" disabled={busy} onClick={() => fileInput.current?.click()}>
          {t('Sicherung wiederherstellen …')}
        </button>
      </div>
      {restoring && (
        <p className="small" role="status">
          {progress}
        </p>
      )}
      {unverified && (
        <p className="small">
          {t(
            'Verschlüsselt herunterladen geht, sobald das Passwort unten mit „Passwort prüfen“ bestätigt ist: Mit einem vertippten Passwort ließe sich die Sicherung nicht wiederherstellen.',
          )}
        </p>
      )}
      <input
        ref={fileInput}
        type="file"
        accept="application/json,application/octet-stream,application/gzip,.json,.enc,.gz"
        hidden
        onChange={(e) => void restore(e)}
      />
      {pending && (
        <form
          className="form"
          onSubmit={(e) => {
            e.preventDefault();
            void send(pending, true, passphrase);
          }}
        >
          <p className="small">
            {t('„{file}“ ist verschlüsselt. Zum Wiederherstellen bitte das Passwort für Sicherungen eingeben.', { file: pending.name })}
          </p>
          <label className="field">
            <span>{t('Passwort für Sicherungen')}</span>
            <input type="password" autoComplete="off" value={passphrase} onChange={(e) => setPassphrase(e.target.value)} required />
          </label>
          <div className="button-row">
            <button type="submit" className="btn btn-primary" disabled={busy || passphrase === ''}>
              {busy ? t('Stellt wieder her …') : t('Wiederherstellen')}
            </button>
            <button type="button" className="btn btn-link" disabled={busy} onClick={() => (discardUpload(), setPending(null))}>
              {t('Abbrechen')}
            </button>
          </div>
        </form>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}

/**
 * Passwort für Sicherungen: Sicherungen außerhalb des Servers (Download, Google Drive) sind damit verschlüsselt. Die App
 * speichert nur einen öffentlichen Schlüssel; ohne das Passwort lässt sich eine verschlüsselte Sicherung nicht
 * wiederherstellen, auch nicht von den Betreuern.
 */
function Verschluesselung({
  status,
  onChange,
  onToast,
}: {
  status: BackupEncryptionStatus;
  onChange: (s: BackupEncryptionStatus) => void;
  onToast: (msg: string) => void;
}) {
  const [mode, setMode] = useState<'view' | 'set' | 'check'>('view');
  const [pass, setPass] = useState('');
  const [repeat, setRepeat] = useState('');
  const [kept, setKept] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  function open(next: 'view' | 'set' | 'check') {
    setMode(next);
    setPass('');
    setRepeat('');
    setKept(false);
    setError(null);
  }

  async function run(fn: () => Promise<void>) {
    setBusy(true);
    setError(null);
    try {
      await fn();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (
      await confirmAsk(
        t(
          'Passwort für Sicherungen entfernen? Neue Sicherungen sind dann unverschlüsselt, auch die in Google Drive. Ältere verschlüsselte Sicherungen brauchen weiter das bisherige Passwort.',
        ),
      )
    )
      void run(async () => {
        onChange(await api.removeBackupEncryption());
        onToast(t('Passwort für Sicherungen entfernt'));
      });
  }

  return (
    <section className="card settings-section" aria-labelledby="backup-enc-title">
      <h3 id="backup-enc-title">{t('Passwort für Sicherungen')}</h3>
      <p className="muted small">
        {t(
          'Mit diesem Passwort sind heruntergeladene Sicherungen und die Sicherungen in Google Drive verschlüsselt: Wer die Datei findet, kann sie ohne das Passwort nicht lesen. Die App speichert das Passwort nicht.',
        )}{' '}
        <strong>
          {t('Ohne das Passwort lässt sich eine verschlüsselte Sicherung nicht wiederherstellen, auch nicht von den Betreuern der App.')}
        </strong>{' '}
        {t(
          'Bitte an einem sicheren Ort aufbewahren (z. B. im Passwort-Manager oder ausgedruckt im Tresor). Die Sicherungen vor Updates auf dem Server bleiben unverschlüsselt.',
        )}
      </p>
      {!status.available ? (
        <>
          <p className="small">{t('Auf diesem Server fehlt PHP die Erweiterung sodium; bitte beim Hoster nachfragen.')}</p>
          {status.stored && (
            <>
              <p className="form-error" role="alert">
                {t(
                  'Ein Passwort ist eingerichtet, lässt sich ohne sodium aber nicht nutzen: Heruntergeladene Sicherungen sind unverschlüsselt, und Sicherungen in Google Drive werden nicht hochgeladen. Entfernst du das Passwort, gehen sie unverschlüsselt dorthin.',
                )}
              </p>
              <div className="button-row">
                <button type="button" className="btn btn-link" disabled={busy} onClick={remove}>
                  {t('Passwort entfernen')}
                </button>
              </div>
            </>
          )}
        </>
      ) : status.configured && mode === 'view' ? (
        <>
          <p className="small">
            {status.set_at ? t('Eingerichtet am {date}.', { date: date(status.set_at) }) : t('Eingerichtet.')} {t('Fingerabdruck:')}{' '}
            <code>{status.fingerprint}</code>
          </p>
          {!status.verified && (
            <p className="small">
              {t(
                'Bitte das Passwort einmal mit „Passwort prüfen“ bestätigen. Erst danach löscht die App in Google Drive die unverschlüsselten Sicherungen, und die mit einem früheren Passwort wechseln wie die übrigen durch (die letzten acht bleiben); bis dahin bleiben sie.',
              )}
            </p>
          )}
          <div className="button-row">
            <button type="button" className="btn btn-secondary" onClick={() => open('check')}>
              {t('Passwort prüfen')}
            </button>
            <button type="button" className="btn btn-link" onClick={() => open('set')}>
              {t('Ändern')}
            </button>
            <button type="button" className="btn btn-link" disabled={busy} onClick={remove}>
              {t('Entfernen')}
            </button>
          </div>
        </>
      ) : mode === 'check' ? (
        <form
          className="form"
          onSubmit={(e) => {
            e.preventDefault();
            void run(async () => {
              const { ok } = await api.verifyBackupEncryption(pass);
              if (ok) {
                onToast(t('Das Passwort für Sicherungen stimmt'));
                onChange(await api.backupEncryption()); // jetzt geprüft: Hinweis weg
                open('view');
              } else setError(t('Das Passwort stimmt nicht.'));
            });
          }}
        >
          <label className="field">
            <span>{t('Passwort für Sicherungen')}</span>
            <input type="password" autoComplete="off" value={pass} onChange={(e) => setPass(e.target.value)} required />
          </label>
          <div className="button-row">
            <button type="submit" className="btn btn-primary" disabled={busy || pass === ''}>
              {t('Prüfen')}
            </button>
            <button type="button" className="btn btn-link" onClick={() => open('view')}>
              {t('Abbrechen')}
            </button>
          </div>
        </form>
      ) : mode === 'set' || !status.configured ? (
        <form
          className="form"
          onSubmit={(e) => {
            e.preventDefault();
            void run(async () => {
              onChange(await api.setBackupEncryption(pass, repeat));
              onToast(t('Passwort für Sicherungen eingerichtet'));
              open('view');
            });
          }}
        >
          {status.configured && (
            <p className="small">
              {t('Das neue Passwort gilt für neue Sicherungen. Ältere verschlüsselte Sicherungen brauchen weiter das bisherige Passwort.')}
            </p>
          )}
          <label className="field">
            <span>{t('Neues Passwort für Sicherungen (mind. {min} Zeichen)', { min: status.min_length })}</span>
            <input
              type="password"
              autoComplete="new-password"
              minLength={status.min_length}
              value={pass}
              onChange={(e) => setPass(e.target.value)}
              required
            />
          </label>
          <label className="field">
            <span>{t('Passwort wiederholen')}</span>
            <input type="password" autoComplete="new-password" value={repeat} onChange={(e) => setRepeat(e.target.value)} required />
          </label>
          <label className="toggle">
            <input type="checkbox" checked={kept} onChange={(e) => setKept(e.target.checked)} />
            <span>{t('Ich habe das Passwort sicher aufbewahrt. Ohne es lässt sich keine verschlüsselte Sicherung wiederherstellen.')}</span>
          </label>
          <div className="button-row">
            <button
              type="submit"
              className="btn btn-primary"
              // Zeichen wie auf dem Server (mb_strlen), nicht UTF-16-Einheiten
              disabled={busy || !kept || [...pass].length < status.min_length || pass !== repeat}
            >
              {busy ? t('Richtet ein …') : t('Passwort einrichten')}
            </button>
            {status.configured && (
              <button type="button" className="btn btn-link" onClick={() => open('view')}>
                {t('Abbrechen')}
              </button>
            )}
          </div>
        </form>
      ) : null}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}

/** Sicherungen automatisch in Google Drive (wöchentlich, die letzten acht bleiben). */
function DriveSicherung({ onToast, noSodium }: { onToast: (msg: string) => void; noSodium: boolean }) {
  const { data, error, loading, reload } = useAsync(() => api.backupDrive(), [], 'admin/backup/drive');
  const [state, setState] = useState<BackupDriveStatus | null>(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const d = state ?? data!;
  // Link zum Google-Zugang mitten im Satz.
  const needsGoogle = t('Dafür braucht die App eine Verbindung über „Mit Google verbinden“ ({link}).').split('{link}').concat('');
  const needsAccess = t(
    'Die Verbindung zu Google erlaubt noch nicht, Dateien anzulegen. Bitte unter {link} die Verbindung trennen und neu mit Google verbinden; dabei das Häkchen für eigene Dateien in Google Drive setzen.',
  )
    .split('{link}')
    .concat('');

  async function run(fn: () => Promise<BackupDriveStatus>, done?: string) {
    setBusy(true);
    setActionError(null);
    try {
      setState(await fn());
      if (done) onToast(done);
    } catch (err) {
      setActionError((err as Error).message);
      // Der Fehler steht auch im Zustand (z. B. beim Hochladen); neu laden zeigt ihn.
      setState(await api.backupDrive().catch(() => d));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card settings-section" aria-labelledby="backup-drive-title">
      <h3 id="backup-drive-title">{t('Sicherungen in Google Drive')}</h3>
      {!d.encrypted && (
        <p className="small">
          {noSodium
            ? t(
                'Zum Verschlüsseln fehlt PHP auf diesem Server die Erweiterung sodium: Ist oben ein Passwort eingerichtet, werden keine Sicherungen hochgeladen, sonst unverschlüsselt.',
              )
            : t(
                'Unverschlüsselt: Wer den Ordner öffnen kann, kann die Sicherungen lesen. Mit einem Passwort für Sicherungen (oben) gehen sie verschlüsselt dorthin.',
              )}
        </p>
      )}
      {!d.available ? (
        <p className="small">
          {needsGoogle[0]}
          <a href="#/einstellungen/google">{t('Google-Zugang')}</a>
          {needsGoogle[1]}
        </p>
      ) : !d.access ? (
        <p className="small">
          {needsAccess[0]}
          <a href="#/einstellungen/google">{t('Google-Zugang')}</a>
          {needsAccess[1]}
        </p>
      ) : null}
      {(d.available && d.access) || d.enabled ? (
        <label className="toggle">
          <input
            type="checkbox"
            checked={d.enabled}
            disabled={busy || (!d.enabled && !(d.available && d.access))}
            onChange={(e) => {
              const on = e.target.checked;
              void run(
                () => api.setBackupDrive(on),
                on ? t('Sicherungen in Google Drive eingeschaltet') : t('Sicherungen in Google Drive ausgeschaltet'),
              );
            }}
          />
          <span>
            {d.email ? t('Wöchentlich in Google Drive sichern ({email})', { email: d.email }) : t('Wöchentlich in Google Drive sichern')}
          </span>
        </label>
      ) : null}
      {d.enabled && (
        <p className="small">
          {t('Letzte Sicherung in Google Drive: {date}', { date: date(d.last_ok) })}
          {d.folder_url && (
            <>
              {' · '}
              <a href={d.folder_url} target="_blank" rel="noopener noreferrer">
                {t('Ordner öffnen')}
              </a>
            </>
          )}
        </p>
      )}
      {d.enabled && d.last_upload && <p className="small">{t('Letztes Hochladen: {stats}', { stats: uploadStatsText(d.last_upload) })}</p>}
      {d.enabled && d.error && (
        <p className="form-error" role="alert">
          {t('Letzter Versuch ({date}) fehlgeschlagen: {error}', { date: date(d.last_try), error: d.error })}
        </p>
      )}
      {d.enabled && d.access && (
        <div className="button-row">
          <button
            type="button"
            className="btn btn-secondary"
            disabled={busy}
            onClick={() => void run(() => api.uploadBackupDrive(), t('Sicherung in Google Drive abgelegt'))}
          >
            {busy ? t('Lädt hoch …') : t('Jetzt in Google Drive sichern')}
          </button>
        </div>
      )}
      {actionError && !(d.enabled && d.error === actionError) && (
        <p className="form-error" role="alert">
          {actionError}
        </p>
      )}
    </section>
  );
}

/**
 * Sicherungen automatisch auf dem eigenen Server (wöchentlich, die letzten vier bleiben) und die Liste aller Sicherungen
 * dort (auch die vor Updates) zum Herunterladen, Wiederherstellen und Löschen.
 */
function ServerSicherung({ onToast, onChanged }: { onToast: (msg: string) => void; onChanged: () => void }) {
  const { data, error, loading, reload } = useAsync(() => api.backupServer(), [], 'admin/backup/server');
  const [state, setState] = useState<BackupServerStatus | null>(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const d = state ?? data!;
  if (!d.available) return null;

  async function run(fn: () => Promise<BackupServerStatus>, done?: string) {
    setBusy(true);
    setActionError(null);
    try {
      setState(await fn());
      if (done) onToast(done);
      onChanged(); // Ampel
    } catch (err) {
      setActionError((err as Error).message);
      setState(await api.backupServer().catch(() => d));
    } finally {
      setBusy(false);
    }
  }

  function download(f: ServerBackupFile) {
    if (!config?.backupUrl) return;
    const a = document.createElement('a');
    a.href = serverBackupUrl(config.backupUrl, f.id);
    a.download = '';
    document.body.appendChild(a);
    a.click();
    a.remove();
    onToast(t('Sicherung wird heruntergeladen'));
  }

  async function restore(f: ServerBackupFile) {
    const { title } = serverBackupLabel(f);
    if (
      !(await confirmAsk(
        t('Alle Daten der App durch die Sicherung „{file}“ ersetzen? Das lässt sich nur mit einer anderen Sicherung rückgängig machen.', {
          file: title,
        }),
      ))
    )
      return;
    setBusy(true);
    setActionError(null);
    try {
      await api.restoreBackupServer(f.id);
      onToast(t('Sicherung wiederhergestellt'));
      setTimeout(() => window.location.reload(), 1500);
    } catch (err) {
      setActionError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <section className="card settings-section" aria-labelledby="backup-server-title">
      <h3 id="backup-server-title">{t('Sicherungen auf dem Server')}</h3>
      <p className="small">
        {t(
          'Die App legt die Sicherungen in einem geschützten Ordner auf dem eigenen Webspace ab, unverschlüsselt wie die Sicherungen vor Updates. Das hilft, wenn Daten versehentlich gelöscht oder geändert wurden. Geht der Server verloren, sind sie mit ihm weg: Lade deshalb trotzdem ab und zu eine Sicherung herunter oder schalte die Sicherungen in Google Drive ein.',
        )}
      </p>
      <label className="toggle">
        <input
          type="checkbox"
          checked={d.enabled}
          disabled={busy}
          onChange={(e) => {
            const on = e.target.checked;
            void run(
              () => api.setBackupServer(on),
              on ? t('Sicherungen auf dem Server eingeschaltet') : t('Sicherungen auf dem Server ausgeschaltet'),
            );
          }}
        />
        <span>{t('Wöchentlich auf dem Server sichern (die letzten {count} bleiben)', { count: d.keep })}</span>
      </label>
      {d.enabled && <p className="small">{t('Letzte Sicherung auf dem Server: {date}', { date: date(d.last_ok) })}</p>}
      {d.error && (
        <p className="form-error" role="alert">
          {t('Letzter Versuch ({date}) fehlgeschlagen: {error}', { date: date(d.last_try), error: d.error })}
        </p>
      )}
      <div className="button-row">
        <button
          type="button"
          className="btn btn-secondary"
          disabled={busy}
          onClick={() => void run(() => api.createBackupServer(), t('Sicherung auf dem Server abgelegt'))}
        >
          {busy ? t('Sichert …') : t('Jetzt auf dem Server sichern')}
        </button>
      </div>
      {d.files.length === 0 ? (
        <p className="small muted">{t('Noch keine Sicherungen auf dem Server.')}</p>
      ) : (
        <ul className="server-backups">
          {d.files.map((f) => {
            const { title, sub } = serverBackupLabel(f);
            return (
              <li key={f.id} className="card row">
                <div className="row-main">
                  <div className="row-title">{title}</div>
                  <div className="row-sub">{sub}</div>
                  <div className="row-actions">
                    {config?.backupUrl && (
                      <IconButton icon="download" label={t('Herunterladen')} disabled={busy} onClick={() => download(f)} />
                    )}
                    {d.can_restore && (
                      <button type="button" className="btn btn-small btn-secondary" disabled={busy} onClick={() => void restore(f)}>
                        {t('Wiederherstellen')}
                      </button>
                    )}
                    <IconButton
                      icon="delete"
                      label={t('Löschen')}
                      variant="danger"
                      disabled={busy}
                      onClick={async () =>
                        (await confirmAsk(t('Die Sicherung „{file}“ vom Server löschen?', { file: title }))) &&
                        void run(() => api.deleteBackupServer(f.id), t('Sicherung gelöscht'))
                      }
                    />
                  </div>
                </div>
              </li>
            );
          })}
        </ul>
      )}
      {actionError && !(d.error === actionError) && (
        <p className="form-error" role="alert">
          {actionError}
        </p>
      )}
    </section>
  );
}
