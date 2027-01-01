import { Suspense, useEffect, useId, useRef, useState, type FormEvent, type ReactNode } from 'react';
import {
  api,
  type CountdownDesign,
  type CountdownUnit,
  type DocumentInfo,
  type GalleryAlbumSummary,
  type GalleryPhoto,
  type Office,
  type Poll,
  type PublicEvent,
  type RichImageLimits,
} from '../api';
import { formatBytes } from '../format';
import { Loading, Sheet, lazyView } from '../ui';
import {
  BLOCK_GROUPS,
  BLOCK_KINDS,
  moveBlock,
  newBlock,
  type BlockDraft,
  type BlockKind,
  type ButtonDraft,
  type ContactsDraft,
  type CountdownDraft,
  type DividerDraft,
  type EventsDraft,
  type NewsDraft,
  type FactsDraft,
  type NoticeDraft,
  type ScheduleDraft,
  type PollDraft,
  type AlbumDraft,
  type DocumentDraft,
  type SponsorsDraft,
  type MapDraft,
  type ImageDraft,
} from './blockDrafts';
import { BlockIcon } from './blockIcons';
import { blockSummary, countdownAfterSummary, countdownGoalSummary, countdownLookSummary } from './blockSummary';
import Countdown from './Countdown';
import { COUNTDOWN_UNITS, eventRange, localIso, previewRange } from './countdown';
import { confirmAsk } from '../ask';
import { useDragSort } from '../dragSort';
import brand from '../generated/brand';
import { t, tc } from '../i18n';
import { officeTitle } from '../officeName';

/** Name einer Blockart; „Sponsoren“ heißt wie der Bereich (eigener Name aus Einstellungen → Navigation, Issue #362). */
const kindLabel = (k: { type: string; label: string }): string => (k.type === 'sponsors' ? brand.labels.sections.sponsors : k.label);

const RichTextEditor = lazyView(() => import('../richtext/RichTextEditor'));

/** Grenzen wie auf dem Server (CountdownBlock::TITLE_MAX, TEXT_MAX, ButtonBlock::LABEL_MAX, EventsBlock::MAX). */
const TITLE_MAX = 100;
const TEXT_MAX = 200;
const LABEL_MAX = 60;
const EVENTS_MAX = 20;
const NEWS_MAX = 10;
const NOTICE_MAX = 1000;
const OFFICES_MAX = 20;

let offices: Promise<Office[]> | null = null;
/** Ämter zur Auswahl, einmal je Sitzung geladen (ohne Bereich Ämter: keine). */
function allOffices(): Promise<Office[]> {
  offices ??= api.offices().then(
    (o) => o.offices,
    () => {
      offices = null;
      return [];
    },
  );
  return offices;
}

function ContactsFields({ block, onChange }: { block: ContactsDraft; onChange: (b: ContactsDraft) => void }) {
  const set = (patch: Partial<ContactsDraft>) => onChange({ ...block, ...patch });
  const [list, setList] = useState<Office[] | null>(null);
  useEffect(() => {
    let alive = true;
    void allOffices().then((l) => alive && setList(l));
    return () => {
      alive = false;
    };
  }, []);
  const toggle = (id: number, on: boolean) =>
    set({ office_ids: on ? [...block.office_ids, id].slice(0, OFFICES_MAX) : block.office_ids.filter((x) => x !== id) });
  return (
    <div className="block-contacts-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input
          type="text"
          maxLength={TITLE_MAX}
          value={block.title}
          placeholder={t('z. B. Sprich uns an')}
          onChange={(e) => set({ title: e.target.value })}
        />
      </label>
      <fieldset className="block-offices">
        <legend>{t('Ämter')}</legend>
        {list === null ? (
          <Loading shape="text" />
        ) : list.length === 0 ? (
          <p className="muted small">{t('Noch keine Ämter angelegt.')}</p>
        ) : (
          list.map((o) => (
            <label key={o.id} className="toggle">
              <input type="checkbox" checked={block.office_ids.includes(o.id)} onChange={(e) => toggle(o.id, e.target.checked)} />{' '}
              {officeTitle(o)}
            </label>
          ))
        )}
        <span className="muted small">
          {t(
            'Die App zeigt, wer das Amt gerade innehat, in der Reihenfolge deiner Auswahl. E-Mail-Adresse und Handynummer sehen nur Personen, die persönliche Angaben sehen dürfen.',
          )}
        </span>
      </fieldset>
    </div>
  );
}

function NoticeFields({ block, onChange }: { block: NoticeDraft; onChange: (b: NoticeDraft) => void }) {
  const set = (patch: Partial<NoticeDraft>) => onChange({ ...block, ...patch });
  return (
    <div className="block-notice-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input type="text" maxLength={TITLE_MAX} value={block.title} onChange={(e) => set({ title: e.target.value })} />
      </label>
      <label className="field">
        <span>{t('Hinweis')}</span>
        <textarea maxLength={NOTICE_MAX} rows={3} value={block.text} onChange={(e) => set({ text: e.target.value })} required />
      </label>
      <label className="field">
        <span>{t('Art')}</span>
        <select value={block.tone} onChange={(e) => set({ tone: e.target.value as NoticeDraft['tone'] })}>
          <option value="info">{t('Info')}</option>
          <option value="warning">{t('Warnung')}</option>
          <option value="success">{t('Erfolg')}</option>
        </select>
      </label>
    </div>
  );
}

const SCHEDULE_MAX = 50;
const FACTS_MAX = 12;

