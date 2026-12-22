import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate } from '@tanstack/react-router';
import {
  ArrowLeft,
  Check,
  Cloud,
  Loader2,
  Maximize2,
  Minimize2,
  Settings2,
  Trash2,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePageTitle } from '@/hooks/use-page-title';
import { formatTimestamp } from '@/lib/format';
import { MilkdownEditor, type MilkdownEditorHandle } from '@/lib/md-editor';
import { assetsApi, writeboxApi, type WriteboxNote } from 'ui-sdk';
import { assetSourceUrl } from 'ui-sdk';

const AUTOSAVE_DEBOUNCE_MS = 1000;

type SaveState = 'idle' | 'pending' | 'saving' | 'saved' | 'error';
type SaveSnapshot = { title: string; content: string; font: string };

function SaveIndicator({ state }: { state: SaveState }) {
  const { t } = useTranslation();

  if (state === 'idle') {
    return null;
  }

  return (
    <span className="flex items-center gap-1 text-xs text-muted-foreground">
      {state === 'saving' && <Loader2 className="size-3.5 animate-spin" />}
      {state === 'saved' && <Check className="size-3.5 text-emerald-500" />}
      {state === 'error' && <Cloud className="size-3.5 text-destructive" />}
      {state === 'pending' && t('writebox.saving')}
      {state === 'saving' && t('writebox.saving')}
      {state === 'saved' && t('writebox.saved')}
      {state === 'error' && t('writebox.saveFailed')}
    </span>
  );
}

interface FontDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  value: string;
  onApply: (fontFamily: string) => void;
}

