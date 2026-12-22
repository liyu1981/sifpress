import { createFileRoute } from '@tanstack/react-router';
import { WriteboxPage } from '@/pages/writebox';

export const Route = createFileRoute('/admin/writebox/')({
  component: WriteboxRoute,
});

function WriteboxRoute() {
  return <WriteboxPage />;
}
