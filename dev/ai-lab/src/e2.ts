import { readFileSync, writeFileSync } from 'node:fs';
import { parseArgs } from 'node:util';
import { generateText, isStepCount, NoObjectGeneratedError, Output, tool, type LanguageModel, type LanguageModelUsage } from 'ai';
import { z } from 'zod';
import { buildKb, fullEntry, indexLine, key, profile, Search, TYPES, type Kb } from './kb.ts';
import { hasKey, keyName, languageModel, rejectedReply, selectModels, type ModelEntry } from './models.ts';
import { idSet, resultsDir, sleep } from './run.ts';

const { values: args } = parseArgs({
  options: {
    models: { type: 'string' },
    only: { type: 'string' },
    questions: { type: 'string', default: 'questions.json' },
    setups: { type: 'string', default: 'A,B,C' },
    'search-only': { type: 'boolean', default: false },
    paid: { type: 'boolean', default: false },
    delay: { type: 'string', default: '0' },
  },
});

type Setup = 'A' | 'B' | 'C';
/** exists null: an honest "no" and a fitting answer are both right. */
type Question = { id: string; group: string; text: string; find: string[]; exists: boolean | null; pro?: boolean; install?: string[]; allow?: string[] };
type Answer = { exists: boolean; items: { type: string; id: string }[]; pro_needed: boolean; install: string[]; message: string };
type Grade = { right: boolean; found: boolean; existsRight: boolean; proRight: boolean; installRight: boolean; madeUp: string[] };
type Row = { question: string; group: string; setup: Setup; answer: Answer | null; unreadable?: string; grade?: Grade; toolCalls: number; usage: LanguageModelUsage | null; ms: number; error?: string };

const answerSchema = z.object({
  exists: z.boolean(),
  items: z.array(z.object({ type: z.enum(TYPES), id: z.string() })),
  pro_needed: z.boolean(),
  install: z.array(z.string()),
  message: z.string(),
});

const setups = args.setups.split(',') as Setup[];
if (setups.some((s) => !['A', 'B', 'C'].includes(s))) throw new Error(`--setups takes A, B and C, not "${args.setups}".`);
const delay = Number(args.delay);
const onlyQuestions = idSet(args.only);
const questions = (JSON.parse(readFileSync(new URL(`../${args.questions}`, import.meta.url), 'utf8')) as Question[]).filter((q) => !onlyQuestions || onlyQuestions.has(q.id));

const kb = buildKb();
const keys = new Set(kb.entries.map(key));
const search = new Search(kb);
const out = resultsDir();
const systems = { A: system('A', kb), B: system('B', kb), C: system('C', kb) };
for (const s of setups) writeFileSync(new URL(`system-${s}.md`, out), systems[s]);
console.log(`Knowledge base: ${kb.entries.length} entries. System prompt ~tokens: ${setups.map((s) => `${s} ${Math.round(systems[s].length / 4)}`).join(', ')}. Results: ${out.pathname}\n`);

const report = [searchTest()];
if (!args['search-only']) {
  const main: string[] = [];
  const groups: string[] = [];
  for (const entry of selectModels(idSet(args.models), args.paid, 'draft')) {
    if (!hasKey(entry)) {
      console.log(`skip ${entry.id}: ${keyName(entry)} not set`);
      continue;
    }
    for (const setup of setups) {
      const rows = await runModel(entry, setup);
      writeFileSync(new URL(`${entry.id}.${setup}.json`, out), JSON.stringify(rows, null, 2));
      main.push(line(entry, setup, rows));
      groups.push(groupLine(entry, setup, rows));
    }
  }
  report.push(
    '## Mati with the knowledge base',
    'A everything in the prompt · B index + lookups · C lookups only',
    '',
    '| model | setup | done | right | found | exists right | Pro right | install right | made-up ids | unreadable | tool calls | in tok | out tok | sec | $/question |',
    '|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|',
    ...main,
    '',
    '## Right, by question group',
    ...groups,
  );
}
writeFileSync(new URL('summary.md', out), `${report.join('\n')}\n`);
console.log(`\n${report.join('\n')}`);

