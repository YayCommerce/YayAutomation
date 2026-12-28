import { afterEach, describe, expect, it } from 'vitest';

import { findTemplate, needsProductReviews, templates } from '@/routes/workflows/templates';

it('adds its 11 templates to the 9 of the free edition', () => {
  expect(templates.map((template) => template.id)).toEqual([
    'cart-reminder',
    'checkout-reminder',
    'checkout-reminder-coupon',
    'high-value-order-alert',
    'first-order-thank-you-discount',
    'first-order-thank-you-free-shipping',
    'review-request',
    'welcome-email',
    'daily-order-digest',
    'cart-series',
    'cart-series-coupon',
    'cross-sell-first-time-buyers',
    'cross-sell-repeat-buyers',
    'cross-sell-coupon',
    'upsell-after-30-days',
    'review-request-reminder',
    'welcome-series',
    'win-back-discount',
    'win-back-free-shipping',
    'login-no-cart',
  ]);
});

describe('needsProductReviews', () => {
  const { wc } = window.yayMatikMeta;
  const before = { ...wc };

  afterEach(() => {
    Object.assign(wc, before);
  });

  it('holds for the reminder and skips cross-sell while reviews are off', () => {
    wc.reviewsEnabled = false;
    expect(needsProductReviews(findTemplate('review-request-reminder')!.graph)).toBe(true);
    expect(needsProductReviews(findTemplate('cross-sell-coupon')!.graph)).toBe(false);
  });
});
