import { useState, type FormEvent } from 'react';
import { t, tn } from '../../i18n';
import { api, type FormerRetention } from '../../api';
import { formatYearOrDate } from '../../format';
import { ErrorBox, Loading, useAsync } from '../../ui';
import { confirmAsk } from '../../ask';

/**
 * Einstellungen → Aufbewahrungsfrist (Standard aus): Nach so vielen Jahren seit dem Ausscheiden löscht die App die
 * persönlichen Angaben; die Chronik bleibt. Vorschau, wen es beim nächsten Lauf und in den nächsten 30 Tagen trifft.
 */
export function FormerRetentionSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.formerRetention(), [], 'admin/former/retention');
  const [form, setForm] = useState<{ years: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const r = data!;
  const f = form ?? { years: r.years > 0 ? String(r.years) : '' };
  const names = (list: FormerRetention['due']) =>
    list.map((p) => `${p.name}${p.left_on ? ` (${formatYearOrDate(p.left_on)})` : ''}`).join(', ');

  async function save(e: FormEvent) {
    e.preventDefault();
    const years = f.years.trim() === '' ? 0 : Number(f.years);
    if (!Number.isInteger(years) || years < 0 || years > 50) {
      setSaveError(t('Bitte die Frist in ganzen Jahren angeben (0 bis 50; leer oder 0 = aus).'));
      return;
    }
    const data = { years };
    setBusy(true);
    setSaveError(null);
    try {
      // Erst zeigen, wen es trifft: Beim Einschalten kommt der erste Lauf wenige Minuten nach dem Speichern, sonst gilt
      // der tägliche Lauf.
      if (years > 0) {
        const preview = await api.setFormerRetention({ ...data, preview: true });
        const due = preview.due.length;
        const question =
          due > 0
            ? tn(
                'Beim nächsten Lauf (spätestens in einem Tag) werden bei {count} Ehemaligen die persönlichen Angaben endgültig gelöscht: {names}. Das lässt sich nicht rückgängig machen. Speichern?',
                'Beim nächsten Lauf (spätestens in einem Tag) werden bei {count} Ehemaligen die persönlichen Angaben endgültig gelöscht: {names}. Das lässt sich nicht rückgängig machen. Speichern?',
                due,
                { names: names(preview.due) },
              )
            : tn(
                'Bei Ehemaligen {count} Jahr nach dem Ausscheiden die persönlichen Angaben endgültig löschen? Zurzeit ist niemand fällig. Speichern?',
                'Bei Ehemaligen {count} Jahre nach dem Ausscheiden die persönlichen Angaben endgültig löschen? Zurzeit ist niemand fällig. Speichern?',
                years,
              );
        if (!(await confirmAsk(question))) return;
      }
      setData(await api.setFormerRetention(data)); // auch in den Zwischenspeicher, neu geladen wird wie sonst
      setForm(null);
      onToast(t('Gespeichert'));
    } catch (err) {
      setSaveError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card settings-section" onSubmit={save} id="einstellungen-aufbewahrung" aria-labelledby="former-retention-title">
      <h3 id="former-retention-title">{t('Aufbewahrungsfrist für Ehemalige')}</h3>
      <p className="small muted">
        {t(
          'Nach dieser Frist löscht die App die persönlichen Angaben von Ehemaligen endgültig. Für die Chronik bleiben Name, Ämter, Punkte, Dienstgrad, Titel, Foto und Eintrittsjahr. Das Konto mit Anmeldung und E-Mail-Adresse bleibt; die Person kann es als Gast weiter nutzen. Leer oder 0 heißt aus.',
        )}
      </p>
      <label className="field">
        <span>{t('Jahre nach dem Ausscheiden')}</span>
        <input
          type="number"
          inputMode="numeric"
          min={0}
          max={50}
          value={f.years}
          onChange={(e) => setForm({ ...f, years: e.target.value })}
        />
      </label>
      {r.years > 0 && (
        <p className="small">
          {r.due.length > 0
            ? t('Beim nächsten Lauf (täglich) fällig: {names}.', { names: names(r.due) })
            : t('Zurzeit ist niemand fällig.')}
          {r.soon.length > 0 && ' ' + t('In den nächsten 30 Tagen fällig: {names}.', { names: names(r.soon) })}
        </p>
      )}
      {saveError && (
        <p className="form-error" role="alert">
          {saveError}
        </p>
      )}
      {form && (
        <div className="button-row">
          <button className="btn" type="submit" disabled={busy}>
            {busy ? t('Speichert …') : t('Speichern')}
          </button>
          <button className="btn btn-secondary" type="button" onClick={() => setForm(null)}>
            {t('Abbrechen')}
          </button>
        </div>
      )}
    </form>
  );
}
