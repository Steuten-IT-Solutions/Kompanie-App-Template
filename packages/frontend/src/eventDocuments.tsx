// Vorhandene Dokumente aus „Dokumente“ mit einem Termin der App verknüpfen (Formular in TermineVerwalten.tsx).
//
// Zur Auswahl stehen die Dokumente, die man selbst in „Dokumente“ sieht. Am Termin sieht sie dann jeder, der den Termin
// sieht, auch eingeschränkte Dokumente (Entscheidung 21.12.2026). Bei öffentlichen Terminen warnt das Feld, dass die
// Dokumente damit öffentlich werden.

import { useEffect, useState } from 'react';
import { api, can, config, type DocumentInfo } from './api';
import brand from './generated/brand';
import { t } from './i18n';
import { Loading, Sheet } from './ui';

/** Verknüpfen kann, wer den Bereich Dokumente hat und dort etwas sieht. */
export const canLinkDocuments = (): boolean => !!config?.features.documents && (can('view_documents') || can('view_restricted_documents'));

/** Gewählte Dokumente mit „×“, darunter „Dokument wählen“ (Fenster mit Suche und Häkchen). */
export function EventDocumentsField({
  id,
  items,
  onChange,
  publicEvent,
}: {
  id: string;
  items: DocumentInfo[];
  onChange: (items: DocumentInfo[]) => void;
  /** Öffentlicher Termin: dann sehen die Dokumente auch Gäste ohne Anmeldung */
  publicEvent: boolean;
}) {
  const [picking, setPicking] = useState(false);
  const section = brand.labels.sections.documents;
  const restricted = items.some((d) => d.visibility === 'managers');
  return (
    <div className="field attachments-field event-documents-field">
      <span id={`${id}-label`}>{section}</span>
      {items.length > 0 && (
        <ul className="attachment-list attachment-list-edit" aria-labelledby={`${id}-label`}>
          {items.map((d) => (
            <li key={d.id}>
              <span className="attachment-icon" aria-hidden="true">
                📄
              </span>
              <span className="attachment-name">{d.title}</span>
              <button
                type="button"
                className="attachment-remove"
                aria-label={t('{name} entfernen', { name: d.title })}
                onClick={() => onChange(items.filter((x) => x.id !== d.id))}
              >
                ×
              </button>
            </li>
          ))}
        </ul>
      )}
      <button type="button" id={id} className="btn btn-secondary attachment-add" onClick={() => setPicking(true)}>
        {t('Dokument wählen')}
      </button>
      {publicEvent && items.length > 0 ? (
        <PublicWarning />
      ) : (
        restricted && (
          <p className="small muted" role="note">
            {t('Achtung: Eingeschränkte {documents} sieht am Termin jeder mit dem internen Kalender.', { documents: section })}
          </p>
        )
      )}
      {picking && <DocumentPicker selected={items} publicEvent={publicEvent} onClose={() => setPicking(false)} onDone={onChange} />}
    </div>
  );
}

/**
 * Warnung bei öffentlichen Terminen (Wunsch 21.12.2026): Dokumente sind sonst nur intern; am öffentlichen Termin kann sie
 * jeder öffnen, auch ohne Anmeldung.
 */
function PublicWarning() {
  return (
    <p className="event-documents-warn" role="alert">
      <strong>{t('Wird öffentlich:')}</strong>{' '}
      {t(
        'Ein Dokument an einem öffentlichen Termin kann jeder öffnen, der den Termin sieht, auch ohne Anmeldung. Das gilt auch für Dokumente, die im Bereich {documents} nur intern oder eingeschränkt sind.',
        { documents: brand.labels.sections.documents },
      )}
    </p>
  );
}

/** Fenster: alle sichtbaren Dokumente mit Häkchen und Suche im Titel; „Übernehmen“ setzt die Auswahl. */
function DocumentPicker({
  selected,
  publicEvent,
  onClose,
  onDone,
}: {
  selected: DocumentInfo[];
  publicEvent: boolean;
  onClose: () => void;
  onDone: (items: DocumentInfo[]) => void;
}) {
  const [docs, setDocs] = useState<DocumentInfo[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [chosen, setChosen] = useState<number[]>(selected.map((d) => d.id));
  // Einmal laden, wenn das Fenster aufgeht
  useEffect(() => {
    let alive = true;
    api
      .documents()
      .then((r) => alive && setDocs([...r.documents].sort((a, b) => a.title.localeCompare(b.title))))
      .catch((e: Error) => alive && setError(e.message));
    return () => {
      alive = false;
    };
  }, []);
  const q = query.trim().toLocaleLowerCase();
  const shown = (docs ?? []).filter((d) => q === '' || d.title.toLocaleLowerCase().includes(q));
  const toggle = (id: number, on: boolean) => setChosen((list) => (on ? [...list, id] : list.filter((x) => x !== id)));
  function done() {
    const byId = new Map((docs ?? []).map((d) => [d.id, d]));
    // Reihenfolge: bisher gewählte zuerst, neue in der Reihenfolge des Antippens; nicht mehr sichtbare bleiben erhalten
    const keep = selected.filter((d) => chosen.includes(d.id));
    const added = chosen.filter((id) => !keep.some((d) => d.id === id)).flatMap((id) => byId.get(id) ?? []);
    onDone([...keep, ...added]);
    onClose();
  }
  return (
    <Sheet title={t('Dokument wählen')} onClose={onClose}>
      {error ? (
        <p className="error">{error}</p>
      ) : !docs ? (
        <Loading shape="text" />
      ) : (
        <>
          {publicEvent && <PublicWarning />}
          <input
            className="search"
            type="search"
            placeholder={t('Titel suchen …')}
            aria-label={t('Titel suchen')}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
          />
          {shown.length === 0 ? (
            <p className="muted">{t('Nichts gefunden.')}</p>
          ) : (
            <div className="event-document-choices">
              {shown.map((d) => (
                <label key={d.id} className="toggle">
                  <input type="checkbox" checked={chosen.includes(d.id)} onChange={(e) => toggle(d.id, e.target.checked)} />
                  <span>
                    {d.title}
                    {d.visibility === 'managers' && <span className="badge badge-level-guest">{t('Eingeschränkt')}</span>}
                  </span>
                </label>
              ))}
            </div>
          )}
          <button type="button" className="btn btn-block" onClick={done}>
            {t('Übernehmen')}
          </button>
        </>
      )}
    </Sheet>
  );
}
