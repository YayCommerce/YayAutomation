import { generateText, NoObjectGeneratedError, Output, type LanguageModel, type LanguageModelUsage, type ModelMessage } from 'ai';
import { z } from 'zod';
import { rejectedReply } from './models.ts';
import { validate, type Graph, type Issue } from './wp.ts';

class BadReply extends Error {}

export type Mode = 'schema' | 'json';

export type Draft = { possible: boolean; reason: string; name: string; graph: Graph };

export type Attempt = {
  draft: Draft | null;
  /** Why the reply couldn't be read as a draft. */
  parseError?: string;
  issues: Issue[];
  usage: LanguageModelUsage | null;
  ms: number;
};

// Step config travels as a JSON string in schema mode: free providers reject open-ended objects in a schema.
function schemaFor(stepIds: string[]) {
  return z.object({
    possible: z.boolean(),
    reason: z.string().describe('Why the workflow does what was asked, or why it cannot be built.'),
    name: z.string(),
    nodes: z.array(
      z.object({
        id: z.string(),
        kind: z.enum(['trigger', 'condition', 'action']),
        block: z.enum(stepIds as [string, ...string[]]),
        config: z.string().describe('The step config as a JSON object string.'),
      }),
    ),
    edges: z.array(
      z.object({
        id: z.string(),
        source: z.string(),
        target: z.string(),
        sourceHandle: z.enum(['then', 'otherwise', '']).describe('"" unless the source is a condition.'),
      }),
    ),
  });
}

const JSON_SHAPE = `Reply with only a JSON object, no prose:
{ "possible": boolean, "reason": string, "name": string, "graph": { "nodes": [...], "edges": [...] } }`;

function withLayout(graph: Graph): Graph {
  return {
    nodes: graph.nodes.map((n, i) => ({ ...n, position: { x: 0, y: i * 170 } })),
    edges: graph.edges.map(({ sourceHandle, ...e }) => (sourceHandle ? { ...e, sourceHandle } : e)),
  };
}

function fromSchema(out: z.infer<ReturnType<typeof schemaFor>>): Draft {
  return {
    possible: out.possible,
    reason: out.reason,
    name: out.name,
    graph: {
      nodes: out.nodes.map((n) => ({ id: n.id, kind: n.kind, data: { block: n.block, config: n.config ? JSON.parse(n.config) : {} } })),
      edges: out.edges,
    },
  };
}

function fromJson(text: string): Draft {
  const start = text.indexOf('{');
  const end = text.lastIndexOf('}');
  if (start < 0 || end < start) throw new BadReply('No JSON object in the reply.');
  const raw = JSON.parse(text.slice(start, end + 1)) as Partial<Draft>;
  return {
    possible: raw.possible !== false,
    reason: String(raw.reason ?? ''),
    name: String(raw.name ?? ''),
    graph: { nodes: raw.graph?.nodes ?? [], edges: raw.graph?.edges ?? [] },
  };
}

function feedback(attempt: Attempt): string {
  if (attempt.parseError) return `Your reply could not be read: ${attempt.parseError}\nReturn the whole draft again, fixed.`;
  const list = attempt.issues.map((i) => `- ${i.nodeId ? `node ${i.nodeId}: ` : ''}${i.message}${i.field ? ` (${i.field})` : ''}`);
  return `Saving this workflow failed with these issues:\n${list.join('\n')}\nReturn the whole draft again, fixed.`;
}

async function once(model: LanguageModel, system: string, messages: ModelMessage[], mode: Mode, stepIds: string[]): Promise<{ attempt: Attempt; text: string }> {
  const started = Date.now();
  let text = '';
  let usage: LanguageModelUsage | null = null;
  try {
    if (mode === 'schema') {
      const result = await generateText({ model, system, messages, maxRetries: 4, output: Output.object({ schema: schemaFor(stepIds) }) });
      text = result.text;
      usage = result.usage;
      const draft = fromSchema(result.output);
      return { attempt: check(draft, usage, Date.now() - started), text };
    }
    const result = await generateText({ model, system: `${system}\n\n${JSON_SHAPE}`, messages, maxRetries: 4 });
    text = result.text;
    usage = result.usage;
    return { attempt: check(fromJson(text), usage, Date.now() - started), text };
  } catch (error) {
    // A bad reply is a result to grade and repair; a failed call (rate limit, unknown model) is not.
    if (!(error instanceof NoObjectGeneratedError || error instanceof SyntaxError || error instanceof BadReply || rejectedReply(error))) throw error;
    if (error instanceof NoObjectGeneratedError) {
      text = error.text ?? text;
      usage = error.usage ?? usage;
    }
    return { attempt: { draft: null, parseError: (error as Error).message.slice(0, 500), issues: [], usage, ms: Date.now() - started }, text };
  }
}

function check(draft: Draft, usage: LanguageModelUsage | null, ms: number): Attempt {
  const issues = draft.possible ? validate(draft.name, withLayout(draft.graph)) : [];
  return { draft, issues, usage, ms };
}

/** Drafts one request; on a parse error or Validator issues, sends them back once. */
export async function draftWorkflow(model: LanguageModel, system: string, request: string, mode: Mode, stepIds: string[]): Promise<Attempt[]> {
  const messages: ModelMessage[] = [{ role: 'user', content: request }];
  const first = await once(model, system, messages, mode, stepIds);
  if (!first.attempt.parseError && first.attempt.issues.length === 0) return [first.attempt];
  messages.push({ role: 'assistant', content: first.text || '(no reply)' }, { role: 'user', content: feedback(first.attempt) });
  const second = await once(model, system, messages, mode, stepIds);
  return [first.attempt, second.attempt];
}
