import type { WorkflowGraph } from '@yaymatik/types';
import { afterEach, describe, expect, it } from 'vitest';

import { structureErrors } from '../model/structure';
import { validateWorkflow } from '../model/validation';
import { steps } from '../steps';
import { workflowRank } from './core/meta';
import {
  findTemplate,
  needsCartTracking,
  needsProductReviews,
  sendsCustomerEmail,
  templates,
  versionsOf,
} from './index';

describe('templates', () => {
  it.each(templates.map((template) => [template.id, template] as const))(
    '%s keeps its conditions exactly as written',
    (_id, template) => {
      for (const node of template.graph.nodes.filter((n) => n.kind === 'condition')) {
        const { match, rules } = node.data.config as { match: string; rules: object[] };
        // A template may leave out `valueType`: it reads as `value`.
        expect(steps.condition.normalize(node.data.config)).toEqual({
          match,
          rules: rules.map((rule) => ({ valueType: 'value', ...rule })),
        });
      }
    },
  );

  it.each(templates.map((template) => [template.id, template] as const))(
    '%s saves and can be activated as is',
    (_id, template) => {
      expect(structureErrors(template.graph)).toEqual([]);
      expect(validateWorkflow({ name: template.name, graph: template.graph })).toEqual([]);
    },
  );

  it('ranks "Most popular" by the fixed workflow order', () => {
    const ranked = Object.entries(workflowRank).sort(([, a], [, b]) => a! - b!);
    expect(ranked.map(([workflow]) => workflow)).toEqual([
      'abandoned_cart',
      'abandoned_checkout',
      'first_order_thank_you',
      'cross_sell_upsell',
      'review_request',
      'welcome',
      'win_back',
      'high_value_order_alert',
      'daily_order_digest',
    ]);
  });

  it('links the versions of one workflow, not the template itself', () => {
    const discount = findTemplate('first-order-thank-you-discount')!;
    expect(versionsOf(discount).map((t) => t.id)).toEqual(['first-order-thank-you-free-shipping']);
    expect(versionsOf(findTemplate('checkout-reminder')!).map((t) => t.id)).toEqual(['checkout-reminder-coupon']);
    expect(versionsOf(findTemplate('high-value-order-alert')!)).toEqual([]);
  });

  it('tells customer emails from staff-only ones', () => {
    expect(sendsCustomerEmail(findTemplate('first-order-thank-you-discount')!.graph)).toBe(true);
    expect(sendsCustomerEmail(findTemplate('high-value-order-alert')!.graph)).toBe(false);
    expect(sendsCustomerEmail(findTemplate('daily-order-digest')!.graph)).toBe(false);
  });
});

describe('needsProductReviews', () => {
  const { wc } = window.yayMatikMeta;
  const before = { ...wc };

  afterEach(() => {
    Object.assign(wc, before);
  });

  it('holds for the review templates while reviews are off', () => {
    wc.reviewsEnabled = false;
    expect(needsProductReviews(findTemplate('review-request')!.graph)).toBe(true);
  });

  it('goes away when reviews are on', () => {
    wc.reviewsEnabled = true;
    expect(needsProductReviews(findTemplate('review-request')!.graph)).toBe(false);
  });

  it('leaves WooCommerce being off to "Install WooCommerce"', () => {
    wc.reviewsEnabled = false;
    wc.active = false;
    expect(needsProductReviews(findTemplate('review-request')!.graph)).toBe(false);
  });

  it('skips other templates', () => {
    wc.reviewsEnabled = false;
    expect(needsProductReviews(findTemplate('welcome-email')!.graph)).toBe(false);
  });
});

describe('needsCartTracking', () => {
  const { wc } = window.yayMatikMeta;
  const before = { ...wc };
  const trigger = (block: string) =>
    ({
      nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block, config: {} } }],
      edges: [],
    }) as WorkflowGraph;

  afterEach(() => {
    Object.assign(wc, before);
  });

  it('holds for a cart or checkout trigger while tracking is off', () => {
    wc.cartTracking = false;
    expect(needsCartTracking(trigger('cart_abandoned'))).toBe(true);
    expect(needsCartTracking(trigger('checkout_abandoned'))).toBe(true);
    expect(needsCartTracking(trigger('order_created'))).toBe(false);
  });

  it('leaves WooCommerce being off to "Install WooCommerce"', () => {
    wc.cartTracking = false;
    wc.active = false;
    expect(needsCartTracking(trigger('cart_abandoned'))).toBe(false);
  });

  it('goes away as soon as tracking is on', () => {
    wc.cartTracking = true;
    expect(needsCartTracking(trigger('cart_abandoned'))).toBe(false);
  });
});
