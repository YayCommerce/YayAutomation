import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { parseArgs } from 'node:util';
import { draftWorkflow, type Attempt, type Mode } from './draft.ts';
import { grade, type Grade, type Request } from './grade.ts';
import { systemPrompt } from './knowledge.ts';
import { hasKey, keyName, languageModel, loadModels, type ModelEntry } from './models.ts';
import { catalog } from './wp.ts';

const { values: args } = parseArgs({
  options: {
    models: { type: 'string' },
    only: { type: 'string' },
    mode: { type: 'string', default: 'schema' },
    paid: { type: 'boolean', default: false },
    delay: { type: 'string', default: '0' },
  },
});

type Row = { request: string; group: string; attempts: Attempt[]; first: Grade; final: Grade; error?: string };

if (!['schema', 'json', 'both'].includes(args.mode)) throw new Error(`--mode must be schema, json or both, not "${args.mode}".`);
const modes: Mode[] = args.mode === 'both' ? ['schema', 'json'] : [args.mode as Mode];
const delay = Number(args.delay);
const pick = (list: string | undefined) => (list ? new Set(list.split(',')) : null);
const onlyModels = pick(args.models);
const onlyRequests = pick(args.only);

const requests = (JSON.parse(readFileSync(new URL('../requests.json', import.meta.url), 'utf8')) as Request[]).filter(
  (r) => !onlyRequests || onlyRequests.has(r.id),
);
const models = loadModels().filter((m) => (!onlyModels || onlyModels.has(m.id)) && (!m.paid || args.paid));

const out = new URL(`../results/${new Date().toISOString().replace(/[:.]/g, '-')}/`, import.meta.url);
mkdirSync(out, { recursive: true });

const cat = catalog();
const system = systemPrompt(cat);
const stepIds = Object.keys(cat.steps);
writeFileSync(new URL('system-prompt.md', out), system);
console.log(`System prompt: ${system.length} chars, ~${Math.round(system.length / 4)} tokens. ${stepIds.length} steps, ${cat.templates.length} templates.`);
console.log(`Results: ${out.pathname}\n`);

const sleep = (ms: number) => new Promise((done) => setTimeout(done, ms));
const summary: string[] = [];

for (const entry of models) {
  if (!hasKey(entry)) {
    console.log(`skip ${entry.id}: ${keyName(entry)} not set`);
    continue;
  }
  for (const mode of modes) {
    const rows = await runModel(entry, mode);
    summary.push(line(entry, mode, rows));
    writeFileSync(new URL(`${entry.id}.${mode}.json`, out), JSON.stringify(rows, null, 2));
  }
}

const header = '| model | mode | done | valid 1st | valid after repair | on intent | impossible refused | in tok | cached | out tok | sec | $/draft |\n|---|---|---|---|---|---|---|---|---|---|---|---|';
const table = `${header}\n${summary.join('\n')}`;
writeFileSync(new URL('summary.md', out), `${table}\n`);
console.log(`\n${table}`);

async function runModel(entry: ModelEntry, mode: Mode): Promise<Row[]> {
  const model = languageModel(entry);
  const rows: Row[] = [];
  let failedCalls = 0;
  for (const request of requests) {
    if (failedCalls >= 3) {
      rows.push({ request: request.id, group: request.group, attempts: [], first: none('skipped'), final: none('skipped'), error: 'skipped after 3 failed calls' });
      continue;
    }
    try {
      const attempts = await draftWorkflow(model, system, request.text, mode, stepIds);
      const first = grade(request, attempts[0].draft, attempts[0].parseError ? 1 : attempts[0].issues.length);
      const last = attempts[attempts.length - 1];
      const final = grade(request, last.draft, last.parseError ? 1 : last.issues.length);
      rows.push({ request: request.id, group: request.group, attempts, first, final });
      failedCalls = 0;
      console.log(`${entry.id} ${mode} ${request.id}: ${final.valid ? 'valid' : 'INVALID'} ${final.onIntent ? 'on-intent' : 'OFF'}${attempts.length > 1 ? ' (repaired)' : ''} ${final.why}`);
    } catch (error) {
      failedCalls++;
      const message = error instanceof Error ? error.message.slice(0, 300) : String(error);
      rows.push({ request: request.id, group: request.group, attempts: [], first: none(message), final: none(message), error: message });
      console.log(`${entry.id} ${mode} ${request.id}: CALL FAILED ${message}`);
    }
    if (delay) await sleep(delay);
  }
  return rows;
}

function none(why: string): Grade {
  return { valid: false, onIntent: false, why };
}

function line(entry: ModelEntry, mode: Mode, rows: Row[]): string {
  const done = rows.filter((r) => !r.error);
  const pct = (n: number) => (done.length ? `${Math.round((n / done.length) * 100)}%` : '–');
  const impossible = done.filter((r) => r.group === 'impossible');
  const calls = done.flatMap((r) => r.attempts);
  const avg = (f: (a: Attempt) => number) => (calls.length ? Math.round(calls.reduce((s, a) => s + f(a), 0) / calls.length) : 0);
  const inTok = avg((a) => a.usage?.inputTokens ?? 0);
  const cached = avg((a) => a.usage?.inputTokenDetails?.cacheReadTokens ?? 0);
  const outTok = avg((a) => a.usage?.outputTokens ?? 0);
  const perDraft = done.length ? calls.length / done.length : 0;
  const cost = ((inTok * entry.price[0] + outTok * entry.price[1]) / 1e6) * perDraft;
  return [
    entry.id,
    mode,
    `${done.length}/${rows.length}`,
    pct(done.filter((r) => r.first.valid).length),
    pct(done.filter((r) => r.final.valid).length),
    pct(done.filter((r) => r.final.onIntent).length),
    impossible.length ? `${impossible.filter((r) => r.final.onIntent).length}/${impossible.length}` : '–',
    inTok,
    cached,
    outTok,
    (avg((a) => a.ms) / 1000).toFixed(1),
    cost.toFixed(4),
  ].join(' | ').replace(/^/, '| ').concat(' |');
}
