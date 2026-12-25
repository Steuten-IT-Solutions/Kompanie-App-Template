import { useMemo, useState } from 'react';
import { api, can, config, roleInfo, type Level } from '../../api';
import { formatEuro, formatYearOrDate, groupCounts as countLabels } from '../../format';
import { navigate, useEntryState } from '../../router';
import { Empty, ErrorBox, Loading, useAsync, RowOpen } from '../../ui';
import { prefetchOnTap, sources } from '../../viewData';
import { rankName, RankStack } from '../../RankBadge';
import { TitleBadges } from '../../TitleBadges';
import {
  defaultDir,
  dirLabel,
  listName,
  loadMemberOrder,
  MEMBER_SORT_LABELS,
  orderFor,
  saveMemberOrder,
  setBrowseOrder,
  sortMembers,
  type MemberOrder,
  type MemberSort,
} from '../../memberSort';
import { MemberAvatar } from '../../memberPhoto';
import { GuestHiddenBadge, guestHiddenLabel, GuestHiddenSheet } from '../../guestHidden';
import { localeTag, t } from '../../i18n';
import { sec, seePoints } from './gemeinsam';

/**
 * Sortierungen der Mitgliederliste: nach Punkten nur, wer sie sieht; nach Eintritt alle; nach Austritt nur bei den
 * Ehemaligen.
 */
export const memberSorts = (): MemberSort[] =>
  (Object.keys(MEMBER_SORT_LABELS) as MemberSort[]).filter((s) => s !== 'left' && (s !== 'points' || seePoints()));

/** Rolle als Titel in der Liste, solange die Person noch als Mitglied aufzunehmen ist (Häkchen an der Rolle, z. B. Anwärter). */
const admitRole = (level: Level) => {
  const r = roleInfo(level);
  return r?.promotable ? r.label : undefined;
};

