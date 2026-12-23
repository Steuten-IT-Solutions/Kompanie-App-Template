import { useEffect, useState, type FormEvent } from 'react';
import { t, tn } from '../../i18n';
import { TranslationsHint } from '../../language';
import {
  api,
  config,
  applyEventKinds,
  applyEventResponses,
  eventKinds,
  eventKindsHidden,
  type AdminSettings,
  type CalendarSourceChoice,
} from '../../api';
import { navigate } from '../../router';
import { confirmAsk } from '../../ask';
import { GoogleLink, Section, googleAccessLabel, type SectionProps, useSave, withPart } from './gemeinsam';

/** Zwischenspeicher des Kalenders in Minuten (Grenzen wie SettingsService::update auf dem Server). */
const CACHE_MINUTES = { min: 1, max: 1440 };

/** Bezeichnung je Quelle des internen Kalenders (Auswahl in den Einstellungen). */
const CALENDAR_SOURCE_LABELS: Record<CalendarSourceChoice, string> = {
  app: t('In der App pflegen'),
  google: t('Google Kalender (Kalender-IDs)'),
  ics: t('iCal-Adresse'),
};

/** Vorauswahl: die gewählte Quelle; ohne Auswahl (Einrichtung von vorher) die, die gerade gilt, sonst die iCal-Adresse. */
function calendarChoice(c: AdminSettings['calendar']): CalendarSourceChoice {
  if (c.choice) return c.choice;
  if (c.source === 'google' || c.source === 'google_connection') return 'google';
  return 'ics';
}

