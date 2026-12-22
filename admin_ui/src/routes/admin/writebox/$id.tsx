import { createFileRoute } from '@tanstack/react-router';
import { WriteboxEditorPage } from '@/pages/writebox-editor';

export const Route = createFileRoute('/admin/writebox/$id')({
  component: WriteboxEditorRoute,
});

function WriteboxEditorRoute() {
  const { id } = Route.useParams();
  return <WriteboxEditorPage id={Number(id)} />;
}
