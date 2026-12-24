import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { describe, expect, it } from 'vitest';

import { RetriesSelect } from './RetriesSelect';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

describe('RetriesSelect', () => {
  it('adds what a retry of the step may do under the timing', () => {
    const container = document.createElement('div');
    const root = createRoot(container);
    act(() => root.render(<RetriesSelect value={0} note="A retry may post the message twice." onChange={() => {}} />));
    expect(container.textContent).toContain(
      'then 3 hours. The run waits meanwhile. A retry may post the message twice.',
    );
    act(() => root.render(<RetriesSelect value={0} note="" onChange={() => {}} />));
    expect(container.textContent).not.toContain('twice');
    act(() => root.unmount());
  });
});
