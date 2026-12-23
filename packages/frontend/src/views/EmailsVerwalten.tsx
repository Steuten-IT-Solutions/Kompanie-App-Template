import { useEffect, useMemo, useRef, useState, type FormEvent, type KeyboardEvent } from 'react';
import {
  api,
  can,
  type BoardMailSummary,
  type MailDetail,
  type MailField,
  type MailGroup,
  type MailListItem,
  type MailOptions,
  type MailSelection,
  type Attachment,
} from '../api';
import { AttachmentList, AttachmentsField } from '../attachments';
import { ComposeEditor } from '../composeEditor';
import { formatShortTime } from '../format';
import RichTextView from '../richtext/RichTextView';
import { goBack, navigate } from '../router';
import { ErrorBox, Loading, RowOpen } from '../ui';
import { confirmAsk } from '../ask';
import { IconButton } from '../icons';
import { t, tn } from '../i18n';

/** Entwurf der E-Mail (auf diesem Gerät): geht beim Sprung zur Signatur-Einrichtung und beim Verlassen nicht verloren. */
const DRAFT_KEY = 'kompanie-mail-draft';
const FIELDS: MailField[] = ['to', 'cc', 'bcc'];
const FIELD_LABELS: Record<MailField, string> = { to: t('An'), cc: t('Cc'), bcc: t('Bcc') };
const EMAIL = /^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/;

interface Draft extends Record<MailField, MailSelection> {
  subject: string;
  text: string;
  /** Cc und Bcc aufgeklappt */
  copies: boolean;
  /** schon hochgeladene Anhänge (Entwürfe auf dem Server, 7 Tage gültig) */
  attachments: Attachment[];
}

const emptySelection = (): MailSelection => ({ groups: [], roles: [], users: [], emails: [] });
const emptyDraft = (): Draft => ({
  subject: '',
  text: '',
  to: emptySelection(),
  cc: emptySelection(),
  bcc: emptySelection(),
  copies: false,
  attachments: [],
});
const isEmpty = (s: MailSelection) => s.groups.length === 0 && s.roles.length === 0 && s.users.length === 0 && s.emails.length === 0;

function readDraft(): Draft | null {
  try {
    const raw = JSON.parse(localStorage.getItem(DRAFT_KEY) ?? 'null');
    if (!raw || typeof raw !== 'object' || typeof raw.subject !== 'string' || typeof raw.text !== 'string') return null;
    const sel = (v: unknown): MailSelection => {
      const o = (v && typeof v === 'object' ? v : {}) as Partial<MailSelection>;
      return {
        groups: Array.isArray(o.groups) ? o.groups.filter((x) => typeof x === 'string') : [],
        roles: Array.isArray(o.roles) ? o.roles.filter((x) => typeof x === 'string') : [],
        users: Array.isArray(o.users) ? o.users.filter((x) => typeof x === 'number') : [],
        emails: Array.isArray(o.emails) ? o.emails.filter((x) => typeof x === 'string') : [],
      };
    };
    return {
      subject: raw.subject,
      text: raw.text,
      to: sel(raw.to),
      cc: sel(raw.cc),
      bcc: sel(raw.bcc),
      copies: !!raw.copies,
      attachments: Array.isArray(raw.attachments) ? raw.attachments : [],
    };
  } catch {
    return null;
  }
}

function saveDraft(draft: Draft | null): void {
  try {
    if (draft === null) localStorage.removeItem(DRAFT_KEY);
    else localStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
  } catch {
    // privater Modus o. ä.: Entwurf nur bis zum Verlassen der Seite
  }
}

/** Entwurf speichern und zurückgeben (für setDraft mit Funktion). */
function withSaved(draft: Draft): Draft {
  saveDraft(draft);
  return draft;
}