export function Calendar({ settings, onSaved, onToast }: SectionProps) {
  const c = settings.calendar;
  // Ältere Server kennen keine Auswahl: dann wie bisher Kalender-IDs und iCal-Adresse zusammen.
  const selectable = c.choice !== undefined;
  const [choice, setChoice] = useState<CalendarSourceChoice>(calendarChoice(c));
  const [url, setUrl] = useState('');
  const [ids, setIds] = useState(c.calendar_ids);
  const [minutes, setMinutes] = useState(String(c.cache_minutes));
  const [result, setResult] = useState<string | null>(null);
  const [testing, setTesting] = useState(false);
  const { busy, error, setError, save } = useSave((s) => {
    // Knopf „Internen Kalender verwalten“ gleich zeigen bzw. ausblenden, ohne die App neu zu laden.
    if (config) config.calendarInApp = s.calendar.source === 'app' && !!config.features.calendar;
    onSaved(s);
  }, onToast);
  const access = googleAccessLabel(settings.google);
  const status = {
    app: t('✓ Die Termine werden in der App gepflegt.'),
    ics: t('✓ Eingerichtet über die iCal-Adresse.'),
    google: t('✓ Eingerichtet über die Google-API (Kalender-IDs und API-Schlüssel).'),
    google_connection: t('✓ Eingerichtet über die Kalender-IDs und {access}.', { access: access || t('den Google-Zugang') }),
    none: t('Noch kein Kalender eingerichtet.'),
  }[c.source];
  const showIds = !selectable || choice === 'google';
  const showUrl = !selectable || choice === 'ics';
  const external = !selectable || choice !== 'app';

  async function test() {
    setTesting(true);
    setResult(null);
    setError(null);
    try {
      const r = await api.testCalendar();
      setResult(
        r.count === 0
          ? t('Verbindung klappt, aber es gibt keine kommenden Termine.')
          : tn('{count} Termin gefunden, z. B. „{title}“.', '{count} Termine gefunden, z. B. „{title}“.', r.count, {
              title: r.sample[0].title,
            }),
      );
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setTesting(false);
    }
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    // Die Grenzen prüfen der Browser (min/max am Feld) und genau noch einmal der Server.
    const cacheMinutes = Number(minutes);
    // Nur die Dauer geändert: auch ohne neue Adresse oder IDs speichern (Issue #177).
    const cache = external && cacheMinutes !== c.cache_minutes ? { calendar_cache_minutes: cacheMinutes } : {};
    if (!selectable) {
      const idsChanged = ids.trim() !== c.calendar_ids;
      if (!url.trim() && !idsChanged) {
        if ('calendar_cache_minutes' in cache) return save(cache);
        if (c.source !== 'none') return onToast(t('Nichts geändert – der Kalender ist schon eingerichtet.'));
        return setError(t('Bitte die iCal-Adresse oder Kalender-IDs eintragen.'));
      }
      return save({ ...(url.trim() ? { calendar_ics_url: url.trim() } : {}), calendar_ids: ids.trim(), ...cache }, () => setUrl(''));
    }
    const changed = choice !== calendarChoice(c);
    if (choice === 'app') {
      if (!changed) return onToast(t('Nichts geändert – die Termine werden schon in der App gepflegt.'));
      return save({ calendar_source: 'app' });
    }
    // Nur die Dauer geändert, die Quelle noch ohne Angaben: nur die Dauer speichern.
    const onlyCache = 'calendar_cache_minutes' in cache && !changed && c.source === 'none';
    if (choice === 'google') {
      if (!ids.trim()) return onlyCache ? save(cache) : setError(t('Bitte die Kalender-IDs eintragen.'));
      if (!changed && ids.trim() === c.calendar_ids && !('calendar_cache_minutes' in cache))
        return onToast(t('Nichts geändert – der Kalender ist schon eingerichtet.'));
      return save({ calendar_source: 'google', calendar_ids: ids.trim(), ...cache });
    }
    if (!url.trim() && !c.ics_url_set) return onlyCache ? save(cache) : setError(t('Bitte die iCal-Adresse eintragen.'));
    if (!changed && !url.trim() && !('calendar_cache_minutes' in cache))
      return onToast(t('Nichts geändert – der Kalender ist schon eingerichtet.'));
    void save({ calendar_source: 'ics', ...(url.trim() ? { calendar_ics_url: url.trim() } : {}), ...cache }, () => setUrl(''));
  }

  return (
    <Section id="kalender" title={t('Kalender für Mitglieder')} busy={busy} error={error} onSubmit={submit}>
      <p className="small">{status}</p>
      {selectable && (
        <label className="field">
          <span>{t('Quelle')}</span>
          <select value={choice} onChange={(e) => setChoice(e.target.value as CalendarSourceChoice)}>
            {(Object.keys(CALENDAR_SOURCE_LABELS) as CalendarSourceChoice[]).map((k) => (
              <option key={k} value={k}>
                {CALENDAR_SOURCE_LABELS[k]}
              </option>
            ))}
          </select>
          <span className="small muted">
            {t(
              'Der interne Kalender ist von den öffentlichen Terminen getrennt. Die Termine kommen aus genau einer Quelle; beim Wechsel bleiben die Angaben der anderen gespeichert.',
            )}
          </span>
        </label>
      )}
      {selectable && choice === 'app' && (
        <p className="small">
          {withPart(t('Termine legst du bei den Terminen über {button} an.'), <strong>{t('Internen Kalender verwalten')}</strong>)}{' '}
          {t('Das darf, wer das Recht „Kalender pflegen“ hat, z. B. über die Rolle „Kalender verwalten“.')}
          {c.source === 'app' && config?.features.calendar && (
            <>
              {' '}
              <button type="button" className="btn btn-link btn-inline" onClick={() => navigate('termine/kalender')}>
                {t('Zu den internen Terminen')}
              </button>
            </>
          )}
        </p>
      )}
      {c.connection_needs_calendar_access && showIds && (
        <p className="small">
          {withPart(
            t(
              'Die Kalender-IDs {ids} sind eingetragen, aber die Verbindung mit Google darf den Kalender nicht lesen (beim Verbinden nicht erlaubt).',
            ),
            <code>{c.calendar_ids}</code>,
          )}{' '}
          {withPart(
            c.source === 'ics'
              ? t(
                  'Unter {link} die Verbindung trennen und neu verbinden, dabei auch das Häkchen für den Kalender setzen; bis dahin gilt die iCal-Adresse.',
                )
              : t('Unter {link} die Verbindung trennen und neu verbinden, dabei auch das Häkchen für den Kalender setzen.'),
            <GoogleLink />,
          )}
        </p>
      )}
      {showIds && (
        <label className="field">
          <span>{t('Google-Kalender-IDs')}</span>
          <input
            type="text"
            autoComplete="off"
            spellCheck={false}
            placeholder="abc123@group.calendar.google.com"
            value={ids}
            onChange={(e) => setIds(e.target.value)}
          />
          <span className="small muted">
            {t('In Google Kalender: Einstellungen des Kalenders → Kalender integrieren → Kalender-ID. Mehrere durch Komma trennen.')}
            {!access && ` ${t('Dafür zuerst den Google-Zugang einrichten.')}`}
          </span>
        </label>
      )}
      {showUrl && (
        <label className="field">
          <span>
            {c.ics_url_set ? t('Neue iCal-Adresse (ersetzt die bisherige)') : selectable ? t('iCal-Adresse') : t('Geheime iCal-Adresse')}
          </span>
          <input
            type="url"
            inputMode="url"
            autoComplete="off"
            placeholder="https://calendar.google.com/calendar/ical/…/basic.ics"
            value={url}
            onChange={(e) => setUrl(e.target.value)}
          />
          <span className="small muted">
            {t(
              'Die Adresse eines Kalenders im iCal-Format, z. B. in Google Kalender: Einstellungen des Kalenders → Kalender integrieren → Geheime Adresse im iCal-Format. Sie wird nicht wieder angezeigt.',
            )}
          </span>
        </label>
      )}
      {external && (
        <label className="field">
          <span>{t('Aktualisieren alle … Minuten')}</span>
          <input
            type="number"
            inputMode="numeric"
            min={CACHE_MINUTES.min}
            max={CACHE_MINUTES.max}
            step={1}
            required
            value={minutes}
            onChange={(e) => setMinutes(e.target.value)}
          />
          <span className="small muted">
            {t(
              'So lange zeigt die App die zuletzt geladenen Termine, bevor sie neu nachfragt ({min} bis {max} Minuten). Kürzere Zeiten zeigen Änderungen schneller, bedeuten aber mehr Abrufe, und das Öffnen der Termine dauert dann öfter länger. Zusätzlich erneuert die App den Kalender stündlich im Hintergrund. „Kalender testen“ und Speichern laden sofort neu.',
              { min: CACHE_MINUTES.min, max: CACHE_MINUTES.max },
            )}
          </span>
        </label>
      )}
      {c.source !== 'none' && c.source !== 'app' && external && (
        <div className="button-row single">
          <button type="button" className="btn btn-secondary" onClick={test} disabled={testing}>
            {testing ? t('Prüft …') : t('Kalender testen')}
          </button>
          <button
            type="button"
            className="btn btn-link"
            onClick={async () =>
              (await confirmAsk(t('Kalender wirklich entfernen?'))) &&
              save({ calendar_ics_url: '', calendar_ids: '', google_api_key: '' }, () => setIds(''))
            }
          >
            {t('Entfernen')}
          </button>
        </div>
      )}
      {result && (
        <p className="small" role="status">
          {result}
        </p>
      )}
    </Section>
  );
}

