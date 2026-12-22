import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { NotebookPen, Plus, Search, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePageTitle } from '@/hooks/use-page-title';
import { formatTimestamp } from '@/lib/format';
import { writeboxApi, type WriteboxNoteSummary } from 'ui-sdk';
import { useAuth } from 'ui-sdk';

function NoteCard({ note, locale }: { note: WriteboxNoteSummary; locale: string }) {
  const { t } = useTranslation();
  const [confirming, setConfirming] = useState(false);
  const queryClient = useQueryClient();

  const remove = useMutation({
    mutationFn: () => writeboxApi.delete(note.id),
    onSuccess: () => {
      toast.success(t('writebox.deleted'));
      void queryClient.invalidateQueries({ queryKey: ['writebox'] });
    },
    onError: () => toast.error(t('writebox.deleteFailed')),
  });

  return (
    <>
      <Card className="group relative flex flex-col gap-2 p-5 transition-colors hover:border-primary/40">
        <Link to="/admin/writebox/$id" params={{ id: String(note.id) }} className="block">
          <h3
            className="truncate text-base font-semibold"
            style={note.font_family ? { fontFamily: note.font_family } : undefined}
          >
            {note.title || t('writebox.untitled')}
          </h3>
          <p className="mt-1 line-clamp-3 min-h-10 text-sm text-muted-foreground">
            {note.excerpt || t('writebox.emptyNote')}
          </p>
          <p className="mt-2 text-xs text-muted-foreground/70">
            {formatTimestamp(note.updated_at, locale)}
          </p>
        </Link>
        <Button
          variant="ghost"
          size="icon"
          className="absolute top-3 right-3 opacity-0 transition-opacity group-hover:opacity-100 focus-visible:opacity-100"
          title={t('writebox.delete')}
          onClick={() => setConfirming(true)}
        >
          <Trash2 className="size-4 text-muted-foreground" />
        </Button>
      </Card>
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={t('writebox.deleteConfirmTitle')}
        description={note.title || t('writebox.untitled')}
        confirmLabel={t('writebox.delete')}
        cancelLabel={t('common.cancel')}
        destructive
        onConfirm={() => {
          remove.mutate();
          setConfirming(false);
        }}
      />
    </>
  );
}

export function WriteboxPage() {
  const { t, i18n } = useTranslation();
  const { user } = useAuth();
  const [search, setSearch] = useState('');
  usePageTitle(t('writebox.title'));

  const canWrite =
    user !== null && (user.permissions.includes('pages.write') || user.roles.includes('admin'));

  const list = useQuery({
    queryKey: ['writebox', 'list', search],
    queryFn: () => writeboxApi.list({ q: search || undefined, per_page: 60 }),
  });

  return (
    <div className="mx-auto w-full max-w-5xl space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-semibold">
            <NotebookPen className="size-6" />
            {t('writebox.title')}
          </h1>
          <p className="mt-1 text-sm text-muted-foreground">{t('writebox.subtitle')}</p>
        </div>
        {canWrite && (
          <Button asChild>
            <Link to="/admin/writebox/new">
              <Plus className="size-4" />
              {t('writebox.newNote')}
            </Link>
          </Button>
        )}
      </div>

      <div className="relative max-w-sm">
        <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
        <Input
          value={search}
          onChange={event => setSearch(event.target.value)}
          placeholder={t('writebox.search')}
          className="pl-9"
        />
      </div>

      {list.isLoading ? (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {Array.from({ length: 6 }, (_, index) => (
            <div key={index} className="glass-control h-32 animate-pulse rounded-2xl" />
          ))}
        </div>
      ) : list.data !== undefined && list.data.items.length > 0 ? (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {list.data.items.map(note => (
            <NoteCard key={note.id} note={note} locale={i18n.language} />
          ))}
        </div>
      ) : (
        <div className="glass-control rounded-2xl p-10 text-center text-sm text-muted-foreground">
          {t('writebox.empty')}
        </div>
      )}
    </div>
  );
}
