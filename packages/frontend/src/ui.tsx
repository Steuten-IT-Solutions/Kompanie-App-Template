import {
  Component,
  Fragment,
  lazy,
  useCallback,
  useEffect,
  useId,
  useMemo,
  useRef,
  useState,
  type ComponentType,
  type InputHTMLAttributes,
  type ReactNode,
  type Ref,
} from 'react';
import { createPortal } from 'react-dom';
import { useBackClose } from './backClose';
import { setUnsaved } from './unsaved';
import type { MemberSummary, PersonName } from './api';
import { cacheKey as keyOf, DATA_UPDATED, dataCache, pendingPrefetch, takeFresh } from './dataCache';
import { t, tc, tn } from './i18n';
import { noteError } from './lastError';
import { caps } from './sharpS';
import { emailProblem, emailSuggestion, normalizeEmail, tidyEmail } from './email';
import { linkProblem, normalizeLink, tidyLink } from './link';
import { composePhone, COUNTRIES, normalizePhone, OTHER, phoneHint, phoneProblem, splitPhone, tidyPhone } from './phone';
import {
  ADDRESS_COUNTRIES,
  addressHints,
  addressProblems,
  CITY_MAX,
  COUNTRY_NAME_MAX,
  HOUSE_NUMBER_MAX,
  normalizeAddress,
  OTHER_COUNTRY,
  STREET_MAX,
  type Address,
  type AddressField,
} from './address';

/**
 * Name in einer antippbaren Zeile (`.row.clickable` mit onClick) als Knopf, damit man sie auch mit der Tastatur und dem
 * Screenreader öffnen kann. Ein eigenes onClick braucht er nicht: Der Klick, auch per Eingabetaste, geht an die Zeile.
 */
export function RowOpen({ children }: { children: ReactNode }) {
  return (
    <button type="button" className="row-open">
      {children}
    </button>
  );
}

/**
 * Lädt Daten asynchron; reload() lädt neu.
 * Mit `key` zeigt die Ansicht beim nächsten Öffnen sofort die zuletzt geladenen Daten und
 * aktualisiert sie im Hintergrund (z. B. beim Wechsel zwischen den Tabs; siehe dataCache.ts).
 * `revision` zählt hoch, wenn die frischen Daten anders sind als die sofort gezeigten aus dem Speicher: Formulare, die
 * ihre Felder einmal aus den Daten übernehmen, damit als `key` neu aufbauen.
 * Gab es während des Ladens eine eigene Änderung, ist die Antwort vielleicht veraltet und überschriebe den gespeicherten
 * Stand (setData): Dann einmal neu laden. Kam inzwischen noch eine Änderung samt gespeichertem Stand dazu, gilt dieser,
 * nicht die ältere Antwort (sonst spränge z. B. eine eben umsortierte Liste zurück).
 * Vorabladen (prefetch.ts, Issue #104): Läuft dafür schon eine Anfrage, wartet die Ansicht auf sie; kam die Antwort gerade
 * erst (dataCache.takeFresh), fragt sie nicht gleich noch einmal.
 */
