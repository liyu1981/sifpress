import { createFileRoute } from '@tanstack/react-router';
import { z } from 'zod';
import { EditorPage } from '@/pages/editor';

const newEditorSearchSchema = z.object({
  from: z.coerce.number().int().positive().optional(),
});

export const Route = createFileRoute('/admin/editor/new')({
  validateSearch: newEditorSearchSchema,
  component: EditorNewRoute,
});

function EditorNewRoute() {
  const { from } = Route.useSearch();
  return <EditorPage slug={null} fromNoteId={from} />;
}