/**
 * Kalender-Abo (Issue #571): Jede Person kann die Termine mit einer persönlichen Adresse in ihrem Kalender abonnieren
 * (Vorgabe an). Ältere Server kennen den Schalter nicht (dann keine Karte).
 */
export function CalendarFeedSetting({ settings, onSaved, onToast }: SectionProps) {
  const c = settings.calendar;
  const [enabled, setEnabled] = useState(c.feed ?? true);
  const { busy, error, save } = useSave(onSaved, onToast);
  if (c.feed === undefined) return null;

  function submit(e: FormEvent) {
    e.preventDefault();
    if (enabled === c.feed) return onToast(t('Nichts geändert.'));
    void save({ calendar_feed: enabled ? '1' : '0' });
  }

  return (
    <Section id="kalender-abo" title={t('Kalender abonnieren')} busy={busy} error={error} onSubmit={submit}>
      <label className="toggle feature-toggle">
        <input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)} />
        <span>
          {t('Kalender-Abo für alle')}
          <span className="small muted feature-desc">
            {t(
              'Jede Person kann die Termine, die sie in der App sieht, mit einer persönlichen Adresse in Google, Apple oder Outlook abonnieren. Ausgeschaltet liefern alle Adressen nichts mehr; wieder eingeschaltet gelten sie wieder.',
            )}
          </span>
        </span>
      </label>
    </Section>
  );
}

