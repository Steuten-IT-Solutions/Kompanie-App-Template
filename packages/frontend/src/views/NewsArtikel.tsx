import DOMPurify from 'dompurify';
import { useState } from 'react';
import { api, config } from '../api';
import { formatShortTime, newsDate } from '../format';
import BlocksView from '../blocks/BlocksView';
import RichTextView from '../richtext/RichTextView';
import { goBack, navigate } from '../router';
import { ErrorBox, lazyView, Loading, useAsync } from '../ui';
import { canWriteNews, openNewsEditor } from './News';
import { confirmAsk } from '../ask';
import { IconButton } from '../icons';
import { t } from '../i18n';
import { UntranslatedNote } from '../language';

const NewsSchreiben = lazyView(() => import('./NewsSchreiben'));

/**
 * Inhalte fremder Webseiten und Feeds: ohne Skripte (Standard von DOMPurify), zusätzlich ohne
 * Stile und Formulare, damit ein Beitrag die App nicht umgestalten oder Eingaben abfragen kann.
 */
function cleanHtml(html: string): string {
  const clean = DOMPurify.sanitize(html, {
    ADD_ATTR: ['target'],
    FORBID_TAGS: [
      'style',
      'form',
      'input',
      'button',
      'textarea',
      'select',
      'option',
      'link',
      'meta',
      'base',
      'dialog',
      'details',
      'summary',
      'marquee',
    ],
    FORBID_ATTR: ['style', 'class', 'id'],
    RETURN_DOM_FRAGMENT: true,
  });
  // DOMPurify 3.5 types sanitize() as nullable; without a fragment there is nothing safe to show.
  if (!clean) return '';
  clean.querySelectorAll('a[target]').forEach((a) => a.setAttribute('rel', 'noopener noreferrer'));
  const div = document.createElement('div');
  div.appendChild(clean);
  return div.innerHTML;
}

export default function NewsArtikel({ id, onToast }: { id: string; onToast: (msg: string) => void }) {
  const { data, error, loading, reload } = useAsync(() => api.newsItem(id), [id], 'news-item');
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);

  if (loading && !data) return <Loading shape="detail" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const n = data!;
  // In der App geschrieben: formatierter Text wie auf den eigenen Seiten (der Server hat ihn schon bereinigt).
  const inApp = !!config?.newsInApp;
  const back = (
    <button className="btn btn-link back" onClick={() => goBack('news')}>
      {t('‹ Alle Neuigkeiten')}
    </button>
  );

  if (editing)
    return (
      <div className="news-article">
        {back}
        <NewsSchreiben
          item={n}
          onToast={onToast}
          onDone={(saved) => {
            setEditing(false);
            if (saved) reload();
          }}
        />
      </div>
    );

  async function remove() {
    if (!(await confirmAsk(t('Beitrag „{title}“ samt seinen Bildern löschen?', { title: n.title })))) return;
    setBusy(true);
    setActionError(null);
    try {
      await api.deleteNews(n.id);
      onToast(t('Beitrag gelöscht'));
      navigate('news');
    } catch (err) {
      setActionError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <article className="news-article">
      {back}
      {inApp
        ? n.cover && <img className="news-hero" src={n.cover} alt="" />
        : n.image && <img className="news-hero" src={n.image} alt="" />}
      {newsDate(n.date) && <div className="news-date">{newsDate(n.date)}</div>}
      <h2 className="news-headline">{n.title}</h2>
      <UntranslatedNote untranslated={n.untranslated} />
      {inApp ? (
        <div className="news-content">
          {n.blocks ? <BlocksView blocks={n.blocks} manager={canWriteNews()} /> : n.content ? <RichTextView html={n.content} /> : null}
        </div>
      ) : (
        <div className="news-content" dangerouslySetInnerHTML={{ __html: cleanHtml(n.content ?? '') }} />
      )}
      {n.link && (
        <a className="btn btn-secondary btn-block" href={n.link} target="_blank" rel="noreferrer">
          {t('Auf der Webseite öffnen')}
        </a>
      )}
      {!inApp && n.edit_url && (
        <div className="icon-row news-article-actions">
          <IconButton icon="edit" label={t('In WordPress bearbeiten')} onClick={() => openNewsEditor(n.edit_url!, reload)} />
        </div>
      )}
      {inApp && canWriteNews() && (
        <>
          {n.updated_at && (
            <p className="muted small">
              {n.updated_by_name
                ? t('Zuletzt geändert {time} von {name}', { time: formatShortTime(n.updated_at), name: n.updated_by_name })
                : t('Zuletzt geändert {time}', { time: formatShortTime(n.updated_at) })}
            </p>
          )}
          {actionError && (
            <p className="form-error" role="alert">
              {actionError}
            </p>
          )}
          <div className="icon-row news-article-actions">
            <IconButton icon="edit" label={t('Bearbeiten')} disabled={busy} onClick={() => setEditing(true)} />
            <IconButton icon="delete" label={t('Löschen')} variant="danger" disabled={busy} onClick={remove} />
          </div>
        </>
      )}
    </article>
  );
}