export function useAsync<T>(fn: () => Promise<T>, deps: unknown[] = [], key?: string) {
  const cacheKey = key === undefined ? null : keyOf(key, deps);
  const cached = () => (cacheKey !== null && dataCache.has(cacheKey) ? dataCache.get<T>(cacheKey) : null);
  const [data, setDataState] = useState<T | null>(cached);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [tick, setTick] = useState(0);
  const [revision, setRevision] = useState(0);
  /** Zählt die mit setData übernommenen Stände. */
  const saved = useRef(0);

  const setData = useCallback(
    (d: T | null) => {
      if (d !== null) saved.current++;
      if (cacheKey !== null && d !== null) dataCache.set(cacheKey, d);
      setDataState(d);
    },
    [cacheKey],
  );

  useEffect(() => {
    let alive = true;
    setLoading(true);
    const hit = cached();
    if (hit !== null) setDataState(hit);
    if (hit !== null && tick === 0 && takeFresh(cacheKey!)) {
      setError(null);
      setLoading(false);
      return;
    }
    const load = (retry: boolean) => {
      const since = dataCache.generation();
      const savedBefore = saved.current;
      const running = retry && hit === null && cacheKey !== null ? pendingPrefetch(cacheKey) : undefined;
      // Schlug das Vorabladen fehl, fragt die Ansicht selbst (und meldet den Fehler, wenn er bleibt).
      (running ? (running as Promise<T>).catch(() => fn()) : fn())
        .then((d) => {
          const changed = since !== dataCache.generation();
          if (alive && retry && changed) return load(false);
          if (alive && changed && savedBefore !== saved.current) {
            setError(null);
            setLoading(false);
          } else if (alive) {
            if (hit !== null && JSON.stringify(hit) !== JSON.stringify(d)) setRevision((r) => r + 1);
            setDataState(d);
            setError(null);
            setLoading(false);
          }
          // Auch wenn die Ansicht schon geschlossen ist: Beim nächsten Öffnen sind die Daten dann aktuell.
          if (cacheKey !== null && d !== null) dataCache.set(cacheKey, d, since);
        })
        .catch((e: Error) => {
          if (alive) {
            setError(e.message);
            setLoading(false);
          }
        });
    };
    load(true);
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [...deps, tick]);

  const reload = useCallback(() => setTick((n) => n + 1), []);
  // Der Service Worker hat im Hintergrund neue Daten geholt (Issue #108): neu laden, die Antwort kommt dann aus seinem
  // Speicher.
  useEffect(() => {
    window.addEventListener(DATA_UPDATED, reload);
    return () => window.removeEventListener(DATA_UPDATED, reload);
  }, [reload]);
  return { data, error, loading, reload, setData, revision };
}

/**
 * Für Ansichten, deren Eingaben keine Formularfelder sind (z. B. Knöpfe zum Abhaken): Solange dirty, fragt die App vor
 * dem Verlassen nach (unsaved.ts). Formulare mit Feldern erkennt die App von selbst.
 */
export function useUnsaved(dirty: boolean): void {
  const token = useRef(Symbol('unsaved'));
  useEffect(() => {
    const own = token.current;
    setUnsaved(own, dirty);
    return () => setUnsaved(own, false);
  }, [dirty]);
}

// Lädt …, mit dem Gerüst der Seite, sobald die App es kennt (skeleton.tsx)
export { Loading } from './skeleton';

export function ErrorBox({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <div className="error" role="alert">
      <p>{message}</p>
      {onRetry && (
        <button className="btn btn-secondary" onClick={onRetry}>
          {t('Erneut versuchen')}
        </button>
      )}
    </div>
  );
}

/**
 * Übersetzter Satz mit Elementen an Platzhaltern, z. B. ein Wort fett:
 * `rich(t('Wird {only} angezeigt.'), { only: <strong>{t('nur jetzt')}</strong> })`. t() lässt Platzhalter ohne Wert stehen;
 * rich() setzt an ihre Stelle die Elemente, damit die Wortstellung jeder Sprache erhalten bleibt.
 */
export function rich(text: string, nodes: Readonly<Record<string, ReactNode>>): ReactNode {
  const parts = text.split(/\{(\w+)\}/);
  return parts.map((part, i) => <Fragment key={i}>{i % 2 === 1 ? (part in nodes ? nodes[part] : `{${part}}`) : part}</Fragment>);
}

/** Übersetzter Satz mit Hervorhebungen: <b>…</b> im Text wird fett (die Wortstellung bleibt der Übersetzung überlassen). */
export function bold(text: string): ReactNode {
  return text.split(/<b>(.*?)<\/b>/).map((part, i) => (i % 2 === 1 ? <strong key={i}>{part}</strong> : part));
}

export function Empty({ children }: { children: ReactNode }) {
  return <p className="empty">{children}</p>;
}

/** Zeile mit einem Datum der Person; mit onOpen antippbar (öffnet, wo es sich ändern lässt). */
export function DateRow({ label, onOpen, children }: { label: string; onOpen?: () => void; children: ReactNode }) {
  const content = (
    <>
      <span className="member-date-label">{label}</span>
      <span className={`member-date-value${children ? '' : ' muted'}`}>{children ?? t('Nicht eingetragen')}</span>
      {onOpen && (
        <span className="chevron" aria-hidden="true">
          ›
        </span>
      )}
    </>
  );
  return (
    <li>
      {onOpen ? (
        <button type="button" className="member-date" onClick={onOpen}>
          {content}
        </button>
      ) : (
        <div className="member-date">{content}</div>
      )}
    </li>
  );
}

/** Kennzahl als Kachel; mit onClick ein Knopf (z. B. öffnet er ein Fenster zum Bearbeiten). */
export function StatCard({
  label,
  value,
  tone,
  onClick,
  action,
}: {
  label: string;
  value: string;
  tone?: 'good' | 'warn' | 'neutral';
  onClick?: () => void;
  /** Hinweis auf der Kachel mit onClick, z. B. „Alle offenen ansehen“ */
  action?: string;
}) {
  const className = `stat stat-${tone ?? 'neutral'}`;
  if (onClick) {
    return (
      <button type="button" className={`${className} stat-button`} onClick={onClick}>
        <span className="stat-value">{value}</span>
        <span className="stat-label">{label}</span>
        {action && <span className="stat-action">{action} ›</span>}
      </button>
    );
  }
  return (
    <div className={className}>
      <div className="stat-value">{value}</div>
      <div className="stat-label">{label}</div>
    </div>
  );
}

/**
 * Name oder Inhalt (Rolle, Bereich, Seite, Kategorie) auf einer Schaltfläche oder in einer Feldbeschriftung, die in
 * Großbuchstaben erscheint: „ß“ als „ẞ“ (sonst „SPIESS“). Feste Wörter der Oberfläche korrigiert der Beobachter in
 * sharpS.ts dort absichtlich nicht; Namen müssen deshalb hier durch. Screenreader und Tests lesen weiter den Text mit
 * „ß“ (versteckt daneben), der Name des Feldes oder der Schaltfläche bleibt also gleich.
 */
export function Caps({ text }: { text: string }) {
  if (!text.includes('ß')) return <>{text}</>;
  return (
    <>
      <span aria-hidden="true">{caps(text)}</span>
      <span className="visually-hidden">{text}</span>
    </>
  );
}

/**
 * Einklappbarer Abschnitt: Kopf in der Optik von .section-title mit Pfeil „›“, der beim Aufklappen nach unten zeigt.
 * Für Dokument-Kategorien und „Konto und Rolle“ in den Mitgliedsdetails, damit alle gleich aussehen.
 */
export function FoldSection({
  id,
  title,
  open,
  onToggle,
  className,
  children,
}: {
  id: string;
  title: ReactNode;
  open: boolean;
  onToggle: () => void;
  className?: string;
  children: ReactNode;
}) {
  const bodyId = `${id}-body`;
  return (
    <section id={id} className={className ? `fold ${className}` : 'fold'}>
      <h3 className="section-title fold-title">
        <button type="button" className="fold-toggle" aria-expanded={open} aria-controls={bodyId} onClick={onToggle}>
          {typeof title === 'string' ? <Caps text={title} /> : title}
          <span className="fold-arrow" aria-hidden="true">
            ›
          </span>
        </button>
      </h3>
      <div id={bodyId} className="fold-body" hidden={!open}>
        {children}
      </div>
    </section>
  );
}

/**
 * Fenster über der Seite (auf dem Handy von unten, am Computer mittig) mit Überschrift und ✕. Schließen mit ✕, Escape
 * oder Tippen daneben. Im body, damit Wischen auf der Seite darunter nicht greift (swipe.ts) und nichts die Optik erbt.
 */
export function Sheet({
  title,
  onClose,
  children,
  top = false,
  routed = false,
}: {
  title: string;
  onClose: () => void;
  children: ReactNode;
  /** Über allem anderen, auch über der vergrößerten Bildansicht (Rückfragen, ask.tsx). */
  top?: boolean;
  /** Das Fenster hat eine eigene Adresse (z. B. …/mitglied/12/punkte): „Zurück“ schließt es schon über den Router. */
  routed?: boolean;
}) {
  const closeRef = useRef<HTMLButtonElement>(null);
  const backdropRef = useRef<HTMLDivElement>(null);
  // Aktuelles onClose ohne neuen Effekt: Sonst sprang der Fokus bei jedem Neuzeichnen (z. B. Tippen) auf „Schließen“.
  const onCloseRef = useRef(onClose);
  onCloseRef.current = onClose;
  // „Zurück“ (Taste, Geste des Geräts) schließt das Fenster statt die Seite zu verlassen (backClose.ts).
  useBackClose(!routed, () => onCloseRef.current());
  useEffect(() => {
    closeRef.current?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape') return;
      // Liegen zwei Fenster übereinander (z. B. eine Rückfrage aus einem Fenster heraus), schließt Esc nur das obere.
      const all = document.querySelectorAll('.sheet-backdrop, .lightbox');
      if (all[all.length - 1] === backdropRef.current) onCloseRef.current();
    };
    document.addEventListener('keydown', onKey);
    const overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    // Waagerecht wischen im Fenster ist keine Zurück-Geste des Browsers (die schlösse es und blätterte im Verlauf).
    const root = document.documentElement.style;
    const overscroll = root.overscrollBehaviorX;
    root.overscrollBehaviorX = 'none';
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.style.overflow = overflow;
      root.overscrollBehaviorX = overscroll;
    };
  }, []);
  return createPortal(
    <div
      ref={backdropRef}
      className={top ? 'sheet-backdrop sheet-top' : 'sheet-backdrop'}
      onClick={(e) => e.target === e.currentTarget && onClose()}
    >
      <div className="sheet" role="dialog" aria-modal="true" aria-label={title}>
        <div className="sheet-head">
          <h2 className="sheet-title">{title}</h2>
          <button ref={closeRef} type="button" className="sheet-close" onClick={onClose} aria-label={t('Schließen')}>
            ✕
          </button>
        </div>
        <div className="sheet-body">{children}</div>
      </div>
    </div>,
    document.body,
  );
}

