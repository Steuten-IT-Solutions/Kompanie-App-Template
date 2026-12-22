// Typen der API (../api.ts): Push-Benachrichtigungen.

export type PushType =
  | 'board'
  | 'board_public'
  | 'board_reminder'
  | 'polls'
  | 'birthdays'
  | 'passive_birthdays'
  | 'jubilees'
  | 'gallery_review'
  | 'gallery_submissions'
  | 'registrations'
  | 'reports_review'
  | 'reports'
  | 'updates'
  | 'backup'
  | 'penalties'
  | 'points'
  | 'ranks'
  | 'titles'
  | 'events'
  | 'reminder'
  | 'responses'
  | 'waitlist'
  | 'lists'
  | 'work_duties'
  | 'news';

/** Angaben des Browsers zu seinem Push-Abo (PushSubscription.toJSON()). */
export interface PushDevice {
  endpoint: string;
  keys: { p256dh: string; auth: string };
}

export interface PushSubscriptionInfo {
  types: PushType[];
  details: boolean;
}

export interface PushStatus {
  supported: boolean;
  publicKey: string;
  types: { key: PushType; label: string }[];
  subscription: PushSubscriptionInfo | null;
}

export interface PushAdmin {
  supported: boolean;
  missing: string[];
  devices: number;
  accounts: number;
  guests: number;
  queued: number;
  reminderHour: number;
  /** Benachrichtigung am Geburtstag; null ohne den Bereich Geburtstage */
  birthdays: { enabled: boolean; hour: number } | null;
  /** Protokoll: je Art der letzte Versand, zuletzt vom Push-Dienst angenommen bzw. abgelehnt (null = noch nie) */
  log: {
    types: { type: string; label: string; at: string; devices: number }[];
    accepted: { at: string; count: number } | null;
    rejected: { at: string; count: number; reason: string } | null;
  };
}
