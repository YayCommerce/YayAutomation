import { mkdirSync } from 'node:fs';

/** A new results/<time>/ folder for this run. */
export function resultsDir(): URL {
  const out = new URL(`../results/${new Date().toISOString().replace(/[:.]/g, '-')}/`, import.meta.url);
  mkdirSync(out, { recursive: true });
  return out;
}

export const sleep = (ms: number) => new Promise((done) => setTimeout(done, ms));

export const idSet = (list: string | undefined) => (list ? new Set(list.split(',')) : null);