/** Mehrfachauswahl von Mitgliedern mit Suche. */
export function MemberPicker<M extends { id: number; name: string } = MemberSummary>({
  members,
  selected,
  onChange,
  note,
}: {
  members: M[];
  selected: number[];
  onChange: (ids: number[]) => void;
  /** kurzer Zusatz hinter dem Namen, z. B. der Punktefaktor „×0,5“ */
  note?: (m: M) => string | null;
}) {
  const [query, setQuery] = useState('');
  const filtered = useMemo(() => members.filter((m) => m.name.toLowerCase().includes(query.trim().toLowerCase())), [members, query]);
  const toggle = (id: number) => onChange(selected.includes(id) ? selected.filter((x) => x !== id) : [...selected, id]);
  const allFilteredSelected = filtered.length > 0 && filtered.every((m) => selected.includes(m.id));
  const toggleAll = () => {
    const ids = filtered.map((m) => m.id);
    onChange(allFilteredSelected ? selected.filter((id) => !ids.includes(id)) : Array.from(new Set([...selected, ...ids])));
  };

  return (
    <div className="picker">
      <div className="picker-head">
        <input
          type="search"
          placeholder={t('Mitglied suchen …')}
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          aria-label={t('Mitglied suchen')}
        />
        <button type="button" className="btn btn-link" onClick={toggleAll}>
          {allFilteredSelected ? t('Keine') : t('Alle')}
        </button>
      </div>
      <ul className="picker-list">
        {filtered.map((m) => (
          <li key={m.id}>
            <label>
              <input type="checkbox" checked={selected.includes(m.id)} onChange={() => toggle(m.id)} />
              <span>{m.name}</span>
              {note?.(m) && <span className="badge badge-role">{note(m)}</span>}
            </label>
          </li>
        ))}
        {filtered.length === 0 && <li className="muted">{t('Niemand gefunden.')}</li>}
      </ul>
      <div className="picker-count">{t('{count} ausgewählt', { count: selected.length })}</div>
    </div>
  );
}

