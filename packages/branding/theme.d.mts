export interface Theme {
  light: Record<string, string>;
  dark: Record<string, string>;
  warnings: string[];
  errors: string[];
}
export interface DarkColors {
  primary: string;
  accent: string;
  background: string;
  card: string;
  text: string;
}
export function deriveTheme(colors: {
  primary: string;
  accent?: string | null;
  background?: string | null;
  dark?: DarkColors | null;
}): Theme;
export function themeCss(theme: Theme): string;
