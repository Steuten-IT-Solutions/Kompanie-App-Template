/**
 * Logo der Kompanie: das eigene der Installation (Einstellungen → Aussehen), sonst das aus dem Paket.
 */
import { config } from './api';
import packageLogo from './generated/logo.png';
import packageLogoSmall from './generated/logo-small.webp';

/** Mitgeliefertes Logo, auch wenn die Installation ein eigenes hat */
export const packageLogoUrl = packageLogo;
/** Bis 512 Pixel */
export const logoUrl = config?.branding?.logo ?? packageLogo;
/** Für die Kopfzeile und Drucksachen, höchstens 144 Pixel hoch */
export const logoSmallUrl = config?.branding?.logo_small ?? packageLogoSmall;