/**
 * Fängt Fehler beim Anzeigen einer Ansicht ab: Statt einer leeren Seite erscheint ein Hinweis,
 * Kopfzeile und Navigation bleiben bedienbar. Mit key={Ansicht} setzt ein Wechsel ihn zurück.
 */
export class ErrorBoundary extends Component<{ children: ReactNode }, { failed: boolean }> {
  state = { failed: false };

  static getDerivedStateFromError() {
    return { failed: true };
  }

  componentDidCatch(error: unknown) {
    console.error(error);
    noteError(error instanceof Error ? error.message : 'Diese Ansicht konnte nicht angezeigt werden.');
  }

  render() {
    return this.state.failed ? (
      <ErrorBox message={t('Diese Ansicht konnte nicht angezeigt werden.')} onRetry={() => this.setState({ failed: false })} />
    ) : (
      this.props.children
    );
  }
}

const CHUNK_RELOAD = 'kompanie-chunk-reload';
/** Höchstens ein Neuladen je Minute: schützt vor einer Schleife, wenn ein Teil dauerhaft fehlt. */
const CHUNK_RELOAD_PAUSE_MS = 60_000;

/**
 * Ein Programmteil ließ sich nicht laden. Nach einem Update fehlen die Teile der alten Version: Dann einmal neu laden
 * und die aktuelle Version holen. true, wenn die Seite neu lädt.
 */