export function Members({ onToast }: { onToast: (msg: string) => void }) {
  // Rollen sehen und danach filtern (auch Gäste): wer Konten sieht
  const canPromote = can('view_accounts');
  // Suche und Filter: beim Zurückkommen aus einem Mitglied wie verlassen (die Stelle in der Liste merkt router.ts);
  // wer die Liste neu öffnet, fängt wieder oben an.
  const [showGuests, setShowGuests] = useEntryState('members-guests', false);
  // Filter und Sortierung zunächst eingeklappt
  const [filtersOpen, setFiltersOpen] = useEntryState('members-filters', false);
  // Filter nach Rolle: Grundrolle oder Zusatzrolle (Issue #66). Gäste lassen sich auch ohne Häkchen wählen.
  const [role, setRole] = useEntryState<Level>('members-role', '');
  const loadGuests = showGuests || (canPromote && role === 'guest');
  // Rollen nur mit dem Kalender (z. B. Anwärter) immer: Sie stehen in der Liste und zählen im Zähler oben mit.
  const { data, error, loading, reload } = useAsync(() => api.members(loadGuests, true), [loadGuests], 'members');
  // Filter nach Titel (nur, wer Titel sieht)
  const [title, setTitle] = useEntryState<number | null>('members-title', null);
  // Nur Personen, die für Gäste ausgeblendet sind (Angabe nur für wer Konten sieht; ältere Server: fehlt)
  const [onlyHidden, setOnlyHidden] = useEntryState('members-guest-hidden', false);
  const knowsHidden = (data ?? []).some((m) => m.guest_hidden !== undefined);
  const [hiding, setHiding] = useState(false);
  const [query, setQuery] = useEntryState('members-query', '');
  const [stored, setStored] = useState<MemberOrder>(loadMemberOrder);
  const sortOptions = memberSorts();
  const order = orderFor(stored, sortOptions);
  const changeOrder = (next: MemberOrder) => {
    setStored(next);
    saveMemberOrder(next);
  };
  // Gemerkter Titel, den niemand mehr trägt: nicht still weiterfiltern.
  const activeTitle = title !== null && (data ?? []).some((m) => (m.titles ?? []).some((t) => t.id === title)) ? title : null;
  // Hinweis am eingeklappten Bereich, damit ein gesetzter Filter nicht übersehen wird (die Sortierung zählt nicht).
  const filtersActive = role !== '' || activeTitle !== null || showGuests || (knowsHidden && onlyHidden);
  const list = useMemo(
    () =>
      sortMembers(
        (data ?? []).filter(
          (m) =>
            m.name.toLowerCase().includes(query.trim().toLowerCase()) &&
            (role === '' || m.level === role || (m.extra_roles ?? []).includes(role)) &&
            (activeTitle === null || (m.titles ?? []).some((t) => t.id === activeTitle)) &&
            (!knowsHidden || !onlyHidden || !!m.guest_hidden),
        ),
        order,
      ),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [data, query, role, activeTitle, knowsHidden, onlyHidden, order.sort, order.dir],
  );
  // Rollen, die in der Liste vorkommen, dazu (wer Rollen vergibt) Gäste
  const present = new Set((data ?? []).flatMap((m) => [m.level, ...(m.extra_roles ?? [])]));
  if (canPromote) present.add('guest');
  const roleOptions = (config?.roles ?? []).filter((r) => present.has(r.key));
  // Zähler je Gruppe wie in der Anwesenheit: alle mit Rolle (ohne Gäste), unabhängig von Suche und Filter.
  // In umgekehrter Reihenfolge der Rollen (Einstellungen → Rollen, von unten nach oben).
  const groupCounts = useMemo(() => {
    const n = new Map<Level, number>();
    for (const m of data ?? []) if (m.group) n.set(m.group, (n.get(m.group) ?? 0) + 1);
    return countLabels(config?.roles ?? [], n);
  }, [data]);
  // Fotos nur, wenn es welche gibt: sonst bliebe die Liste wie bisher, ohne Spalte nur mit Anfangsbuchstaben.
  const withPhotos = (data ?? []).some((m) => m.photo_url);
  // Titel, die in der Liste vorkommen, alphabetisch
  const titleOptions = [...new Map((data ?? []).flatMap((m) => m.titles ?? []).map((t) => [t.id, t])).values()].sort((a, b) =>
    a.title.localeCompare(b.title, 'de'),
  );

  function open(id: number) {
    setBrowseOrder('mitglied', list);
    navigate(`verwaltung/mitglied/${id}`);
  }

  if (loading && !data) return <Loading shape="people" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;

  return (
    <div>
      {groupCounts.length > 0 && (
        <p className="member-counts small muted" role="status">
          {groupCounts.join(' · ')}
        </p>
      )}
      {can('create_users') && (
        <div className="button-row add-member">
          <button className="btn" onClick={() => navigate('verwaltung/neu')}>
            + {t('Mitglied anlegen')}
          </button>
          {knowsHidden && (
            <button className="btn btn-secondary guest-hidden-open" onClick={() => setHiding(true)}>
              {guestHiddenLabel()}
            </button>
          )}
        </div>
      )}
      {hiding && data && (
        <GuestHiddenSheet
          people={sortMembers(
            data.filter((m) => m.level !== 'guest'),
            order,
          )}
          onClose={() => setHiding(false)}
          onChanged={reload}
          onToast={onToast}
        />
      )}
      <input
        className="search"
        type="search"
        placeholder={t('Mitglied suchen …')}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        aria-label={t('Mitglied suchen')}
      />
      <button
        type="button"
        className="member-filters-toggle"
        aria-expanded={filtersOpen}
        aria-controls="member-filters"
        onClick={() => setFiltersOpen(!filtersOpen)}
      >
        {t('Filter und Sortierung')}
        {filtersActive && <span className="badge badge-role">{t('aktiv')}</span>}
        <span className="member-filters-arrow" aria-hidden="true">
          ›
        </span>
      </button>
      <div id="member-filters" className="member-filters" hidden={!filtersOpen}>
        {canPromote && roleOptions.length > 1 && (
          <select className="role-filter" value={role} onChange={(e) => setRole(e.target.value)} aria-label={t('Nach Rolle filtern')}>
            <option value="">{t('Alle Rollen')}</option>
            {roleOptions.map((r) => (
              <option key={r.key} value={r.key}>
                {r.label}
              </option>
            ))}
          </select>
        )}
        {titleOptions.length > 0 && (
          <select
            className="role-filter"
            value={activeTitle ?? ''}
            onChange={(e) => setTitle(e.target.value === '' ? null : Number(e.target.value))}
            aria-label={t('Nach {titles} filtern', { titles: sec.titles })}
          >
            <option value="">{t('Alle {titles}', { titles: sec.titles })}</option>
            {titleOptions.map((t) => (
              <option key={t.id} value={t.id}>
                {t.title}
              </option>
            ))}
          </select>
        )}
        <div className="field-row member-sort">
          {/* Kein umschließendes <label>: dessen Text enthielte sonst alle Optionen. */}
          <div className="field">
            <span id="member-sort-label">{t('Sortierung')}</span>
            <select
              aria-labelledby="member-sort-label"
              value={order.sort}
              // Neue Sortierung beginnt in ihrer üblichen Richtung (Namen A → Z, Eintritt früheste, Punkte die meisten zuerst).
              onChange={(e) => {
                const sort = e.target.value as MemberSort;
                changeOrder({ sort, dir: defaultDir(sort) });
              }}
            >
              {sortOptions.map((s) => (
                <option key={s} value={s}>
                  {s === 'points' ? sec.points : MEMBER_SORT_LABELS[s]}
                </option>
              ))}
            </select>
          </div>
          <div className="field member-sort-dir">
            <span id="member-sort-dir-label">{t('Reihenfolge')}</span>
            <button
              type="button"
              className="btn btn-secondary"
              aria-labelledby="member-sort-dir-label member-sort-dir-value"
              title={t('Reihenfolge umkehren')}
              onClick={() => changeOrder({ ...order, dir: order.dir === 'asc' ? 'desc' : 'asc' })}
            >
              <span id="member-sort-dir-value">{dirLabel(order.sort, order.dir)}</span>
            </button>
          </div>
        </div>
        {knowsHidden && (
          <label className="toggle">
            <input type="checkbox" checked={onlyHidden} onChange={(e) => setOnlyHidden(e.target.checked)} />
            {t('Nur Personen, die für Gäste ausgeblendet sind')}
          </label>
        )}
        {canPromote && (
          <label className="toggle">
            <input type="checkbox" checked={showGuests} onChange={(e) => setShowGuests(e.target.checked)} />
            {t('Auch Gast-Konten anzeigen (um ihnen eine Rolle zu geben)')}
          </label>
        )}
      </div>
      <ul className="card-list">
        {list.map((m) => (
          <li key={m.id} className="card row clickable member-row" onClick={() => open(m.id)} {...prefetchOnTap(sources.member(m.id))}>
            {withPhotos && <MemberAvatar url={m.photo_url} name={m.name} size="medium" />}
            <div className="row-main">
              <div className="row-title">
                <RowOpen>{listName(m, order.sort)}</RowOpen> <TitleBadges titles={m.titles} role={admitRole(m.level)} />
                {m.no_access && <span className="badge badge-no-access">{t('ohne Zugang')}</span>}
                {m.guest_hidden && <GuestHiddenBadge />}
              </div>
              <div className="row-sub">
                {/* Eintritt und Punkte nur, wenn danach sortiert ist, damit die Reihenfolge nachvollziehbar ist. */}
                {order.sort === 'joined' && m.joined_on && t('Eintritt {date}', { date: formatYearOrDate(m.joined_on) })}
                {order.sort === 'joined' && m.joined_on && (m.open_cents ?? 0) > 0 && ' · '}
                {order.sort === 'points' && seePoints() && `${(m.points ?? 0).toLocaleString(localeTag())} ${sec.points}`}
                {order.sort === 'points' && seePoints() && (m.open_cents ?? 0) > 0 && ' · '}
                {(m.open_cents ?? 0) > 0 && <span className="neg">{t('{amount} offen', { amount: formatEuro(m.open_cents ?? 0) })}</span>}
              </div>
            </div>
            {/* Dienstgrad rechts, gegenüber dem Foto: Abzeichen, darunter die Bezeichnung. Ohne Dienstgrad bleibt die
                Spalte leer, damit der Text in allen Zeilen gleich mittig steht. */}
            {m.rank_title !== undefined && (
              <div className="member-row-rank">
                {m.rank_title && <RankStack url={m.rank_badge_url} title={rankName(m.rank_id, m.rank_title)} />}
              </div>
            )}
            <span className="chevron" aria-hidden="true">
              ›
            </span>
          </li>
        ))}
        {list.length === 0 && <Empty>{t('Niemand gefunden.')}</Empty>}
      </ul>
    </div>
  );
}
