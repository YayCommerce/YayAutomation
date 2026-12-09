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
};

const keys = {
  google: 'GOOGLE_GENERATIVE_AI_API_KEY',
  groq: 'GROQ_API_KEY',
  openrouter: 'OPENROUTER_API_KEY',
} as const;

export function loadModels(): ModelEntry[] {
  return JSON.parse(readFileSync(new URL('../models.json', import.meta.url), 'utf8')) as ModelEntry[];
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
