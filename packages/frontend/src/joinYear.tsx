// Seite einer Person in der Mitgliederliste: wem Geburtstag und Eintrittsjahr dort erscheinen (wählt nur die Person
// selbst), dazu der Eintritt (Datum oder nur das Jahr) unter „Mein Konto“ (nur ansehen) und in den Mitgliedsdetails (ändern,
// wer Mitglieder anlegen darf). Auf der Seite steht er, wie er eingetragen ist (Datum oder nur das Jahr).

import { useState, type FormEvent } from 'react';
import { api, can, config, type JoinYear, type ProfileVisibility } from './api';
import { editYearOrDate, formatYearOrDate } from './format';
import brand from './generated/brand';
import { Caps, ErrorBox, useAsync } from './ui';
import { confirmAsk } from './ask';
import { AccountCard } from './accountCard';
import { t } from './i18n';

const sec = brand.labels.sections;

export const PROFILE_OPTIONS: Record<ProfileVisibility, string> = {
  none: t('Nicht anzeigen'),
  members: t('Mitgliedern anzeigen'),
  public: t('Öffentlich anzeigen'),
};

/** Die Seite in der Mitgliederliste gibt es nur mit dem Bereich; wählen kann nur, wer Mitglied ist. */
export function profileChoice(): boolean {
  return !!config?.features.directory && can('member');
}

/** Auswahl, wem eine Angabe auf der eigenen Seite in der Mitgliederliste erscheint. */
export function ProfileSelect({
  value,
  onChange,
  disabled = false,
}: {
  value: ProfileVisibility;
  onChange: (v: ProfileVisibility) => void;
  disabled?: boolean;
}) {
  // Die Bezeichnung der Kompanie mit Caps (ß in Großbuchstaben), der Satz drumherum übersetzt.
  const [before, after = ''] = t('Auf meiner Seite unter „{directory}“').split('{directory}');
  return (
    <label className="field profile-select">
      <span>
        {before}
        <Caps text={sec.directory} />
        {after}
      </span>
      <select value={value} disabled={disabled} onChange={(e) => onChange(e.target.value as ProfileVisibility)}>
        {(Object.keys(PROFILE_OPTIONS) as ProfileVisibility[]).map((k) => (
          <option key={k} value={k}>
            {PROFILE_OPTIONS[k]}
          </option>
        ))}
      </select>
    </label>
  );
}

/** Hinweis zur gewählten Anzeige; „öffentlich“ heißt: für jeden mit der Adresse der App. */
export function profileHint(v: ProfileVisibility): string {
  return v === 'public'
    ? t('Öffentlich: Jeder, der die Adresse der App kennt, sieht es, auch ohne Anmeldung.')
    : v === 'members'
      ? t('Nur angemeldete Mitglieder sehen es.')
      : t('Niemand sieht es auf deiner Seite.');
}

/** Eintritt eines Eintrags zum Bearbeiten (ältere Server ohne date: das Jahr). */
const editValue = (j: JoinYear | null): string => (j ? editYearOrDate(j.date ?? String(j.year)) : '');

/** Eintritt zum Anzeigen neben der Beschriftung „Eintritt“: „12.03.2005“ bzw. „2005“. */
export const joinText = (j: JoinYear): string => formatYearOrDate(j.date ?? String(j.year));

/** Eintritt als Satz: „Eingetreten am 12.03.2005“ bzw. „Eingetreten 2005“. */
const joinedSentence = (j: JoinYear): string => {
  const text = joinText(j);
  return text.length === 4 ? t('Eingetreten {year}', { year: text }) : t('Eingetreten am {date}', { date: text });
};

/** Grobe Prüfung (der Server prüft genau, auch ob es den Tag gibt): Text = Fehlermeldung, sonst die Eingabe. */
function readDate(v: string): { date: string } | string {
  const date = v.trim();
  if (!/^(\d{1,2}\.\d{1,2}\.)?\d{4}$/.test(date)) return t('Bitte den Eintritt als TT.MM.JJJJ oder nur das Jahr angeben.');
  if (Number(date.slice(-4)) > new Date().getFullYear()) return t('Der Eintritt darf nicht in der Zukunft liegen.');
  return { date };
}

