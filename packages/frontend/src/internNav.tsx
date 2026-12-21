import { AdminIcon } from './adminNav';
import { targetIcon } from './navigation';
import { config } from './api';
import { goBack, navigate } from './router';
import { tileCount } from './tileCount';
import { TileArrange, TileGrid } from './tiles';
import { Caps } from './ui';

/** Bereich eines Untermenüs: eigene Ansicht (#/<id>). */
export type InternTab = { id: string; label: string };

/** Startseite eines Untermenüs („Intern“ mit dem Recht view_intern oder eines aus Einstellungen → Navigation, Issue #277):
 * je Bereich, den die Person sieht, ein Knopf mit Symbol wie in der Verwaltung, in der persönlichen Anordnung (page:
 * intern oder menue/<n>). */
export function InternMenu({ tabs, label = 'Intern', page = 'intern' }: { tabs: InternTab[]; label?: string; page?: string }) {
  return (
    <nav aria-label={label}>
      <TileArrange pages={[page]}>
        <TileGrid
          page={page}
          className="admin-tiles"
          tiles={tabs.map((t) => {
            // Zahl im Kreis wie in der Verwaltung: Listen zum Ausfüllen, in denen für die Person noch etwas offen ist
            const badge = tileCount(t.id, { listsOpen: config?.listsToFill?.open, workDutiesMine: config?.workDuties?.mine });
            return {
              id: t.id,
              label: t.label,
              node: (
                <button type="button" className="card admin-tile" title={badge?.title} onClick={() => navigate(t.id)}>
                  <AdminIcon id={targetIcon(t.id)} />
                  <span className="tile-label">
                    <Caps text={t.label} />
                  </span>
                  {badge && (
                    <span className="count-badges" aria-hidden="true">
                      <span className="count-badge">{badge.text}</span>
                    </span>
                  )}
                </button>
              ),
            };
          })}
        />
      </TileArrange>
    </nav>
  );
}

/** Zurück zur Startseite des Untermenüs (to: „intern“ oder „menue/<n>“). */
export function MenuBack({ to, label }: { to: string; label: string }) {
  return (
    <button type="button" className="btn btn-link back" onClick={() => goBack(to)}>
      ‹ {label}
    </button>
  );
}