/** Zeilen einer Liste (Ablauf, Zahlen) bearbeiten: hinzufügen, entfernen. */
function RowsEditor<T>({
  rows,
  onChange,
  empty,
  max,
  addLabel,
  render,
}: {
  rows: T[];
  onChange: (rows: T[]) => void;
  empty: T;
  max: number;
  addLabel: string;
  render: (row: T, set: (r: T) => void, n: number) => ReactNode;
}) {
  return (
    <div className="block-rows">
      {rows.map((r, n) => (
        <div key={n} className="block-row field-row">
          {render(r, (next) => onChange(rows.map((x, j) => (j === n ? next : x))), n)}
          <button
            type="button"
            className="btn btn-small btn-secondary"
            aria-label={t('Zeile {n} entfernen', { n: n + 1 })}
            disabled={rows.length === 1}
            onClick={() => onChange(rows.filter((_, j) => j !== n))}
          >
            ×
          </button>
        </div>
      ))}
      <button
        type="button"
        className="btn btn-small btn-secondary"
        disabled={rows.length >= max}
        onClick={() => onChange([...rows, { ...empty }])}
      >
        {addLabel}
      </button>
    </div>
  );
}

function ScheduleFields({ block, onChange }: { block: ScheduleDraft; onChange: (b: ScheduleDraft) => void }) {
  return (
    <div className="block-schedule-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input type="text" maxLength={TITLE_MAX} value={block.title} onChange={(e) => onChange({ ...block, title: e.target.value })} />
      </label>
      <RowsEditor
        rows={block.items}
        onChange={(items) => onChange({ ...block, items })}
        empty={{ time: '', text: '' }}
        max={SCHEDULE_MAX}
        addLabel={t('+ Programmpunkt')}
        render={(r, set, n) => (
          <>
            <label className="field block-row-short">
              <span>{t('Zeit')}</span>
              <input
                type="text"
                maxLength={20}
                value={r.time}
                placeholder="14:00"
                aria-label={t('Zeit {n}', { n: n + 1 })}
                onChange={(e) => set({ ...r, time: e.target.value })}
              />
            </label>
            <label className="field">
              <span>{t('Programmpunkt')}</span>
              <input
                type="text"
                maxLength={200}
                value={r.text}
                aria-label={t('Programmpunkt {n}', { n: n + 1 })}
                onChange={(e) => set({ ...r, text: e.target.value })}
                required
              />
            </label>
          </>
        )}
      />
    </div>
  );
}

function FactsFields({ block, onChange }: { block: FactsDraft; onChange: (b: FactsDraft) => void }) {
  return (
    <div className="block-facts-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input type="text" maxLength={TITLE_MAX} value={block.title} onChange={(e) => onChange({ ...block, title: e.target.value })} />
      </label>
      <RowsEditor
        rows={block.items}
        onChange={(items) => onChange({ ...block, items })}
        empty={{ value: '', label: '' }}
        max={FACTS_MAX}
        addLabel={t('+ Zahl')}
        render={(r, set, n) => (
          <>
            <label className="field block-row-short">
              <span>{t('Wert')}</span>
              <input
                type="text"
                maxLength={20}
                value={r.value}
                placeholder="1848"
                aria-label={t('Wert {n}', { n: n + 1 })}
                onChange={(e) => set({ ...r, value: e.target.value })}
                required
              />
            </label>
            <label className="field">
              <span>{t('Bezeichnung')}</span>
              <input
                type="text"
                maxLength={60}
                value={r.label}
                placeholder={t('gegründet')}
                aria-label={t('Bezeichnung {n}', { n: n + 1 })}
                onChange={(e) => set({ ...r, label: e.target.value })}
                required
              />
            </label>
          </>
        )}
      />
    </div>
  );
}

/** Liste einmal je Sitzung laden (ohne Recht oder Bereich: leer). */
function cached<T>(load: () => Promise<T[]>): () => Promise<T[]> {
  let p: Promise<T[]> | null = null;
  return () =>
    (p ??= load().catch(() => {
      p = null;
      return [];
    }));
}
const allPolls = cached<Poll>(() => api.polls());
const allAlbums = cached<GalleryAlbumSummary & { year: string }>(() =>
  api.gallery().then((g) => g.years.flatMap((y) => y.albums.map((a) => ({ ...a, year: y.year })))),
);

function useList<T>(load: () => Promise<T[]>): T[] | null {
  const [list, setList] = useState<T[] | null>(null);
  useEffect(() => {
    let alive = true;
    void load().then((l) => alive && setList(l));
    return () => {
      alive = false;
    };
  }, [load]);
  return list;
}

const allDocuments = cached<DocumentInfo>(() => api.documents().then((r) => r.documents));

function DocumentFields({ block, onChange }: { block: DocumentDraft; onChange: (b: DocumentDraft) => void }) {
  const list = useList(allDocuments);
  const picked = list?.find((d) => d.id === block.document_id);
  return (
    <label className="field">
      <span>{t('Dokument')}</span>
      {list === null ? (
        <Loading shape="text" />
      ) : (
        <select value={block.document_id || ''} onChange={(e) => onChange({ ...block, document_id: Number(e.target.value) || 0 })} required>
          <option value="">{t('Dokument wählen')}</option>
          {block.document_id > 0 && !picked && (
            <option value={block.document_id}>{block.document_title ?? t('Dokument {id}', { id: block.document_id })}</option>
          )}
          {list.map((d) => (
            <option key={d.id} value={d.id}>
              {d.title} ({d.ext.toUpperCase()}){d.visibility === 'managers' ? ' – ' + t('nur Pflege') : ''}
            </option>
          ))}
        </select>
      )}
      <span className="muted small">
        {t('Sichtbar nur für alle, die das Dokument in den Dokumenten sehen dürfen; für andere und ohne Anmeldung fehlt der Block.')}
      </span>
    </label>
  );
}

function SponsorsFields({ block, onChange }: { block: SponsorsDraft; onChange: (b: SponsorsDraft) => void }) {
  return (
    <label className="field">
      <span>{t('Überschrift (optional)')}</span>
      <input
        type="text"
        maxLength={TITLE_MAX}
        value={block.title}
        placeholder={t('z. B. Mit Dank an unsere Sponsoren')}
        onChange={(e) => onChange({ ...block, title: e.target.value })}
      />
      <span className="muted small">{t('Zeigt alle Einträge in ihrer Reihenfolge, mit Logo und Link.')}</span>
    </label>
  );
}

const IMAGE_ALT_MAX = 200;
const IMAGE_CAPTION_MAX = 200;
const IMAGE_ACCEPT = ['image/png', 'image/jpeg', 'image/webp'];