export function mailSummaryText(mail: BoardMailSummary): string {
  const parts = [t('{sent} von {total} gesendet', { sent: mail.sent, total: mail.recipients })];
  if (mail.pending > 0) parts.push(t('{count} ausstehend', { count: mail.pending }));
  if (mail.failed > 0) parts.push(t('{count} fehlgeschlagen', { count: mail.failed }));
  if (mail.cancelled > 0) parts.push(t('{count} nicht mehr gesendet', { count: mail.cancelled }));
  return parts.join(', ');
}

type Suggestion =
  | { kind: 'group'; key: string; label: string; hint: string }
  | { kind: 'role'; key: string; label: string; hint: string }
  | { kind: 'user'; id: number; label: string; hint: string };

/** Erreichbare Empfänger einer Gruppe, z. B. „12 von 14 mit Adresse + 2 Adressen“. */
function groupCount(g: MailGroup): string {
  const base = t('{count} von {total} mit Adresse', { count: g.with_email, total: g.members });
  return g.emails.length > 0 ? `${base} + ${tn('{count} Adresse', '{count} Adressen', g.emails.length)}` : base;
}

/**
 * Empfänger eines Felds wie in einem Mailprogramm: ausgewählte Gruppen, Rollen, Mitglieder und Adressen als Kärtchen;
 * Eingabe sucht Gruppen, Rollen und Mitglieder, eine Adresse übernimmt Enter, Komma oder Verlassen des Felds (auch mehrere
 * eingefügte auf einmal). Im Inhalt einer Mailgruppe (withGroups false) keine Gruppen: Gruppen enthalten keine Gruppen.
 */
