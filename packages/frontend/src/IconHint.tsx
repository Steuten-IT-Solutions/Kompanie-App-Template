import { useState } from 'react';
import { config } from './api';
import brand from './generated/brand';
import { iconHintDue, iconHintSeen, iconInstalled, iconVersion } from './iconHint';
import { t } from './i18n';
import { detectPlatform, isStandalone } from './install';
import { logoUrl } from './logo';
import { navigate } from './router';

const version = iconVersion(brand.iconVersion, config?.branding?.logo, config?.testCopy === true);

window.addEventListener('appinstalled', () => {
  try {
    iconInstalled(version, localStorage);
  } catch {
    /* ohne Speicher kein Hinweis */
  }
});

/** Hinweis „Neues App-Symbol“ in der installierten App (iconHint.ts), einmal je Wechsel. Am Computer nicht. */
export default function IconHint() {
  const [due, setDue] = useState(() => {
    try {
      return isStandalone() && detectPlatform() !== 'other' && iconHintDue(version, localStorage);
    } catch {
      return false;
    }
  });
  if (!due) return null;
  const dismiss = () => {
    try {
      iconHintSeen(version, localStorage);
    } catch {
      /* egal */
    }
    setDue(false);
  };
  return (
    <div className="install-hint" role="note">
      <img src={logoUrl} alt="" className="install-hint-logo" />
      <div className="install-hint-text">
        <strong>{t('Neues App-Symbol')}</strong>
        <span>{t('Dein Startbildschirm zeigt noch das alte? So bekommst du das neue.')}</span>
      </div>
      <button className="btn btn-small install-hint-btn" onClick={() => navigate('installieren')}>
        {t("So geht's")}
      </button>
      <button className="btn btn-link install-hint-close" onClick={dismiss} aria-label={t('Hinweis schließen')}>
        ✕
      </button>
    </div>
  );
}