let imageLimits: Promise<RichImageLimits> | null = null;
/** Grenzen des Servers für Bilder, einmal je Sitzung geladen. */
function serverImageLimits(): Promise<RichImageLimits> {
  imageLimits ??= api.richImageLimits().catch((err) => {
    imageLimits = null;
    throw err;
  });
  return imageLimits;
}

/** Eigenes Bild: hochladen (Bildspeicher der App wie Bilder im Text), Beschreibung, Bildunterschrift, Größe. */
/** Bild prüfen (Art, Größe laut Server) und in den Bildspeicher hochladen; Fehler als lesbarer Text. */
async function uploadChecked(file: File): Promise<{ uid: string; url: string; width: number; height: number }> {
  if (!IMAGE_ACCEPT.includes(file.type)) throw new Error(t('Erlaubt sind Bilder als JPG, PNG oder WebP.'));
  const max = (await serverImageLimits().catch(() => null))?.max_image_bytes ?? null;
  if (max !== null && file.size > max) {
    throw new Error(
      t('„{name}“ ist {size} groß; der Server nimmt Bilder bis {max} an. Bitte ein kleineres Bild wählen.', {
        name: file.name,
        size: formatBytes(file.size),
        max: formatBytes(max),
      }),
    );
  }
  return api.uploadRichImage(file);
}

