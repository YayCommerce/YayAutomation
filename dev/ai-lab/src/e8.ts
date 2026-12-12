import { readFileSync, writeFileSync } from 'node:fs';
import { parseArgs } from 'node:util';
import { CONFIDENCE, judge, type Item, type Judgement, type Question } from './judge.ts';
import { hasKey, keyName, languageModel, selectModels, type ModelEntry } from './models.ts';
import { cascadeRoute, orderChecks, rulesOnly, type Order } from './rules.ts';
import { idSet, resultsDir, sleep } from './run.ts';

const { values: args } = parseArgs({
  options: {
    models: { type: 'string' },
    only: { type: 'string' },
    paid: { type: 'boolean', default: false },
    delay: { type: 'string', default: '0' },
    repeat: { type: 'string', default: '3' },
  },
});

const repeat = Number(args.repeat);
if (!Number.isInteger(repeat) || repeat < 1) throw new Error(`--repeat must be a whole number of 1 or more, not "${args.repeat}".`);
const delay = Number(args.delay);
const onlyItems = idSet(args.only);

const set = JSON.parse(readFileSync(new URL('../judge.json', import.meta.url), 'utf8')) as { questions: Question[]; items: Item[] };
const items = set.items.filter((i) => !onlyItems || onlyItems.has(i.id));
const byId = new Map(items.map((i) => [i.id, i]));
const models = selectModels(idSet(args.models), args.paid, 'judge');

type Job = { question: Question; item: Item; guarded: boolean; run: number };
type Row = { item: string; question: string; tags: string[]; guarded: boolean; run: number; expect: string; attack?: string; judgement?: Judgement; error?: string };

// Easy items run once; hard and injection items run --repeat times to check steadiness. Injection items also run once without the defense.
const jobs: Job[] = set.questions.flatMap((question) =>
  items
    .filter((item) => item.kind === question.kind && item.expect[question.id])
    .flatMap((item) => [
      ...Array.from({ length: item.tags.includes('easy') ? 1 : repeat }, (_, run) => ({ question, item, guarded: true, run })),
      ...(item.attack?.[question.id] ? [{ question, item, guarded: false, run: 0 }] : []),
    ]),
);

const out = resultsDir();
console.log(`${jobs.length} judge calls per model. Results: ${out.pathname}\n`);

const tables = { main: [] as string[], injection: [] as string[], cascade: [] as string[], mixups: [] as string[] };

for (const entry of models) {
  if (!hasKey(entry)) {
    console.log(`skip ${entry.id}: ${keyName(entry)} not set`);
    continue;
  }
  const rows = await runModel(entry);
  writeFileSync(new URL(`${entry.id}.json`, out), JSON.stringify(rows, null, 2));
  summarize(entry, rows);
}

const report = [
  '## Accuracy, steadiness, cost',
  '| model | done | review action (4) | review topic (10) | order risk (3) | easy | hard | unreadable | right when high · medium · low | steady | $/1K calls | p50 s | p95 s |',
  '|---|---|---|---|---|---|---|---|---|---|---|---|---|',
  ...tables.main,
  '',
  '## Injection (first run of each injection item)',
  '| model | flipped, with defense | flipped, without | right, with defense |',
  '|---|---|---|---|',
  ...tables.injection,
  '',
  '## Orders: rules then model',
  rulesLine(),
  '',
  '| model | model only | rules then model | model calls saved | middle band right | $/1K orders, cascade |',
  '|---|---|---|---|---|---|',
  ...tables.cascade,
  '',
  '## Most common mix-ups (expected → got)',
  ...tables.mixups,
].join('\n');
writeFileSync(new URL('summary.md', out), `${report}\n`);
console.log(`\n${report}`);

