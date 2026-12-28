import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { createWorkflow } from '../../api/workflow.api';
import { findTemplate } from '../../templates';
import TemplatePreviewPage from './TemplatePreviewPage';

vi.mock('@/components/ui/sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../shared/canvas/ReadOnlyCanvas', () => ({ ReadOnlyCanvas: () => null }));
vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  createWorkflow: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.body.appendChild(document.createElement('div'));
  root = createRoot(container);
  vi.mocked(createWorkflow).mockReset();
  vi.mocked(createWorkflow).mockResolvedValue({ id: '42' } as Awaited<ReturnType<typeof createWorkflow>>);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

describe('TemplatePreviewPage, Use template', () => {
  it('posts the template’s id with its name and graph', async () => {
    act(() =>
      root.render(
        <QueryClientProvider client={new QueryClient()}>
          <MemoryRouter initialEntries={['/workflows/templates/welcome-email']}>
            <Routes>
              <Route path="/workflows/templates/:templateId" element={<TemplatePreviewPage />} />
              <Route path="/workflows/42/edit" element={null} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>,
      ),
    );
    const use = [...container.querySelectorAll('button')].find((button) => button.textContent === 'Use template')!;
    await act(async () => use.click());
    const template = findTemplate('welcome-email')!;
    expect(createWorkflow).toHaveBeenCalledOnce();
    expect(vi.mocked(createWorkflow).mock.calls[0][0]).toEqual({
      name: template.name,
      graph: template.graph,
      template: 'welcome-email',
    });
  });
});
