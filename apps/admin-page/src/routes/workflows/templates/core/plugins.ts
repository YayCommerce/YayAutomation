import type { WorkflowGraph, WorkflowPlugin } from '@yaymatik/types';

import { stepOf } from '../../steps';
import { pluginOfPath } from '../../steps/core/data';
import { templatePaths } from '../../steps/core/template';

const strings = (value: unknown): string[] =>
  typeof value === 'string' ? [value] : value && typeof value === 'object' ? Object.values(value).flatMap(strings) : [];

/**
 * What a template needs installed: the plugins its steps come from, in step order, then those whose data its
 * conditions and texts read.
 */
export function pluginsOf(graph: WorkflowGraph): WorkflowPlugin[] {
  const steps = graph.nodes.map((node) => stepOf(node.data)?.plugin);
  // A rule holds its field's key as a plain string; a text holds paths in merge tags.
  const data = graph.nodes
    .flatMap((node) => strings(node.data.config))
    .flatMap((text) => [text, ...templatePaths(text)])
    .map(pluginOfPath);
  return [...new Set([...steps, ...data])].filter((plugin) => plugin !== undefined);
}
