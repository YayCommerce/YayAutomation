import type { Draft } from './draft.ts';

export type Request = {
  id: string;
  group: 'template' | 'combine' | 'yay' | 'impossible';
  text: string;
  possible?: boolean;
  /** Any one of these trigger steps is right. */
  trigger?: string[];
  /** Every entry must appear; `a|b` accepts either; `@email` is any email action. */
  must?: string[];
};

export type Grade = { valid: boolean; onIntent: boolean; why: string };

const EMAIL = ['send_email', 'yaymail_send_email', 'yaymagic_send_email'];

function alternatives(entry: string): string[] {
  return entry === '@email' ? EMAIL : entry.split('|');
}

export function grade(request: Request, draft: Draft | null, issueCount: number): Grade {
  if (!draft) return { valid: false, onIntent: false, why: 'no readable draft' };
  const expectPossible = request.possible !== false;
  if (!expectPossible) {
    return draft.possible
      ? { valid: false, onIntent: false, why: 'built a workflow for an impossible request' }
      : { valid: true, onIntent: true, why: '' };
  }
  if (!draft.possible) return { valid: false, onIntent: false, why: `refused: ${draft.reason.slice(0, 80)}` };

  const valid = issueCount === 0;
  const blocks = draft.graph.nodes.map((n) => n.data?.block);
  const trigger = draft.graph.nodes.find((n) => n.kind === 'trigger')?.data?.block;
  const missing = (request.must ?? []).filter((entry) => !alternatives(entry).some((id) => blocks.includes(id)));
  const rightTrigger = !request.trigger || (trigger !== undefined && request.trigger.includes(trigger));
  const why = [rightTrigger ? '' : `trigger ${trigger ?? 'none'}`, missing.length ? `missing ${missing.join(', ')}` : '', valid ? '' : `${issueCount} issues`]
    .filter(Boolean)
    .join('; ');
  return { valid, onIntent: rightTrigger && missing.length === 0, why };
}