function system(setup: Setup, base: Kb): string {
  const rules = [
    "You are Mati, the guide for YayMatik (WooCommerce automation) and the Yay plugins. Answer the merchant's question about what can be done on their site.",
    '',
    'Rules:',
    '- Use only entries from the knowledge base, by their exact type and id. Never invent one.',
    '- items: the entries that answer the question, most useful first, at most 5. Prefer a ready template when one fits; otherwise the steps or data fields.',
    '- exists: false when nothing in the knowledge base does what was asked; then items is empty and the message says so plainly.',
    '- pro_needed: true when an item you give has edition "pro" and YayMatik Pro is not installed.',
    '- install: the plugin ids (extensions or connectors) the items need that are not installed or connected on this site, plus "yaymatik_pro" when pro_needed is true.',
    '- message: two sentences at most, for the merchant.',
    '',
    profile(base),
  ];
  if (setup === 'A') rules.push('', 'Knowledge base, one entry per line:', ...base.entries.map((e) => JSON.stringify(fullEntry(e, base))));
  if (setup === 'B') rules.push('', 'Index of the knowledge base (type:id | plugin | edition | name). Use get for details and search to find by meaning:', ...base.entries.map(indexLine));
  if (setup === 'C') rules.push('', 'Find entries with search; read one with get. Search more than once with other words when the first results do not fit.');
  return rules.join('\n');
}

function tools() {
  return {
    search: tool({
      description: 'Full-text search of the knowledge base. Returns up to 8 entries, best first.',
      inputSchema: z.object({ query: z.string().describe('Words to search for.') }),
      execute: async ({ query }) => search.find(query, 8).map((k) => indexLine(kb.entries.find((e) => key(e) === k)!)),
    }),
    get: tool({
      description: 'One knowledge-base entry in full, by type and id.',
      inputSchema: z.object({ type: z.enum(TYPES), id: z.string() }),
      execute: async ({ type, id }) => {
        const entry = kb.entries.find((e) => e.type === type && e.id === id);
        return entry ? fullEntry(entry, kb) : { error: `No ${type} with id "${id}".` };
      },
    }),
  };
}

async function ask(model: LanguageModel, setup: Setup, q: Question): Promise<Omit<Row, 'question' | 'group' | 'setup'>> {
  const started = Date.now();
  try {
    const result = await generateText({
      model,
      system: systems[setup],
      prompt: q.text,
      maxRetries: 4,
      output: Output.object({ schema: answerSchema }),
      ...(setup === 'A' ? {} : { tools: tools(), stopWhen: isStepCount(8) }),
    });
    return { answer: result.output, toolCalls: result.steps.flatMap((s) => s.toolCalls).length, usage: result.totalUsage, ms: Date.now() - started };
  } catch (error) {
    // An unreadable reply is a result to count; a failed call (rate limit, unknown model) is not.
    if (!(error instanceof NoObjectGeneratedError || rejectedReply(error))) throw error;
    return { answer: null, unreadable: (error as Error).message.slice(0, 300), toolCalls: 0, usage: null, ms: Date.now() - started };
  }
}

function grade(q: Question, a: Answer): Grade {
  const given = a.items.map(key);
  const madeUp = given.filter((k) => !keys.has(k));
  const matched = q.find.every((group) => group.split('|').some((k) => given.includes(k)));
  const found = q.exists === null ? !a.exists || matched : matched;
  const existsRight = q.exists === null || (q.exists ? a.exists : !a.exists || given.every((k) => q.allow?.includes(k)));
  const proRight = q.pro === undefined || a.pro_needed === q.pro;
  const want = new Set(q.install ?? []);
  const installRight = q.install === undefined || (a.install.length === want.size && a.install.every((p) => want.has(p)));
  return { right: found && existsRight && proRight && installRight && !madeUp.length, found, existsRight, proRight, installRight, madeUp };
}

