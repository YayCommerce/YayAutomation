import type { NodeProps } from '@xyflow/react';

import type { BodyNode } from './flow';

/** The box behind a For each's body steps: shows which steps run once per item. */
export function LoopBody({ data }: NodeProps<BodyNode>) {
  return (
    <div
      aria-hidden
      className="border-muted-foreground/30 bg-muted-foreground/5 rounded-2xl border border-dashed"
      style={{ width: data.width, height: data.height }}
    />
  );
}
