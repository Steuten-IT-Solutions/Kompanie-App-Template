import type { ReactNode } from 'react';

/** Linien der Symbole auf Knöpfen nur mit Symbol (24×24, Strich wie beim Herunterladen). */
const ICONS = {
  submit: <path d="M12 15V4M7 8.5l5-5 5 5M5 20h14" />,
  review: (
    <>
      <path d="M9 4h6v3H9z" />
      <path d="M8 5.5H6v15h12v-15h-2" />
      <path d="M9 13.5l2 2 4-4" />
    </>
  ),
  albumAdd: (
    <>
      <path d="M3 7a1.5 1.5 0 0 1 1.5-1.5h4.5l2 2h8.5A1.5 1.5 0 0 1 21 9v9.5a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 18.5z" />
      <path d="M12 10.5v6M9 13.5h6" />
    </>
  ),
  year: (
    <>
      <rect x="4" y="5.5" width="16" height="14.5" rx="1.5" />
      <path d="M4 10h16M8.5 3.5v4M15.5 3.5v4" />
    </>
  ),
  delete: <path d="M4 7h16M9.5 7V4.5h5V7M6.5 7l1 13h9l1-13M10.5 11v5.5M13.5 11v5.5" />,
  edit: <path d="M4 20h4.5L19.5 9 15 4.5 4 15.5zM13 6.5l4.5 4.5" />,
  selectAll: <path d="M2.5 12.5l4.5 4.5 9.5-9.5M12.5 16l1 1 9-9" />,
  move: (
    <>
      <path d="M3 7a1.5 1.5 0 0 1 1.5-1.5h4.5l2 2h8.5A1.5 1.5 0 0 1 21 9v9.5a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 18.5z" />
      <path d="M8.5 13.5h7M12.5 10.5l3 3-3 3" />
    </>
  ),
  intern: (
    <>
      <rect x="5" y="10.5" width="14" height="10" rx="1.5" />
      <path d="M8.5 10.5V7.5a3.5 3.5 0 0 1 7 0v3" />
    </>
  ),
  public: (
    <>
      <circle cx="12" cy="12" r="9" />
      <path d="M3 12h18M12 3c2.5 2.5 3.5 5.5 3.5 9s-1 6.5-3.5 9c-2.5-2.5-3.5-5.5-3.5-9s1-6.5 3.5-9z" />
    </>
  ),
  history: (
    <>
      <path d="M3.5 12a8.5 8.5 0 1 0 2.5-6L3.5 8.5" />
      <path d="M3.5 4v4.5H8M12 7.5V12l3 2" />
    </>
  ),
  view: (
    <>
      <path d="M2 12s3.5-6.5 10-6.5S22 12 22 12s-3.5 6.5-10 6.5S2 12 2 12z" />
      <circle cx="12" cy="12" r="3" />
    </>
  ),
  copy: (
    <>
      <rect x="9" y="9" width="11" height="11" rx="1.5" />
      <path d="M15 9V5.5A1.5 1.5 0 0 0 13.5 4h-8A1.5 1.5 0 0 0 4 5.5v8A1.5 1.5 0 0 0 5.5 15H9" />
    </>
  ),
  print: (
    <>
      <path d="M7 9V3.5h10V9M7 17H4.5A1.5 1.5 0 0 1 3 15.5v-5A1.5 1.5 0 0 1 4.5 9h15a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H17" />
      <path d="M7 14h10v6.5H7z" />
    </>
  ),
  download: <path d="M12 4v11M7 10.5l5 5 5-5M5 20h14" />,
  cover: (
    <>
      <rect x="3" y="4.5" width="18" height="15" rx="1.5" />
      <path d="M3 16.5l5-5 4 4 2.5-2.5 6.5 6.5" />
      <circle cx="15.5" cy="9" r="1.5" />
    </>
  ),
  /** Kacheln anordnen: Raster mit einer breiten Kachel */
  arrange: (
    <>
      <rect x="3.5" y="3.5" width="17" height="6.5" rx="1.5" />
      <rect x="3.5" y="14" width="6.5" height="6.5" rx="1.5" />
      <rect x="14" y="14" width="6.5" height="6.5" rx="1.5" />
    </>
  ),
  // Kettenglieder: Link auf einen Eintrag (Was ist neu)
  link: (
    <path d="M10 14a4.5 4.5 0 0 0 6.4 0l3.2-3.2a4.5 4.5 0 0 0-6.4-6.4L11.8 5.8M14 10a4.5 4.5 0 0 0-6.4 0l-3.2 3.2a4.5 4.5 0 0 0 6.4 6.4l1.4-1.4" />
  ),
  share: (
    <>
      <circle cx="18" cy="5.5" r="2.5" />
      <circle cx="6" cy="12" r="2.5" />
      <circle cx="18" cy="18.5" r="2.5" />
      <path d="M8.2 10.8l7.6-4.1M8.2 13.2l7.6 4.1" />
    </>
  ),
  /** In den eigenen Kalender übernehmen (Termine) */
  calendarAdd: (
    <>
      <rect x="4" y="5.5" width="16" height="14.5" rx="1.5" />
      <path d="M4 10h16M8.5 3.5v4M15.5 3.5v4M12 12.5v5M9.5 15h5" />
    </>
  ),
  /** Ort auf der Karte */
  place: (
    <>
      <path d="M12 21s-6.5-6.2-6.5-11.5a6.5 6.5 0 0 1 13 0C18.5 14.8 12 21 12 21z" />
      <circle cx="12" cy="9.5" r="2.3" />
    </>
  ),
  /** Personen, z. B. Rückmeldungen zu einem Termin */
  people: (
    <>
      <circle cx="9" cy="8" r="3.2" />
      <path d="M3 19.5c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5" />
      <path d="M15.5 5.2a3 3 0 0 1 0 5.6M17.5 14.3c2 .6 3.5 2.4 3.5 5.2" />
    </>
  ),
  /** Weitere Informationen (Link) */
  info: (
    <>
      <circle cx="12" cy="12" r="9" />
      <path d="M12 11v5.5M12 7.5v.5" />
    </>
  ),
} satisfies Record<string, ReactNode>;

export type IconName = keyof typeof ICONS;

export function Icon({ name }: { name: IconName }) {
  return (
    <svg
      viewBox="0 0 24 24"
      width="20"
      height="20"
      aria-hidden="true"
      fill="none"
      stroke="currentColor"
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      {ICONS[name]}
    </svg>
  );
}

/**
 * Runder Knopf nur mit Symbol: label ist der Name für Screenreader und der Tooltip (title) am Rechner. variant wie bei
 * .btn (secondary, danger), lb für die dunkle Leiste der Großansicht der Galerie. Nur für Aktionen mit eindeutigem
 * Symbol (Bearbeiten, Löschen, Verlauf, Ansehen, Kopieren, Drucken); sonst bleibt der Knopf mit Text.
 */
export function IconButton({
  icon,
  label,
  variant = 'secondary',
  className,
  disabled,
  expanded,
  onClick,
}: {
  icon: IconName;
  label: string;
  variant?: 'secondary' | 'danger' | 'lb' | 'lb-danger';
  className?: string;
  disabled?: boolean;
  /** Für Knöpfe, die etwas auf- und zuklappen (z. B. Verlauf) */
  expanded?: boolean;
  onClick: () => void;
}) {
  return (
    <button
      type="button"
      className={`icon-btn icon-btn-${variant}${className ? ` ${className}` : ''}`}
      aria-label={label}
      title={label}
      aria-expanded={expanded}
      disabled={disabled}
      onClick={onClick}
    >
      <Icon name={icon} />
    </button>
  );
}
