import type { Workflow, WorkflowGraph, WorkflowNode } from '@yaymatik/types';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { deleteNotes } from './deleteNotes';

const node = (block: string, config: Record<string, unknown>) =>
  ({ id: block, kind: 'action', position: { x: 0, y: 0 }, data: { block, config } }) as WorkflowNode;
const graph = (...nodes: WorkflowNode[]): WorkflowGraph => ({ nodes, edges: [] });
const workflow = (live: WorkflowGraph, draft: WorkflowGraph | null = null) => ({ graph: live, draft }) as Workflow;

describe('deleteNotes', () => {
  const steps = window.yayMatikMeta.automation.steps as Record<string, unknown>;
  beforeEach(() => {
    steps.acme_mail = { editor: { field: 'design_id', button: 'Customize', deleteNote: 'Acme designs go too.' } };
    steps.acme_plain = { editor: { field: 'design_id', button: 'Customize' } };
  });
  afterEach(() => {
    delete steps.acme_mail;
    delete steps.acme_plain;
  });

  it('names a plugin once, for a filled editor field in the live graph or the draft', () => {
    expect(
      deleteNotes([
        workflow(graph(node('acme_mail', { design_id: 'd1' }))),
        workflow(graph(node('acme_mail', { design_id: '' })), graph(node('acme_mail', { design_id: 'd2' }))),
      ]),
    ).toEqual(['Acme designs go too.']);
  });

  it('says nothing for an empty field, a plugin without a note, or a core step', () => {
    expect(
      deleteNotes([
        workflow(
          graph(
            node('acme_mail', { design_id: '' }),
            node('acme_plain', { design_id: 'd1' }),
            node('send_email', { subject: 'Hi' }),
          ),
        ),
      ]),
    ).toEqual([]);
  });
});
