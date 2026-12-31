// Leitet aus Haupt- und Akzentfarbe das vollständige Farbschema für hell und dunkel ab
// und prüft die Lesbarkeit. Fehler und Warnungen sind für Menschen formuliert.

import { contrast, ensureBackground, ensureContrast, fromHsl, hsl, mix, readableOn, shiftLightness, softOn } from './color.mjs';

const TEXT_MIN = 4.5;

/**
 * Flächen in der Haupt- und Akzentfarbe (Kopfzeile, Knöpfe, Kennzahlen, Leiste) samt Schrift darauf.
 * Die abgedunkelten Stufen dürfen dabei nicht schlechter lesbar werden als die Hauptfarbe selbst.
 */
function surfaces(primary, accent) {
  const onPrimary = readableOn(primary);
  const primaryDeep = ensureBackground(shiftLightness(primary, -0.1), onPrimary, Math.min(TEXT_MIN, contrast(onPrimary, primary)));
  const primaryInk = mix(shiftLightness(primary, -0.22), '#000000', 0.1);
  const barTop = ensureBackground(primaryDeep, onPrimary, TEXT_MIN);
  const barBottom = ensureBackground(primaryInk, onPrimary, TEXT_MIN);
  const accentLight = shiftLightness(accent, 0.15);
  return {
    primary,
    'primary-deep': primaryDeep,
    'primary-ink': primaryInk,
    'on-primary': onPrimary,
    'on-primary-soft': softOn(onPrimary, [primary, primaryDeep], TEXT_MIN, 0.18),
    // Akzent als Schrift auf der Hauptfarbe (aktiver Umschalter, Schrittnummern); sonst onPrimary.
    'accent-on-primary': ensureContrast(accentLight, primary, TEXT_MIN) ?? onPrimary,
    'bar-top': barTop,
    'bar-bottom': barBottom,
    'on-bar-muted': softOn(onPrimary, [barTop, barBottom], TEXT_MIN),
    accent,
    'accent-light': accentLight,
    'on-accent': readableOn(accent),
  };
}

/**
 * Dunkle Darstellung aus selbst gewählten Farben (Einstellungen → Aussehen). Alles, was nicht gewählt wird (Linien,
 * gedämpfte Schrift, Warnfarben), folgt daraus und bleibt auf Karten und Hintergrund lesbar.
 */
function manualDark({ primary, accent, background: bg, card, text: ink }) {
  const onBoth = (color) => ensureContrast(ensureContrast(color, card, TEXT_MIN) ?? ink, bg, TEXT_MIN) ?? ink;
  const accentText = onBoth(shiftLightness(accent, 0.1));
  const hintBg = mix(card, accent, 0.16);
  return {
    ...surfaces(primary, accent),
    'primary-text': onBoth(shiftLightness(primary, 0.25)),
    'accent-text': accentText,
    bg,
    card,
    ink,
    'ink-2': onBoth(mix(ink, bg, 0.2)),
    muted: onBoth(mix(ink, bg, 0.4)),
    line: mix(card, ink, 0.1),
    'line-strong': mix(card, ink, 0.2),
    good: onBoth('#6fd08f'),
    danger: onBoth('#f08a73'),
    warn: onBoth('#f0a868'),
    'accent-dark': accentText,
    'hint-strong': ensureContrast(accentText, hintBg, TEXT_MIN) ?? ink,
    'hint-text': ensureContrast(mix(ink, bg, 0.2), hintBg, TEXT_MIN) ?? ink,
  };
}

/**
 * dark: eigene Farben für die dunkle Darstellung, immer alle fünf; ohne sie berechnet.
 *
 * @param {{primary: string, accent?: string, background?: string, dark?: {primary: string, accent: string, background: string, card: string, text: string} | null}} colors
 * @returns {{light: Record<string,string>, dark: Record<string,string>, warnings: string[], errors: string[]}}
 */
