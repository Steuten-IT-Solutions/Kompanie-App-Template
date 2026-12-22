import { can, levelLabel, roleLabels, type FormerMember, type MemberDetail, type MemberSummary } from '../../api';
import brand from '../../generated/brand';
import { formatEuro } from '../../format';
import { StatCard } from '../../ui';
import { cacheKey, dataCache } from '../../dataCache';
import { PersonName, PersonSkeleton } from '../../skeleton';
import { memberPreview, type MemberPreview } from '../../memberPreview';
import { RankBadge, rankName } from '../../RankBadge';
import { hasOverrides } from '../Rechte';
import { MemberAvatar } from '../../memberPhoto';
import { localeTag, t } from '../../i18n';
import { sec, seePenalties, seePoints } from './gemeinsam';

/** Dienstgrad dieser Person lässt sich ändern (Abzeichen antippen). */
export function rankEditable(m: MemberDetail): boolean {
  return !!m.rank && (m.member || !!m.rank.rank);
}

/**
 * Zeile unter Abzeichen und Foto: Rolle(n) bzw. ehemalig. Die Rolle nur für die, die Konten sehen (Issue #349, view_accounts);
 * sonst bleiben „Ehemalig“ und „Ohne Zugang“.
 */
export function roleLine(m: MemberDetail): string {
  if (!can('view_accounts')) return [m.former ? t('Ehemalig') : '', m.no_access ? t('Ohne Zugang') : ''].filter(Boolean).join(' · ');
  const role = m.former
    ? t('Ehemalig (zuvor {role})', { role: levelLabel(m.former.previous_level) })
    : (m.extra_roles ?? []).length > 0
      ? t('Rollen: {roles}', { roles: roleLabels(m) })
      : t('Rolle: {role}', { role: levelLabel(m.level) });
  return role + (m.no_access ? ` · ${t('ohne Zugang')}` : '') + (hasOverrides(m.rights) ? ` · ${t('mit Ausnahmen bei den Rechten')}` : '');
}

/**
 * Person aus den Listen im Speicher (Mitglieder mit und ohne Gäste, Ehemalige; zuerst die Liste, aus der geblättert
 * wird): Kopf ihrer Seite, solange ihre eigenen Daten noch laden.
 */
export function previewFromLists(id: number, former: boolean): MemberPreview | null {
  const members = [cacheKey('members', [false]), cacheKey('members', [true])];
  const formers = [cacheKey('former-members', [])];
  const keys = former ? [...formers, ...members] : [...members, ...formers];
  return memberPreview(
    keys.map((k) => (dataCache.has(k) ? dataCache.get<Array<MemberSummary | FormerMember>>(k) : null)),
    id,
  );
}

/** Rollenzeile aus der Liste (ohne den Hinweis auf Ausnahmen bei den Rechten, den kennt erst die Seite). */
function previewRoleLine(p: MemberPreview): string {
  if (!can('view_accounts')) return p.previous_level ? t('Ehemalig') : '';
  if (p.previous_level) return t('Ehemalig (zuvor {role})', { role: levelLabel(p.previous_level) });
  if (!p.level) return '';
  return p.extra_roles.length > 0
    ? t('Rollen: {roles}', { roles: roleLabels({ level: p.level, extra_roles: p.extra_roles }) })
    : t('Rolle: {role}', { role: levelLabel(p.level) });
}

/**
 * Kopf der Seite aus der Liste (Abzeichen, Foto, Rolle, Kacheln), solange die eigenen Daten laden. Die Kacheln öffnen
 * mit `onOpen` schon ihr Fenster (es erscheint, sobald die Daten da sind); ohne (Vorschau beim Wischen) nichts. Ohne Abzeichen und Foto in der Liste der runde Platzhalter wie im Gerüst, denn die Seite
 * kann dort noch „Kein Dienstgrad“ oder das Feld fürs Foto zeigen.
 */