/**
 * Zu- und Absagen bei Terminen des internen Kalenders: erst einschalten (Vorgabe aus), dann die Erinnerung an/aus und
 * ihr Vorlauf in Tagen. Ältere Server kennen den Schalter nicht (dann nur die Erinnerung).
 */
export function CalendarResponses({ settings, onSaved, onToast }: SectionProps) {
  const c = settings.calendar;
  const switchable = c.responses !== undefined;
  const [enabled, setEnabled] = useState(c.responses ?? true);
  const [on, setOn] = useState(c.response_reminder ?? true);
  const [days, setDays] = useState(String(c.response_reminder_days ?? 3));
  const { busy, error, save } = useSave(onSaved, onToast);
  // Gespeicherten Schalter übernehmen: Knöpfe am Termin, Anmeldeschluss beim Pflegen
  useEffect(() => {
    if (c.responses !== undefined) applyEventResponses(c.responses);
  }, [c.responses]);
  if (c.response_reminder === undefined) return null;

  function submit(e: FormEvent) {
    e.preventDefault();
    const n = Number(days);
    const same = on === c.response_reminder && n === c.response_reminder_days;
    if ((!switchable || enabled === c.responses) && (same || !enabled)) return onToast(t('Nichts geändert.'));
    void save({
      ...(switchable ? { calendar_responses: enabled ? '1' : '0' } : {}),
      ...(enabled ? { calendar_response_reminder: on ? '1' : '0', ...(on ? { calendar_response_reminder_days: n } : {}) } : {}),
    });
  }

  return (
    <Section id="zu-und-absagen" title={t('Zu- und Absagen')} busy={busy} error={error} onSubmit={submit}>
      <p className="small muted">
        {t(
          'Bei jedem Termin des internen Kalenders sagen alle mit dem Recht „zu- und absagen“ zu oder ab. Eine Absage schlägt in der Anwesenheit „entschuldigt“ vor. Wer sich noch nicht gemeldet hat, bekommt auf Wunsch eine Benachrichtigung (nur auf Geräten mit eingeschalteten Benachrichtigungen, keine E-Mail).',
        )}
      </p>
      {switchable && (
        <label className="toggle feature-toggle">
          <input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)} />
          <span>
            {t('Zu- und Absagen bei Terminen')}
            <span className="small muted feature-desc">
              {t(
                'Ausgeschaltet gibt es keine Knöpfe am Termin, keine Erinnerung und keinen Vorschlag in der Anwesenheit. Bisherige Rückmeldungen bleiben gespeichert.',
              )}
            </span>
          </span>
        </label>
      )}
      {enabled && (
        <label className="toggle feature-toggle">
          <input type="checkbox" checked={on} onChange={(e) => setOn(e.target.checked)} />
          <span>
            {t('An Zu- und Absage erinnern')}
            <span className="small muted feature-desc">{t('Nur an alle, die bei dem Termin noch nicht zu- oder abgesagt haben.')}</span>
          </span>
        </label>
      )}
      {enabled && on && (
        <label className="field">
          <span>{t('Erinnerung … Tage vor dem Termin')}</span>
          <input
            type="number"
            inputMode="numeric"
            min={1}
            max={30}
            step={1}
            required
            value={days}
            onChange={(e) => setDays(e.target.value)}
          />
          <span className="small muted">
            {t(
              'Zur Uhrzeit der Erinnerung unter Benachrichtigungen. Hat ein Termin einen Anmeldeschluss, kommt die Erinnerung am Tag davor.',
            )}
          </span>
        </label>
      )}
    </Section>
  );
}

const KIND_MAX = 40;
const KINDS_MAX = 30;

