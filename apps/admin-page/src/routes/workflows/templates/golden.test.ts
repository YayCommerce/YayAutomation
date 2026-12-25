import { expect, it } from 'vitest';

import { templates } from './index';

const edition = process.env.YAYMATIK_EDITION === 'lite' ? 'lite' : 'pro';

it('dumps the core templates in list order', async () => {
  const core = templates
    .filter((template) => !template.plugin)
    .map(({ id, name, description, category, workflow, createdAt, graph }) => ({
      id,
      name,
      description,
      category,
      workflow,
      createdAt,
      graph,
    }));
  await expect(`${JSON.stringify(core, null, 2)}\n`).toMatchFileSnapshot(
    `../../../../../../tests/fixtures/core-templates-${edition}.json`,
  );
});
