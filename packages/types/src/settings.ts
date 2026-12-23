/** PHP `SettingsRoutes`: `GET` / `PUT /settings`. */
export interface Settings {
  cartTracking: boolean;
  abandonMinutes: number;
  captureGuestEmail: boolean;
  cartRetentionDays: number;
  runRetentionDays: number;
  /** Body passes of every For each in one run, together. */
  loopItemLimit: number;
  unsubscribeText: string;
  /** Marketing email goes only to customers who opted in. */
  marketingOptIn: boolean;
  /** The checkout checkbox's text; blank = the default. */
  optInLabel: string;
}

export interface SettingsResponse extends Settings {
  /** The unsubscribe page's own text, shown while `unsubscribeText` is blank. Read-only. */
  unsubscribeDefault: string;
}

/** `GET /settings/opt-in-impact`: what turning opt-in mode on holds back. */
export interface OptInImpact {
  /** Active workflows that email customers and aren't transactional-only. */
  workflows: { id: string; name: string }[];
  /** Active workflows with a cart trigger. */
  cartWorkflows: { id: string; name: string }[];
  /** Addresses opted in so far; null when they couldn't be counted. */
  optedIn: number | null;
}

/** One entry of a `PUT /settings` 400's `data.errors`. */
export interface SettingsFieldError {
  field: keyof Settings;
  message: string;
}
