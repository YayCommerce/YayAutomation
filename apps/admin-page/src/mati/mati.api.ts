import type { WorkflowGraph } from '@yaymatik/types';

import { api } from '@/lib/api/api';
import { request } from '@/routes/workflows/api/workflow.api';

/** Each Mati button: the two that work, and the ones that ask "would you use this?". */
export type MatiItem =
  'explain' | 'review' | 'describe' | 'welcome' | 'suggest' | 'check' | 'plan' | 'judge-step' | 'combine' | 'add-ideas';

export interface Explanation {
  reason: string;
  fix: string[];
  confidence: 'low' | 'medium' | 'high';
}

export type MatiDraft =
  | { possible: false; reason: string }
  | { possible: true; reason: string; name: string; graph: WorkflowGraph; issues: string[] };

/** Set up on this site (the YAYMATIK_AI_* constants). Off: no Mati button anywhere. */
export const matiOn = () => window.yayMatikMeta.mati;

// The server gives a model call up to 60 seconds; a draft may take two calls (the draft, then a repair).
const oneCall = { timeout: 70000, retry: 0 };
const twoCalls = { timeout: 130000, retry: 0 };

export const explainRun = (run: string) =>
  request<Explanation>(api.post('mati/explain', { json: { run: Number(run) }, ...oneCall }));

export const draftWorkflow = (text: string) =>
  request<MatiDraft>(api.post('mati/draft', { json: { text }, ...twoCalls }));

export const sendMatiFeedback = (feedback: { item: MatiItem; yes: boolean; note?: string; ref?: string }) =>
  request<{ saved: true }>(api.post('mati/feedback', { json: feedback }));
