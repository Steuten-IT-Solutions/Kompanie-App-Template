import { useEffect, useId, useState, type ReactNode, type RefObject } from 'react';

/**
 * Karte unter Meins → Konto, die eingeklappt beginnt: Die Seite ist lang (Kontakt, Geburtstag, Kalender, KI-Zugang,
 * Passwort …), eingeklappt sieht man alle Bereiche auf einen Blick und tippt nur den an, den man braucht. Der Inhalt
 * bleibt beim Einklappen erhalten (nur versteckt), angefangene Eingaben gehen also nicht verloren.
 *
 * `forceOpen` klappt die Karte auf, sobald es wahr wird, z. B. beim Sprung auf …/konto/signatur.
 */
export function AccountCard({
  title,
  className,
  bodyClassName,
  forceOpen = false,
  sectionRef,
  id,
  children,
}: {
  title: string;
  className?: string;
  /** z. B. "stack" für gleiche Abstände zwischen den Bausteinen im Inhalt */
  bodyClassName?: string;
  forceOpen?: boolean;
  sectionRef?: RefObject<HTMLElement>;
  id?: string;
  children: ReactNode;
}) {
  const [open, setOpen] = useState(forceOpen);
  const bodyId = useId();
  useEffect(() => {
    if (forceOpen) setOpen(true);
  }, [forceOpen]);
  return (
    <section ref={sectionRef} id={id} className={`card account-card account-fold${className ? ` ${className}` : ''}`}>
      <h3>
        <button type="button" className="account-fold-toggle" aria-expanded={open} aria-controls={bodyId} onClick={() => setOpen(!open)}>
          {title}
          <span className="fold-arrow" aria-hidden="true">
            ›
          </span>
        </button>
      </h3>
      <div id={bodyId} className={`account-fold-body${bodyClassName ? ` ${bodyClassName}` : ''}`} hidden={!open}>
        {children}
      </div>
    </section>
  );
}
