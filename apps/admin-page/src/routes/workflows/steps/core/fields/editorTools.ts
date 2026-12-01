import { createContext, useContext } from 'react';
import type { EmailPreview } from '@yaymatik/types';

/** The open step's iframe editor, from the panel: its URL for the unsaved step, and writing its field. Null outside. */
export interface EditorTools {
  open: () => Promise<{ url: string; sample: { orderId: number | null; userId: number | null } }>;
  save: (field: string, value: string | number) => void;
  /** The email as it would send with the editor's unsaved design; rejects with why it can't be shown. */
  preview: (design: EditorDesign) => Promise<EmailPreview>;
}

export interface EditorDesign {
  subject?: string;
  html: string;
}

export const EditorToolsContext = createContext<EditorTools | null>(null);

export const useEditorTools = () => useContext(EditorToolsContext);
