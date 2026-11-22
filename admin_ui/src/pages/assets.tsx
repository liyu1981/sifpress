import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Copy, Link2, Loader2, Search, Trash2, Upload, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import { ApiError, assetMarkdownLink, copyText, uploadAssetResumable } from 'ui-sdk';
import { makeImageThumb, makeVideoThumb } from 'ui-sdk';
import { useAuth } from 'ui-sdk';
import { type Asset, type AssetKind, assetSourceUrl, assetsApi, systemApi } from 'ui-sdk';
import { cn } from '@/lib/utils';
import { formatBytes, formatTimestamp } from '@/lib/format';
import { AssetThumb } from '@/components/asset-thumb';
import { AssetDetailDialog } from '@/components/asset-detail-dialog';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { shouldOptimizeByDefault, useImageOptimize } from '@/hooks/use-image-optimize';

const PER_PAGE = 24;
const ACCEPT =
  'image/jpeg,image/png,image/gif,image/webp,image/avif,video/mp4,video/webm,video/ogg';

interface UploadItem {
  key: string;
  file: File;
  status: 'queued' | 'processing' | 'done' | 'error';
  error?: string;
  duplicate?: boolean;
  optimize: boolean;
  /** 0..1, from completed parts (fetch cannot report upload progress). */
  progress?: number;
  /** Aborts the in-flight upload when the user removes the row. */
  controller?: AbortController;
}

