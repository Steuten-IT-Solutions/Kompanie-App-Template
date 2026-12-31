export interface Theme {
  light: Record<string, string>;
  dark: Record<string, string>;
  warnings: string[];
  errors: string[];
}
export function deriveTheme(colors: { primary: string; accent?: string | null; background?: string | null }): Theme;
export function themeCss(theme: Theme): string;