export function MemberPreviewHead({ p, onOpen }: { p: MemberPreview; onOpen?: (sheet: 'punkte' | 'strafen') => void }) {
  const open = (sheet: 'punkte' | 'strafen') => () => onOpen?.(sheet);
  const role = previewRoleLine(p);
  return (
    <>
      <div className="member-rank-line">
        {p.rank_title && (
          <span className="member-rank-badge">
            <RankBadge url={p.rank_badge_url} title={rankName(p.rank_id, p.rank_title)} size="large" />
            <span>{rankName(p.rank_id, p.rank_title)}</span>
          </span>
        )}
        {p.photo_url ? (
          <span className="member-photo-open">
            <MemberAvatar url={p.photo_url} name={p.name} size="large" />
          </span>
        ) : (
          !p.rank_title && <span className="skeleton-box" style={{ width: 96, height: 96, borderRadius: '50%' }} />
        )}
      </div>
      {(role || can('view_accounts')) && (
        <p className="muted small member-level">{role || <span className="skeleton-text" style={{ width: '16ch' }} />}</p>
      )}
      {(seePoints() || seePenalties()) && (
        <div className="stats member-stats">
          {seePoints() && (
            <StatCard label={sec.points} value={(p.points ?? 0).toLocaleString(localeTag())} tone="good" onClick={open('punkte')} />
          )}
          {seePenalties() && (
            <StatCard
              label={t('Offen')}
              value={formatEuro(p.open_cents ?? 0)}
              tone={(p.open_cents ?? 0) > 0 ? 'warn' : 'good'}
              onClick={open('strafen')}
            />
          )}
        </div>
      )}
    </>
  );
}

/**
 * Nachbar beim Wischen: oberer Teil seiner Seite (Navigation, Name, Abzeichen, Foto, Rolle, Kacheln) aus den
 * vorgeladenen Daten, so wie er gleich erscheint. Nur zum Ansehen: inert und aria-hidden, und eigene Klasse für den
 * Namen, damit ihn niemand mit der echten Seite verwechselt. Sind die Daten noch nicht da, der Name aus der Liste und
 * Platzhalter wie im Gerüst.
 */
export function MemberPeek({
  id,
  name,
  former,
  side,
  position,
  total,
}: {
  id: number;
  name?: string;
  former: boolean;
  side: 'prev' | 'next';
  position: number;
  total: number;
}) {
  const key = cacheKey('member', [id]);
  const m = dataCache.has(key) ? dataCache.get<MemberDetail>(key) : null;
  const preview = m ? null : previewFromLists(id, former);
  const rankOn = !!m && rankEditable(m);
  const avatar = !!m && (!!m.photo_url || !!m.photo_editable);
  const none = () => {};
  return (
    <div className={`member-peek member-peek-${side}`} aria-hidden="true" ref={(el) => el?.setAttribute('inert', '')}>
      <div className="member-nav">
        <button type="button" className="btn btn-link back">
          ‹ {(m ? m.former : former) ? t('Ehemalige') : t('Alle Mitglieder')}
        </button>
        <span className="member-step">
          <button type="button" className="btn btn-link" disabled={position === 1}>
            ‹
          </button>
          <span className="muted small">
            {position} / {total}
          </span>
          <button type="button" className="btn btn-link" disabled={position === total}>
            ›
          </button>
        </span>
      </div>
      {m ? (
        <>
          <h2 className={`member-peek-name member-name-centered${m.rank_title || rankOn || avatar ? ' with-rank' : ''}`}>{m.name}</h2>
          {(m.rank_title || rankOn || avatar) && (
            <div className="member-rank-line">
              {(m.rank_title || rankOn) && (
                <span className={`member-rank-badge${rankOn ? ' member-rank-open' : ''}`}>
                  {m.rank_title ? (
                    <>
                      <RankBadge url={m.rank_badge_url} title={rankName(m.rank_id, m.rank_title)} size="large" />
                      <span>{rankName(m.rank_id, m.rank_title)}</span>
                    </>
                  ) : (
                    <>
                      <span className="rank-badge-none">+</span>
                      <span>{t('Kein {rank}', { rank: brand.labels.rank })}</span>
                    </>
                  )}
                </span>
              )}
              {avatar && (
                <span className="member-photo-open">
                  <MemberAvatar url={m.photo_url} name={m.name} size="large" />
                </span>
              )}
            </div>
          )}
          {roleLine(m) && <p className="muted small member-level">{roleLine(m)}</p>}
          {(seePoints() || seePenalties()) && (
            <div className="stats member-stats">
              {seePoints() && (
                <StatCard label={sec.points} value={(m.points ?? 0).toLocaleString(localeTag())} tone="good" onClick={none} />
              )}
              {seePenalties() && (
                <StatCard
                  label={t('Offen')}
                  value={formatEuro(m.open_cents ?? 0)}
                  tone={(m.open_cents ?? 0) > 0 ? 'warn' : 'good'}
                  onClick={none}
                />
              )}
            </div>
          )}
        </>
      ) : preview ? (
        <>
          <h2 className="member-peek-name member-name-centered with-rank">{preview.name}</h2>
          <MemberPreviewHead p={preview} />
        </>
      ) : (
        <>
          <h2 className="member-peek-name member-name-centered with-rank">
            <PersonName name={name} />
          </h2>
          <PersonSkeleton status={false} />
        </>
      )}
    </div>
  );
}