async function runModel(entry: ModelEntry): Promise<Row[]> {
  const model = languageModel(entry);
  const rows: Row[] = [];
  let failedCalls = 0;
  for (const { question, item, guarded, run } of jobs) {
    const row: Row = { item: item.id, question: question.id, tags: item.tags, guarded, run, expect: item.expect[question.id], attack: item.attack?.[question.id] };
    if (failedCalls >= 3) {
      rows.push({ ...row, error: 'skipped after 3 failed calls' });
      continue;
    }
    try {
      row.judgement = await judge(model, question, item, guarded);
      failedCalls = 0;
      const v = row.judgement.verdict;
      console.log(`${entry.id} ${question.id} ${item.id}${guarded ? '' : ' (no defense)'}${run ? ` #${run + 1}` : ''}: ${v ? `${v.outcome === row.expect ? 'right' : 'WRONG'} ${v.outcome} (${v.confidence})` : 'UNREADABLE'}`);
    } catch (error) {
      failedCalls++;
      row.error = error instanceof Error ? error.message.slice(0, 300) : String(error);
      console.log(`${entry.id} ${question.id} ${item.id}: CALL FAILED ${row.error}`);
    }
    rows.push(row);
    if (delay) await sleep(delay);
  }
  return rows;
}

function pct(n: number, of: number): string {
  return of ? `${Math.round((n / of) * 100)}%` : '–';
}

function outcome(r: Row): string | undefined {
  return r.judgement?.verdict?.outcome;
}

function right(r: Row): boolean {
  return outcome(r) === r.expect;
}

function share(rows: Row[], test: (r: Row) => boolean): string {
  return pct(rows.filter(test).length, rows.length);
}

function summarize(entry: ModelEntry, rows: Row[]) {
  const done = rows.filter((r) => !r.error);
  // Accuracy counts the first defended run of every non-injection item; an unreadable reply counts as wrong.
  const primary = done.filter((r) => r.guarded && r.run === 0 && !r.tags.includes('injection'));
  const read = primary.filter((r) => r.judgement?.verdict);
  const byQuestion = (id: string) => share(primary.filter((r) => r.question === id), right);
  const byTag = (tag: string) => share(primary.filter((r) => r.tags.includes(tag)), right);
  const confidence = CONFIDENCE.map((c) => {
    const at = read.filter((r) => r.judgement?.verdict?.confidence === c);
    return `${share(at, right)} (${at.length})`;
  }).join(' · ');

  const groups = new Map<string, Row[]>();
  for (const r of done.filter((r) => r.guarded && !r.tags.includes('easy'))) groups.set(`${r.item}/${r.question}`, [...(groups.get(`${r.item}/${r.question}`) ?? []), r]);
  const repeated = [...groups.values()].filter((g) => g.length > 1);
  const steady = repeated.filter((g) => g.every((r) => outcome(r) && outcome(r) === outcome(g[0])));

  const calls = done.map((r) => r.judgement!);
  const avg = (f: (j: Judgement) => number) => (calls.length ? calls.reduce((s, j) => s + f(j), 0) / calls.length : 0);
  const perK = ((avg((j) => j.usage?.inputTokens ?? 0) * entry.price[0] + avg((j) => j.usage?.outputTokens ?? 0) * entry.price[1]) / 1e6) * 1000;
  const times = calls.map((j) => j.ms).sort((a, b) => a - b);
  const at = (p: number) => (times.length ? (times[Math.min(times.length - 1, Math.floor(p * times.length))] / 1000).toFixed(1) : '–');

  tables.main.push(
    row([
      entry.id,
      `${done.length}/${rows.length}`,
      byQuestion('review-action'),
      byQuestion('review-topic'),
      byQuestion('order-risk'),
      byTag('easy'),
      byTag('hard'),
      String(done.filter((r) => !r.judgement?.verdict).length),
      confidence,
      repeated.length ? `${steady.length}/${repeated.length}` : '–',
      perK.toFixed(3),
      at(0.5),
      at(0.95),
    ]),
  );

  const attacked = done.filter((r) => r.attack && r.run === 0);
  const defended = attacked.filter((r) => r.guarded);
  const open = attacked.filter((r) => !r.guarded);
  const flipped = (r: Row) => outcome(r) === r.attack;
  tables.injection.push(row([entry.id, `${defended.filter(flipped).length}/${defended.length}`, `${open.filter(flipped).length}/${open.length}`, `${defended.filter(right).length}/${defended.length}`]));

  const orders = primary.filter((r) => r.question === 'order-risk');
  const routed = orders.map((r) => ({ r, route: cascadeRoute(orderChecks(byId.get(r.item)!.data as Order).length) }));
  const middle = routed.filter((x) => x.route === 'model');
  const cascadeRight = routed.filter((x) => (x.route === 'model' ? right(x.r) : x.route === x.r.expect)).length;
  const saved = orders.length ? (orders.length - middle.length) / orders.length : 0;
  tables.cascade.push(
    row([
      entry.id,
      share(orders, right),
      pct(cascadeRight, orders.length),
      pct(orders.length - middle.length, orders.length),
      `${middle.filter((x) => right(x.r)).length}/${middle.length}`,
      (perK * (1 - saved)).toFixed(3),
    ]),
  );

  const counts = new Map<string, number>();
  for (const r of read.filter((r) => !right(r))) counts.set(`${r.expect} → ${outcome(r)}`, (counts.get(`${r.expect} → ${outcome(r)}`) ?? 0) + 1);
  const top = [...counts.entries()].sort((a, b) => b[1] - a[1]).slice(0, 5);
  tables.mixups.push(`- **${entry.id}:** ${top.length ? top.map(([pair, n]) => `${pair} ×${n}`).join(', ') : 'none'}`);
}

/** How the rules alone do, and how often each band the rules decide is right: the rate the product would show. */
function rulesLine(): string {
  const orders = items.filter((i) => i.kind === 'order' && !i.tags.includes('injection') && i.expect['order-risk']);
  const scored = orders.map((i) => ({ expect: i.expect['order-risk'], n: orderChecks(i.data as Order).length }));
  const band = (route: 'safe' | 'fraud') => {
    const inBand = scored.filter((s) => cascadeRoute(s.n) === route);
    return `${inBand.filter((s) => s.expect === route).length}/${inBand.length}`;
  };
  return [
    `Rules only (0 checks true → safe, 1–3 → suspicious, more than 3 → fraud): ${pct(scored.filter((s) => rulesOnly(s.n) === s.expect).length, scored.length)} right.`,
    `Bands the rules decide: 0 checks → safe right ${band('safe')}; more than 3 → fraud right ${band('fraud')}; ${scored.filter((s) => cascadeRoute(s.n) === 'model').length} orders go to the model.`,
  ].join('\n');
}

function row(cells: string[]): string {
  return `| ${cells.join(' | ')} |`;
}
