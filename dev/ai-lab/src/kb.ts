import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { kbSource } from './wp.ts';

export const TYPES = ['plugin', 'step', 'template', 'field'] as const;
type Type = (typeof TYPES)[number];

export type Entry = {
  type: Type;
  id: string;
  name: string;
  purpose: string;
  plugin: string;
  edition: 'free' | 'pro' | '';
  kind?: string;
  uses?: string[];
  related: string;
};

export type Kb = { entries: Entry[]; installed: string[] };

type Extra = {
  installed: string[];
  plugins: { id: string; kind: string; name: string; purpose: string; related: string }[];
  steps: { id: string; plugin: string; kind: string; name: string; purpose: string; edition: 'free' | 'pro'; related: string }[];
  templates: { id: string; plugin: string; name: string; purpose: string; edition: 'free' | 'pro'; uses: string[]; related: string }[];
  related: Record<string, string>;
};

export const key = (e: { type: string; id: string }) => `${e.type}:${e.id}`;

const PLUGIN_IDS = ['yayloyalty', 'yaywholesale', 'yaypricing', 'yaysmtp', 'yaymail', 'yaymagic'];

// Core templates live in the admin app's TS files, which import UI code; the lab reads their id, name and description as text.
function coreTemplates(): Entry[] {
  const apps = new URL('../../../apps/admin-page/src/', import.meta.url);
  const dirs: [string, 'free' | 'pro'][] = [
    ['routes/workflows/templates/', 'free'],
    ['pro/routes/workflows/templates/', 'pro'],
  ];
  return dirs.flatMap(([dir, edition]) =>
    readdirSync(new URL(dir, apps)).flatMap((name) => {
      const file = new URL(`${dir}${name}/index.ts`, apps);
      if (!existsSync(file)) return [];
      const text = readFileSync(file, 'utf8');
      const found = text.matchAll(/id: '([^']+)',\s*(?:category: '[^']+',\s*)?name: __\(\s*'([^']+)'[\s\S]*?description: __\(\s*'((?:[^'\\]|\\.)+)'/g);
      return [...found].map(([, id, title, purpose]) => ({ type: 'template' as const, id, name: title, purpose: purpose.replace(/\\'/g, "'"), plugin: 'yaymatik', edition, related: '' }));
    }),
  );
}

export function buildKb(): Kb {
  const src = kbSource();
  const extra = JSON.parse(readFileSync(new URL('../kb-extra.json', import.meta.url), 'utf8')) as Extra;
  const entries: Entry[] = [
    ...src.plugins.map((p) => ({ type: 'plugin' as const, id: p.id, name: p.label, purpose: p.description, plugin: p.id, edition: '' as const, related: '' })),
    ...extra.plugins.map((p) => ({ type: 'plugin' as const, id: p.id, name: p.name, purpose: p.purpose, plugin: p.id, edition: '' as const, kind: p.kind, related: p.related })),
    ...src.steps.map((s) => ({ type: 'step' as const, id: s.id, name: s.label, purpose: s.description, plugin: s.plugin, kind: s.kind, edition: src.pro_steps.includes(s.id) ? ('pro' as const) : ('free' as const), related: '' })),
    ...extra.steps.map((s) => ({ type: 'step' as const, ...s })),
    ...src.fields.map((f) => ({
      type: 'field' as const,
      id: f.key,
      name: f.label,
      purpose: `${f.group}: ${f.label}.`,
      plugin: PLUGIN_IDS.find((p) => f.key.includes(p)) ?? 'woocommerce',
      edition: src.pro_fields.includes(f.key) ? ('pro' as const) : ('free' as const),
      related: '',
    })),
    ...coreTemplates(),
    ...src.templates.map((t) => ({ type: 'template' as const, id: t.id, name: t.name, purpose: t.description, plugin: t.plugin, edition: 'free' as const, related: '' })),
    ...extra.templates.map((t) => ({ type: 'template' as const, ...t })),
  ];
  for (const e of entries) e.related ||= extra.related[e.id] ?? '';
  return { entries, installed: extra.installed };
}

/** One line per entry: what the model always sees in the index setup. */
export function indexLine(e: Entry): string {
  return [key(e), e.plugin, e.edition || '-', e.name].join(' | ');
}

/** The whole entry, as a lookup returns it and the "everything" setup sends it. */
export function fullEntry(e: Entry, kb: Kb): Record<string, unknown> {
  return { ...e, key: key(e), installed: kb.installed.includes(e.plugin) };
}

/** The site profile every setup gets. */
export function profile(kb: Kb): string {
  return `Installed or connected on this site: ${kb.installed.join(', ')}. YayMatik Pro is ${kb.installed.includes('yaymatik_pro') ? '' : 'not '}installed.`;
}

const STOP = new Set('a an and are can do does for from how i if in is it me my of on or our the their them they this to we what when where which who with you your'.split(' '));

/** Full-text search over name, purpose and related words; related words weigh less, so their matches rank lower. */
export class Search {
  private db = new DatabaseSync(':memory:');

  constructor(kb: Kb) {
    this.db.exec("CREATE VIRTUAL TABLE kb USING fts5(key UNINDEXED, name, purpose, related, tokenize='porter')");
    const insert = this.db.prepare('INSERT INTO kb VALUES (?, ?, ?, ?)');
    for (const e of kb.entries) insert.run(key(e), `${e.name} ${e.id.replace(/[_.-]/g, ' ')}`, e.purpose, e.related);
  }

  /** Entry keys, best first. */
  find(text: string, limit: number): string[] {
    const words = text
      .toLowerCase()
      .split(/[^a-z0-9]+/)
      .filter((w) => w.length > 1 && !STOP.has(w));
    if (!words.length) return [];
    const query = words.map((w) => `"${w}"`).join(' OR ');
    const rows = this.db.prepare('SELECT key FROM kb WHERE kb MATCH ? ORDER BY bm25(kb, 0, 10, 4, 1.5) LIMIT ?').all(query, limit) as { key: string }[];
    return rows.map((r) => r.key);
  }
}
