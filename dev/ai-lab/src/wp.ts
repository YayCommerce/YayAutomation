import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const phpDir = resolve(dirname(fileURLToPath(import.meta.url)), '../php');
const tmp = mkdtempSync(join(tmpdir(), 'ai-lab-'));

function wpRoot(): string {
  let dir = phpDir;
  while (dir !== dirname(dir)) {
    if (existsSync(join(dir, 'wp-config.php'))) return dir;
    dir = dirname(dir);
  }
  throw new Error('No wp-config.php above dev/ai-lab: run the lab inside a local WordPress.');
}

const root = wpRoot();

function evalFile(file: string, args: string[] = []): string {
  return execFileSync('wp', ['eval-file', join(phpDir, file), ...args, `--path=${root}`], {
    encoding: 'utf8',
    maxBuffer: 64 * 1024 * 1024,
  });
}

export type Catalog = {
  steps: Record<string, CatalogStep>;
  data: CatalogData[];
  operators: unknown;
  templates: CatalogTemplate[];
  plugins: unknown;
};
export type CatalogStep = {
  kind: 'trigger' | 'condition' | 'action';
  plugin: string;
  label: string;
  description: string;
  fields: CatalogField[];
  outputs?: { key: string; label: string; type: string }[];
};
export type CatalogField = {
  key: string;
  type: string;
  label: string;
  required?: boolean;
  default?: unknown;
  options?: { value: string; label: string }[];
};
export type CatalogData = {
  id: string;
  label: string;
  description: string;
  fields: { key: string; label: string; type: string; options?: { value: string }[]; block?: boolean }[];
};
export type CatalogTemplate = { id: string; name: string; description: string; plugin: string; graph: Graph };

export type Graph = {
  nodes: { id: string; kind: string; position?: { x: number; y: number }; data: { block: string; config: unknown } }[];
  edges: { id: string; source: string; target: string; sourceHandle?: string }[];
};
export type Issue = { code: string; message: string; field?: string; nodeId?: string };

export function catalog(): Catalog {
  return JSON.parse(evalFile('catalog.php')) as Catalog;
}

export function validate(name: string, graph: Graph): Issue[] {
  const file = join(tmp, 'draft.json');
  writeFileSync(file, JSON.stringify({ name, graph }));
  return (JSON.parse(evalFile('validate.php', [file])) as { errors: Issue[] }).errors;
}

export type KbSource = {
  steps: { id: string; plugin: string; kind: string; label: string; description: string }[];
  fields: { key: string; label: string; group: string }[];
  templates: { id: string; plugin: string; name: string; description: string }[];
  plugins: { id: string; label: string; description: string }[];
  pro_steps: string[];
  pro_fields: string[];
};

export function kbSource(): KbSource {
  return JSON.parse(evalFile('kb.php')) as KbSource;
}
