import { act } from 'react';
import type { Workflow, WorkflowGraph } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { addNode, setNodeStep } from '../../model/graph';
import { EditorContext, type EditorState } from './editor.context';
import { InsertStepButton } from './InsertableEdge';
import { useWorkflowForm, WorkflowFormContext, type WorkflowForm } from './useWorkflowForm';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

/** Order paid → Add order note. */
const graph = (): WorkflowGraph => {
  const start: WorkflowGraph = {
    nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_paid', config: {} } }],
    edges: [],
  };
  return setNodeStep(addNode(start, 't', 'action', undefined, 'note'), 'note', 'add_order_note');
};

function Harness({ editor, state }: { editor: { form?: WorkflowForm }; state: EditorState }) {
  const form = useWorkflowForm({ draft: graph(), graph: graph() } as Workflow);
  Object.assign(editor, { form });
  return (
    <WorkflowFormContext.Provider value={form}>
      <EditorContext.Provider value={state}>
        <InsertStepButton edgeId="e-t-note" source="t" target="note" hover={false} />
      </EditorContext.Provider>
    </WorkflowFormContext.Provider>
  );
}

const key = (target: EventTarget, name: string) =>
  act(() => {
    target.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true }));
  });
const menuItems = () => [...document.querySelectorAll('[role="menuitem"]')].map((item) => item.textContent);

describe('InsertStepButton', () => {
  it('is named for the two steps, in tab order, opens with Enter and closes with Escape', () => {
    const state: EditorState = { openNodeId: null, openPanel: vi.fn(), issueModes: new Map(), requestDelete: vi.fn() };
    act(() => root.render(<Harness editor={{}} state={state} />));
    const button = container.querySelector<HTMLButtonElement>(
      'button[aria-label="Insert a step between Order paid and Add order note"]',
    )!;
    expect(button).not.toBeNull();
    expect(button.tabIndex).toBe(0);

    act(() => button.focus());
    key(button, 'Enter');
    expect(menuItems()).toContain('Action');
    expect(menuItems()).toContain('Condition');

    key(document.activeElement ?? document, 'Escape');
    expect(menuItems()).toEqual([]);
  });

  it('inserts the step in one change and opens its panel', () => {
    const editor: { form?: WorkflowForm } = {};
    const state: EditorState = { openNodeId: null, openPanel: vi.fn(), issueModes: new Map(), requestDelete: vi.fn() };
    act(() => root.render(<Harness editor={editor} state={state} />));
    const button = container.querySelector<HTMLButtonElement>('button[aria-label^="Insert a step between"]')!;
    act(() => button.focus());
    key(button, 'Enter');
    const set = vi.spyOn(editor.form!, 'setFieldValue');
    const action = [...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find(
      (item) => item.textContent === 'Action',
    )!;
    act(() => action.click());

    expect(set).toHaveBeenCalledTimes(1);
    const added = editor.form!.state.values.graph.nodes.at(-1)!;
    expect(added.kind).toBe('action');
    expect(state.openPanel).toHaveBeenCalledWith(added.id);
    expect(editor.form!.state.values.graph.edges.map(({ source, target }) => `${source}→${target}`)).toEqual([
      `t→${added.id}`,
      `${added.id}→note`,
    ]);
  });
});
