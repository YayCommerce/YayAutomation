import { readFileSync } from 'node:fs';
import { createGoogleGenerativeAI } from '@ai-sdk/google';
import { createGroq } from '@ai-sdk/groq';
import { createOpenRouter } from '@openrouter/ai-sdk-provider';
import type { LanguageModel } from 'ai';

export type ModelEntry = {
  id: string;
  provider: 'google' | 'groq' | 'openrouter';
  model: string;
  /** USD per million tokens: [input, output]. */
  price: [number, number];
  paid?: boolean;
  /** Only for the judge experiment: too small for drafting. */
  judgeOnly?: boolean;
};

const keys = {
  google: 'GOOGLE_GENERATIVE_AI_API_KEY',
  groq: 'GROQ_API_KEY',
  openrouter: 'OPENROUTER_API_KEY',
} as const;

function loadModels(): ModelEntry[] {
  return JSON.parse(readFileSync(new URL('../models.json', import.meta.url), 'utf8')) as ModelEntry[];
}

/** The models a run uses: the ids asked for (or all), paid ones only with --paid, judge-only ones only for the judge. */
export function selectModels(ids: Set<string> | null, paid: boolean, job: 'draft' | 'judge'): ModelEntry[] {
  return loadModels().filter((m) => (!ids || ids.has(m.id)) && (!m.paid || paid) && (job === 'judge' || !m.judgeOnly));
}

export function hasKey(entry: ModelEntry): boolean {
  return Boolean(process.env[keys[entry.provider]]);
}

export function keyName(entry: ModelEntry): string {
  return keys[entry.provider];
}

export function languageModel(entry: ModelEntry): LanguageModel {
  switch (entry.provider) {
    case 'google':
      return createGoogleGenerativeAI()(entry.model);
    case 'groq':
      return createGroq()(entry.model);
    case 'openrouter':
      return createOpenRouter({ apiKey: process.env.OPENROUTER_API_KEY })(entry.model);
  }
}