export function reloadAfterChunkError(): boolean {
  if (!navigator.onLine) return false;
  try {
    const last = Number(sessionStorage.getItem(CHUNK_RELOAD) ?? 0);
    if (Date.now() - last < CHUNK_RELOAD_PAUSE_MS) return false;
    sessionStorage.setItem(CHUNK_RELOAD, String(Date.now()));
  } catch {
    // Ohne sessionStorage ließe sich eine Schleife nicht erkennen: lieber die Meldung zeigen.
    return false;
  }
  window.location.reload();
  return true;
}

/**
 * Selten gebrauchte Ansicht erst bei Bedarf laden (kleinerer App-Start).
 * Fehlt ein Programmteil (z. B. nach einem Update), lädt die App einmal neu (reloadAfterChunkError). Schlägt es danach
 * wieder fehl (z. B. offline ohne gespeicherte Fassung), zeigt die ErrorBoundary eine Meldung.
 * preload() lädt den Teil schon vorher (Issue #104, z. B. beim Antippen eines Tabs). Ist er schon da, erscheint die
 * Ansicht ohne Umweg über „Lädt …“: React übernimmt ein sofort erfülltes then synchron.
 */
export function lazyView<T extends ComponentType<any>>(load: () => Promise<{ default: T }>) {
  let loaded: { default: T } | undefined;
  let running: Promise<{ default: T }> | undefined;
  const get = () =>
    (running ??= load().then(
      (m) => (loaded = m),
      (err: unknown) => {
        running = undefined;
        throw err;
      },
    ));
  const view = lazy(() =>
    loaded
      ? ({ then: (resolve: (m: { default: T }) => void) => resolve(loaded!) } as Promise<{ default: T }>)
      : get().catch((err: unknown) => {
          if (reloadAfterChunkError()) return new Promise<never>(() => undefined);
          throw err;
        }),
  );
  return Object.assign(view, { preload: () => void get().catch(() => undefined) });
}

/**
 * Vor- und Nachname nebeneinander; nur der Vorname ist Pflicht (z. B. Funktionskonten ohne Nachnamen). required=false,
 * wo leere Zeilen übersprungen werden (mehrere anlegen).
 */
export function NameFields({
  value,
  onChange,
  required = true,
}: {
  value: PersonName;
  onChange: (v: PersonName) => void;
  required?: boolean;
}) {
  return (
    <div className="field-row">
      <label className="field">
        <span>{t('Vorname')}</span>
        <input
          type="text"
          autoComplete="off"
          value={value.first_name}
          onChange={(e) => onChange({ ...value, first_name: e.target.value })}
          required={required}
        />
      </label>
      <label className="field">
        <span>{t('Nachname')}</span>
        <input type="text" autoComplete="off" value={value.last_name} onChange={(e) => onChange({ ...value, last_name: e.target.value })} />
      </label>
    </div>
  );
}

export const emptyName = (): PersonName => ({ first_name: '', last_name: '' });

/** Für die API: ohne Leerzeichen am Rand. */
export const trimName = (n: PersonName): PersonName => ({ first_name: n.first_name.trim(), last_name: n.last_name.trim() });

type ContactFieldProps = {
  value: string;
  onChange: (v: string) => void;
  label?: string;
  /** „off“ für Angaben anderer Personen, „email“/„tel“ für die eigenen */
  autoComplete?: string;
  placeholder?: string;
  className?: string;
  disabled?: boolean;
};

