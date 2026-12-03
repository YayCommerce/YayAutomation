import type { Workflow, WorkflowGraph } from '@yaymatik/types';

/**
 * What another plugin deletes with these workflows (its `editor.delete_note`), once each: for its steps whose
 * editor field is filled, in the live graph or the draft. Empty when none.
 */
export function deleteNotes(workflows: Workflow[]): string[] {
  const notes = new Set<string>();
  const graphs = workflows.flatMap((workflow): WorkflowGraph[] =>
    workflow.draft ? [workflow.graph, workflow.draft] : [workflow.graph],
  );
  for (const node of graphs.flatMap((graph) => graph?.nodes ?? [])) {
    const editor = node.data.block ? window.yayMatikMeta.automation.steps[node.data.block]?.editor : undefined;
    const value = editor?.deleteNote ? node.data.config?.[editor.field] : undefined;
    if (editor?.deleteNote && value !== undefined && value !== null && value !== '') notes.add(editor.deleteNote);
  }
  return [...notes];
}
