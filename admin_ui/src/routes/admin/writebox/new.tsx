import { useMutation } from '@tanstack/react-query';
import { createFileRoute, useNavigate } from '@tanstack/react-router';
import { Loader2 } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { writeboxApi } from 'ui-sdk';

export const Route = createFileRoute('/admin/writebox/new')({
  component: WriteboxNewRoute,
});

/**
 * One-click writebox composer (`?p=sifpress/writebox/new` redirects here).
 * Creates the note immediately, then replaces the URL with the editor route;
 * unauthenticated visitors are shown the login gate by the root layout and
 * come back to this route after sign-in.
 */
function WriteboxNewRoute() {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const startedRef = useRef(false);

  const create = useMutation({
    mutationFn: () => writeboxApi.create({}),
    onSuccess: note => {
      navigate({
        to: '/admin/writebox/$id',
        params: { id: String(note.id) },
        replace: true,
      });
    },
  });

  useEffect(() => {
    // StrictMode runs effects twice; the ref keeps one note per visit.
    if (startedRef.current || create.isPending) {
      return;
    }
    startedRef.current = true;
    create.mutate();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return (
    <div className="flex min-h-40 items-center justify-center gap-2 text-sm text-muted-foreground">
      <Loader2 className="size-4 animate-spin" />
      {t('writebox.creating')}
    </div>
  );
}