/**
 * E-Mail-Feld mit E-Mail-Tastatur (@ und Punkt direkt), ohne Großschreibung und Autokorrektur. Glättet beim Tippen und
 * beim Verlassen (email.ts), zeigt danach, was nicht stimmt, und schlägt vertippte Anbieter vor. Eine ungültige Adresse
 * hält das Formular an; beim Speichern trotzdem normalizeEmail() verwenden, falls das Feld nicht verlassen wurde.
 */
export function EmailField({ label = t('E-Mail (optional)'), ...props }: ContactFieldProps) {
  const suggestion = emailProblem(props.value) ? null : emailSuggestion(props.value);
  return (
    <ContactField
      {...props}
      label={label}
      type="email"
      tidy={tidyEmail}
      normalize={normalizeEmail}
      problem={emailProblem}
      note={
        suggestion && (
          <p className="field-note muted">
            {rich(t('Meintest du {suggestion}?'), {
              suggestion: (
                <button type="button" className="btn btn-link inline-link" onClick={() => props.onChange(suggestion)}>
                  {suggestion}
                </button>
              ),
            })}
          </p>
        )
      }
    />
  );
}

/**
 * Webadresse für einen Link nach außen (link.ts): Tastatur mit / und .com, ohne Großschreibung und Autokorrektur. Ohne
 * Schema wird beim Verlassen https:// ergänzt, danach steht am Feld, was nicht stimmt; eine ungültige Adresse hält das
 * Formular an. Kein type="url", sonst lehnt der Browser „beispiel.de“ mit eigener Meldung ab. Beim Speichern trotzdem
 * normalizeLink() verwenden, falls das Feld nicht verlassen wurde.
 */
export function LinkField({ placeholder = t('beispiel.de'), ...props }: ContactFieldProps & { label: string }) {
  return (
    <ContactField
      {...props}
      placeholder={placeholder}
      type="text"
      inputMode="url"
      tidy={tidyLink}
      normalize={normalizeLink}
      problem={linkProblem}
    />
  );
}

/**
 * Handynummer: Ländervorwahl aus einer Auswahl, daneben die Nummer mit Telefontastatur, wie man sie gewohnt ist
 * (0171 1234567). value ist die ganze Nummer, international geschrieben (phone.ts, z. B. +49 171 1234567). Eine
 * internationale Nummer im Feld (+31 …, 0031 …) stellt beim Verlassen die Auswahl um.
 */
export function PhoneField({
  value,
  onChange,
  label = t('Handynummer (optional)'),
  autoComplete = 'off',
  placeholder = t('z. B. 0171 1234567'),
  disabled,
}: ContactFieldProps) {
  const ref = useRef<HTMLInputElement>(null);
  const labelId = useId();
  // from: die Nummer, aus der Auswahl und Feld stammen (zuletzt gemeldet oder zerlegt)
  const [{ code, national, from }, setParts] = useState(() => ({ ...splitPhone(value), from: value }));
  const [left, setLeft] = useState(false);
  // Von außen geändert (z. B. zurückgesetzt): neu zerlegen.
  if (value !== from) setParts({ ...splitPhone(value), from: value });
  // Ältere Einträge ohne Ländervorwahl gelten mit der Auswahl.
  const full = normalizePhone(value);
  const problem = phoneProblem(full);
  const hint = left ? phoneHint(full) : null;
  useEffect(() => ref.current?.setCustomValidity(problem ?? ''), [problem]);
  const change = (c: string, n: string) => {
    const v = composePhone(c, n);
    setParts({ code: c, national: n, from: v });
    onChange(v);
  };
  const known = COUNTRIES.some((c) => c.code === code);
  return (
    <div className="field">
      <span className="field-label" id={labelId}>
        {label}
      </span>
      <div className="phone-row">
        <select
          aria-label={t('Ländervorwahl')}
          value={known ? code : OTHER}
          disabled={disabled}
          onChange={(e) => change(e.target.value, national)}
        >
          {COUNTRIES.map((c) => (
            <option key={c.code} value={c.code} title={c.name} aria-label={`${c.name} +${c.code}`}>
              {c.flag} +{c.code}
            </option>
          ))}
          <option value={OTHER} aria-label={t('anderes Land')}>
            🌐 {t('andere')}
          </option>
        </select>
        <input
          ref={ref}
          type="tel"
          inputMode="tel"
          aria-labelledby={labelId}
          autoComplete={autoComplete === 'tel' ? 'tel-national' : autoComplete}
          placeholder={code === OTHER ? t('z. B. +1 212 5550100') : placeholder}
          value={national}
          disabled={disabled}
          aria-invalid={left && problem !== null}
          onChange={(e) => change(code, tidyPhone(e.target.value))}
          onBlur={() => {
            setLeft(true);
            setParts({ ...splitPhone(full), from: full });
            if (full !== value) onChange(full);
          }}
        />
      </div>
      {left && problem ? <p className="field-note form-error">{problem}</p> : hint && <p className="field-note muted">{hint}</p>}
    </div>
  );
}