export function deriveTheme(colors) {
  const warnings = [];
  const errors = [];
  const primary = colors.primary.toLowerCase();
  const [ph, ps] = hsl(primary);

  // Akzent: angegeben oder aus der Hauptfarbe (gedrehter Farbton, kräftig, mittelhell).
  const accent = (colors.accent ?? fromHsl(ph + 40, Math.max(0.55, ps * 0.9), 0.55)).toLowerCase();

  const bg = (colors.background ?? mix('#f8f8f6', primary, 0.04)).toLowerCase();
  const card = '#ffffff';
  const ink = mix('#16181d', primary, 0.12);

  // Text in Hauptfarbe (Links, Überschriften) muss auf Hintergrund und Karten lesbar sein.
  const primaryText = ensureContrast(primary, card, TEXT_MIN) && ensureContrast(ensureContrast(primary, card, TEXT_MIN), bg, TEXT_MIN);
  if (!primaryText) {
    errors.push('Die Hauptfarbe lässt sich nicht so abdunkeln, dass Text darin lesbar ist.');
  } else if (primaryText !== primary) {
    warnings.push(`Die Hauptfarbe ist als Schriftfarbe schlecht lesbar; für Text wird ${primaryText} verwendet.`);
  }
  if (contrast(ink, bg) < TEXT_MIN) {
    errors.push('Die Hintergrundfarbe ist zu dunkel: Text darauf wäre nicht lesbar. Bitte einen hellen Hintergrund wählen.');
  }

  const base = surfaces(primary, accent);
  const onPrimary = base['on-primary'];
  const onAccent = base['on-accent'];
  const warn = '#9c4a14';

  const light = {
    ...base,
    'primary-text': primaryText ?? primary,
    // Akzent als Schrift auf Karten (Datum der News, Pfeile).
    'accent-dark': ensureContrast(ensureContrast(shiftLightness(accent, -0.2), card, TEXT_MIN) ?? ink, bg, TEXT_MIN) ?? ink,
    bg,
    card,
    ink,
    'ink-2': mix(ink, bg, 0.22),
    // Gedämpfte Schrift steht auf Karten und auf dem Seitenhintergrund.
    muted: ensureContrast(ensureContrast(mix(ink, bg, 0.45), card, TEXT_MIN) ?? ink, bg, TEXT_MIN) ?? ink,
    line: mix(bg, primary, 0.1),
    'line-strong': mix(bg, primary, 0.22),
    good: '#1f6b3a',
    danger: '#a3301a',
    warn,
    // Fläche für Warnungen (offene Beträge, Warnknöpfe) mit weißer Schrift, hell wie dunkel.
    'warn-surface': warn,
    'on-warn': '#ffffff',
    // Fläche für den Wartungshinweis mit weißer Schrift, hell wie dunkel (danger ist dunkel als Schrift aufgehellt).
    'danger-surface': '#b3261e',
    'on-danger': '#ffffff',
  };
  // Hinweisbanner: leicht in der Akzentfarbe getönte Karte (siehe styles.css .install-hint).
  const hintBg = mix(card, accent, 0.16);
  light['hint-strong'] = ensureContrast(light['primary-ink'], hintBg, TEXT_MIN) ?? ink;
  light['hint-text'] = ensureContrast(light['ink-2'], hintBg, TEXT_MIN) ?? ink;

  const darkBg = fromHsl(ph, Math.min(ps, 0.45), 0.09);
  const darkCard = fromHsl(ph, Math.min(ps, 0.4), 0.14);
  const darkInk = '#e9e7e2';
  const accentTextDark = ensureContrast(shiftLightness(accent, 0.1), darkCard, TEXT_MIN) ?? '#ffffff';
  const primaryTextDark = ensureContrast(shiftLightness(primary, 0.25), darkCard, TEXT_MIN) ?? '#ffffff';
  let dark = {
    'primary-text': primaryTextDark,
    'accent-text': accentTextDark,
    bg: darkBg,
    card: darkCard,
    ink: darkInk,
    'ink-2': mix(darkInk, darkBg, 0.2),
    muted: ensureContrast(ensureContrast(mix(darkInk, darkBg, 0.4), darkCard, TEXT_MIN) ?? darkInk, darkBg, TEXT_MIN) ?? darkInk,
    line: fromHsl(ph, Math.min(ps, 0.35), 0.22),
    'line-strong': fromHsl(ph, Math.min(ps, 0.35), 0.3),
    good: '#6fd08f',
    danger: '#f08a73',
    warn: '#f0a868',
    'accent-dark': accentTextDark,
    'hint-strong': accentTextDark,
    'hint-text': mix(darkInk, darkBg, 0.2),
  };
  light['accent-text'] = light['primary-text'];
  if (colors.dark) {
    const own = Object.fromEntries(Object.entries(colors.dark).map(([key, value]) => [key, value.toLowerCase()]));
    dark = manualDark(own);
    if (Math.min(contrast('#ffffff', own.background), contrast('#ffffff', own.card)) < TEXT_MIN) {
      errors.push('Hintergrund und Karten der dunklen Darstellung sind zu hell. Bitte dunklere Farben wählen.');
    } else if (Math.min(contrast(own.text, own.background), contrast(own.text, own.card)) < TEXT_MIN) {
      errors.push('Die Schrift der dunklen Darstellung ist zu dunkel. Bitte eine hellere Farbe wählen.');
    }
  }

  for (const [name, a, b] of [
    ['Schrift auf Hauptfarbe', onPrimary, primary],
    ['Schrift auf Akzentfarbe', onAccent, accent],
  ]) {
    const c = contrast(a, b);
    if (c < 3) errors.push(`${name}: Kontrast ${c.toFixed(1)} : 1 ist zu gering.`);
    else if (c < TEXT_MIN) warnings.push(`${name}: Kontrast ${c.toFixed(1)} : 1 – nur für große Schrift ausreichend.`);
  }
  return { light, dark, warnings, errors };
}

/** CSS mit den Farben als Variablen, hell und dunkel. */
export function themeCss(theme) {
  const vars = (obj) =>
    Object.entries(obj)
      .map(([k, v]) => `  --${k}: ${v};`)
      .join('\n');
  return `/* Automatisch erzeugt aus kompanie.json – nicht von Hand ändern. */
:root {
${vars(theme.light)}
  color-scheme: light;
}

@media (prefers-color-scheme: dark) {
  :root {
${vars(theme.dark).replace(/^/gm, '  ')}
    color-scheme: dark;
  }
}
`;
}