function FontDialog({ open, onOpenChange, value, onApply }: FontDialogProps) {
  const { t } = useTranslation();
  const [draft, setDraft] = useState(value);

  useEffect(() => {
    if (open) {
      setDraft(value);
    }
  }, [open, value]);

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{t('writebox.fontTitle')}</DialogTitle>
          <DialogDescription>{t('writebox.fontHint')}</DialogDescription>
        </DialogHeader>
        <div className="space-y-3">
          <div className="space-y-1.5">
            <Label htmlFor="writebox-font">{t('writebox.fontLabel')}</Label>
            <Input
              id="writebox-font"
              value={draft}
              onChange={event => setDraft(event.target.value)}
              placeholder='e.g. "Comic Code", cursive'
              autoFocus
            />
          </div>
          <div
            className="glass-control rounded-xl p-4 text-sm"
            style={{ fontFamily: draft || undefined }}
          >
            {t('writebox.fontPreview')} — The quick brown fox jumps over the lazy dog.
            快速的棕色狐狸。
          </div>
        </div>
        <DialogFooter>
          <Button variant="ghost" onClick={() => onApply('')}>
            {t('writebox.fontReset')}
          </Button>
          <Button onClick={() => onApply(draft.trim())}>{t('common.save')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export function WriteboxEditorPage({ id }: { id: number }) {
  const { t, i18n } = useTranslation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const editorRef = useRef<MilkdownEditorHandle>(null);
  const [title, setTitle] = useState('');
  const [saveState, setSaveState] = useState<SaveState>('idle');
  const [fontOpen, setFontOpen] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [focusMode, setFocusMode] = useState(false);
  const savedRef = useRef<SaveSnapshot>({ title: '', content: '', font: '' });
  const latestRef = useRef<SaveSnapshot | null>(null);
  const titleRef = useRef('');
  const contentRef = useRef('');
  const fontRef = useRef('');
  const initializedIdRef = useRef<number | null>(null);
  const saveTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const savingRef = useRef(false);
  const dirtyRef = useRef(false);

  usePageTitle(t('writebox.title'));

  const noteQuery = useQuery({
    queryKey: ['writebox', 'note', id],
    queryFn: () => writeboxApi.get(id),
  });

  const note: WriteboxNote | undefined = noteQuery.data;

  useEffect(() => {
    if (note === undefined || initializedIdRef.current === id) {
      return;
    }
    initializedIdRef.current = id;
    titleRef.current = note.title;
    contentRef.current = note.content_md;
    fontRef.current = note.font_family;
    savedRef.current = { title: note.title, content: note.content_md, font: note.font_family };
    latestRef.current = null;
    setTitle(note.title);
  }, [note, id]);

  const flush = useCallback(
    function flushSnapshot(snapshot: SaveSnapshot) {
      if (
        snapshot.title === savedRef.current.title &&
        snapshot.content === savedRef.current.content &&
        snapshot.font === savedRef.current.font
      ) {
        return;
      }
      if (savingRef.current) {
        latestRef.current = snapshot;
        dirtyRef.current = true;
        return;
      }
      savingRef.current = true;
      setSaveState('saving');
      void writeboxApi
        .update({
          id,
          title: snapshot.title,
          content_md: snapshot.content,
          font_family: snapshot.font,
        })
        .then(updated => {
          savedRef.current = {
            title: updated.title,
            content: updated.content_md,
            font: updated.font_family,
          };
          savingRef.current = false;
          setSaveState('saved');
          toast.success(t('writebox.saved'));
          void queryClient.invalidateQueries({ queryKey: ['writebox', 'list'] });
          if (dirtyRef.current) {
            dirtyRef.current = false;
            const latest = latestRef.current;
            if (latest !== null) {
              flushSnapshot(latest);
            }
          }
        })
        .catch(() => {
          savingRef.current = false;
          setSaveState('error');
          toast.error(t('writebox.saveFailed'));
        });
    },
    [id, queryClient, t],
  );

  const scheduleSave = useCallback(
    (snapshot: SaveSnapshot) => {
      latestRef.current = snapshot;
      if (saveTimerRef.current !== null) {
        clearTimeout(saveTimerRef.current);
      }
      saveTimerRef.current = setTimeout(() => {
        saveTimerRef.current = null;
        const latest = latestRef.current;
        if (latest !== null) {
          flush(latest);
        }
      }, AUTOSAVE_DEBOUNCE_MS);
    },
    [flush],
  );

  const flushNow = useCallback(() => {
    if (saveTimerRef.current !== null) {
      clearTimeout(saveTimerRef.current);
      saveTimerRef.current = null;
    }
    const latest = latestRef.current;
    if (latest !== null) {
      flush(latest);
    }
  }, [flush]);

  const handleContentChange = useCallback(
    (markdown: string) => {
      contentRef.current = markdown;
      scheduleSave({ title: titleRef.current, content: markdown, font: fontRef.current });
    },
    [scheduleSave],
  );

  /*
   * Flush the last pending snapshot when leaving the page so nothing is lost.
   * The snapshot in `latestRef` is the source of truth here, not the editor:
   * on unmount React detaches the child editor's ref before this cleanup
   * runs, and `flush` no-ops when the snapshot matches the last saved state.
   */
  useEffect(
    () => () => {
      if (saveTimerRef.current !== null) {
        clearTimeout(saveTimerRef.current);
        saveTimerRef.current = null;
      }
      const latest = latestRef.current;
      if (latest !== null) {
        flush(latest);
      }
    },
    [flush],
  );

  const applyFont = useMutation({
    mutationFn: (fontFamily: string) => {
      if (saveTimerRef.current !== null) {
        clearTimeout(saveTimerRef.current);
        saveTimerRef.current = null;
      }
      return writeboxApi.update({
        id,
        font_family: fontFamily,
        title: titleRef.current,
        content_md: contentRef.current,
      });
    },
    onSuccess: updated => {
      savedRef.current = {
        title: updated.title,
        content: updated.content_md,
        font: updated.font_family,
      };
      fontRef.current = updated.font_family;
      if (latestRef.current !== null) {
        latestRef.current = { ...latestRef.current, font: updated.font_family };
      }
      setFontOpen(false);
      setSaveState('saved');
      void queryClient.invalidateQueries({ queryKey: ['writebox'] });
    },
    onError: () => toast.error(t('writebox.saveFailed')),
  });

  const remove = useMutation({
    mutationFn: () => writeboxApi.delete(id),
    onSuccess: () => {
      toast.success(t('writebox.deleted'));
      void queryClient.invalidateQueries({ queryKey: ['writebox'] });
      navigate({ to: '/admin/writebox' });
    },
    onError: () => toast.error(t('writebox.deleteFailed')),
  });

  const handleUpload = useCallback(async (file: File): Promise<string> => {
    const formData = new FormData();
    formData.append('file', file);
    const result = await assetsApi.create(formData);
    return assetSourceUrl(result.asset.id, result.asset.name, result.asset.kind);
  }, []);

  // Esc leaves focus mode.
  useEffect(() => {
    if (!focusMode) {
      return;
    }
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setFocusMode(false);
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [focusMode]);

  if (noteQuery.isLoading) {
    return (
      <div className="glass-control mx-auto h-96 w-full max-w-4xl animate-pulse rounded-2xl" />
    );
  }

  if (note === undefined) {
    return (
      <div className="mx-auto w-full max-w-4xl text-center text-sm text-muted-foreground">
        {t('writebox.noteNotFound')}
      </div>
    );
  }

  const fontStack = note.font_family || undefined;
  const editorStyle = fontStack
    ? ({ '--writebox-font': fontStack, fontFamily: fontStack } as React.CSSProperties)
    : undefined;

  return (
    <div
      className={
        focusMode
          ? 'fixed inset-0 z-50 flex flex-col bg-background'
          : 'mx-auto w-full max-w-4xl space-y-4'
      }
    >
      {/* Hidden, not unmounted, so the editor below keeps its tree position
          in both modes and never remounts (a remount would drop debounced edits). */}
      <div className={focusMode ? 'hidden' : 'space-y-4'}>
        <div className="flex flex-wrap items-center gap-2">
          <Button variant="ghost" size="sm" asChild>
            <Link to="/admin/writebox">
              <ArrowLeft className="size-4" />
              {t('writebox.backToList')}
            </Link>
          </Button>
          <SaveIndicator state={saveState} />
          <span className="ml-auto text-xs text-muted-foreground">
            {formatTimestamp(note.updated_at, i18n.language)}
          </span>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => setFocusMode(true)}
            title={t('writebox.focusEnter')}
          >
            <Maximize2 className="size-4" />
          </Button>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => setFontOpen(true)}
            title={t('writebox.fontTitle')}
          >
            <Settings2 className="size-4" />
          </Button>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => setDeleting(true)}
            title={t('writebox.delete')}
          >
            <Trash2 className="size-4 text-muted-foreground" />
          </Button>
        </div>

        <Input
          value={title}
          onChange={event => {
            const next = event.target.value;
            setTitle(next);
            titleRef.current = next;
            scheduleSave({ title: next, content: contentRef.current, font: fontRef.current });
          }}
          onBlur={flushNow}
          placeholder={t('writebox.titlePlaceholder')}
          className="border-0 bg-transparent px-2 text-3xl font-semibold shadow-none focus-visible:ring-0"
          style={fontStack ? { fontFamily: fontStack } : undefined}
        />
      </div>

      <div
        className={
          focusMode
            ? 'writebox-editor mx-auto w-full max-w-3xl flex-1 overflow-y-auto px-4 pt-16 pb-24'
            : 'writebox-editor glass-control overflow-hidden rounded-2xl'
        }
        style={editorStyle}
      >
        <MilkdownEditor
          ref={editorRef}
          key={id}
          defaultValue={note.content_md}
          onUpload={handleUpload}
          onChange={handleContentChange}
        />
      </div>

      {focusMode && (
        <div className="pointer-events-none absolute top-0 right-0 z-10 flex items-center gap-2 p-3 opacity-20 transition-opacity hover:opacity-100 focus-within:opacity-100">
          <SaveIndicator state={saveState} />
          <Button
            variant="ghost"
            size="sm"
            className="pointer-events-auto"
            onClick={() => setFocusMode(false)}
            title={`${t('writebox.focusExit')} (Esc)`}
          >
            <Minimize2 className="size-4" />
          </Button>
        </div>
      )}

      <FontDialog
        open={fontOpen}
        onOpenChange={setFontOpen}
        value={note.font_family}
        onApply={fontFamily => applyFont.mutate(fontFamily)}
      />

      <ConfirmDialog
        open={deleting}
        onOpenChange={setDeleting}
        title={t('writebox.deleteConfirmTitle')}
        description={title || t('writebox.untitled')}
        confirmLabel={t('writebox.delete')}
        cancelLabel={t('common.cancel')}
        destructive
        onConfirm={() => {
          setDeleting(false);
          remove.mutate();
        }}
      />
    </div>
  );
}