function ImageFields({ block, onChange }: { block: ImageDraft; onChange: (b: ImageDraft) => void }) {
  const set = (patch: Partial<ImageDraft>) => onChange({ ...block, ...patch });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function upload(file: File | null) {
    if (!file) return;
    setError(null);
    setBusy(true);
    try {
      const img = await uploadChecked(file);
      set({ image: img.uid, url: img.url, width: img.width, height: img.height });
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="block-image-fields">
      {block.url ? (
        <img
          className="block-image-preview"
          src={block.url}
          alt={block.alt}
          width={block.width || undefined}
          height={block.height || undefined}
        />
      ) : (
        block.image !== '' && <p className="muted small">{t('Das Bild fehlt. Bitte ein neues hochladen.')}</p>
      )}
      <div className="button-row">
        <label className="btn btn-small btn-secondary">
          {busy ? t('Lädt …') : block.url ? t('Bild ersetzen') : t('Bild wählen')}
          <input
            type="file"
            accept=".jpg,.jpeg,.png,.webp"
            hidden
            aria-label={t('Bild')}
            disabled={busy}
            onChange={(e) => {
              void upload(e.target.files?.[0] ?? null);
              e.target.value = '';
            }}
          />
        </label>
      </div>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <label className="field">
        <span>{t('Bildunterschrift (optional)')}</span>
        <input type="text" maxLength={IMAGE_CAPTION_MAX} value={block.caption} onChange={(e) => set({ caption: e.target.value })} />
      </label>
      <label className="field">
        <span>{t('Beschreibung für Screenreader (optional)')}</span>
        <input
          type="text"
          maxLength={IMAGE_ALT_MAX}
          value={block.alt}
          placeholder={t('z. B. Gruppenfoto vor dem Rathaus')}
          onChange={(e) => set({ alt: e.target.value })}
        />
        <span className="muted small">{t('Wird vorgelesen, wenn jemand das Bild nicht sehen kann.')}</span>
      </label>
      <label className="field">
        <span>{t('Größe')}</span>
        <select value={block.size} onChange={(e) => set({ size: e.target.value as ImageDraft['size'] })}>
          <option value="full">{t('Volle Breite')}</option>
          <option value="medium">{t('Mittel')}</option>
          <option value="small">{t('Klein')}</option>
        </select>
        <span className="muted small">{t('Ein Bild wird nie größer gezeigt, als es ist.')}</span>
      </label>
    </div>
  );
}

function MapFields({ block, onChange }: { block: MapDraft; onChange: (b: MapDraft) => void }) {
  return (
    <div className="block-map-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input
          type="text"
          maxLength={TITLE_MAX}
          value={block.title}
          placeholder={t('z. B. So findet ihr uns')}
          onChange={(e) => onChange({ ...block, title: e.target.value })}
        />
      </label>
      <label className="field">
        <span>{t('Ort oder Adresse')}</span>
        <input
          type="text"
          maxLength={200}
          value={block.place}
          placeholder={t('z. B. Am Markt 1, 12345 Musterstadt')}
          onChange={(e) => onChange({ ...block, place: e.target.value })}
          required
        />
        <span className="muted small">
          {t(
            'Der Knopf „Karte“ öffnet den Ort in der Karten-App des Geräts, wie beim Ort eines Termins. Es wird keine Karte eines fremden Anbieters eingebettet.',
          )}
        </span>
      </label>
    </div>
  );
}

function PollFields({ block, onChange }: { block: PollDraft; onChange: (b: PollDraft) => void }) {
  const list = useList(allPolls);
  return (
    <label className="field">
      <span>{t('Umfrage')}</span>
      {list === null ? (
        <Loading shape="text" />
      ) : (
        <select value={block.poll_id || ''} onChange={(e) => onChange({ ...block, poll_id: Number(e.target.value) || 0 })} required>
          <option value="">{t('Umfrage wählen')}</option>
          {block.poll_id > 0 && !list.some((p) => p.id === block.poll_id) && (
            <option value={block.poll_id}>{block.poll_title ?? t('Umfrage {id}', { id: block.poll_id })}</option>
          )}
          {list.map((p) => (
            <option key={p.id} value={p.id}>
              {p.title}
              {p.status === 'ended' ? ' ' + t('(beendet)') : ''}
            </option>
          ))}
        </select>
      )}
      <span className="muted small">{t('Sichtbar nur für alle, die an Umfragen teilnehmen dürfen; für andere fehlt der Block.')}</span>
    </label>
  );
}

function AlbumFields({ block, onChange }: { block: AlbumDraft; onChange: (b: AlbumDraft) => void }) {
  const list = useList(allAlbums);
  return (
    <div className="block-album-fields">
      <label className="field">
        <span>{t('Album')}</span>
        {list === null ? (
          <Loading shape="text" />
        ) : (
          <select value={block.album_id || ''} onChange={(e) => onChange({ ...block, album_id: Number(e.target.value) || 0 })} required>
            <option value="">{t('Album wählen')}</option>
            {block.album_id > 0 && !list.some((a) => a.id === block.album_id) && (
              <option value={block.album_id}>{block.album_title ?? t('Album {id}', { id: block.album_id })}</option>
            )}
            {list.map((a) => (
              <option key={a.id} value={a.id}>
                {a.title} ({a.year})
              </option>
            ))}
          </select>
        )}
      </label>
      <label className="field">
        <span>{t('Wie viele Bilder')}</span>
        <input
          type="number"
          min={1}
          max={12}
          value={block.count}
          onChange={(e) => onChange({ ...block, count: Math.max(1, Math.min(12, Number(e.target.value) || 1)) })}
        />
      </label>
    </div>
  );
}

function DividerFields({ block, onChange }: { block: DividerDraft; onChange: (b: DividerDraft) => void }) {
  return (
    <label className="field">
      <span>{t('Art der Trennung')}</span>
      <select value={block.style} onChange={(e) => onChange({ ...block, style: e.target.value as DividerDraft['style'] })}>
        <option value="line">{t('Linie')}</option>
        <option value="space">{t('Nur Abstand')}</option>
      </select>
    </label>
  );
}

function ButtonFields({ block, onChange }: { block: ButtonDraft; onChange: (b: ButtonDraft) => void }) {
  const set = (patch: Partial<ButtonDraft>) => onChange({ ...block, ...patch });
  return (
    <div className="block-button-fields">
      <label className="field">
        <span>{t('Beschriftung')}</span>
        <input
          type="text"
          maxLength={LABEL_MAX}
          value={block.label}
          placeholder={t('z. B. Jetzt anmelden')}
          onChange={(e) => set({ label: e.target.value })}
          required
        />
      </label>
      <label className="field">
        <span>{t('Ziel')}</span>
        <input type="text" inputMode="url" value={block.url} onChange={(e) => set({ url: e.target.value })} required />
        <span className="muted small">
          {t(
            'Eine Adresse mit https://, eine E-Mail-Adresse mit mailto:, eine Telefonnummer mit tel: oder eine Seite der App wie #/termine.',
          )}
        </span>
      </label>
      <label className="field">
        <span>{t('Aussehen')}</span>
        <select value={block.style} onChange={(e) => set({ style: e.target.value as ButtonDraft['style'] })}>
          <option value="primary">{t('Hervorgehoben')}</option>
          <option value="secondary">{t('Zurückhaltend')}</option>
        </select>
      </label>
    </div>
  );
}

function EventsFields({ block, onChange }: { block: EventsDraft; onChange: (b: EventsDraft) => void }) {
  const set = (patch: Partial<EventsDraft>) => onChange({ ...block, ...patch });
  return (
    <div className="block-events-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input
          type="text"
          maxLength={TITLE_MAX}
          value={block.title}
          placeholder={t('z. B. Unsere nächsten Termine')}
          onChange={(e) => set({ title: e.target.value })}
        />
      </label>
      <label className="field">
        <span>{t('Wie viele Termine')}</span>
        <input
          type="number"
          min={1}
          max={EVENTS_MAX}
          value={block.count}
          onChange={(e) => set({ count: Math.max(1, Math.min(EVENTS_MAX, Number(e.target.value) || 1)) })}
        />
        <span className="muted small">{t('Die App zeigt immer die nächsten Termine ab heute.')}</span>
      </label>
    </div>
  );
}

function NewsFields({ block, onChange }: { block: NewsDraft; onChange: (b: NewsDraft) => void }) {
  const set = (patch: Partial<NewsDraft>) => onChange({ ...block, ...patch });
  return (
    <div className="block-events-fields">
      <label className="field">
        <span>{t('Überschrift (optional)')}</span>
        <input
          type="text"
          maxLength={TITLE_MAX}
          value={block.title}
          placeholder={t('z. B. Neues aus der Kompanie')}
          onChange={(e) => set({ title: e.target.value })}
        />
      </label>
      <label className="field">
        <span>{t('Wie viele Beiträge')}</span>
        <input
          type="number"
          min={1}
          max={NEWS_MAX}
          value={block.count}
          onChange={(e) => set({ count: Math.max(1, Math.min(NEWS_MAX, Number(e.target.value) || 1)) })}
        />
        <span className="muted small">{t('Die App zeigt immer die neuesten Beiträge.')}</span>
      </label>
    </div>
  );
}

/**
 * Knopf „+ Block einfügen“ an einer Stelle der Liste. Er öffnet ein Fenster mit allen Blockarten, je mit Symbol, Name
 * und kurzer Erklärung; Tippen fügt den Block ein und schließt das Fenster („Zurück“ schließt es ebenso, Sheet).
 */
function InsertBlock({ onInsert, slim = false }: { onInsert: (type: BlockKind) => void; slim?: boolean }) {
  const [open, setOpen] = useState(false);
  return (
    <div className="block-insert">
      <button
        type="button"
        className={slim ? 'block-insert-slim' : 'btn btn-secondary block-insert-btn'}
        aria-haspopup="dialog"
        aria-label={slim ? t('Block hier einfügen') : undefined}
        onClick={() => setOpen(true)}
      >
        {slim ? <span aria-hidden="true">+</span> : t('+ Block einfügen')}
      </button>
      {open && (
        <Sheet title={t('Block einfügen')} onClose={() => setOpen(false)}>
          <div className="block-kind-groups">
            {BLOCK_GROUPS.map((g) => (
              <section key={g.id} className="block-kind-group" aria-labelledby={`block-group-${g.id}`}>
                <h3 id={`block-group-${g.id}`} className="block-kind-group-title">
                  {g.label}
                </h3>
                <ul className="block-kinds">
                  {BLOCK_KINDS.filter((k) => k.group === g.id).map((k) => (
                    <li key={k.type}>
                      <button
                        type="button"
                        className="block-kind"
                        data-kind={k.type}
                        onClick={() => {
                          setOpen(false);
                          onInsert(k.type);
                        }}
                      >
                        <span className="block-kind-icon">
                          <BlockIcon type={k.type} />
                        </span>
                        <span className="block-kind-text">
                          <strong>{kindLabel(k)}</strong>
                          <span className="muted small">{k.hint}</span>
                        </span>
                      </button>
                    </li>
                  ))}
                </ul>
              </section>
            ))}
          </div>
        </Sheet>
      )}
    </div>
  );
}

let events: Promise<PublicEvent[]> | null = null;
/** Termine zur Auswahl, einmal je Sitzung geladen (ohne Recht view_events: keine). */
function upcomingEvents(): Promise<PublicEvent[]> {
  events ??= api.events().catch(() => {
    events = null;
    return [];
  });
  return events;
}

/**
 * Einklappbare Rubrik in den Einstellungen eines Blocks: eingeklappt steht darunter in einer Zeile, was gerade gilt.
 * Der Inhalt bleibt beim Einklappen erhalten (nur versteckt).
 */
function BlockPart({
  title,
  summary,
  open,
  onToggle,
  children,
}: {
  title: string;
  summary: string;
  open: boolean;
  onToggle: () => void;
  children: ReactNode;
}) {
  const id = useId();
  return (
    <section className="block-part" onInvalidCapture={() => !open && onToggle()}>
      <button type="button" className="block-part-toggle" aria-expanded={open} aria-controls={id} onClick={onToggle}>
        <span className="block-part-text">
          <strong>{title}</strong>
          {!open && <span className="muted small">{summary}</span>}
        </span>
        <span className="fold-arrow" aria-hidden="true">
          ›
        </span>
      </button>
      <div id={id} className="block-part-body" hidden={!open}>
        {children}
      </div>
    </section>
  );
}

/** Aussehen zur Auswahl, in der Reihenfolge der Kacheln. */
const COUNTDOWN_DESIGNS: { value: CountdownDesign; label: string }[] = [
  { value: 'card', label: tc('Design', 'Karte') },
  { value: 'boxes', label: tc('Design', 'Kästen') },
  { value: 'sheet', label: tc('Design', 'Kalenderblatt') },
  { value: 'line', label: tc('Design', 'Eine Zeile') },
  { value: 'flip', label: tc('Design', 'Klappzahlen') },
  { value: 'rings', label: tc('Design', 'Kreise') },
  { value: 'banner', label: tc('Design', 'Banner mit Foto') },
];
const UNIT_LABELS: Record<CountdownUnit, string> = {
  day: tc('Angabe', 'Tage'),
  hour: tc('Angabe', 'Stunden'),
  minute: tc('Angabe', 'Minuten'),
  second: tc('Angabe', 'Sekunden'),
};

/** Jetzt als Datum und Uhrzeit in Ortszeit, zum Vorbelegen des Startzeitpunkts der Kreise. */
function nowFields(): { from_date: string; from_time: string } {
  const d = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  return {
    from_date: `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`,
    from_time: `${pad(d.getHours())}:${pad(d.getMinutes())}`,
  };
}

/**
 * Design und Angaben eines Countdowns: Kacheln mit einer kleinen echten Vorschau je Design, darunter „Angaben“
 * (automatisch oder Tage/Stunden/Minuten/Sekunden einzeln). Mindestens eine Angabe bleibt angehakt.
 */
/**
 * Foto für das Banner: hochladen (wie der Bild-Block) oder aus einem Album der Galerie wählen. Es gilt immer nur eines.
 */
function BannerPhotoFields({ block, set }: { block: CountdownDraft; set: (patch: Partial<CountdownDraft>) => void }) {
  const [from, setFrom] = useState<'upload' | 'gallery'>(block.photo_id ? 'gallery' : 'upload');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const albums = useList(allAlbums);
  const [albumId, setAlbumId] = useState(0);
  const [photos, setPhotos] = useState<GalleryPhoto[] | null>(null);
  useEffect(() => {
    if (!albumId) return;
    let alive = true;
    setPhotos(null);
    void api
      .galleryAlbum(albumId)
      .then((a) => alive && setPhotos(a.photos.filter((p) => (p.type ?? 'image') === 'image')))
      .catch(() => alive && setPhotos([]));
    return () => {
      alive = false;
    };
  }, [albumId]);

  async function upload(file: File | null) {
    if (!file) return;
    setError(null);
    setBusy(true);
    try {
      const img = await uploadChecked(file);
      set({ image: img.uid, photo_id: null, image_url: img.url });
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <fieldset className="block-source countdown-banner-photo">
      <legend>{t('Foto für das Banner')}</legend>
      <label className="toggle">
        <input type="radio" checked={from === 'upload'} onChange={() => setFrom('upload')} /> {t('Foto hochladen')}
      </label>
      <label className="toggle">
        <input type="radio" checked={from === 'gallery'} onChange={() => setFrom('gallery')} /> {t('Aus der Galerie wählen')}
      </label>
      {from === 'upload' ? (
        <div className="button-row">
          <label className="btn btn-small btn-secondary">
            {busy ? t('Lädt …') : block.image ? t('Bild ersetzen') : t('Bild wählen')}
            <input
              type="file"
              accept=".jpg,.jpeg,.png,.webp"
              hidden
              aria-label={t('Foto für das Banner')}
              disabled={busy}
              onChange={(e) => {
                void upload(e.target.files?.[0] ?? null);
                e.target.value = '';
              }}
            />
          </label>
        </div>
      ) : (
        <>
          <label className="field">
            <span>{t('Album')}</span>
            {albums === null ? (
              <Loading shape="text" />
            ) : (
              <select value={albumId || ''} onChange={(e) => setAlbumId(Number(e.target.value) || 0)}>
                <option value="">{t('Album wählen')}</option>
                {albums.map((a) => (
                  <option key={a.id} value={a.id}>
                    {a.title} ({a.year})
                  </option>
                ))}
              </select>
            )}
          </label>
          {albumId > 0 &&
            (photos === null ? (
              <Loading shape="text" />
            ) : (
              <div className="countdown-banner-choices" role="radiogroup" aria-label={t('Foto')}>
                {photos.map((p) => (
                  <button
                    key={p.id}
                    type="button"
                    role="radio"
                    aria-checked={block.photo_id === p.id}
                    className={`countdown-banner-choice${block.photo_id === p.id ? ' is-selected' : ''}`}
                    onClick={() => set({ photo_id: p.id, image: null, image_url: p.large })}
                  >
                    <img src={p.thumb} alt={p.name} loading="lazy" />
                    {p.intern && <span className="countdown-banner-intern">{t('intern')}</span>}
                  </button>
                ))}
              </div>
            ))}
        </>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <span className="muted small">
        {t(
          'Wer das Foto nicht sehen darf (z. B. ein internes Foto der Galerie für Gäste oder auf der Webseite), sieht das Banner in der Hauptfarbe.',
        )}
      </span>
    </fieldset>
  );
}

function CountdownLook({
  block,
  set,
  idPrefix,
  range,
  eventTitle,
}: {
  block: CountdownDraft;
  set: (patch: Partial<CountdownDraft>) => void;
  idPrefix: string;
  range: { starts_at: string | null; ends_at: string | null; from_at: string | null };
  eventTitle: string | null;
}) {
  const design = block.design ?? 'card';
  const units = block.units ?? null;
  const toggleUnit = (unit: CountdownUnit, on: boolean) => {
    const next = COUNTDOWN_UNITS.filter((u) => (u === unit ? on : units?.includes(u)));
    if (next.length > 0) set({ units: next });
  };
  return (
    <>
      <fieldset className="countdown-designs">
        <legend>{t('Design')}</legend>
        <div className="countdown-design-options">
          {COUNTDOWN_DESIGNS.map((d) => (
            <label key={d.value} className={`countdown-design-option${design === d.value ? ' is-selected' : ''}`}>
              <input
                type="radio"
                className="visually-hidden"
                name={`${idPrefix}-design`}
                checked={design === d.value}
                onChange={() => set({ design: d.value, ...(d.value === 'rings' && !block.from_date ? nowFields() : {}) })}
              />
              <span className="countdown-design-sample" aria-hidden="true">
                <Countdown block={{ ...block, design: d.value, event_title: eventTitle, ...range }} />
              </span>
              <span className="countdown-design-name">{d.label}</span>
            </label>
          ))}
        </div>
      </fieldset>
      {design === 'rings' && (
        <>
          <fieldset className="block-source">
            <legend>{t('Kreise')}</legend>
            <label className="toggle">
              <input type="radio" name={`${idPrefix}-ring`} checked={block.ring !== 'one'} onChange={() => set({ ring: 'each' })} />{' '}
              {t('Ein Kreis je Angabe')}
            </label>
            <label className="toggle">
              <input type="radio" name={`${idPrefix}-ring`} checked={block.ring === 'one'} onChange={() => set({ ring: 'one' })} />{' '}
              {t('Ein Kreis für alles')}
            </label>
          </fieldset>
          <div className="field-row">
            <label className="field">
              <span>{t('Kreise voll am')}</span>
              <input type="date" value={block.from_date ?? ''} onChange={(e) => set({ from_date: e.target.value })} required />
            </label>
            <label className="field">
              <span>{t('Uhrzeit (optional)')}</span>
              <input type="time" value={block.from_time ?? ''} onChange={(e) => set({ from_time: e.target.value })} />
            </label>
          </div>
          <span className="muted small">
            {t('Ab hier leert sich der Kreis bis zum Ziel. Vorbelegt ist der Zeitpunkt, an dem du das Design gewählt hast.')}
          </span>
        </>
      )}
      {design === 'banner' && <BannerPhotoFields block={block} set={set} />}
      <fieldset className="countdown-units">
        <legend>{t('Angaben')}</legend>
        <label className="toggle">
          <input type="radio" name={`${idPrefix}-units`} checked={units === null} onChange={() => set({ units: null })} />{' '}
          {t('Automatisch: immer zwei passende Angaben')}
        </label>
        <label className="toggle">
          <input
            type="radio"
            name={`${idPrefix}-units`}
            checked={units !== null}
            onChange={() => units === null && set({ units: ['day', 'hour'] })}
          />{' '}
          {t('Selbst wählen')}
        </label>
        {units !== null && (
          <div className="countdown-unit-checks">
            {COUNTDOWN_UNITS.map((u) => (
              <label key={u} className="toggle">
                <input type="checkbox" checked={units.includes(u)} onChange={(e) => toggleUnit(u, e.target.checked)} /> {UNIT_LABELS[u]}
              </label>
            ))}
            <span className="muted small">{t('Angaben, die gerade bei null stehen, werden ausgeblendet.')}</span>
          </div>
        )}
      </fieldset>
    </>
  );
}

type PartProps = { open: boolean; onToggle: () => void };

function CountdownFields({
  block,
  onChange,
  idPrefix,
  audience,
}: {
  block: CountdownDraft;
  onChange: (b: CountdownDraft) => void;
  idPrefix: string;
  /** Rubrik „Wer sieht den Block?“ (gemeinsam für alle Blockarten) */
  audience: (part: PartProps) => ReactNode;
}) {
  const [openPart, setOpenPart] = useState<string | null>('goal');
  const part = (id: string): PartProps => ({ open: openPart === id, onToggle: () => setOpenPart(openPart === id ? null : id) });
  const set = (patch: Partial<CountdownDraft>) => onChange({ ...block, ...patch });
  const [list, setList] = useState<PublicEvent[] | null>(null);
  useEffect(() => {
    if (block.source !== 'event' || list) return;
    let alive = true;
    void upcomingEvents().then((l) => alive && setList(l));
    return () => {
      alive = false;
    };
  }, [block.source, list]);
  const event = block.source === 'event' ? list?.find((e) => e.id === block.event_id) : undefined;
  const range = block.source === 'event' ? (event ? eventRange(event) : { starts_at: null, ends_at: null }) : previewRange(block);
  const eventTitle = event?.title ?? block.event_title ?? null;
  const preview = { ...range, from_at: block.from_date ? localIso(block.from_date, block.from_time) : null };
  return (
    <div className="block-countdown-fields block-split">
      <div className="block-preview">
        <span className="muted small">{t('Vorschau')}</span>
        <Countdown block={{ ...block, event_title: eventTitle, ...preview }} />
      </div>
      <div className="block-parts">
        <BlockPart title={t('Inhalt')} summary={countdownGoalSummary(block, event)} {...part('goal')}>
          <label className="field">
            <span>{t('Überschrift (optional)')}</span>
            <input
              type="text"
              maxLength={TITLE_MAX}
              value={block.title}
              placeholder={t('z. B. Bis zum Fest')}
              onChange={(e) => set({ title: e.target.value })}
            />
          </label>
          <div className="field">
            <span id={`${idPrefix}-source`}>{t('Zählt bis')}</span>
            <div className="segmented" role="group" aria-labelledby={`${idPrefix}-source`}>
              {(['event', 'date'] as const).map((s) => (
                <button
                  key={s}
                  type="button"
                  className={block.source === s ? 'active' : ''}
                  aria-pressed={block.source === s}
                  onClick={() => set({ source: s })}
                >
                  {s === 'event' ? t('Termin') : t('Datum')}
                </button>
              ))}
            </div>
          </div>
          {block.source === 'event' ? (
            <label className="field">
              <span>{t('Termin')}</span>
              {list === null ? (
                <Loading shape="text" />
              ) : (
                <select
                  value={block.event_id ?? ''}
                  onChange={(e) => set({ event_id: e.target.value ? Number(e.target.value) : undefined })}
                  required
                >
                  <option value="">{t('Termin wählen')}</option>
                  {block.event_id && !event && (
                    <option value={block.event_id}>{block.event_title ?? t('Termin {id}', { id: block.event_id })}</option>
                  )}
                  {list.map((ev) => (
                    <option key={ev.id} value={ev.id}>
                      {ev.title} ({ev.start_date.split('-').reverse().join('.')})
                    </option>
                  ))}
                </select>
              )}
              <span className="muted small">
                {t('Wird der Termin verschoben, zählt der Countdown mit. Beginn und Ende kommen aus dem Termin.')}
              </span>
            </label>
          ) : (
            <>
              <div className="field-row">
                <label className="field">
                  <span>{t('Datum')}</span>
                  <input type="date" value={block.date ?? ''} onChange={(e) => set({ date: e.target.value })} required />
                </label>
                <label className="field">
                  <span>{t('Uhrzeit (optional)')}</span>
                  <input type="time" value={block.time ?? ''} onChange={(e) => set({ time: e.target.value })} />
                </label>
              </div>
              <div className="field-row">
                <label className="field">
                  <span>{t('Ende am (optional)')}</span>
                  <input type="date" value={block.end_date ?? ''} onChange={(e) => set({ end_date: e.target.value })} />
                </label>
                <label className="field">
                  <span>{t('Ende um (optional)')}</span>
                  <input type="time" value={block.end_time ?? ''} onChange={(e) => set({ end_time: e.target.value })} />
                </label>
              </div>
            </>
          )}
        </BlockPart>
        <BlockPart title={t('Aussehen')} summary={countdownLookSummary(block, COUNTDOWN_DESIGNS, UNIT_LABELS)} {...part('look')}>
          <CountdownLook block={block} set={set} idPrefix={idPrefix} range={preview} eventTitle={eventTitle} />
        </BlockPart>
        <BlockPart title={t('Wenn es so weit ist')} summary={countdownAfterSummary(block)} {...part('after')}>
          <label className="field">
            <span>{t('Text, solange es läuft (optional)')}</span>
            <input
              type="text"
              maxLength={TEXT_MAX}
              value={block.running_text}
              placeholder={t('z. B. Das Fest läuft!')}
              onChange={(e) => set({ running_text: e.target.value })}
            />
          </label>
          <label className="field">
            <span>{t('Danach')}</span>
            <select value={block.after} onChange={(e) => set({ after: e.target.value as CountdownDraft['after'] })}>
              <option value="text">{t('Text zeigen')}</option>
              <option value="hide">{t('Block ausblenden')}</option>
            </select>
          </label>
          {block.after === 'text' && (
            <label className="field">
              <span>{t('Text danach (optional)')}</span>
              <input
                type="text"
                maxLength={TEXT_MAX}
                value={block.after_text}
                placeholder={t('z. B. Danke fürs Mitfeiern!')}
                onChange={(e) => set({ after_text: e.target.value })}
              />
            </label>
          )}
        </BlockPart>
        {audience(part('audience'))}
      </div>
    </div>
  );
}

/**
 * Inhalt aus Blöcken bearbeiten: jeder Block eine Zeile mit Symbol, Name und Kurzinfo, am Griff zu verschieben; davor und
 * am Ende lässt sich ein Block einfügen. Aufgeklappt (immer nur einer) stehen darin die Einstellungen, „Wer sieht den
 * Block?“, Verschieben mit ↑ und ↓ und Entfernen.
 */
export default function BlocksEditor({
  value,
  onChange,
  idPrefix,
  allLabel = t('Für alle, die die Seite sehen'),
  renderText,
}: {
  value: BlockDraft[];
  onChange: (blocks: BlockDraft[]) => void;
  idPrefix: string;
  /** Bezeichnung für audience all (z. B. „Für alle, die die Nachricht sehen“) */
  allLabel?: string;
  /** eigener Editor für Textblöcke (Schwarzes Brett: mit „Signatur einfügen“) */
  renderText?: (props: { value: string; onChange: (html: string) => void; id: string }) => ReactNode;
}) {
  // Ein neuer Block ist gleich aufgeklappt; offen ist immer höchstens einer.
  const insert = (at: number, type: BlockKind) => {
    const added = newBlock(type);
    setOpenId(added.id);
    onChange([...value.slice(0, at), added, ...value.slice(at)]);
  };
  const update = (i: number, b: BlockDraft) => onChange(value.map((x, j) => (j === i ? b : x)));
  const [openId, setOpenId] = useState<string | null>(value.length === 1 ? value[0].id : null);
  const [audienceOpen, setAudienceOpen] = useState(false);
  const drag = useDragSort(value, onChange);
  const invalid = useRef(false);
  /**
   * Fehlt beim Speichern eine Pflichtangabe in einem eingeklappten Block, kann der Browser sie nicht zeigen. Darum klappt
   * der erste betroffene Block (und darin seine Rubrik, BlockPart) auf und die Meldung erscheint danach am Feld.
   */
  const showInvalid = (id: string, e: FormEvent<HTMLElement>) => {
    if (invalid.current) {
      e.stopPropagation();
      return;
    }
    const field = e.target as HTMLInputElement;
    if (field.checkVisibility()) {
      return;
    }
    invalid.current = true;
    setOpenId(id);
    setTimeout(() => {
      field.reportValidity();
      invalid.current = false;
    }, 50);
  };
  const toggle = (id: string) => {
    setAudienceOpen(false);
    setOpenId(openId === id ? null : id);
  };
  return (
    <div className="blocks-editor block-list">
      {value.length === 0 && <p className="muted small">{t('Noch keine Blöcke.')}</p>}
      {value.map((b, i) => {
        const kind = BLOCK_KINDS.find((k) => k.type === b.type);
        const label = kind ? kindLabel(kind) : b.type;
        const id = `${idPrefix}-${b.id}`;
        const open = openId === b.id;
        const summary = blockSummary(b);
        const audience = (p: PartProps) => (
          <BlockPart title={t('Wer sieht den Block?')} summary={b.audience === 'members' ? t('Nur Mitglieder') : allLabel} {...p}>
            <div className="block-audience" role="radiogroup" aria-label={t('Zielgruppe des Blocks ({name})', { name: label })}>
              {(['all', 'members'] as const).map((a) => (
                <label key={a} className="toggle">
                  <input
                    type="radio"
                    name={`${id}-audience`}
                    checked={b.audience === a}
                    onChange={() => update(i, { ...b, audience: a })}
                  />{' '}
                  {a === 'all' ? allLabel : t('Nur Mitglieder')}
                </label>
              ))}
            </div>
          </BlockPart>
        );
        return (
          <div key={b.id} {...drag.itemProps(i, 'block-entry')}>
            <InsertBlock onInsert={(kind) => insert(i, kind)} slim />
            <div className={`block-item card${open ? ' is-open' : ''}`} onInvalidCapture={(e) => showInvalid(b.id, e)}>
              <div className="block-item-head">
                {!open && value.length > 1 && drag.handle(i, summary ? `${label}: ${summary}` : label)}
                <button
                  type="button"
                  className="block-item-toggle"
                  aria-expanded={open}
                  aria-controls={`${id}-body`}
                  onClick={() => toggle(b.id)}
                >
                  <span className="block-kind-icon">
                    <BlockIcon type={b.type} />
                  </span>
                  <span className="block-item-text">
                    <strong>{label}</strong>
                    {!open && summary && <span className="muted small">{summary}</span>}
                  </span>
                  {b.audience === 'members' && <span className="badge badge-level-guest">{t('nur Mitglieder')}</span>}
                  <span className="fold-arrow" aria-hidden="true">
                    ›
                  </span>
                </button>
              </div>
              <div id={`${id}-body`} className="block-item-body" hidden={!open}>
                {b.type === 'text' && renderText ? (
                  renderText({ value: b.html, onChange: (html) => update(i, { ...b, html }), id })
                ) : b.type === 'text' ? (
                  <Suspense fallback={<Loading shape="text" chunk />}>
                    <RichTextEditor value={b.html} onChange={(html) => update(i, { ...b, html })} label={t('Text')} id={id} />
                  </Suspense>
                ) : b.type === 'button' ? (
                  <ButtonFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'events' ? (
                  <EventsFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'news' ? (
                  <NewsFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'contacts' ? (
                  <ContactsFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'notice' ? (
                  <NoticeFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'divider' ? (
                  <DividerFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'schedule' ? (
                  <ScheduleFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'facts' ? (
                  <FactsFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'poll' ? (
                  <PollFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'album' ? (
                  <AlbumFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'document' ? (
                  <DocumentFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'sponsors' ? (
                  <SponsorsFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'map' ? (
                  <MapFields block={b} onChange={(c) => update(i, c)} />
                ) : b.type === 'image' ? (
                  <ImageFields block={b} onChange={(c) => update(i, c)} />
                ) : (
                  <CountdownFields block={b} onChange={(c) => update(i, c)} idPrefix={id} audience={audience} />
                )}
                {b.type !== 'countdown' && audience({ open: audienceOpen, onToggle: () => setAudienceOpen(!audienceOpen) })}
                <div className="block-item-actions">
                  <button
                    type="button"
                    className="btn btn-small btn-secondary"
                    disabled={i === 0}
                    onClick={() => onChange(moveBlock(value, i, -1))}
                    aria-label={t('{name} nach oben', { name: label })}
                  >
                    ↑
                  </button>
                  <button
                    type="button"
                    className="btn btn-small btn-secondary"
                    disabled={i === value.length - 1}
                    onClick={() => onChange(moveBlock(value, i, 1))}
                    aria-label={t('{name} nach unten', { name: label })}
                  >
                    ↓
                  </button>
                  <button
                    type="button"
                    className="btn btn-small btn-danger"
                    onClick={async () =>
                      (await confirmAsk(t('Block „{name}“ entfernen?', { name: label }))) && onChange(value.filter((_, j) => j !== i))
                    }
                  >
                    {t('Entfernen')}
                  </button>
                </div>
              </div>
            </div>
          </div>
        );
      })}
      <InsertBlock onInsert={(kind) => insert(value.length, kind)} />
    </div>
  );
}