function RecipientField({
  field,
  value,
  options,
  onChange,
  label,
  withGroups = true,
}: {
  field: MailField;
  value: MailSelection;
  options: MailOptions;
  onChange: (value: MailSelection) => void;
  label?: string;
  withGroups?: boolean;
}) {
  const fieldLabel = label ?? FIELD_LABELS[field];
  const [query, setQuery] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [active, setActive] = useState(0);
  const inputRef = useRef<HTMLInputElement>(null);
  const id = `mail-${field}`;
  const listId = `${id}-suggestions`;

  const suggestions = useMemo<Suggestion[]>(() => {
    const q = query.trim().toLowerCase();
    if (q === '' || q.includes('@')) return [];
    const groups: Suggestion[] = withGroups
      ? options.groups
          .filter((g) => !value.groups.includes(g.key) && g.label.toLowerCase().includes(q))
          .map((g) => ({ kind: 'group', key: g.key, label: g.label, hint: t('Gruppe · {count}', { count: groupCount(g) }) }))
      : [];
    const roles: Suggestion[] = options.roles
      .filter((r) => !value.roles.includes(r.key) && r.label.toLowerCase().includes(q))
      .map((r) => ({
        kind: 'role',
        key: r.key,
        label: r.label,
        hint: t('Rolle · {count}', { count: t('{count} von {total} mit Adresse', { count: r.with_email, total: r.members }) }),
      }));
    const users: Suggestion[] = options.members
      .filter((m) => !value.users.includes(m.id) && m.name.toLowerCase().includes(q))
      .map((m) => ({ kind: 'user', id: m.id, label: m.name, hint: m.email ? t('Mitglied') : t('ohne Mailadresse') }));
    return [...groups, ...roles, ...users].slice(0, 8);
  }, [query, options, value, withGroups]);

  const pick = (s: Suggestion) => {
    if (s.kind === 'group') onChange({ ...value, groups: [...value.groups, s.key] });
    else if (s.kind === 'role') onChange({ ...value, roles: [...value.roles, s.key] });
    else onChange({ ...value, users: [...value.users, s.id] });
    setQuery('');
    setActive(0);
    setError(null);
    inputRef.current?.focus();
  };

  /** Adressen aus der Eingabe übernehmen; ungültige bleiben stehen. */
  const takeEmails = (): boolean => {
    const parts = query.split(/[\s,;]+/).filter((p) => p !== '');
    if (parts.length === 0) return false;
    const valid = parts.filter((p) => EMAIL.test(p));
    const invalid = parts.filter((p) => !EMAIL.test(p));
    if (valid.length > 0) {
      const known = new Set(value.emails.map((e) => e.toLowerCase()));
      const add = valid.filter((e) => !known.has(e.toLowerCase()) && known.add(e.toLowerCase()));
      onChange({ ...value, emails: [...value.emails, ...add] });
    }
    setQuery(invalid.join(' '));
    setError(invalid.length > 0 ? t('Keine gültige Adresse: {list}', { list: invalid.join(', ') }) : null);
    return valid.length > 0;
  };

  const onKey = (e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'ArrowDown' && suggestions.length > 0) {
      e.preventDefault();
      setActive((a) => (a + 1) % suggestions.length);
    } else if (e.key === 'ArrowUp' && suggestions.length > 0) {
      e.preventDefault();
      setActive((a) => (a - 1 + suggestions.length) % suggestions.length);
    } else if (e.key === 'Enter' || e.key === ',' || e.key === ';') {
      if (query.trim() === '') return;
      e.preventDefault();
      if (suggestions.length > 0) pick(suggestions[Math.min(active, suggestions.length - 1)]);
      else if (query.includes('@')) takeEmails();
      else
        setError(
          withGroups
            ? t('Keine Gruppe, keine Rolle und kein Mitglied gefunden. Oder eine Mailadresse eingeben.')
            : t('Keine Rolle und kein Mitglied gefunden. Oder eine Mailadresse eingeben.'),
        );
    } else if (e.key === 'Backspace' && query === '') {
      if (value.emails.length > 0) onChange({ ...value, emails: value.emails.slice(0, -1) });
      else if (value.users.length > 0) onChange({ ...value, users: value.users.slice(0, -1) });
      else if (value.roles.length > 0) onChange({ ...value, roles: value.roles.slice(0, -1) });
      else if (value.groups.length > 0) onChange({ ...value, groups: value.groups.slice(0, -1) });
    }
  };

  const group = (key: string) => options.groups.find((g) => g.key === key);
  const role = (key: string) => options.roles.find((r) => r.key === key);
  const member = (uid: number) => options.members.find((m) => m.id === uid);

  return (
    <div className="field mail-recipients">
      <span id={`${id}-label`}>{fieldLabel}</span>
      <div className="mail-recipient-box" onClick={() => inputRef.current?.focus()}>
        <ul className="mail-chips" aria-labelledby={`${id}-label`}>
          {value.groups.map((key) => (
            <li key={`g-${key}`} className="mail-chip mail-chip-role mail-chip-group">
              <span>
                {group(key)?.label ?? t('Gelöschte Gruppe')}
                <span className="mail-chip-note"> · {t('Gruppe ({count})', { count: group(key)?.with_email ?? 0 })}</span>
              </span>
              <button
                type="button"
                aria-label={t('{name} entfernen', { name: group(key)?.label ?? t('Gruppe') })}
                onClick={() => onChange({ ...value, groups: value.groups.filter((g) => g !== key) })}
              >
                ×
              </button>
            </li>
          ))}
          {value.roles.map((key) => (
            <li key={`r-${key}`} className="mail-chip mail-chip-role">
              <span>
                {role(key)?.label ?? key}
                <span className="mail-chip-note"> · {t('Rolle ({count})', { count: role(key)?.with_email ?? 0 })}</span>
              </span>
              <button
                type="button"
                aria-label={t('{name} entfernen', { name: role(key)?.label ?? key })}
                onClick={() => onChange({ ...value, roles: value.roles.filter((r) => r !== key) })}
              >
                ×
              </button>
            </li>
          ))}
          {value.users.map((uid) => (
            <li key={`u-${uid}`} className={`mail-chip ${member(uid)?.email === false ? 'mail-chip-missing' : ''}`}>
              <span>
                {member(uid)?.name ?? t('Unbekannt')}
                {member(uid)?.email === false && <span className="mail-chip-note"> · {t('ohne Adresse')}</span>}
              </span>
              <button
                type="button"
                aria-label={t('{name} entfernen', { name: member(uid)?.name ?? t('Mitglied') })}
                onClick={() => onChange({ ...value, users: value.users.filter((u) => u !== uid) })}
              >
                ×
              </button>
            </li>
          ))}
          {value.emails.map((email) => (
            <li key={`e-${email}`} className="mail-chip mail-chip-email">
              <span>{email}</span>
              <button
                type="button"
                aria-label={t('{name} entfernen', { name: email })}
                onClick={() => onChange({ ...value, emails: value.emails.filter((x) => x !== email) })}
              >
                ×
              </button>
            </li>
          ))}
        </ul>
        <input
          ref={inputRef}
          id={id}
          type="text"
          className={`mail-recipient-input mail-${field}-input`}
          value={query}
          placeholder={
            isEmpty(value) ? (withGroups ? t('Gruppe, Rolle, Mitglied oder Adresse …') : t('Rolle, Mitglied oder Adresse …')) : ''
          }
          aria-label={
            withGroups
              ? t('{field}: Gruppe, Rolle, Mitglied oder Adresse', { field: fieldLabel })
              : t('{field}: Rolle, Mitglied oder Adresse', { field: fieldLabel })
          }
          aria-autocomplete="list"
          aria-controls={listId}
          aria-expanded={suggestions.length > 0}
          autoComplete="off"
          onChange={(e) => {
            setQuery(e.target.value);
            setActive(0);
            setError(null);
          }}
          onKeyDown={onKey}
          onBlur={() => query.includes('@') && takeEmails()}
          onPaste={(e) => {
            const text = e.clipboardData.getData('text');
            if (/[\s,;]/.test(text.trim()) && text.includes('@')) {
              e.preventDefault();
              const parts = (query + ' ' + text).split(/[\s,;<>]+/).filter((p) => p !== '');
              const valid = parts.filter((p) => EMAIL.test(p));
              const known = new Set(value.emails.map((x) => x.toLowerCase()));
              onChange({
                ...value,
                emails: [...value.emails, ...valid.filter((x) => !known.has(x.toLowerCase()) && known.add(x.toLowerCase()))],
              });
              const rest = parts.filter((p) => !EMAIL.test(p) && p.includes('@'));
              setQuery(rest.join(' '));
              setError(rest.length > 0 ? t('Keine gültige Adresse: {list}', { list: rest.join(', ') }) : null);
            }
          }}
        />
      </div>
      {suggestions.length > 0 && (
        <ul id={listId} className="card mail-suggestions" role="listbox">
          {suggestions.map((s, i) => (
            <li key={s.kind === 'user' ? `u-${s.id}` : `${s.kind[0]}-${s.key}`} role="option" aria-selected={i === active}>
              <button
                type="button"
                className={i === active ? 'active' : ''}
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => pick(s)}
              >
                <span>{s.label}</span>
                <span className="muted small">{s.hint}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {error && <p className="form-error small">{error}</p>}
    </div>
  );
}

/** E-Mail schreiben: Absender, Empfänger (An, Cc, Bcc), Betreff, formatierter Text wie am Brett; Bestätigung vor dem Senden. */
function Compose({ options, onSent, onToast }: { options: MailOptions; onSent: () => void; onToast: (msg: string) => void }) {
  const [draft, setDraft] = useState<Draft>(() => readDraft() ?? emptyDraft());
  const [editorKey, setEditorKey] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const update = (changes: Partial<Draft>) =>
    setDraft((d) => {
      const next = { ...d, ...changes };
      saveDraft(next);
      return next;
    });
  const noRecipients = FIELDS.every((f) => isEmpty(draft[f]));
  const showCopies = draft.copies || !isEmpty(draft.cc) || !isEmpty(draft.bcc);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (noRecipients) return setError(t('Bitte mindestens einen Empfänger auswählen.'));
    if (draft.subject.trim() === '') return setError(t('Bitte einen Betreff eingeben.'));
    if (draft.text.trim() === '') return setError(t('Bitte einen Text eingeben.'));
    const selection = { to: draft.to, cc: draft.cc, bcc: draft.bcc };
    setBusy(true);
    try {
      const p = await api.mailPreview(selection);
      if (p.recipients === 0) {
        setError(t('Keiner der gewählten Empfänger hat eine Mailadresse.'));
        return;
      }
      const lines = [
        tn('E-Mail „{subject}“ jetzt an {count} Empfänger senden?', 'E-Mail „{subject}“ jetzt an {count} Empfänger senden?', p.recipients, {
          subject: draft.subject.trim(),
        }),
        '',
        t('An: {to} · Cc: {cc} · Bcc: {bcc}', { to: p.to, cc: p.cc, bcc: p.bcc }),
        t('Absender: {name} <{email}>', { name: options.from_name, email: options.from }),
      ];
      if (draft.attachments.length > 0) lines.push(t('Anhänge: {list}', { list: draft.attachments.map((a) => a.name).join(', ') }));
      if (p.skipped.length > 0) lines.push('', t('Ohne Mailadresse (bekommen nichts): {list}', { list: p.skipped.join(', ') }));
      if (!(await confirmAsk(lines.join('\n')))) return;
      await api.sendMail({ subject: draft.subject, text: draft.text, attachments: draft.attachments.map((a) => a.uid), ...selection });
      saveDraft(null);
      setDraft(emptyDraft());
      setEditorKey((k) => k + 1);
      onToast(t('E-Mail wird versendet'));
      onSent();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card mail-form" onSubmit={submit}>
      <h3>{t('E-Mail schreiben')}</h3>
      <p className="muted small mail-from">
        {t('Von: {name} <{email}> · Antworten gehen an diese Adresse.', { name: options.from_name, email: options.from })}
      </p>
      <RecipientField field="to" value={draft.to} options={options} onChange={(to) => update({ to })} />
      {showCopies ? (
        <>
          <RecipientField field="cc" value={draft.cc} options={options} onChange={(cc) => update({ cc })} />
          <RecipientField field="bcc" value={draft.bcc} options={options} onChange={(bcc) => update({ bcc })} />
        </>
      ) : (
        <button type="button" className="btn btn-link mail-copies-toggle" onClick={() => update({ copies: true })}>
          {t('Cc und Bcc hinzufügen')}
        </button>
      )}
      <label className="field">
        <span>{t('Betreff')}</span>
        <input
          type="text"
          className="mail-subject-input"
          value={draft.subject}
          maxLength={255}
          onChange={(e) => update({ subject: e.target.value })}
          required
        />
      </label>
      <div className="field">
        <span>{t('Text')}</span>
        <ComposeEditor
          key={editorKey}
          value={draft.text}
          onChange={(text) => update({ text })}
          label={t('Text der E-Mail')}
          id="mail-new-text"
          returnTo="verwaltung/mail"
          saveDraft={() => saveDraft(draft)}
        />
      </div>
      <AttachmentsField
        id="mail-attachments"
        items={draft.attachments}
        onAdd={(a) => setDraft((d) => withSaved({ ...d, attachments: [...d.attachments, a] }))}
        onRemove={(uid) => setDraft((d) => withSaved({ ...d, attachments: d.attachments.filter((a) => a.uid !== uid) }))}
      />
      {error && <p className="form-error small">{error}</p>}
      <button
        className="btn btn-block"
        type="submit"
        disabled={busy || noRecipients || draft.subject.trim() === '' || draft.text.trim() === ''}
      >
        {busy ? t('Sendet …') : t('Senden')}
      </button>
    </form>
  );
}

const STATUS: Record<MailDetail['log'][number]['status'], string> = {
  pending: t('ausstehend'),
  sent: t('gesendet'),
  failed: t('fehlgeschlagen'),
  cancelled: t('nicht mehr gesendet'),
};

/** Eine versendete E-Mail: Empfänger wie ausgewählt, Inhalt und Versand je Empfänger. */
function Detail({ id }: { id: number }) {
  const [data, setData] = useState<MailDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const load = () => {
    setError(null);
    api.mail(id).then(setData, (err: Error) => setError(err.message));
  };
  useEffect(load, [id]);
  return (
    <div>
      <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung/mail')}>
        ‹ {t('E-Mails')}
      </button>
      {error ? (
        <ErrorBox message={error} onRetry={load} />
      ) : !data ? (
        <Loading shape="text" />
      ) : (
        <article className="card board-card mail-detail">
          <span className="board-meta">
            {data.author_name ?? t('Unbekannt')} · {formatShortTime(data.created_at)}
          </span>
          <h3 className="board-title">{data.subject}</h3>
          <dl className="mail-selection">
            {FIELDS.filter((f) => {
              const s = data.selection[f];
              return s && ((s.groups ?? []).length > 0 || s.roles.length > 0 || s.users.length > 0 || s.emails.length > 0);
            }).map((f) => (
              <div key={f}>
                <dt>{FIELD_LABELS[f]}:</dt>
                <dd>
                  {[
                    ...(data.selection[f].groups ?? []).map((g) => t('{name} (Gruppe)', { name: g.label })),
                    ...data.selection[f].roles.map((r) => t('{name} (Rolle)', { name: r.label })),
                    ...data.selection[f].users.map((u) => u.name ?? t('gelöschtes Konto')),
                    ...data.selection[f].emails,
                  ].join(', ')}
                </dd>
              </div>
            ))}
          </dl>
          <RichTextView html={data.text} className="board-text" />
          <AttachmentList items={data.attachments} />
          <p className="muted small mail-status">{t('Versand: {summary}', { summary: mailSummaryText(data.mail) })}</p>
          {data.mail.pending > 0 && (
            <button type="button" className="btn btn-link" onClick={load}>
              {t('Stand aktualisieren')}
            </button>
          )}
          <details className="board-mail-log">
            <summary>{t('Versand je Empfänger')}</summary>
            <ul>
              {data.log.map((l, i) => (
                <li key={i} className={`board-mail-${l.status}`}>
                  {FIELD_LABELS[l.field]}: {l.name ? `${l.name} <${l.email}>` : l.email} – {STATUS[l.status]}
                  {l.error && <span className="muted small"> – {l.error}</span>}
                </li>
              ))}
            </ul>
          </details>
        </article>
      )}
    </div>
  );
}

/** Verlauf: versendete E-Mails, neueste zuerst. */
function History({ items, keepDays }: { items: MailListItem[]; keepDays: number }) {
  return (
    <section className="mail-history">
      <h2 className="board-page-title">{t('Versendete E-Mails')}</h2>
      {items.length === 0 ? (
        <p className="muted small">{t('Noch keine.')}</p>
      ) : (
        <ul className="card-list mail-history-list">
          {items.map((m) => (
            <li key={m.id} className="card row clickable mail-history-item" onClick={() => navigate(`verwaltung/mail/${m.id}`)}>
              <div className="row-main">
                <div className="row-title">
                  <RowOpen>{m.subject}</RowOpen>
                </div>
                <div className="row-sub">
                  {m.author_name ?? t('Unbekannt')} · {formatShortTime(m.created_at)} · {mailSummaryText(m.mail)}
                </div>
              </div>
            </li>
          ))}
        </ul>
      )}
      <p className="muted small">
        {tn(
          'Versendete E-Mails bleiben {count} Tag im Verlauf; danach werden sie samt Protokoll gelöscht.',
          'Versendete E-Mails bleiben {count} Tage im Verlauf; danach werden sie samt Protokoll gelöscht.',
          keepDays,
        )}
      </p>
    </section>
  );
}

/** Wer zu einer Standardgruppe gehört (die App bestimmt es beim Senden). */
const STANDARD_HINTS: Record<string, string> = {
  members: t('Alle, deren Rolle „Gehört zur Kompanie“ hat, auch Admins und eigene Rollen wie Spieß; ohne Anwärter.'),
  all: t('Alle Konten außer Gästen, auch Anwärter.'),
};

interface GroupDraft {
  /** null: neue Gruppe */
  key: string | null;
  standard: boolean;
  label: string;
  content: MailSelection;
}

/**
 * Mailgruppen (verwaltung/mail/gruppen): Standardgruppen nur umbenennen, eigene aus Rollen, Konten und freien Adressen
 * anlegen, bearbeiten, löschen. Aufgelöst wird beim Senden; Ehemalige bekommen nie eine Mail.
 */
function Groups({ onToast }: { onToast: (msg: string) => void }) {
  const [options, setOptions] = useState<MailOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [edit, setEdit] = useState<GroupDraft | null>(null);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const load = () => {
    setError(null);
    api.mailOptions().then(setOptions, (err: Error) => setError(err.message));
  };
  useEffect(load, []);

  const run = async (action: () => Promise<MailGroup[]>, done: string) => {
    setBusy(true);
    setFormError(null);
    try {
      const groups = await action();
      setOptions((o) => (o ? { ...o, groups } : o));
      setEdit(null);
      onToast(done);
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  const save = (e: FormEvent) => {
    e.preventDefault();
    if (!edit) return;
    const content = { roles: edit.content.roles, users: edit.content.users, emails: edit.content.emails };
    if (edit.key === null) void run(() => api.createMailGroup({ label: edit.label, ...content }), t('Gruppe angelegt'));
    else if (edit.standard) void run(() => api.updateMailGroup(edit.key!, { label: edit.label }), t('Gespeichert'));
    else void run(() => api.updateMailGroup(edit.key!, { label: edit.label, ...content }), t('Gespeichert'));
  };

  const back = (
    <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung/mail')}>
      ‹ {t('E-Mails')}
    </button>
  );
  if (error)
    return (
      <div>
        {back}
        <ErrorBox message={error} onRetry={load} />
      </div>
    );
  if (!options) return <Loading />;
  const describe = (g: MailGroup): string => {
    if (g.standard) return STANDARD_HINTS[g.key] ?? '';
    const roles = g.roles.map((k) => options.roles.find((r) => r.key === k)?.label ?? k);
    const users = g.users.map((id) => options.members.find((m) => m.id === id)?.name ?? t('Unbekannt'));
    return [...roles.map((r) => t('{name} (Rolle)', { name: r })), ...users, ...g.emails].join(', ') || t('leer');
  };

  return (
    <div className="mail-groups">
      {back}
      <h2 className="board-page-title">{t('Mailgruppen')}</h2>
      <ul className="card-list">
        {options.groups.map((g) => (
          <li key={g.key} className="card row mail-group-item">
            <div className="row-main">
              <div className="row-title">
                {g.label}
                {g.standard && <span className="muted small"> · {t('Standardgruppe')}</span>}
              </div>
              <div className="row-sub">{describe(g)}</div>
              <div className="row-sub">{groupCount(g)}</div>
              <div className="row-actions">
                <button
                  className="btn btn-small btn-secondary"
                  disabled={busy}
                  onClick={() => {
                    setFormError(null);
                    setEdit({
                      key: g.key,
                      standard: g.standard,
                      label: g.label,
                      content: { ...emptySelection(), roles: g.roles, users: g.users, emails: g.emails },
                    });
                  }}
                >
                  {g.standard ? t('Umbenennen') : t('Bearbeiten')}
                </button>
                {!g.standard && (
                  <IconButton
                    icon="delete"
                    label={t('Löschen')}
                    variant="danger"
                    disabled={busy}
                    onClick={async () =>
                      (await confirmAsk(t('Mailgruppe „{name}“ löschen?', { name: g.label }))) &&
                      void run(() => api.deleteMailGroup(g.key), t('Gelöscht'))
                    }
                  />
                )}
              </div>
            </div>
          </li>
        ))}
      </ul>
      {formError && !edit && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      {edit ? (
        <form className="form card mail-group-form" onSubmit={save}>
          <h3>{edit.key === null ? t('Neue Mailgruppe') : edit.standard ? t('Standardgruppe umbenennen') : t('Mailgruppe bearbeiten')}</h3>
          <label className="field">
            <span>{t('Bezeichnung')}</span>
            <input
              type="text"
              className="mail-group-label"
              maxLength={60}
              value={edit.label}
              onChange={(e) => setEdit({ ...edit, label: e.target.value })}
              placeholder={t('z. B. Vorstand')}
              required
            />
          </label>
          {edit.standard ? (
            <p className="muted small">{STANDARD_HINTS[edit.key ?? ''] ?? ''}</p>
          ) : (
            <RecipientField
              field="to"
              label={t('Mitglieder der Gruppe')}
              withGroups={false}
              value={edit.content}
              options={options}
              onChange={(content) => setEdit({ ...edit, content })}
            />
          )}
          {formError && <p className="form-error small">{formError}</p>}
          <div className="row-actions">
            <button className="btn" type="submit" disabled={busy || edit.label.trim() === ''}>
              {t('Speichern')}
            </button>
            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setEdit(null)}>
              {t('Abbrechen')}
            </button>
          </div>
        </form>
      ) : (
        <button
          type="button"
          className="btn btn-block mail-group-new"
          onClick={() => {
            setFormError(null);
            setEdit({ key: null, standard: false, label: '', content: emptySelection() });
          }}
        >
          {t('Neue Mailgruppe')}
        </button>
      )}
    </div>
  );
}

/**
 * Verwaltung → E-Mails (Recht send_mail): E-Mail schreiben an Mailgruppen, Rollen, Mitglieder und beliebige Adressen (An,
 * Cc, Bcc) mit demselben Editor wie am Schwarzen Brett, darunter der Verlauf; verwaltung/mail/<id> zeigt eine versendete
 * E-Mail, verwaltung/mail/gruppen die Mailgruppen.
 */
export function MailAdmin({ path, onToast }: { path: string[]; onToast: (msg: string) => void }) {
  // Nur sehen (view_mail): Verlauf mit Versandprotokoll; schreiben und Mailgruppen mit send_mail
  const send = can('send_mail');
  const detail = path[0] && /^\d+$/.test(path[0]) ? Number(path[0]) : null;
  const groups = send && path[0] === 'gruppen';
  const [options, setOptions] = useState<MailOptions | null>(null);
  const [history, setHistory] = useState<{ items: MailListItem[]; keep_days: number } | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = () => {
    setError(null);
    Promise.all([send ? api.mailOptions() : Promise.resolve(null), api.mails()]).then(
      ([o, h]) => {
        setOptions(o);
        setHistory(h);
      },
      (err: Error) => setError(err.message),
    );
  };
  useEffect(() => {
    if (detail === null && !groups) load();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- load hängt nur an send, das sich nicht ändert
  }, [detail, groups]);

  if (detail !== null) return <Detail id={detail} />;
  if (groups) return <Groups onToast={onToast} />;
  if (error) return <ErrorBox message={error} onRetry={load} />;
  if ((send && !options) || !history) return <Loading />;
  return (
    <div className="mail-page">
      {options &&
        (options.available ? (
          <Compose options={options} onSent={() => api.mails().then(setHistory, () => undefined)} onToast={onToast} />
        ) : (
          <div className="card mail-unavailable">
            <p>{options.reason ?? t('Der Mailversand ist noch nicht eingerichtet.')}</p>
          </div>
        ))}
      {options && (
        <button type="button" className="btn btn-link mail-groups-link" onClick={() => navigate('verwaltung/mail/gruppen')}>
          {t('Mailgruppen verwalten ({count})', { count: options.groups.length })}
        </button>
      )}
      <History items={history.items} keepDays={history.keep_days} />
    </div>
  );
}
