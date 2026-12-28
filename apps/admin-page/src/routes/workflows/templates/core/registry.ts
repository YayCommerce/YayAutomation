import type { WorkflowTemplate } from '@yaymatik/types';

/** Lists templates and finds one by id. */
export function createTemplateRegistry(list: WorkflowTemplate[]) {
  const byId = new Map(list.map((template) => [template.id, template]));
  return {
    templates: list,
    findTemplate: (id: string) => byId.get(id),
    /** The other templates of the same workflow, in list order. */
    versionsOf: (template: WorkflowTemplate) =>
      list.filter((other) => other.workflow === template.workflow && other.id !== template.id),
  };
}