/**
 * Terminarten (z. B. Versammlung): zur Auswahl am Termin und an Anwesenheitslisten, etwa als Voraussetzung für die
 * Aufnahme. Gespeichert wird die Bezeichnung; entfernte Arten bleiben an Terminen und Listen stehen. Je Art ein Haken, ob
 * sie als Schild neben dem Titel des Termins steht (Vorgabe: ja). Namen in weiteren Sprachen stehen unter
 * Einstellungen → Sprachen → Übersetzungen (Kennung ist der deutsche Name).
 */
export function EventKinds({ onToast }: { onToast: (msg: string) => void }) {
  const saved = eventKinds();
  const savedHidden = eventKindsHidden();
  const toRows = (kinds: string[], hidden: string[]) =>
    kinds.length > 0 ? kinds.map((name) => ({ name, tag: !hidden.includes(name) })) : [{ name: '', tag: true }];
  const [rows, setRows] = useState(() => toRows(saved, savedHidden));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const update = (i: number, change: Partial<{ name: string; tag: boolean }>) =>
    setRows(rows.map((x, j) => (j === i ? { ...x, ...change } : x)));

  async function submit(e: FormEvent) {
    e.preventDefault();
    const filled = rows.map((r) => ({ ...r, name: r.name.trim() })).filter((r) => r.name !== '');
    const list = filled.map((r) => r.name);
    const hidden = filled.filter((r) => !r.tag).map((r) => r.name);
    const lower = list.map((n) => n.toLowerCase());
    const twice = list.find((_, i) => lower.indexOf(lower[i]) !== i);
    if (twice) return setError(t('Die Terminart „{kind}“ steht doppelt in der Liste.', { kind: twice }));
    const kindsChanged = list.join('\n') !== saved.join('\n') || hidden.join('\n') !== savedHidden.join('\n');
    if (!kindsChanged) return onToast(t('Nichts geändert.'));
    setBusy(true);
    setError(null);
    try {
      const r = await api.setEventKinds(list, hidden);
      applyEventKinds(r.kinds, r.hidden ?? hidden);
      setRows(toRows(r.kinds, r.hidden ?? hidden));
      onToast(t('Gespeichert'));
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Section id="terminarten" title={t('Terminarten')} busy={busy} error={error} onSubmit={submit}>
      <TranslationsHint />
      <p className="small muted">
        {t(
          'Zum Beispiel Versammlung oder Arbeitsdienst. Wer Termine pflegt, wählt die Art beim Termin, auch bei Terminen aus Google oder iCal. Anwesenheitslisten übernehmen sie. Steht der Name einer Art im Titel, schlägt die App sie vor.',
        )}
      </p>
      <div className="field poll-options-edit">
        <span>{t('Terminarten')}</span>
        {rows.map((r, i) => (
          <div className="event-kind-edit" key={i}>
            <div className="poll-option-edit">
              <input
                type="text"
                aria-label={t('Terminart {n}', { n: i + 1 })}
                value={r.name}
                maxLength={KIND_MAX}
                onChange={(e) => update(i, { name: e.target.value })}
              />
              {(rows.length > 1 || r.name !== '') && (
                <button
                  type="button"
                  className="btn btn-link"
                  aria-label={t('Terminart {n} entfernen', { n: i + 1 })}
                  onClick={() => setRows(rows.length > 1 ? rows.filter((_, j) => j !== i) : [{ name: '', tag: true }])}
                >
                  ×
                </button>
              )}
            </div>
            <label className="toggle">
              <input
                type="checkbox"
                aria-label={t('Terminart {n} als Schild am Termin zeigen', { n: i + 1 })}
                checked={r.tag}
                onChange={(e) => update(i, { tag: e.target.checked })}
              />
              <span>{t('Als Schild am Termin zeigen')}</span>
            </label>
          </div>
        ))}
        {rows.length < KINDS_MAX && (
          <button type="button" className="btn btn-link poll-add-option" onClick={() => setRows([...rows, { name: '', tag: true }])}>
            + {t('Terminart')}
          </button>
        )}
      </div>
      <p className="small muted">
        {t(
          'Ohne Schild bleibt die Art am Termin gespeichert und zählt weiter, etwa für die Aufnahme; sie steht dann nur nicht neben dem Titel. Termine und Listen behalten ihre Art, auch wenn du sie hier entfernst.',
        )}
      </p>
    </Section>
  );
}