export function AssetsPage() {
  const { t, i18n } = useTranslation();
  const { user, has } = useAuth();
  const queryClient = useQueryClient();

  usePageTitle(t('assets.title'));

  const canUpload = user !== null && (user.roles.includes('admin') || has('assets.upload'));
  const { ensureWithinLimit, optimizeDialog } = useImageOptimize();

  const [kind, setKind] = useState<'all' | AssetKind>('all');
  const [query, setQuery] = useState('');
  const [submitted, setSubmitted] = useState('');
  const [page, setPage] = useState(1);
  const [queue, setQueue] = useState<UploadItem[]>([]);
  const [dragOver, setDragOver] = useState(false);
  const [copiedId, setCopiedId] = useState<number | null>(null);
  const [copyFallback, setCopyFallback] = useState<string | null>(null);
  const [pendingDelete, setPendingDelete] = useState<Asset | null>(null);
  const [detailAsset, setDetailAsset] = useState<Asset | null>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const copyTimerRef = useRef<number | null>(null);

  useEffect(
    () => () => {
      if (copyTimerRef.current !== null) {
        window.clearTimeout(copyTimerRef.current);
      }
    },
    [],
  );

  const listQuery = useQuery({
    queryKey: ['assets', { kind, q: submitted, page }],
    queryFn: () =>
      assetsApi.list({
        ...(kind !== 'all' ? { kind } : {}),
        ...(submitted !== '' ? { q: submitted } : {}),
        page,
        per_page: PER_PAGE,
      }),
  });

  const systemQuery = useQuery({
    queryKey: ['system', 'status'],
    queryFn: systemApi.status,
    staleTime: 60_000,
  });

  const limits = systemQuery.data?.asset_limits;
  const isOverLimit = (file: File): boolean =>
    limits !== undefined && file.size > limits.image_max_bytes;

  const remove = useMutation({
    mutationFn: (id: number) => assetsApi.remove(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['assets'] });
    },
  });

  const setPublic = useMutation({
    mutationFn: ({ id, is_public }: { id: number; is_public: boolean }) =>
      assetsApi.update(id, { is_public }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['assets'] });
    },
  });

  function addFiles(files: FileList | File[]) {
    const next: UploadItem[] = [];
    for (const file of Array.from(files)) {
      const supported = file.type.startsWith('image/') || file.type.startsWith('video/');
      next.push({
        key: `${file.name}-${file.size}-${file.lastModified}-${Math.random()}`,
        file,
        status: supported ? 'queued' : 'error',
        error: supported ? undefined : t('assets.unsupported'),
        optimize: shouldOptimizeByDefault(file),
      });
    }
    setQueue(current => [...current, ...next]);
  }

  async function uploadOne(item: UploadItem) {
    const controller = new AbortController();

    setQueue(current =>
      current.map(entry =>
        entry.key === item.key ? { ...entry, status: 'processing' as const, controller } : entry,
      ),
    );

    try {
      /*
       * Thumbnails and dimensions are computed client-side first (no GD or
       * Imagick here), then the file itself goes up in parts. The upload id is
       * remembered by uploadAssetResumable, so a failure here leaves enough
       * behind for the next attempt to send only what is missing.
       */
      let thumb: Blob | null = null;
      let width = 0;
      let height = 0;
      let duration = 0;

      if (item.file.type.startsWith('video/')) {
        const meta = await makeVideoThumb(item.file);
        thumb = meta.thumb;
        width = meta.width;
        height = meta.height;
        duration = meta.duration;
      } else {
        const meta = await makeImageThumb(item.file);
        thumb = meta.thumb;
        width = meta.width;
        height = meta.height;
      }

      const result = await uploadAssetResumable({
        file: item.file,
        thumb,
        ...(width > 0 ? { width } : {}),
        ...(height > 0 ? { height } : {}),
        ...(duration > 0 ? { duration } : {}),
        signal: controller.signal,
        onProgress: progress => {
          setQueue(current =>
            current.map(entry =>
              entry.key === item.key
                ? { ...entry, progress: progress.total > 0 ? progress.sent / progress.total : 0 }
                : entry,
            ),
          );
        },
      });

      setQueue(current =>
        current.map(entry =>
          entry.key === item.key
            ? {
                ...entry,
                status: 'done' as const,
                progress: 1,
                duplicate: result.duplicate,
                controller: undefined,
              }
            : entry,
        ),
      );

      queryClient.invalidateQueries({ queryKey: ['assets'] });
    } catch (err) {
      const aborted = err instanceof DOMException && err.name === 'AbortError';
      const reason = aborted
        ? t('assets.uploadCancelled')
        : err instanceof ApiError
          ? (err.data.error ?? err.data.reason ?? t('assets.uploadError'))
          : t('assets.uploadError');

      setQueue(current =>
        current.map(entry =>
          entry.key === item.key
            ? {
                ...entry,
                status: aborted ? ('queued' as const) : ('error' as const),
                error: aborted ? undefined : reason,
                controller: undefined,
              }
            : entry,
        ),
      );
    }
  }

  async function startUpload() {
    const pending = queue.filter(entry => entry.status === 'queued');
    for (const item of pending) {
      let current = item;

      if (item.file.type.startsWith('image/')) {
        const overLimit = isOverLimit(item.file);

        if (overLimit || item.optimize) {
          const optimized = await ensureWithinLimit(item.file, { optional: !overLimit });
          if (optimized === null) {
            setQueue(list =>
              list.map(entry =>
                entry.key === item.key
                  ? { ...entry, status: 'error' as const, error: t('assets.optimizeSkipped') }
                  : entry,
              ),
            );
            continue;
          }
          if (optimized !== item.file) {
            current = { ...item, file: optimized };
            setQueue(list =>
              list.map(entry => (entry.key === item.key ? { ...entry, file: optimized } : entry)),
            );
          }
        }
      }

      await uploadOne(current);
    }
  }

  async function copyLink(asset: Asset) {
    const text = assetMarkdownLink(asset.name, asset.id, asset.kind);

    if (!(await copyText(text))) {
      setCopyFallback(text);
    }

    setCopiedId(asset.id);
    if (copyTimerRef.current !== null) {
      window.clearTimeout(copyTimerRef.current);
    }
    copyTimerRef.current = window.setTimeout(() => {
      copyTimerRef.current = null;
      setCopiedId(null);
    }, 1500);
  }

  async function copyUrl(asset: Asset) {
    const url = assetSourceUrl(asset.id, asset.name, asset.kind);

    if (await copyText(url)) {
      toast.success(t('assets.copied'));
    } else {
      setCopyFallback(url);
    }
  }

  function handleDelete(asset: Asset) {
    setPendingDelete(asset);
  }

  const pendingCount = queue.filter(entry => entry.status === 'queued').length;
  const busy = queue.some(entry => entry.status === 'processing');

  const items = listQuery.data?.items ?? [];
  const total = listQuery.data?.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / PER_PAGE));

  return (
    <div className="mx-auto w-full max-w-5xl space-y-6">
      <header className="flex flex-wrap items-end justify-between gap-3">
        <div className="space-y-2">
          <h1 className="font-heading text-2xl font-bold tracking-tight sm:text-3xl">
            {t('assets.title')}
          </h1>
          <p className="text-sm text-muted-foreground">{t('assets.description')}</p>
        </div>
        <Badge variant="outline">{t('assets.total', { count: total })}</Badge>
      </header>

      {canUpload && (
        <Card>
          <CardHeader>
            <CardAction>
              <Upload className="size-5 text-muted-foreground" />
            </CardAction>
            <CardTitle>{t('assets.uploadTitle')}</CardTitle>
            <CardDescription>{t('assets.uploadDescription')}</CardDescription>
          </CardHeader>
          <CardContent className="space-y-3">
            <div
              role="button"
              tabIndex={0}
              onClick={() => inputRef.current?.click()}
              onKeyDown={event => {
                if (event.key === 'Enter' || event.key === ' ') {
                  inputRef.current?.click();
                }
              }}
              onDragOver={event => {
                event.preventDefault();
                setDragOver(true);
              }}
              onDragLeave={() => setDragOver(false)}
              onDrop={event => {
                event.preventDefault();
                setDragOver(false);
                if (event.dataTransfer.files.length > 0) {
                  addFiles(event.dataTransfer.files);
                }
              }}
              className={cn(
                'flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-6 py-10 text-center transition-colors',
                dragOver
                  ? 'border-primary bg-primary/5'
                  : 'border-border/70 hover:border-primary/50 hover:bg-muted/40',
              )}
            >
              <Upload className="size-8 text-muted-foreground" />
              <p className="text-sm font-medium">{t('assets.dropHere')}</p>
              <p className="text-xs text-muted-foreground">{t('assets.uploadHint')}</p>
              {limits !== undefined && (
                <p className="text-xs text-muted-foreground">
                  {t('assets.limitHint', {
                    image: formatBytes(limits.image_max_bytes),
                    video: formatBytes(limits.video_max_bytes),
                  })}
                </p>
              )}
            </div>
            <input
              ref={inputRef}
              type="file"
              multiple
              accept={ACCEPT}
              className="hidden"
              onChange={event => {
                if (event.target.files !== null) {
                  addFiles(event.target.files);
                }
                event.target.value = '';
              }}
            />

            {queue.length > 0 && (
              <ul className="space-y-1.5">
                {queue.map(item => (
                  <li
                    key={item.key}
                    className="flex items-center gap-2 rounded-lg bg-muted/50 px-3 py-2 text-sm"
                  >
                    {item.status === 'processing' ? (
                      <Loader2 className="size-4 shrink-0 animate-spin text-muted-foreground" />
                    ) : item.status === 'done' ? (
                      <Check className="size-4 shrink-0 text-emerald-600" />
                    ) : item.status === 'error' ? (
                      <X className="size-4 shrink-0 text-destructive" />
                    ) : (
                      <Upload className="size-4 shrink-0 text-muted-foreground" />
                    )}
                    <span className="min-w-0 flex-1 truncate">{item.file.name}</span>
                    {item.status === 'processing' && item.progress !== undefined && (
                      <span
                        className="h-1.5 w-16 shrink-0 overflow-hidden rounded-full bg-muted sm:w-24"
                        role="progressbar"
                        aria-valuenow={Math.round(item.progress * 100)}
                        aria-valuemin={0}
                        aria-valuemax={100}
                      >
                        <span
                          className="block h-full rounded-full bg-primary transition-[width] duration-200"
                          style={{ width: `${Math.min(100, Math.round(item.progress * 100))}%` }}
                        />
                      </span>
                    )}
                    <Badge variant="outline">{formatBytes(item.file.size)}</Badge>
                    {item.file.type.startsWith('image/') && item.status === 'queued' && (
                      <label
                        className="flex shrink-0 cursor-pointer items-center gap-1.5 text-xs text-muted-foreground"
                        title={t('assets.optimizeToggleHint')}
                      >
                        <input
                          type="checkbox"
                          className="size-4 accent-primary"
                          checked={item.optimize || isOverLimit(item.file)}
                          disabled={isOverLimit(item.file)}
                          onChange={event =>
                            setQueue(current =>
                              current.map(entry =>
                                entry.key === item.key
                                  ? { ...entry, optimize: event.target.checked }
                                  : entry,
                              ),
                            )
                          }
                        />
                        <span className="hidden sm:inline">{t('assets.optimizeToggle')}</span>
                      </label>
                    )}
                    {item.duplicate && <Badge variant="secondary">{t('assets.duplicate')}</Badge>}
                    {item.error !== undefined && (
                      <span className="truncate text-xs text-destructive">{item.error}</span>
                    )}
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon-xs"
                      aria-label={t('assets.remove')}
                      onClick={() => {
                        item.controller?.abort();
                        setQueue(current => current.filter(entry => entry.key !== item.key));
                      }}
                      disabled={item.status === 'processing'}
                    >
                      <X />
                    </Button>
                  </li>
                ))}
              </ul>
            )}

            {queue.length > 0 && (
              <Button onClick={startUpload} disabled={pendingCount === 0 || busy}>
                {busy && <Loader2 className="animate-spin" />}
                {busy ? t('assets.uploading') : t('assets.upload')}
              </Button>
            )}
          </CardContent>
        </Card>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <Tabs
          value={kind}
          onValueChange={value => {
            setKind(value as 'all' | AssetKind);
            setPage(1);
          }}
        >
          <TabsList>
            <TabsTrigger value="all">{t('assets.filterAll')}</TabsTrigger>
            <TabsTrigger value="image">{t('assets.filterImages')}</TabsTrigger>
            <TabsTrigger value="video">{t('assets.filterVideos')}</TabsTrigger>
          </TabsList>
        </Tabs>

        <form
          className="relative min-w-0 flex-1"
          onSubmit={event => {
            event.preventDefault();
            setSubmitted(query.trim());
            setPage(1);
          }}
        >
          <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={query}
            onChange={event => setQuery(event.target.value)}
            placeholder={t('assets.search')}
            className="pl-8"
          />
        </form>
      </div>

      {listQuery.isLoading ? (
        <div className="flex justify-center py-12">
          <Loader2 className="size-6 animate-spin text-muted-foreground" />
        </div>
      ) : items.length === 0 ? (
        <div className="py-12 text-center">
          <p className="text-sm text-muted-foreground">
            {submitted !== '' ? t('assets.searchEmpty', { q: submitted }) : t('assets.empty')}
          </p>
        </div>
      ) : (
        <>
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            {items.map(asset => (
              <div
                key={asset.id}
                className="glass-control flex flex-col overflow-hidden rounded-xl"
              >
                <button
                  type="button"
                  className="aspect-[4/3] w-full cursor-zoom-in bg-muted/30"
                  onClick={() => setDetailAsset(asset)}
                  aria-label={t('assets.details')}
                >
                  <AssetThumb asset={asset} />
                </button>
                <div className="flex flex-1 flex-col gap-2 p-3">
                  <p className="truncate text-sm font-medium" title={asset.name}>
                    {asset.name}
                  </p>
                  <div className="flex flex-wrap gap-1">
                    <Badge variant="secondary">
                      {asset.kind === 'image' ? t('assets.image') : t('assets.video')}
                    </Badge>
                    <Badge variant="outline">{formatBytes(asset.size_bytes)}</Badge>
                    {asset.width !== null && asset.height !== null && (
                      <Badge variant="outline">
                        {asset.width}×{asset.height}
                      </Badge>
                    )}
                    {asset.duration !== null && (
                      <Badge variant="outline">{asset.duration.toFixed(1)}s</Badge>
                    )}
                  </div>
                  <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                    <span className="truncate">
                      {formatTimestamp(asset.created_at, i18n.language)}
                      {' · '}
                      {t('assets.by', { name: asset.uploaded_by_name || '—' })}
                    </span>
                    {asset.can_edit ? (
                      <Switch
                        checked={asset.is_public}
                        disabled={setPublic.isPending}
                        onCheckedChange={value =>
                          setPublic.mutate({ id: asset.id, is_public: value })
                        }
                        aria-label={asset.is_public ? t('assets.private') : t('assets.public')}
                        title={asset.is_public ? t('assets.public') : t('assets.private')}
                      />
                    ) : (
                      <Badge variant="outline">
                        {asset.is_public ? t('assets.public') : t('assets.private')}
                      </Badge>
                    )}
                  </div>
                  <div className="mt-auto flex items-center gap-1">
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      className="flex-1 justify-start"
                      onClick={() => copyLink(asset)}
                    >
                      {copiedId === asset.id ? <Check className="text-emerald-600" /> : <Copy />}
                      {copiedId === asset.id ? t('assets.copied') : t('assets.copyMarkdown')}
                    </Button>
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon-sm"
                      aria-label={t('assets.copyUrl')}
                      title={t('assets.copyUrl')}
                      onClick={() => void copyUrl(asset)}
                    >
                      <Link2 />
                    </Button>
                    {asset.can_edit && (
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        className="text-destructive"
                        aria-label={t('assets.delete')}
                        onClick={() => handleDelete(asset)}
                        disabled={remove.isPending}
                      >
                        <Trash2 />
                      </Button>
                    )}
                  </div>
                </div>
              </div>
            ))}
          </div>

          {pages > 1 && (
            <div className="flex items-center justify-between">
              <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={page <= 1}
                onClick={() => setPage(value => value - 1)}
              >
                {t('assets.prev')}
              </Button>
              <span className="text-sm text-muted-foreground">
                {t('assets.page', { page, pages })}
              </span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={page >= pages}
                onClick={() => setPage(value => value + 1)}
              >
                {t('assets.next')}
              </Button>
            </div>
          )}
        </>
      )}

      <ConfirmDialog
        open={pendingDelete !== null}
        onOpenChange={open => {
          if (!open) setPendingDelete(null);
        }}
        title={t('assets.deleteConfirm')}
        confirmLabel={t('common.delete')}
        cancelLabel={t('common.cancel')}
        destructive
        onConfirm={() => {
          if (pendingDelete !== null) {
            remove.mutate(pendingDelete.id);
          }
          setPendingDelete(null);
        }}
      />

      <ConfirmDialog
        open={copyFallback !== null}
        onOpenChange={open => {
          if (!open) setCopyFallback(null);
        }}
        title={t('assets.copyManual')}
        confirmLabel={t('common.close')}
        onConfirm={() => setCopyFallback(null)}
      >
        <Input
          readOnly
          value={copyFallback ?? ''}
          onFocus={event => event.target.select()}
          className="h-9 font-mono text-xs"
        />
      </ConfirmDialog>

      {optimizeDialog}

      <AssetDetailDialog
        asset={detailAsset}
        onOpenChange={open => {
          if (!open) setDetailAsset(null);
        }}
      />
    </div>
  );
}
