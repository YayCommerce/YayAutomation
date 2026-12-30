import type { WorkflowGraph } from '@yaymatik/types';

import { api } from '@/lib/api/api';
import { request } from '@/routes/workflows/api/workflow.api';

/** Roadmap items with a Mati button: the two that work, and the ones that ask "would you use this?". */
export type MatiItem = 'MT1' | 'MT2' | 'MT3' | 'MT4' | 'MT8' | 'MT9' | 'MT10' | 'MT11' | 'MT12' | 'MT13';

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

// A free-tier model can take most of a minute; the server gives up at 60 seconds.
const slow = { timeout: 70000, retry: 0 };

export const explainRun = (run: string) =>
  request<Explanation>(api.post('mati/explain', { json: { run: Number(run) }, ...slow }));

export const draftWorkflow = (text: string) => request<MatiDraft>(api.post('mati/draft', { json: { text }, ...slow }));

export const sendMatiFeedback = (feedback: { item: MatiItem; yes: boolean; note?: string; ref?: string }) =>
  request<{ saved: true }>(api.post('mati/feedback', { json: feedback }));
