import { useEffect, useState, type FormEvent } from 'react';
import { api, can, config, levelLabel, type CreatedUser, type Level } from '../../api';
import brand from '../../generated/brand';
import { todayYmd } from '../../format';
import { goBack, navigate } from '../../router';
import { AddressFields, Caps, emptyName, EmailField, Loading, NameFields, PhoneField, rich, trimName, useAsync } from '../../ui';
import { normalizeEmail } from '../../email';
import { normalizePhone } from '../../phone';
import { addressInput, EMPTY_ADDRESS } from '../../address';
import { rankName } from '../../RankBadge';
import { ranksUsePoints } from '../DienstgradeVerwalten';
import { installUrl } from '../../install';
import { confirmNewAdmin, Credentials, NewAccountExtraRoles, NewAccountRole, validExtraRoles } from '../Konten';
import { BirthdayFields, birthdayString, canEnterBirthdays, emptyBirthday, readBirthday } from '../../birthdays';
import { PhotoPicker, type PreparedPhoto } from '../../memberPhoto';
import { confirmAsk } from '../../ask';
import { GuestHiddenField } from '../../guestHidden';
import { t } from '../../i18n';
import { canPoints, canRanks, sec } from './gemeinsam';

/**
 * Wer Rollen vergeben darf, legt hier die Grundrolle und die Zusatzrollen fest (Issue #66): genau eine Grundrolle,
 * dazu beliebig viele eigene Rollen zum Ankreuzen; die Rechte sind die aller Rollen zusammen. Zusatzrollen gibt es nur
 * zu einer Grundrolle mit „Gehört zur Kompanie“ und nicht für Admins.
 */
