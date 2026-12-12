import type { Catalog, CatalogField, Graph } from './wp.ts';

// Long option lists (countries, currencies) cost thousands of tokens and never help a draft.
const MAX_OPTIONS = 12;

function options(list?: { value: string }[]): string {
  if (!list?.length) return '';
  if (list.length > MAX_OPTIONS) return ` (${list.length} options, e.g. ${list.slice(0, 3).map((o) => o.value).join(', ')})`;
  return ` (${list.map((o) => o.value).join(' | ')})`;
}

function field(f: CatalogField): string {
  const def = f.default === undefined || f.default === '' ? '' : ` default ${JSON.stringify(f.default)}`;
  return `${f.key}: ${f.type}${f.required ? ', required' : ''}${options(f.options)}${def}`;
}

function bare(graph: Graph): Graph {
  return { nodes: graph.nodes.map(({ position: _p, ...n }) => n), edges: graph.edges };
}

/** The fixed system prompt: rules, then every step, data field and template. Same bytes every call, so providers can cache it. */
export function systemPrompt(c: Catalog): string {
  const steps = Object.entries(c.steps)
    .map(([id, s]) => {
      const fields = s.fields.map((f) => `    - ${field(f)}`).join('\n');
      const outputs = s.outputs?.length ? `\n  outputs: ${s.outputs.map((o) => o.key).join(', ')}` : '';
      return `- ${id} [${s.kind}, ${s.plugin}]: ${s.label}. ${s.description}${fields ? `\n  config:\n${fields}` : ''}${outputs}`;
    })
    .join('\n');
  const data = c.data
    .map((d) => `- ${d.id}: ${d.description}\n  ${d.fields.map((f) => `${f.key} (${f.type})${options(f.options)}`).join('; ')}`)
    .join('\n');
  const templates = c.templates
    .map((t) => `### ${t.name} (${t.plugin})\n${t.description}\n${JSON.stringify(bare(t.graph))}`)
    .join('\n\n');

  return `You draft automation workflows for YayMatik, a WooCommerce automation plugin.
The merchant describes what they want. You return one workflow draft as JSON. The merchant reviews it before turning it on.

## Rules
- Use only the steps listed under "Steps". Never invent a step id, a config key or a plugin.
- A workflow has exactly one trigger node. Every other node is reached from it through edges.
- Node: { id, kind: "trigger" | "condition" | "action", data: { block: <step id>, config: <object> } }. Ids: letters, digits, _ and -.
- Edge: { id, source, target }. An edge leaving a condition also has sourceHandle "then" (rules match) or "otherwise".
- Condition config: { match: "all" | "any", rules: [ { field: <data field key>, operator, value } ] }.
- Text can insert data with {{ key }}, e.g. {{ customer.first_name | default: "there" }}. Email messages are HTML.
- A later step can insert an earlier step's output with {{ steps.<node id>.<output> }}, and the trigger's with {{ trigger.<output> }}.
- Use a step from another plugin (yayloyalty, yaywholesale, yaymail, yaymagic, yaysmtp) only when the request needs what it does.
- If no listed step can do what the merchant asks, set possible to false, explain why in reason, and return an empty graph.

## Operators
${JSON.stringify(c.operators)}

## Steps
${steps}

## Data fields
${data}

## Templates (examples of good workflows)
${templates}`;
}
