import type { WorkflowGraph } from '@yaymatik/types';

import { api } from '@/lib/api/api';
import { request } from '@/routes/workflows/api/workflow.api';
import type { LearnedField } from '../../../../integrations/hooks.query';

/** Mirrors PHP `HttpTest::send()`. */
export interface HttpTestResult {
  ok: boolean;
  /** 0 when the server didn't answer. */
  status: number;
  reason: string;
  ms: number;
  /** Cut at 10 KB. */
  body: string;
  /** Top-level fields of a JSON object answer; none when it failed. */
  fields: LearnedField[];
  /** The run history line, e.g. "POST api.example.com/leads → 200 in 340 ms". */
  message: string;
  /** Sent with made-up data: the store has nothing the trigger could use yet. */
  sample: boolean;
}

/** One real request from the step as the editor has it, saved or not. 400 with `issues` when its settings have any. */
export const sendHttpTest = (
  workflowId: string,
  input: { nodeId: string; config: Record<string, unknown>; graph: WorkflowGraph },
) =>
  // The outside server may take up to the request's 15 s timeout.
  request<HttpTestResult>(api.post(`workflows/${workflowId}/http-test`, { json: input, timeout: 30000 }));