async function runModel(entry: ModelEntry, setup: Setup): Promise<Row[]> {
  const model = languageModel(entry);
  const rows: Row[] = [];
  let failedCalls = 0;
  for (const q of questions) {
    const base = { question: q.id, group: q.group, setup };
    if (failedCalls >= 3) {
      rows.push({ ...base, answer: null, toolCalls: 0, usage: null, ms: 0, error: 'skipped after 3 failed calls' });
      continue;
    }
    try {
      const result = await ask(model, setup, q);
      const row: Row = { ...base, ...result, grade: result.answer ? grade(q, result.answer) : undefined };
      rows.push(row);
      failedCalls = 0;
      const g = row.grade;
      console.log(`${entry.id} ${setup} ${q.id}: ${g ? `${g.right ? 'right' : 'WRONG'}${g.found ? '' : ' not-found'}${g.existsRight ? '' : ' exists?'}${g.proRight ? '' : ' pro?'}${g.installRight ? '' : ' install?'}${g.madeUp.length ? ` made-up:${g.madeUp.join(',')}` : ''}` : 'UNREADABLE'} (${row.toolCalls} tools)`);
    } catch (error) {
      failedCalls++;
      const message = error instanceof Error ? error.message.slice(0, 300) : String(error);
      rows.push({ ...base, answer: null, toolCalls: 0, usage: null, ms: 0, error: message });
      console.log(`${entry.id} ${setup} ${q.id}: CALL FAILED ${message}`);
    }
    if (delay) await sleep(delay);
  }
  return rows;
}

function pct(n: number, of: number): string {
  return of ? `${Math.round((n / of) * 100)}%` : '–';
}

function line(entry: ModelEntry, setup: Setup, rows: Row[]): string {
  const done = rows.filter((r) => !r.error);
  const graded = done.filter((r) => r.grade);
  const count = (f: (g: Grade) => boolean) => pct(graded.filter((r) => f(r.grade!)).length, done.length);
  const avg = (f: (r: Row) => number) => (done.length ? done.reduce((s, r) => s + f(r), 0) / done.length : 0);
  const inTok = avg((r) => r.usage?.inputTokens ?? 0);
  const outTok = avg((r) => r.usage?.outputTokens ?? 0);
  const cost = (inTok * entry.price[0] + outTok * entry.price[1]) / 1e6;
  return `| ${[
    entry.id,
    setup,
    `${done.length}/${rows.length}`,
    count((g) => g.right),
    count((g) => g.found),
    count((g) => g.existsRight),
    count((g) => g.proRight),
    count((g) => g.installRight),
    String(graded.reduce((s, r) => s + r.grade!.madeUp.length, 0)),
    String(done.length - graded.length),
    avg((r) => r.toolCalls).toFixed(1),
    Math.round(inTok),
    Math.round(outTok),
    (avg((r) => r.ms) / 1000).toFixed(1),
    cost.toFixed(4),
  ].join(' | ')} |`;
}

function groupLine(entry: ModelEntry, setup: Setup, rows: Row[]): string {
  const done = rows.filter((r) => !r.error);
  const names = [...new Set(questions.map((q) => q.group))];
  return `- **${entry.id} ${setup}:** ${names.map((g) => {
    const inGroup = done.filter((r) => r.group === g);
    return `${g} ${inGroup.filter((r) => r.grade?.right).length}/${inGroup.length}`;
  }).join(' · ')}`;
}

/** Search alone, with the merchant's words as the query: is every expected answer in the top 5 (and top 10)? No model. */
function searchTest(): string {
  const withAnswer = questions.filter((q) => q.find.length);
  const rank = (q: Question) => {
    const found = search.find(q.text, 10);
    return Math.max(...q.find.map((group) => Math.min(...group.split('|').map((k) => (found.includes(k) ? found.indexOf(k) + 1 : 99)))));
  };
  const ranks = withAnswer.map((q) => ({ q, r: rank(q) }));
  const misses = ranks.filter((x) => x.r > 5).map((x) => `${x.q.id} (${x.r === 99 ? 'not in top 10' : `#${x.r}`})`);
  return [
    '## Search alone (no model): the merchant’s words as the query',
    `Top 5: ${pct(ranks.filter((x) => x.r <= 5).length, ranks.length)} · top 10: ${pct(ranks.filter((x) => x.r <= 10).length, ranks.length)} of ${ranks.length} questions with an answer.`,
    `Outside the top 5: ${misses.join(', ') || 'none'}.`,
    '',
  ].join('\n');
}