export function RoleControl({
  id,
  level,
  extra,
  member,
  onChanged,
  onToast,
}: {
  id: number;
  level: Level;
  extra: Level[];
  member: boolean;
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  // Angekreuzte Zusatzrollen gleich zeigen, nicht erst nach dem Neuladen; bei einem Fehler wieder der Stand des Servers.
  const [checked, setChecked] = useState<Level[]>(extra);
  const saved = extra.join(',');
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => setChecked(extra), [saved]);
  // Admins ernennen geht nur in der eigenständigen Version; bei WordPress im WP-Backend.
  const adminsHere = config?.variant === 'standalone';
  const readOnly = (
    <>
      <p className="muted small member-level">
        {extra.length > 0 ? t('Grundrolle: {role}', { role: levelLabel(level) }) : t('Rolle: {role}', { role: levelLabel(level) })}
        {level === 'admin' && !adminsHere && ` ${t('(wird im WordPress-Backend verwaltet)')}`}
      </p>
      {extra.length > 0 && (
        <p className="muted small member-level">{t('Zusatzrollen: {roles}', { roles: extra.map(levelLabel).join(', ') })}</p>
      )}
    </>
  );
  // Ohne das Recht steht die Rolle nirgends auf der Seite (Issue #349); wer Konten nur sieht, sieht sie ohne Ändern.
  if (!can('view_accounts')) return null;
  if (!can('promote_users') || (level === 'admin' && !adminsHere) || id === config?.user?.id) {
    return readOnly;
  }
  async function save(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    try {
      await action();
      onToast(msg);
      onChanged();
    } catch (e) {
      setChecked(extra);
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  async function change(next: Level) {
    if (next === level) return;
    if (
      next === 'admin' &&
      !(await confirmAsk(t('Wirklich zum {role} machen? Admins dürfen alles, auch Einstellungen ändern.', { role: levelLabel('admin') })))
    ) {
      return;
    }
    void save(() => api.setRole(id, next), t('Grundrolle geändert: {role}', { role: levelLabel(next) }));
  }
  function toggle(key: Level, on: boolean) {
    // In der Reihenfolge der Rollen speichern, wie der Server sie zurückgibt.
    const next = (config?.roles ?? []).map((r) => r.key).filter((k) => (k === key ? on : checked.includes(k)));
    setChecked(next);
    void save(
      () => api.setExtraRoles(id, next),
      on ? t('Zusatzrolle vergeben: {role}', { role: levelLabel(key) }) : t('Zusatzrolle entfernt: {role}', { role: levelLabel(key) }),
    );
  }
  // Rollen der Installation (Einstellungen → Rollen); Admin nur, wo Admins in der App ernannt werden.
  const levels: Level[] = (config?.roles ?? []).map((r) => r.key).filter((k) => k !== 'admin' || adminsHere);
  // Zusatzrollen: nur eigene Rollen, nicht die Grundrolle selbst.
  const extras = (config?.roles ?? []).filter((r) => r.extra && r.key !== level);
  return (
    <>
      <label className="field role-control">
        <span className="field-label">{t('Grundrolle')}</span>
        <select value={level} disabled={busy} onChange={(e) => change(e.target.value)}>
          {!levels.includes(level) && (
            <option value={level} disabled>
              {t('Unbekannte Rolle – bitte wählen')}
            </option>
          )}
          {levels.map((l) => (
            <option key={l} value={l}>
              {levelLabel(l)}
            </option>
          ))}
        </select>
      </label>
      {member && level !== 'admin' && extras.length > 0 && (
        <fieldset className="field role-control extra-roles">
          <legend className="field-label">{t('Zusatzrollen')}</legend>
          <p className="muted small">{t('Die Person hat die Rechte aller ihrer Rollen zusammen.')}</p>
          {extras.map((r) => (
            <label key={r.key} className="toggle">
              <input type="checkbox" checked={checked.includes(r.key)} disabled={busy} onChange={(e) => toggle(r.key, e.target.checked)} />
              {r.label}
            </label>
          ))}
        </fieldset>
      )}
      {!member && extra.length === 0 && level !== 'admin' && level !== 'guest' && (
        <p className="muted small">{t('Zusatzrollen gibt es nur zu einer Grundrolle, die zur Kompanie gehört.')}</p>
      )}
    </>
  );
}

/**
 * Admins erzeugen ein neues Startpasswort, z. B. wenn jemand sein Passwort vergessen hat. Bei einem Mitglied ohne Zugang
 * heißt das „Zugang einrichten“: Danach hat es Benutzername und Startpasswort.
 */
export function ResetPassword({
  id,
  name,
  level,
  noAccess,
  onToast,
}: {
  id: number;
  name: string;
  level: Level;
  noAccess: boolean;
  onToast: (msg: string) => void;
}) {
  const [password, setPassword] = useState<string | null>(null);
  const [created, setCreated] = useState<CreatedUser | null>(null);
  const [busy, setBusy] = useState(false);
  if (!can('create_users') || id === config?.user?.id || level === 'guest') return null;
  async function reset() {
    if (
      !(await confirmAsk(
        noAccess
          ? t('Zugang für {name} einrichten? Die App erzeugt ein Startpasswort, das du der Person weitergibst.', { name })
          : t('Neues Startpasswort für {name} erzeugen? Das bisherige Passwort gilt danach nicht mehr, alle Geräte werden abgemeldet.', {
              name,
            }),
      ))
    ) {
      return;
    }
    setBusy(true);
    try {
      const res = await api.resetPassword(id);
      if (noAccess) {
        setCreated({ id, name, username: res.username ?? '', email: '', level, password: res.password });
      } else {
        setPassword(res.password);
      }
    } catch (e) {
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  if (created) return <Credentials people={[created]} />;
  if (noAccess) {
    return (
      <div className="no-access-panel">
        <p className="muted small">
          {rich(
            t(
              '{name} hat noch keinen Zugang. Stellt die Person eine Anfrage, kannst du sie unter {requests} mit diesem Mitglied verbinden.',
              {
                name,
              },
            ),
            { requests: <strong>{t('Anfragen')}</strong> },
          )}
        </p>
        <button className="btn btn-secondary btn-block set-up-access" disabled={busy} onClick={reset}>
          {busy ? t('Richtet ein …') : t('Zugang einrichten')}
        </button>
      </div>
    );
  }
  if (password) {
    return (
      <div className="card created">
        <p className="muted small">
          {rich(t('Neues Startpasswort – wird {only} angezeigt. Bitte persönlich weitergeben.'), {
            only: <strong>{t('nur jetzt')}</strong>,
          })}
        </p>
        <p className="credentials-password" data-testid="reset-password">
          {password}
        </p>
        <p className="small">
          {rich(t('App noch nicht installiert? Anleitung: {url}'), { url: <span className="credentials-url">{installUrl()}</span> })}
        </p>
      </div>
    );
  }
  return (
    <button className="btn btn-link small reset-password" disabled={busy} onClick={reset}>
      {t('Passwort vergessen? Neues Startpasswort erzeugen')}
    </button>
  );
}

/** Zweiten Faktor einer anderen Person zurücksetzen, z. B. nach dem Verlust des Handys (nur Admins). */
export function ResetSecondFactor({ id, name, onToast }: { id: number; name: string; onToast: (msg: string) => void }) {
  const [state, setState] = useState<'idle' | 'busy' | 'done'>('idle');
  if (state === 'done') return null;
  async function reset() {
    const question = t('Zweiten Faktor von {name} zurücksetzen? Danach reicht zum Anmelden wieder das Passwort.', { name });
    if (!(await confirmAsk(question, { okLabel: t('Zurücksetzen') }))) return;
    setState('busy');
    try {
      await api.resetSecondFactor(id);
      setState('done');
      onToast(t('Zweiter Faktor zurückgesetzt'));
    } catch (e) {
      setState('idle');
      onToast((e as Error).message);
    }
  }
  return (
    <button className="btn btn-link small" disabled={state === 'busy'} onClick={reset}>
      {t('Handy verloren? Zweiten Faktor zurücksetzen')}
    </button>
  );
}

/* ------------------------------------------------------------------ */

export function NewMember() {
  const [name, setName] = useState(emptyName());
  const [level, setLevel] = useState<Level>('member');
  const [extraRoles, setExtraRoles] = useState<Level[]>([]);
  // Übernahme bestehender Mitglieder: Anfangspunkte (mit Punkte verwalten) und Dienstgrad (mit Dienstgrade verwalten).
  const [initialPoints, setInitialPoints] = useState('');
  const [initialDate, setInitialDate] = useState(todayYmd());
  const [rankId, setRankId] = useState('');
  const ranks = useAsync(() => (canRanks() ? api.ranks() : Promise.resolve([])), [], 'new-member-ranks');
  const extras = level === 'member';
  const pointsNum = Number(initialPoints || 0);
  const rankOptions = (ranks.data ?? []).filter((r) => !ranksUsePoints() || r.min_points === null || r.min_points <= pointsNum);
  const [username, setUsername] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [address, setAddress] = useState(EMPTY_ADDRESS);
  const [birthday, setBirthday] = useState(emptyBirthday());
  const [photo, setPhoto] = useState<PreparedPhoto | null>(null);
  // Ohne Zugang: z. B. für Chroniken und Ämter, wenn die Person sich (noch) nicht anmeldet.
  const [noAccess, setNoAccess] = useState(false);
  const [guestHidden, setGuestHidden] = useState(false);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [created, setCreated] = useState<CreatedUser | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    if (!name.first_name.trim()) return setFormError(t('Bitte einen Vornamen angeben.'));
    const bday = canEnterBirthdays() ? readBirthday(birthday) : null;
    if (typeof bday === 'string') return setFormError(bday);
    if (!(await confirmNewAdmin(level))) return;
    setBusy(true);
    try {
      setCreated(
        await api.createUser({
          ...trimName(name),
          ...(username.trim() && !noAccess ? { username: username.trim() } : {}),
          ...(normalizeEmail(email) ? { email: normalizeEmail(email) } : {}),
          ...(normalizePhone(phone) ? { phone: normalizePhone(phone) } : {}),
          ...(addressInput(address) ? { address: addressInput(address) } : {}),
          level,
          ...(validExtraRoles(level, extraRoles).length > 0 ? { extra_roles: validExtraRoles(level, extraRoles) } : {}),
          ...(extras && canPoints() && pointsNum > 0 ? { initial_points: pointsNum, initial_points_date: initialDate } : {}),
          ...(extras && canRanks() && rankOptions.some((r) => String(r.id) === rankId) ? { rank_id: Number(rankId) } : {}),
          ...(bday ? { birthday: birthdayString(bday) } : {}),
          ...(photo ? { photo: photo.file } : {}),
          ...(noAccess ? { no_access: true } : {}),
          ...(guestHidden ? { guest_hidden: true } : {}),
        }),
      );
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  if (created) {
    return (
      <div>
        <h2 className="member-name no-print">{t('{name} ist angelegt', { name: created.name })}</h2>
        {created.no_access ? (
          <div className="card created no-access-created">
            {created.warning && (
              <p className="form-error" role="alert">
                {created.warning}
              </p>
            )}
            <p>
              {t(
                'Ohne Zugang: {name} meldet sich noch nicht an, steht aber wie jedes Mitglied in der Mitgliederliste und lässt sich z. B. bei {offices} auswählen.',
                { name: created.name, offices: sec.offices },
              )}
            </p>
            <p className="muted small">
              {rich(
                t(
                  'Einen Zugang bekommt {name} später beim Mitglied mit {setUp} oder beim Freigeben einer Anfrage unter {requests} mit {link}.',
                  { name: created.name },
                ),
                {
                  setUp: <strong>{t('Zugang einrichten')}</strong>,
                  requests: <strong>{t('Anfragen')}</strong>,
                  link: <strong>{t('Mit diesem Mitglied verbinden')}</strong>,
                },
              )}
            </p>
            <button className="btn btn-block" onClick={() => goBack('verwaltung/mitglieder')}>
              ‹ {t('Zur Mitgliederliste')}
            </button>
          </div>
        ) : (
          <Credentials people={[created]} onDone={() => navigate('verwaltung/mitglieder')} />
        )}
        <button
          className="btn btn-secondary btn-block no-print"
          onClick={() => {
            setCreated(null);
            setName(emptyName());
            setUsername('');
            setEmail('');
            setPhone('');
            setAddress(EMPTY_ADDRESS);
            setInitialPoints('');
            setRankId('');
            setBirthday(emptyBirthday());
            setPhoto(null);
            setNoAccess(false);
            setGuestHidden(false);
          }}
        >
          {t('Weiteres Mitglied')}
        </button>
      </div>
    );
  }
  // Erst mit den Dienstgraden zeigen: Sonst taucht das Feld dafür später auf und schiebt den Rest des Formulars nach unten.
  if (canRanks() && ranks.loading && !ranks.data) return <Loading shape="form" />;

  return (
    <form className="form" onSubmit={submit}>
      <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung/mitglieder')}>
        ‹ {t('Alle Mitglieder')}
      </button>
      <button type="button" className="btn btn-secondary btn-block bulk-link" onClick={() => navigate('verwaltung/neu-mehrere')}>
        {t('Mehrere auf einmal anlegen')}
      </button>
      <button type="button" className="btn btn-secondary btn-block bulk-link" onClick={() => navigate('verwaltung/import')}>
        {t('Aus Datei importieren (Excel oder CSV)')}
      </button>
      <NameFields value={name} onChange={setName} />
      <label className="toggle no-access-toggle">
        <input type="checkbox" checked={noAccess} onChange={(e) => setNoAccess(e.target.checked)} />
        {t('Ohne Zugang (meldet sich noch nicht an)')}
      </label>
      <GuestHiddenField checked={guestHidden} onChange={setGuestHidden} />
      {!noAccess && (
        <label className="field">
          <span>{t('Benutzername (optional)')}</span>
          <input
            type="text"
            autoComplete="off"
            autoCapitalize="none"
            placeholder={t('wird sonst aus dem Namen gebildet')}
            value={username}
            onChange={(e) => setUsername(e.target.value)}
          />
        </label>
      )}
      <EmailField value={email} onChange={setEmail} />
      <PhoneField value={phone} onChange={setPhone} />
      <AddressFields value={address} onChange={setAddress} />
      <NewAccountRole label={t('Rolle')} value={level} onChange={setLevel} />
      <NewAccountExtraRoles base={level} value={validExtraRoles(level, extraRoles)} onChange={setExtraRoles} />
      {extras && canPoints() && (
        <>
          <label className="field">
            <span>
              <Caps text={sec.points} /> {t('(Anfangsbestand, optional)')}
            </span>
            <input type="number" inputMode="numeric" min={0} value={initialPoints} onChange={(e) => setInitialPoints(e.target.value)} />
          </label>
          <label className="field">
            <span>{t('Stand vom')}</span>
            <input type="date" value={initialDate} onChange={(e) => setInitialDate(e.target.value)} />
          </label>
        </>
      )}
      {extras && canRanks() && (ranks.data ?? []).length > 0 && (
        <label className="field">
          <span>
            <Caps text={brand.labels.rank} /> {t('(optional)')}
          </span>
          <select value={rankOptions.some((r) => String(r.id) === rankId) ? rankId : ''} onChange={(e) => setRankId(e.target.value)}>
            <option value="">{t('Kein {rank}', { rank: brand.labels.rank })}</option>
            {rankOptions.map((r) => (
              <option key={r.id} value={r.id}>
                {rankName(r.id, r.title)}
              </option>
            ))}
          </select>
        </label>
      )}
      {extras && (canPoints() || canRanks()) && (
        <p className="muted small">
          {t('Für die Übernahme bestehender Mitglieder: aktuellen Stand an {points} und {rank} eintragen.', {
            points: sec.points,
            rank: brand.labels.rank,
          })}
        </p>
      )}
      {canEnterBirthdays() && (
        <fieldset className="fieldset new-member-birthday">
          <legend>{t('Geburtstag (optional)')}</legend>
          <BirthdayFields value={birthday} onChange={setBirthday} />
        </fieldset>
      )}
      <fieldset className="fieldset new-member-photo">
        <legend>{t('Foto (optional)')}</legend>
        <PhotoPicker name={`${name.first_name} ${name.last_name}`.trim()} value={photo} onChange={setPhoto} onError={setFormError} />
      </fieldset>
      <p className="muted small">
        {noAccess ? t('Ohne Zugang gibt es kein Startpasswort.') : t('Das neue Konto bekommt ein zufälliges Startpasswort.')}
        {!can('promote_users') && ` ${t('Andere Rollen vergibt danach, wer Rollen vergeben darf.')}`}
      </p>
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Legt an …') : t('Mitglied anlegen')}
      </button>
    </form>
  );
}