function DateField({ value, onChange, disabled }: { value: string; onChange: (v: string) => void; disabled: boolean }) {
  return (
    <label className="field join-year-field">
      <span>{t('Datum oder Jahr')}</span>
      <input
        type="text"
        inputMode="decimal"
        autoComplete="off"
        maxLength={10}
        placeholder={t('TT.MM.JJJJ oder JJJJ')}
        value={value}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value.replace(/[^\d.]/g, ''))}
      />
    </label>
  );
}

/** „Mein Konto“: eigener Eintritt (nur ansehen, eintragen kann ihn die Verwaltung) und wem er auf der eigenen Seite erscheint. */
export function OwnJoinYearCard({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.myJoinYear(), [], 'me/join-year');
  const [profile, setProfile] = useState<ProfileVisibility | null>(null);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const pending = loading && !data;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const current = data?.join_year ?? null;
  const p = profile ?? current?.profile ?? 'members';

  async function save(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    setBusy(true);
    try {
      const res = await api.saveMyJoinYearProfile(p);
      setData({ join_year: res.join_year });
      setProfile(null);
      onToast(t('Anzeige gespeichert'));
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <AccountCard title={t('Eintritt')} className="join-year-card">
      <form className="form" onSubmit={save}>
        {!pending && <p className="join-year-current">{current ? joinedSentence(current) : t('Nicht eingetragen.')}</p>}
        <p className="muted small">{t('Den Eintritt trägt ein, wer Mitglieder anlegen darf. Stimmt er nicht, melde dich dort.')}</p>
        {current && (
          <>
            <ProfileSelect value={p} onChange={setProfile} disabled={busy} />
            <p className="muted small">{profileHint(p)}</p>
            {formError && (
              <p className="form-error" role="alert">
                {formError}
              </p>
            )}
            <button className="btn btn-block" type="submit" disabled={busy}>
              {busy ? t('Speichert …') : t('Anzeige speichern')}
            </button>
          </>
        )}
      </form>
    </AccountCard>
  );
}

/**
 * Mitgliedsdetails (create_users): Eintritt (Datum oder Jahr) setzen oder entfernen. Wem das Jahr auf der Seite der
 * Person erscheint, wählt nur die Person selbst; hier steht es nur zur Info.
 */
export function MemberJoinYear({
  id,
  joinYear,
  onChanged,
  onToast,
}: {
  id: number;
  joinYear: JoinYear | null;
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [value, setValue] = useState(editValue(joinYear));
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  async function run(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    setFormError(null);
    try {
      await action();
      onToast(msg);
      onChanged();
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  function save(e: FormEvent) {
    e.preventDefault();
    const input = readDate(value);
    if (typeof input === 'string') return setFormError(input);
    void run(() => api.setMemberJoinYear(id, input.date), t('Eintritt gespeichert'));
  }

  return (
    <form className="member-join-year" onSubmit={save}>
      <h3 className="section-title">{t('Eintritt')}</h3>
      <div className="card member-join-year-card">
        <p className="member-join-year-current">{joinYear ? joinedSentence(joinYear) : t('Nicht eingetragen.')}</p>
        {joinYear?.profile && config?.features.directory && (
          <p className="muted small">
            {t('Auf der Seite unter „{directory}“: {choice} (wählt nur die Person selbst)', {
              directory: sec.directory,
              choice: PROFILE_OPTIONS[joinYear.profile],
            })}
          </p>
        )}
        <DateField value={value} onChange={setValue} disabled={busy} />
        {formError && (
          <p className="form-error" role="alert">
            {formError}
          </p>
        )}
        <div className="button-row">
          <button className="btn" type="submit" disabled={busy}>
            {t('Eintritt speichern')}
          </button>
          {joinYear && (
            <button
              type="button"
              className="btn btn-secondary"
              disabled={busy}
              onClick={async () =>
                (await confirmAsk(t('Eintritt entfernen?'))) &&
                run(async () => {
                  await api.deleteMemberJoinYear(id);
                  setValue('');
                }, t('Eintritt entfernt'))
              }
            >
              {t('Entfernen')}
            </button>
          )}
        </div>
      </div>
    </form>
  );
}