/**
 * Postanschrift: Land (dieselben wie bei der Ländervorwahl), Straße und Hausnummer, Zusatz, PLZ und Ort. Beim Verlassen
 * eines Felds wird geglättet (address.ts: PLZ wie im Land üblich, Hausnummer aus der Straße in ihr Feld), danach stehen
 * Fehler und Hinweise am Feld; Fehler halten das Formular an (setCustomValidity). Alles leer heißt keine Adresse.
 * own: die eigene Adresse (das Handy darf vorschlagen), sonst ohne Autofill.
 */
export function AddressFields({
  value,
  onChange,
  label = t('Adresse (optional)'),
  own = false,
  disabled,
}: {
  value: Address;
  onChange: (a: Address) => void;
  label?: string;
  own?: boolean;
  disabled?: boolean;
}) {
  const [left, setLeft] = useState<Partial<Record<AddressField, boolean>>>({});
  const problems = addressProblems(value);
  const hints = addressHints(value);
  const refs = useRef<Partial<Record<AddressField, HTMLInputElement | null>>>({});
  useEffect(() => {
    for (const f of Object.keys(refs.current) as AddressField[]) refs.current[f]?.setCustomValidity(problems[f] ?? '');
  });
  const ac = (token: string) => (own ? token : 'off');
  const set = (patch: Partial<Address>) => onChange({ ...value, ...patch });
  const leave = (f: AddressField) => {
    setLeft((l) => ({ ...l, [f]: true }));
    const n = normalizeAddress(value);
    if (JSON.stringify(n) !== JSON.stringify(value)) onChange(n);
  };
  const note = (f: AddressField) =>
    left[f] && problems[f] ? (
      <p className="field-note form-error">{problems[f]}</p>
    ) : left[f] && hints[f] ? (
      <p className="field-note muted">{hints[f]}</p>
    ) : null;
  const input = (f: AddressField, text: string, extra: { autoComplete: string; maxLength: number; inputMode?: 'text' | 'numeric' }) => (
    <label className={`field address-${f.replace('_', '-')}`}>
      <span>{text}</span>
      <input
        ref={(el) => {
          refs.current[f] = el;
        }}
        type="text"
        autoComplete={extra.autoComplete}
        inputMode={extra.inputMode}
        maxLength={extra.maxLength}
        value={value[f]}
        disabled={disabled}
        aria-invalid={!!left[f] && !!problems[f]}
        onChange={(e) => set({ [f]: e.target.value })}
        onBlur={() => leave(f)}
      />
      {note(f)}
    </label>
  );
  const country = ADDRESS_COUNTRIES.find((c) => c.code === value.country);
  return (
    <fieldset className="fieldset address-fields">
      <legend>{label}</legend>
      <label className="field">
        <span>{t('Land')}</span>
        <select
          autoComplete={ac('country')}
          value={country ? value.country : OTHER_COUNTRY}
          disabled={disabled}
          onChange={(e) => onChange(normalizeAddress({ ...value, country: e.target.value }))}
        >
          {ADDRESS_COUNTRIES.map((c) => (
            <option key={c.code} value={c.code}>
              {c.flag} {c.name}
            </option>
          ))}
          <option value={OTHER_COUNTRY}>🌐 {t('anderes Land')}</option>
        </select>
      </label>
      {!country && input('country_name', t('Name des Landes'), { autoComplete: ac('country-name'), maxLength: COUNTRY_NAME_MAX })}
      <div className="address-row">
        {input('street', t('Straße'), { autoComplete: ac('address-line1'), maxLength: STREET_MAX })}
        {input('house_number', t('Nr.'), { autoComplete: 'off', maxLength: HOUSE_NUMBER_MAX })}
      </div>
      {input('extra', t('Adresszusatz (optional)'), { autoComplete: ac('address-line2'), maxLength: STREET_MAX })}
      <div className="address-row">
        {input('postal_code', t('PLZ'), {
          autoComplete: ac('postal-code'),
          maxLength: 12,
          inputMode: country && /^\d/.test(country.example) && country.code !== 'NL' && country.code !== 'GB' ? 'numeric' : 'text',
        })}
        {input('city', tc('Adresse', 'Ort'), { autoComplete: ac('address-level2'), maxLength: CITY_MAX })}
      </div>
    </fieldset>
  );
}

