import { useState, type FormEvent } from 'react';
import { api, can, type PersonalInfo } from './api';
import { addressInput, EMPTY_ADDRESS, formatAddress, mapLinkTarget, mapPlatform, mapUrl } from './address';
import { normalizeEmail } from './email';
import { normalizePhone } from './phone';
import { t } from './i18n';
import { AddressFields, EmailField, PhoneField } from './ui';

/**
 * Mitgliedsdetails → Persönliche Angaben: E-Mail-Adresse, Handynummer und Adresse der Person (Antippen: Ort in der Karten-App). Sehen mit view_personal
 * (sonst schickt der Server sie nicht), ändern mit manage_personal. Mit birthday steht oben der Geburtstag; Antippen
 * öffnet sein eigenes Fenster (Sichtbarkeit und Alter stellt nur die Person selbst ein). Eine neue eigene E-Mail-Adresse
 * nur mit dem aktuellen Passwort (wie unter Meins → Konto).
 */
export function PersonalPanel({
  id,
  personal,
  self,
  emailEditable = true,
  birthday,
  onChanged,
  onToast,
}: {
  id: number;
  personal: PersonalInfo;
  self: boolean;
  /** Der Server lässt eine andere E-Mail-Adresse zu (sonst nur, wer Mitglieder anlegt) */
  emailEditable?: boolean;
  /** Geburtstag wie angezeigt (null ohne Eintrag) und was Antippen öffnet; fehlt, wenn er hier nicht steht */
  birthday?: { text: string | null; onOpen: () => void };
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [editing, setEditing] = useState<PersonalInfo | null>(null);
  // Stand beim Öffnen: Gespeichert wird nur, was sich daran geändert hat. Sonst schriebe ein Formular, das noch vor dem
  // Neuladen der Seite geöffnet wurde, ältere Werte zurück.
  const [start, setStart] = useState<PersonalInfo | null>(null);
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const emailChanged = editing !== null && start !== null && normalizeEmail(editing.email).toLowerCase() !== start.email.toLowerCase();
  const ownEmailChanged = self && emailChanged;
  const lines = formatAddress(personal.address);
  const map = mapUrl(personal.address, mapPlatform());

  async function save(e: FormEvent) {
    e.preventDefault();
    if (!editing) return;
    setFormError(null);
    if (ownEmailChanged && !password) return setFormError(t('Bitte zur Bestätigung das aktuelle Passwort eingeben.'));
    const phone = normalizePhone(editing.phone);
    const address = addressInput(editing.address);
    const before = start ?? personal;
    setBusy(true);
    try {
      await api.updatePersonal(id, {
        ...(emailChanged ? { email: normalizeEmail(editing.email) } : {}),
        ...(phone !== normalizePhone(before.phone) ? { phone } : {}),
        ...(JSON.stringify(address) !== JSON.stringify(addressInput(before.address)) ? { address } : {}),
        ...(ownEmailChanged ? { current_password: password } : {}),
      });
      setEditing(null);
      setStart(null);
      setPassword('');
      onToast(t('Gespeichert'));
      onChanged();
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  function cancel() {
    setEditing(null);
    setStart(null);
    setPassword('');
    setFormError(null);
  }

  return (
    <section className="member-personal">
      <h3 className="section-title">{t('Persönliche Angaben')}</h3>
      {editing ? (
        <form className="form card account-card" onSubmit={save}>
          <EmailField value={editing.email} onChange={(email) => setEditing({ ...editing, email })} disabled={!emailEditable} />
          {!emailEditable && <p className="muted small">{t('Die E-Mail-Adresse ändert nur, wer Mitglieder anlegen darf.')}</p>}
          <PhoneField value={editing.phone} onChange={(phone) => setEditing({ ...editing, phone })} />
          <AddressFields value={editing.address ?? EMPTY_ADDRESS} onChange={(address) => setEditing({ ...editing, address })} />
          {ownEmailChanged && (
            <label className="field">
              <span>{t('Aktuelles Passwort (zur Bestätigung der neuen E-Mail-Adresse)')}</span>
              <input type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
            </label>
          )}
          {formError && (
            <p className="form-error" role="alert">
              {formError}
            </p>
          )}
          <div className="button-row">
            <button className="btn" type="submit" disabled={busy}>
              {busy ? t('Speichert …') : t('Speichern')}
            </button>
            <button className="btn btn-secondary" type="button" onClick={cancel} disabled={busy}>
              {t('Abbrechen')}
            </button>
          </div>
        </form>
      ) : (
        <div className="card account-card">
          <dl className="contact-list">
            {birthday && (
              <>
                <dt>{t('Geburtstag')}</dt>
                <dd>
                  <button type="button" className="link-button" onClick={birthday.onOpen}>
                    {birthday.text ?? t('nicht hinterlegt')}
                  </button>
                </dd>
              </>
            )}
            <dt>{t('E-Mail-Adresse')}</dt>
            <dd>
              {personal.email ? (
                <a href={`mailto:${personal.email}`}>{personal.email}</a>
              ) : (
                <span className="muted">{t('nicht hinterlegt')}</span>
              )}
            </dd>
            <dt>{t('Handynummer')}</dt>
            <dd>
              {personal.phone ? (
                <a href={`tel:${personal.phone.replace(/[^\d+]/g, '')}`}>{personal.phone}</a>
              ) : (
                <span className="muted">{t('nicht hinterlegt')}</span>
              )}
            </dd>
            <dt>{t('Adresse')}</dt>
            {/* Antippen: der Ort in der Karten-App */}
            <dd className="address-lines">
              {map ? (
                <a href={map} {...mapLinkTarget(map)}>
                  {lines.join('\n')}
                </a>
              ) : (
                <span className="muted">{t('nicht hinterlegt')}</span>
              )}
            </dd>
          </dl>
          {can('manage_personal') && (
            <button
              className="btn btn-secondary btn-block"
              onClick={() => {
                setEditing(personal);
                setStart(personal);
              }}
            >
              {t('Ändern')}
            </button>
          )}
        </div>
      )}
    </section>
  );
}
