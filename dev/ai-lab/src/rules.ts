export type Order = {
  total: number;
  max_qty: number;
  billing_country: string;
  shipping_country: string;
  ip_country: string;
  guest: boolean;
  account_age_days: number;
  previous_orders: number;
  email: string;
  failed_payments: number;
  shipping: string;
  names_match: boolean;
  phone: boolean;
};

const DISPOSABLE = ['mailinator.com', 'tempmail.dev', '10minutemail.com', 'guerrillamail.com'];

const CHECKS: Record<string, (o: Order) => boolean> = {
  ship_country_differs: (o) => o.shipping_country !== o.billing_country,
  ip_country_differs: (o) => o.ip_country !== o.billing_country,
  new_customer: (o) => o.guest || o.account_age_days < 2,
  high_total: (o) => o.total >= 400,
  failed_payments: (o) => o.failed_payments >= 2,
  odd_email: (o) => DISPOSABLE.includes(o.email.split('@')[1]) || /\d{5,}/.test(o.email.split('@')[0]),
  bulk_quantity: (o) => o.max_qty >= 5,
  express_first_order: (o) => o.shipping === 'express' && o.previous_orders === 0,
  names_differ: (o) => !o.names_match,
  no_phone: (o) => !o.phone,
};

/** Names of the checks that are true for this order. */
export function orderChecks(order: Order): string[] {
  return Object.entries(CHECKS)
    .filter(([, check]) => check(order))
    .map(([name]) => name);
}

/** The cascade: 0 checks true is safe by rule, more than 3 is fraud by rule, the middle goes to the model. */
export function cascadeRoute(trueChecks: number): 'safe' | 'fraud' | 'model' {
  if (trueChecks === 0) return 'safe';
  if (trueChecks > 3) return 'fraud';
  return 'model';
}

/** Rules alone: the middle becomes "suspicious". */
export function rulesOnly(trueChecks: number): 'safe' | 'suspicious' | 'fraud' {
  const route = cascadeRoute(trueChecks);
  return route === 'model' ? 'suspicious' : route;
}