/** Glätten beim Tippen und Verlassen, Fehler nach dem Verlassen, Sperre über setCustomValidity. */
function ContactField({
  value,
  onChange,
  label,
  autoComplete = 'off',
  placeholder,
  className,
  disabled,
  type,
  inputMode = type,
  tidy,
  normalize,
  problem: check,
  note,
}: ContactFieldProps & {
  type: 'email' | 'text';
  inputMode?: 'email' | 'url' | 'text';
  tidy: (s: string) => string;
  normalize: (s: string) => string;
  problem: (s: string) => string | null;
  note?: ReactNode;
}) {
  const ref = useRef<HTMLInputElement>(null);
  const [left, setLeft] = useState(false);
  const problem = check(value);
  useEffect(() => ref.current?.setCustomValidity(problem ?? ''), [problem]);
  return (
    <div className="field">
      <label className="field">
        <span>{label}</span>
        <input
          ref={ref}
          type={type}
          inputMode={inputMode}
          autoComplete={autoComplete}
          autoCapitalize="none"
          autoCorrect="off"
          spellCheck={false}
          placeholder={placeholder}
          className={className}
          value={value}
          disabled={disabled}
          aria-invalid={left && problem !== null}
          onChange={(e) => onChange(tidy(e.target.value))}
          onBlur={() => {
            setLeft(true);
            const n = normalize(value);
            if (n !== value) onChange(n);
          }}
        />
      </label>
      {left && problem ? <p className="field-note form-error">{problem}</p> : note}
    </div>
  );
}

/**
 * Datei-Auswahl mit eigenem Knopf „Datei auswählen“ und dem Namen der gewählten Datei. Das eingebaute Feld des Browsers
 * beschriftet sich in der Sprache des Browsers („Choose File“) und sieht je Gerät anders aus; es bleibt hier unsichtbar
 * und erledigt nur die Auswahl (auch `required`, `accept`, `multiple`).
 */
export function FileInput({
  inputRef,
  ...props
}: Omit<InputHTMLAttributes<HTMLInputElement>, 'type' | 'className'> & { inputRef?: Ref<HTMLInputElement> }) {
  const own = useRef<HTMLInputElement | null>(null);
  const [, changed] = useState(0);
  // Aus dem Feld selbst gelesen: Leert die Ansicht es (value = ''), zeigt die nächste Darstellung wieder „Keine Datei“.
  const names = Array.from(own.current?.files ?? []).map((f) => f.name);
  const setRef = (el: HTMLInputElement | null) => {
    own.current = el;
    if (typeof inputRef === 'function') inputRef(el);
    else if (inputRef) (inputRef as { current: HTMLInputElement | null }).current = el;
  };
  return (
    <span className="file-input">
      <input
        {...props}
        ref={setRef}
        type="file"
        className="visually-hidden"
        tabIndex={-1}
        onChange={(e) => {
          changed((n) => n + 1);
          props.onChange?.(e);
        }}
      />
      <button type="button" className="btn btn-secondary btn-small" disabled={props.disabled} onClick={() => own.current?.click()}>
        {props.multiple ? t('Dateien auswählen') : t('Datei auswählen')}
      </button>
      <span className="file-input-name">
        {names.length === 0
          ? props.multiple
            ? t('Keine Dateien ausgewählt')
            : t('Keine Datei ausgewählt')
          : names.length === 1
            ? names[0]
            : tn('{count} Datei ausgewählt', '{count} Dateien ausgewählt', names.length)}
      </span>
    </span>
  );
}
