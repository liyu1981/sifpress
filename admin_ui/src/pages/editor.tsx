import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate } from '@tanstack/react-router';
import {
  ArrowLeft,
  Bot,
  ChevronDown,
  Eye,
  Loader2,
  Lock,
  Plus,
  RotateCcw,
  Save,
  Sparkles,
  Trash2,
  Undo2,
  UserPlus,
  X,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DeletePageMenu } from '@/components/delete-page-menu';
import { OwnerPicker, type PageOwner } from '@/components/owner-picker';
import { SifpressReAgent } from '@/components/agent/sifpress-reagent';
import { ReviewChangesDialog } from '@/components/review-changes-dialog';
import type { AgentDraft, EditorMutationBridge } from '@liyu1981/reagent';
import { TagsInput } from '@/components/tags-input';
import { RevisionGraph } from '@/components/revision-graph';
import { ReviewDiffView } from '@/components/review-diff-view';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import { useImageOptimize } from '@/hooks/use-image-optimize';
import { toast } from 'sonner';
import { ApiError, assetSourceUrl, sifrontUrl, writeboxApi, writePreviewBuffer } from 'ui-sdk';
import { useAuth } from 'ui-sdk';
import {
  buildFrontMatter,
  frontMatterString,
  parseFrontMatter,
  RESERVED_FRONT_MATTER_KEYS,
} from '@/lib/front-matter';
import { blocksFromDiffLines } from '@/lib/diff/blocks';
import {
  MilkdownEditor,
  type EditorSelection,
  type EditorSelectionContext,
  type MilkdownEditorHandle,
} from '@/lib/md-editor';
import {
  escapeTableCodePipes,
  assetsApi,
  type Grant,
  type DiffLine,
  type Page,
  type PageStatus,
  pagesApi,
} from 'ui-sdk';

const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

function todayString(): string {
  const now = new Date();
  return [
    now.getFullYear(),
    String(now.getMonth() + 1).padStart(2, '0'),
    String(now.getDate()).padStart(2, '0'),
  ].join('-');
}

interface SavePayload {
  slug: string;
  title: string;
  status: 'published' | 'draft';
  hide_from_search: boolean;
  content_md: string;
  created_at: string;
  updated_at: string;
  commit_message: string;
  created_by: number | null;
}

interface ExtraField {
  id: number;
  key: string;
  value: string;
}

function scalarToString(value: unknown): string {
  if (typeof value === 'string') {
    return value;
  }
  if (typeof value === 'number' || typeof value === 'boolean') {
    return String(value);
  }
  if (Array.isArray(value)) {
    return value.map(scalarToString).join(', ');
  }
  return '';
}

function errorMessages(error: ApiError | null): string[] {
  if (error === null) {
    return [];
  }

  const messages = Object.values(error.data.errors ?? {}).flat();

  return messages.length > 0 ? messages : error.data.error ? [error.data.error] : [];
}

function SegmentedControl<T extends string>({
  value,
  options,
  onChange,
}: {
  value: T;
  options: Array<{ value: T; label: string }>;
  onChange: (next: T) => void;
}) {
  return (
    <div className="flex items-center gap-1 rounded-full bg-muted/60 p-1">
      {options.map(option => (
        <button
          key={option.value}
          type="button"
          onClick={() => onChange(option.value)}
          className={`rounded-full px-3 py-1 text-xs font-medium transition-colors ${
            value === option.value
              ? 'bg-accent text-accent-foreground'
              : 'text-muted-foreground hover:text-foreground'
          }`}
        >
          {option.label}
        </button>
      ))}
    </div>
  );
}

/**
 * One row of the access table: username, a changeable edit/view
 * selector (granted rows only), the note, and the action cell (Save
 * once the permission changes, Revoke for removable grants).
 */
function GrantRow({
  grant,
  onSave,
  onRevoke,
  saving,
}: {
  grant: Grant;
  onSave: (permission: 'edit' | 'view') => void;
  onRevoke: () => void;
  saving: boolean;
}) {
  const { t } = useTranslation();
  const [permission, setPermission] = useState<'edit' | 'view'>(grant.permission);

  useEffect(() => {
    setPermission(grant.permission);
  }, [grant.permission]);

  const isFixed = grant.kind !== 'grant';
  const isGuest = grant.username === '_guest_';
  const changed = !isFixed && permission !== grant.permission;
  const label =
    grant.username === '_guest_'
      ? grant.name || t('editor.websiteGuest')
      : grant.username === 'admin'
        ? t('editor.websiteAdmin')
        : grant.username;
  const note =
    grant.note ??
    (grant.granted_by_name ? t('editor.grantBy', { name: grant.granted_by_name }) : '');

  return (
    <tr>
      <td className="px-3 py-2">
        <span className="truncate font-medium">{label}</span>
      </td>
      <td className="px-3 py-2">
        <Select
          value={isFixed ? 'edit' : permission}
          onValueChange={value => setPermission(value as 'edit' | 'view')}
          disabled={isFixed}
        >
          <SelectTrigger
            size="sm"
            className="h-7 w-full min-w-[6.5rem] text-xs"
            aria-label={t('editor.grantPermissionField')}
          >
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="edit">{t('editor.permissionEdit')}</SelectItem>
            <SelectItem value="view">{t('editor.permissionView')}</SelectItem>
          </SelectContent>
        </Select>
      </td>
      <td className="px-3 py-2">
        <div className="flex flex-wrap items-center gap-1.5">
          {grant.kind === 'owner' && (
            <Badge variant="secondary">{t('editor.grantRoleOwner')}</Badge>
          )}
          {grant.kind === 'admin' && (
            <Badge variant="secondary">{t('editor.grantRoleAdmin')}</Badge>
          )}
          {note !== '' && <span className="text-xs text-muted-foreground">{note}</span>}
        </div>
      </td>
      <td className="px-3 py-2">
        <div className="flex items-center justify-end gap-1.5">
          {changed && (
            <Button type="button" size="xs" onClick={() => onSave(permission)} disabled={saving}>
              {t('editor.save')}
            </Button>
          )}
          {!isFixed && !isGuest && (
            <Button type="button" variant="ghost" size="xs" onClick={onRevoke} disabled={saving}>
              {t('editor.grantRevoke')}
            </Button>
          )}
        </div>
      </td>
    </tr>
  );
}

function EditorSkeleton() {
  return (
    <div className="glass-control animate-pulse rounded-2xl">
      <div className="space-y-4 p-8">
        <div className="h-3 w-1/4 rounded bg-muted" />
        <div className="h-8 w-2/3 rounded bg-muted" />
        <div className="h-40 w-full rounded bg-muted" />
      </div>
    </div>
  );
}

function RevisionDiff({
  lines,
  currentId,
  revisionId,
}: {
  lines: DiffLine[];
  currentId: string | null;
  revisionId: string;
}) {
  const { t } = useTranslation();
  const blocks = useMemo(() => blocksFromDiffLines(lines), [lines]);
  const short = (id: string | null) => (id === null || id === '' ? '—' : id.slice(0, 8));

  if (lines.length === 0) {
    return (
      <div className="py-1 text-xs text-muted-foreground">{t('editor.revisionDiffEmpty')}</div>
    );
  }

  return (
    <div className="overflow-hidden rounded-lg border border-border/40 bg-background/70">
      <div className="grid grid-cols-2 border-b border-border/40 text-[10px] font-medium tracking-wider text-muted-foreground uppercase">
        <span className="px-2 py-1">
          {t('editor.revisionDiffCurrent')}{' '}
          <span className="font-mono normal-case text-muted-foreground/70">
            ({short(currentId)})
          </span>
        </span>
        <span className="border-l border-border/40 px-2 py-1">
          {t('editor.revisionDiffRevision')}{' '}
          <span className="font-mono normal-case text-muted-foreground/70">
            ({short(revisionId)})
          </span>
        </span>
      </div>
      <div className="max-h-80 overflow-auto">
        <ReviewDiffView blocks={blocks} readOnly />
      </div>
    </div>
  );
}

export function EditorPage({
  slug,
  revision,
  fromNoteId,
}: {
  slug: string | null;
  revision?: string;
  fromNoteId?: number;
}) {
  const { t } = useTranslation();
  const { user, isAdmin } = useAuth();
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  const editing = slug !== null;
  usePageTitle(editing ? t('editor.editTitle') : t('editor.newTitle'));

  const pageQuery = useQuery({
    queryKey: ['page', slug ?? 'new'],
    queryFn: () => (slug ? pagesApi.get({ slug }) : Promise.resolve(null)),
    enabled: editing,
  });

  /*
   * "Create article from a writebox note": /admin/editor/new?from=<id>
   * prefills title + body from the note before the editor mounts.
   */
  const noteQuery = useQuery({
    queryKey: ['writebox', 'note', fromNoteId],
    // Number(): `from` may arrive as a string (URL-parsed search) when the
    // route's coerce schema is bypassed, e.g. after a search validation error.
    queryFn: () => writeboxApi.get(Number(fromNoteId)),
    enabled: !editing && fromNoteId !== undefined && fromNoteId !== null,
  });
  const noteErrorToastedRef = useRef(false);

  const [title, setTitle] = useState('');
  const [slugValue, setSlugValue] = useState('');
  const [date, setDate] = useState(editing ? '' : todayString());
  const [updatedDate, setUpdatedDate] = useState('');
  const [tags, setTags] = useState<string[]>([]);
  const [extraFields, setExtraFields] = useState<ExtraField[]>([]);
  const [extraOpen, setExtraOpen] = useState(false);
  const [seoTitle, setSeoTitle] = useState('');
  const [seoDescription, setSeoDescription] = useState('');
  const [seoKeywords, setSeoKeywords] = useState('');
  const [seoOgImage, setSeoOgImage] = useState('');
  const [seoCanonical, setSeoCanonical] = useState('');
  const [seoNoindex, setSeoNoindex] = useState(false);
  const [seoOpen, setSeoOpen] = useState(false);
  const [published, setPublished] = useState(false);
  const [hideFromSearch, setHideFromSearch] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [saveError, setSaveError] = useState<ApiError | null>(null);
  const [commitNote, setCommitNote] = useState(editing ? 'Update article' : 'Initial version');
  const [owner, setOwner] = useState<PageOwner | null>(null);
  const editorRef = useRef<MilkdownEditorHandle>(null);
  const { ensureWithinLimit, optimizeDialog } = useImageOptimize();
  const reviewBaselineRef = useRef<string | null>(null);
  const pendingProposalRef = useRef<string | null>(null);
  const selectionRangeRef = useRef<EditorSelection | null>(null);
  const selectionContextRef = useRef<EditorSelectionContext | null>(null);
  const pendingSelectionRef = useRef<string | null>(null);
  const reviewModeRef = useRef<'document' | 'selection'>('document');
  const extraFieldIdRef = useRef(0);
  const editorSnapshotRef = useRef({
    title: '',
    slug: '',
    date: '',
    tags: [] as string[],
    extra: [] as ExtraField[],
    seo: {
      seo_title: '',
      description: '',
      keywords: '',
      og_image: '',
      canonical: '',
      noindex: false,
    },
    body: '',
    commitNote: editing ? 'Update article' : 'Initial version',
  });

  const [body, setBody] = useState('');
  const [bodyTab, setBodyTab] = useState<'editor' | 'source'>('editor');
  const [activeTab, setActiveTab] = useState<'editor' | 'revisions' | 'permissions'>('editor');
  const [sourceBody, setSourceBody] = useState('');
  const [sourceDirty, setSourceDirty] = useState(false);

  const [frontTab, setFrontTab] = useState<'fields' | 'raw'>('fields');
  const [rawFront, setRawFront] = useState('');
  const [rawDirty, setRawDirty] = useState(false);
  const [rawError, setRawError] = useState<string | null>(null);

  const [agentOpen, setAgentOpen] = useState(false);
  const [review, setReview] = useState<{
    before: string;
    after: string;
    context?: EditorSelectionContext;
  } | null>(null);
  const [agentSelection, setAgentSelection] = useState<string | null>(null);
  const [hasSelection, setHasSelection] = useState(false);
  const [expandedDiffRevisionId, setExpandedDiffRevisionId] = useState<string | null>(null);
  const [restorePending, setRestorePending] = useState<string | null>(null);
  const isRevisionPreview = !!revision;
  const revisionQuery = useQuery({
    queryKey: ['revision-preview', revision],
    queryFn: () => {
      if (revision === undefined) {
        throw new Error('No revision');
      }
      return pagesApi.revision(revision);
    },
    enabled: !!revision,
  });
  const [grantUsername, setGrantUsername] = useState('');
  const [grantPermission, setGrantPermission] = useState<'edit' | 'view'>('edit');
  const [grantNote, setGrantNote] = useState('');
  const [grantError, setGrantError] = useState<ApiError | null>(null);

  useEffect(() => {
    if (!editing && fromNoteId !== undefined && fromNoteId !== null) {
      const note = noteQuery.data;
      if (noteQuery.isError) {
        // A failed note fetch must not strand the page on the loading
        // skeleton forever: surface it once and hand back an empty editor.
        if (!noteErrorToastedRef.current) {
          noteErrorToastedRef.current = true;
          toast.error(t('writebox.noteNotFound'));
        }
        setLoaded(true);
        return;
      }
      if (note === undefined || loaded) {
        return;
      }
      setTitle(note.title);
      setBody(escapeTableCodePipes(note.content_md));
      setSourceBody(escapeTableCodePipes(note.content_md));
      // If the editor is already mounted (fromNoteId arrived after the first
      // render), push the body in — defaultValue is only read at mount.
      editorRef.current?.setMarkdown(note.content_md);
      setLoaded(true);
      return;
    }

    if (!editing || loaded) {
      return;
    }

    // In revision preview mode, load from the revision data instead of page
    if (isRevisionPreview && revisionQuery.data) {
      const { revision: rev } = revisionQuery.data;
      const meta = parseFrontMatter(rev.content_md);
      const data = meta.data;

      setTitle(typeof data.title === 'string' ? data.title : '');
      setSlugValue(typeof data.slug === 'string' ? data.slug : '');
      setDate(typeof data.date === 'string' ? data.date : '');
      setTags(
        Array.isArray(data.tags)
          ? data.tags.filter((tag): tag is string => typeof tag === 'string')
          : [],
      );
      setSeoTitle(frontMatterString(data, 'seo_title') ?? '');
      setSeoDescription(frontMatterString(data, 'description') ?? '');
      setSeoKeywords(frontMatterString(data, 'keywords') ?? '');
      setSeoOgImage(frontMatterString(data, 'og_image') ?? '');
      setSeoCanonical(frontMatterString(data, 'canonical') ?? '');
      setSeoNoindex(data.noindex === true);
      const extras: ExtraField[] = Object.entries(data)
        .filter(([key]) => !RESERVED_FRONT_MATTER_KEYS.has(key))
        .map(([key, value]) => {
          extraFieldIdRef.current += 1;
          return { id: extraFieldIdRef.current, key, value: scalarToString(value) };
        });
      setExtraFields(extras);
      setExtraOpen(extras.length > 0);
      setBody(escapeTableCodePipes(meta.content));
      setSourceBody(escapeTableCodePipes(meta.content));
      setPublished(pageQuery.data?.status === 'published');
      setHideFromSearch(pageQuery.data?.hide_from_search === true);
      setLoaded(true);
    }

    if (isRevisionPreview) return; // waiting for revision data

    if (pageQuery.data === undefined) {
      return;
    }

    const page = pageQuery.data;

    if (page) {
      const meta = parseFrontMatter(page.content_md);
      const data = meta.data;

      setTitle(typeof data.title === 'string' ? data.title : '');
      setSlugValue(typeof data.slug === 'string' ? data.slug : '');
      setDate(typeof data.date === 'string' ? data.date : '');
      setTags(
        Array.isArray(data.tags)
          ? data.tags.filter((tag): tag is string => typeof tag === 'string')
          : [],
      );

      setSeoTitle(frontMatterString(data, 'seo_title') ?? '');
      setSeoDescription(frontMatterString(data, 'description') ?? '');
      setSeoKeywords(frontMatterString(data, 'keywords') ?? '');
      setSeoOgImage(frontMatterString(data, 'og_image') ?? '');
      setSeoCanonical(frontMatterString(data, 'canonical') ?? '');
      setSeoNoindex(data.noindex === true);

      const extras: ExtraField[] = Object.entries(data)
        .filter(([key]) => !RESERVED_FRONT_MATTER_KEYS.has(key))
        .map(([key, value]) => {
          extraFieldIdRef.current += 1;
          return { id: extraFieldIdRef.current, key, value: scalarToString(value) };
        });
      setExtraFields(extras);
      setExtraOpen(extras.length > 0);

      setBody(escapeTableCodePipes(meta.content));
      setSourceBody(escapeTableCodePipes(meta.content));
      setPublished(page.status === 'published');
      setHideFromSearch(page.hide_from_search === true);
      setOwner(
        page.created_by === null
          ? null
          : { id: page.created_by, name: page.created_by_name, username: '' },
      );
      setLoaded(true);
    }
  }, [
    editing,
    loaded,
    pageQuery.data,
    isRevisionPreview,
    revisionQuery.data,
    fromNoteId,
    noteQuery.data,
    noteQuery.isError,
  ]);

  const handleUpload = useCallback(
    async (file: File): Promise<string> => {
      const optimized = await ensureWithinLimit(file);
      if (optimized === null) {
        throw new Error('upload cancelled');
      }
      const formData = new FormData();
      formData.append('file', optimized);
      const result = await assetsApi.create(formData);
      return assetSourceUrl(result.asset.id, result.asset.name, result.asset.kind);
    },
    [ensureWithinLimit],
  );

  const save = useMutation({
    mutationFn: async (meta: SavePayload) => {
      const existing = pageQuery.data;

      if (editing && existing != null) {
        const nextOwner = meta.created_by;

        return pagesApi.update({
          id: existing.id,
          slug: meta.slug,
          title: meta.title,
          content_md: meta.content_md,
          created_at: meta.created_at,
          updated_at: meta.updated_at,
          commit_message: meta.commit_message,
          ...(nextOwner !== null && nextOwner !== existing.created_by
            ? { created_by: nextOwner }
            : {}),
        });
      }

      return pagesApi.create({
        slug: meta.slug,
        title: meta.title,
        status: meta.status,
        hide_from_search: meta.hide_from_search,
        content_md: meta.content_md,
        created_at: meta.created_at,
        commit_message: meta.commit_message,
      });
    },
    onSuccess: page => {
      queryClient.invalidateQueries({ queryKey: ['pages'] });
      queryClient.invalidateQueries({ queryKey: ['page', page.slug] });
      reviewBaselineRef.current = null;
      pendingProposalRef.current = null;
      setReview(null);
      navigate({ to: '/admin/article/$slug', params: { slug: page.slug } });
    },
    onError: err => {
      setSaveError(err instanceof ApiError ? err : null);
    },
  });

  const setFlags = useMutation({
    mutationFn: (flags: { status?: PageStatus; hide_from_search?: boolean }) => {
      const existing = pageQuery.data;

      if (existing == null) {
        throw new Error('No page');
      }

      return pagesApi.setFlags({ id: existing.id, ...flags });
    },
    onSuccess: (updatedPage: Page) => {
      queryClient.setQueryData(['page', updatedPage.slug], updatedPage);
      queryClient.invalidateQueries({ queryKey: ['pages'] });
      setPublished(updatedPage.status === 'published');
      setHideFromSearch(updatedPage.hide_from_search);
    },
    onError: err => {
      if (pageQuery.data != null) {
        setPublished(pageQuery.data.status === 'published');
        setHideFromSearch(pageQuery.data.hide_from_search);
      }
      setSaveError(err instanceof ApiError ? err : null);
    },
  });

  const handlePublishedChange = (next: boolean): void => {
    setPublished(next);

    if (!editing || isRevisionPreview || pageQuery.data == null) {
      return;
    }

    setFlags.mutate({ status: next ? 'published' : 'draft' });
  };

  const handleHideFromSearchChange = (next: boolean): void => {
    setHideFromSearch(next);

    if (!editing || isRevisionPreview || pageQuery.data == null) {
      return;
    }

    setFlags.mutate({ hide_from_search: next });
  };

  const buildFrontMatterFromFields = (): string =>
    buildFrontMatter({
      title: title.trim(),
      slug: slugValue.trim(),
      date: date.trim(),
      tags,
      extra: extraFields
        .map(field => ({ key: field.key.trim(), value: field.value }))
        .filter(field => field.key !== ''),
      seo: {
        seo_title: seoTitle.trim(),
        description: seoDescription.trim(),
        keywords: seoKeywords.trim(),
        og_image: seoOgImage.trim(),
        canonical: seoCanonical.trim(),
        noindex: seoNoindex,
      },
    });

  const applyRawFront = (raw: string): boolean => {
    const meta = parseFrontMatter(`${raw.trimEnd()}\n\n`);
    const data = meta.data;

    if (Object.keys(data).length === 0) {
      setRawError(t('editor.rawInvalid'));
      return false;
    }

    setTitle(typeof data.title === 'string' ? data.title : '');
    setSlugValue(typeof data.slug === 'string' ? data.slug : '');
    setDate(typeof data.date === 'string' ? data.date : '');
    setTags(
      Array.isArray(data.tags)
        ? data.tags.filter((tag): tag is string => typeof tag === 'string')
        : [],
    );

    setSeoTitle(frontMatterString(data, 'seo_title') ?? '');
    setSeoDescription(frontMatterString(data, 'description') ?? '');
    setSeoKeywords(frontMatterString(data, 'keywords') ?? '');
    setSeoOgImage(frontMatterString(data, 'og_image') ?? '');
    setSeoCanonical(frontMatterString(data, 'canonical') ?? '');
    setSeoNoindex(data.noindex === true);

    const extras: ExtraField[] = Object.entries(data)
      .filter(([key]) => !RESERVED_FRONT_MATTER_KEYS.has(key))
      .map(([key, value]) => {
        extraFieldIdRef.current += 1;
        return { id: extraFieldIdRef.current, key, value: scalarToString(value) };
      });
    setExtraFields(extras);
    setExtraOpen(extras.length > 0);

    setRawError(null);
    return true;
  };

  const switchFrontTab = (next: 'fields' | 'raw'): void => {
    if (next === frontTab) {
      return;
    }

    if (next === 'raw') {
      setRawFront(buildFrontMatterFromFields());
      setRawDirty(false);
      setRawError(null);
    } else if (rawDirty && !applyRawFront(rawFront)) {
      return;
    }

    setFrontTab(next);
  };

  const switchBodyTab = (next: 'editor' | 'source'): void => {
    if (next === bodyTab) {
      return;
    }

    if (next === 'source') {
      editorRef.current?.closePopups();
      setSourceBody(editorRef.current?.getMarkdown() ?? '');
      setSourceDirty(false);
    } else if (sourceDirty) {
      editorRef.current?.setMarkdown(sourceBody);
      setSourceDirty(false);
    }

    setBodyTab(next);
  };

  /** Validate and assemble the save payload — shared by Save and Preview. */
  function buildSavePayload(): SavePayload | null {
    setSaveError(null);

    const errors: Record<string, string> = {};
    const cleanTitle = title.trim();
    const cleanSlug = slugValue.trim().toLowerCase();
    const cleanDate = date.trim();
    const cleanUpdatedDate = updatedDate.trim();

    if (cleanTitle === '') {
      errors.title = t('editor.metaTitleRequired');
    }

    if (cleanSlug === '') {
      errors.slug = t('editor.metaSlugRequired');
    } else if (!SLUG_RE.test(cleanSlug)) {
      errors.slug = t('editor.slugInvalid');
    }

    if (cleanDate !== '' && !DATE_RE.test(cleanDate)) {
      errors.date = t('editor.metaDateInvalid');
    }

    if (cleanUpdatedDate !== '' && !DATE_RE.test(cleanUpdatedDate)) {
      errors.updated_at = t('editor.metaDateInvalid');
    }

    if (Object.keys(errors).length > 0) {
      const fieldErrors = Object.fromEntries(
        Object.entries(errors).map(([field, message]) => [field, [message]]),
      );
      setSaveError(new ApiError(422, { error: t('editor.metaInvalid'), errors: fieldErrors }));
      return null;
    }

    let frontBlock: string;

    if (frontTab === 'raw' && rawDirty) {
      const meta = parseFrontMatter(`${rawFront.trimEnd()}\n\n`);
      if (Object.keys(meta.data).length === 0) {
        setSaveError(new ApiError(422, { error: t('editor.rawInvalid'), errors: {} }));
        return null;
      }
      frontBlock = `${rawFront.trimEnd()}\n\n`;
    } else {
      frontBlock = buildFrontMatterFromFields();
    }

    const bodyMd = bodyTab === 'source' ? sourceBody : (editorRef.current?.getMarkdown() ?? '');

    return {
      slug: cleanSlug,
      title: cleanTitle,
      status: published ? 'published' : 'draft',
      hide_from_search: hideFromSearch,
      created_by: owner?.id ?? null,
      content_md: frontBlock + bodyMd,
      created_at: cleanDate !== '' ? `${cleanDate} 00:00:00` : '',
      updated_at: cleanUpdatedDate !== '' ? `${cleanUpdatedDate} 00:00:00` : '',
      commit_message:
        commitNote.trim() !== ''
          ? commitNote.trim()
          : editing
            ? 'Update article'
            : 'Initial version',
    };
  }

  function handleSave(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    const payload = buildSavePayload();

    if (payload !== null) {
      save.mutate(payload);
    }
  }

  /**
   * Open the sifront on exactly what is on screen: the buffer is parked in
   * sessionStorage and the new tab renders it (`?preview=1`), so unsaved —
   * and never-saved — text previews without touching the database.
   */
  function handlePreview(): void {
    const payload = buildSavePayload();

    if (payload === null) {
      return;
    }

    const written = writePreviewBuffer({
      slug: payload.slug,
      edit_slug: editing && pageQuery.data ? pageQuery.data.slug : 'new',
      title: payload.title,
      content_md: payload.content_md,
      status: payload.status,
      created_at: payload.created_at,
      updated_at: payload.updated_at,
      created_by_name: user?.name ?? '',
    });

    if (!written) {
      setSaveError(new ApiError(422, { error: t('editor.previewUnavailable'), errors: {} }));
      return;
    }

    window.open(
      sifrontUrl(`/article/${payload.slug}`, { preview: '1' }),
      '_blank',
      'noopener,noreferrer',
    );
  }

  const addExtraField = (): void => {
    extraFieldIdRef.current += 1;
    setExtraFields(prev => [...prev, { id: extraFieldIdRef.current, key: '', value: '' }]);
    setExtraOpen(true);
  };

  const updateExtraField = (id: number, patch: Partial<ExtraField>): void => {
    setExtraFields(prev => prev.map(field => (field.id === id ? { ...field, ...patch } : field)));
  };

  const removeExtraField = (id: number): void => {
    setExtraFields(prev => prev.filter(field => field.id !== id));
  };

  const page = pageQuery.data ?? null;
  const canManageGrants = page !== null && (isAdmin || page.created_by === user?.id);
  const canChangeOwner = page !== null && (isAdmin || page.created_by === user?.id);

  const grantsQuery = useQuery({
    queryKey: ['page-grants', page?.id],
    queryFn: () => {
      if (page === null) {
        throw new Error('No page');
      }
      return pagesApi.grants(page.id);
    },
    enabled: editing && page !== null && canManageGrants,
  });

  const grant = useMutation({
    mutationFn: (args: { username: string; permission: 'edit' | 'view'; note?: string }) => {
      if (page === null) {
        throw new Error('No page');
      }
      return pagesApi.grant(page.id, args.username, args.permission, args.note);
    },
    onSuccess: () => {
      setGrantError(null);
      queryClient.invalidateQueries({ queryKey: ['page-grants', page?.id] });
    },
    onError: err => {
      setGrantError(err instanceof ApiError ? err : null);
    },
  });

  function handleAddGrant() {
    grant.mutate({
      username: grantUsername.trim(),
      permission: grantPermission,
      note: grantNote,
    });
    setGrantUsername('');
    setGrantPermission('edit');
    setGrantNote('');
  }

  const revoke = useMutation({
    mutationFn: (username: string) => {
      if (page === null) {
        throw new Error('No page');
      }
      return pagesApi.revokeGrant(page.id, username);
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['page-grants', page?.id] });
    },
  });

  const revisionsQuery = useQuery({
    queryKey: ['page-revisions', page?.id],
    queryFn: () => {
      if (page === null) {
        throw new Error('No page');
      }
      return pagesApi.revisions(page.id);
    },
    enabled: editing && page !== null,
  });

  const diffQuery = useQuery({
    queryKey: ['revision-diff', expandedDiffRevisionId, page?.current_revision_id],
    queryFn: () => {
      const currentRevisionId = page?.current_revision_id;
      if (expandedDiffRevisionId === null || currentRevisionId == null) {
        throw new Error('No revision selected');
      }
      return pagesApi.revisionDiff(expandedDiffRevisionId, currentRevisionId);
    },
    enabled: !!expandedDiffRevisionId && !!page?.current_revision_id,
  });
  const restoreMutation = useMutation({
    mutationFn: (revId: string) => pagesApi.restoreRevision(revId),
    onSuccess: updatedPage => {
      queryClient.invalidateQueries({ queryKey: ['pages'] });
      queryClient.invalidateQueries({ queryKey: ['page', slug] });
      queryClient.invalidateQueries({ queryKey: ['page-revisions', updatedPage.id] });
      setRestorePending(null);
      navigate({ to: '/admin/editor/$slug', params: { slug: updatedPage.slug } });
    },
    onError: () => {
      setRestorePending(null);
    },
  });

  const writeEditorContent = useCallback((markdown: string) => {
    editorRef.current?.setMarkdown(markdown);
    editorSnapshotRef.current = { ...editorSnapshotRef.current, body: markdown };
    setBody(markdown);
    setSourceBody(markdown);
  }, []);

  const editorBridge: EditorMutationBridge = useMemo(
    () => ({
      getFrontMatter: () => {
        const snap = editorSnapshotRef.current;
        return {
          title: snap.title,
          slug: snap.slug,
          date: snap.date,
          tags: snap.tags,
          extra: snap.extra.map(field => ({ key: field.key, value: field.value })),
          seo: snap.seo,
        };
      },
      getFrontMatterYaml: () => {
        const snap = editorSnapshotRef.current;
        const block = buildFrontMatter({
          title: snap.title,
          slug: snap.slug,
          date: snap.date,
          tags: snap.tags,
          extra: snap.extra.map(field => ({ key: field.key, value: field.value })),
          seo: snap.seo,
        });
        return block.replace(/^---\n/, '').replace(/\n---\n$/, '');
      },
      setFrontMatter: patch => {
        if (patch.title !== undefined) {
          setTitle(patch.title);
          editorSnapshotRef.current = { ...editorSnapshotRef.current, title: patch.title };
        }
        if (patch.slug !== undefined) {
          setSlugValue(patch.slug);
          editorSnapshotRef.current = { ...editorSnapshotRef.current, slug: patch.slug };
        }
        if (patch.date !== undefined) {
          setDate(patch.date);
          editorSnapshotRef.current = { ...editorSnapshotRef.current, date: patch.date };
        }
        if (patch.tags !== undefined) {
          setTags(patch.tags);
          editorSnapshotRef.current = { ...editorSnapshotRef.current, tags: patch.tags };
        }
        if (patch.extra !== undefined) {
          const extras: ExtraField[] = patch.extra.map(field => {
            extraFieldIdRef.current += 1;
            return { id: extraFieldIdRef.current, key: field.key, value: field.value };
          });
          setExtraFields(extras);
          setExtraOpen(extras.length > 0);
          editorSnapshotRef.current = { ...editorSnapshotRef.current, extra: extras };
        }
        if (patch.seo !== undefined) {
          setSeoTitle(patch.seo.seo_title ?? '');
          setSeoDescription(patch.seo.description ?? '');
          setSeoKeywords(patch.seo.keywords ?? '');
          setSeoOgImage(patch.seo.og_image ?? '');
          setSeoCanonical(patch.seo.canonical ?? '');
          setSeoNoindex(patch.seo.noindex ?? false);
          editorSnapshotRef.current = { ...editorSnapshotRef.current, seo: patch.seo };
        }
      },
      getContent: () =>
        pendingProposalRef.current ??
        editorRef.current?.getMarkdown() ??
        editorSnapshotRef.current.body,
      setContent: markdown => {
        const range = selectionRangeRef.current;
        if (range !== null && pendingSelectionRef.current === null) {
          const full = editorRef.current?.getMarkdown() ?? editorSnapshotRef.current.body;
          // While a selection revision is active, a short proposal is the
          // revised selection, not a whole-document rewrite (models often call
          // update_content anyway). Route it to the selection so the review
          // stays selection-scoped with surrounding context.
          const looksLikeWholeDoc = markdown.length >= Math.max(1, full.length) * 0.6;
          if (!looksLikeWholeDoc) {
            pendingSelectionRef.current = markdown;
            return;
          }
        }
        if (reviewBaselineRef.current === null) {
          reviewBaselineRef.current =
            editorRef.current?.getMarkdown() ?? editorSnapshotRef.current.body;
        }
        pendingProposalRef.current = markdown;
      },
      getSelection: () => selectionRangeRef.current ?? editorRef.current?.getSelection() ?? null,
      updateSelection: markdown => {
        if (selectionRangeRef.current === null) {
          const selection = editorRef.current?.getSelection();
          if (selection === null || selection === undefined) {
            return;
          }
          selectionRangeRef.current = selection;
        }
        pendingSelectionRef.current = markdown;
      },
      openReview: () => {
        const pendingSelection = pendingSelectionRef.current;
        const range = selectionRangeRef.current;
        if (pendingSelection !== null && range !== null) {
          if (range.markdown === pendingSelection) {
            selectionRangeRef.current = null;
            pendingSelectionRef.current = null;
            return;
          }
          setAgentOpen(false);
          reviewModeRef.current = 'selection';
          setReview({
            before: range.markdown,
            after: pendingSelection,
            context: selectionContextRef.current ?? undefined,
          });
          return;
        }

        const before = reviewBaselineRef.current;
        const after = pendingProposalRef.current;
        if (before === null || after === null) {
          return;
        }
        if (before === after) {
          reviewBaselineRef.current = null;
          pendingProposalRef.current = null;
          return;
        }
        setAgentOpen(false);
        reviewModeRef.current = 'document';
        setReview({ before, after });
      },
      getCommitNote: () => editorSnapshotRef.current.commitNote,
      setCommitNote: note => {
        setCommitNote(note);
        editorSnapshotRef.current = { ...editorSnapshotRef.current, commitNote: note };
      },
    }),
    [writeEditorContent],
  );

  const handleReviewClose = useCallback(
    (result: string) => {
      if (reviewModeRef.current === 'selection') {
        const range = selectionRangeRef.current;
        if (range !== null && result !== range.markdown) {
          editorRef.current?.applyToSelection(result, { from: range.from, to: range.to });
          const next = editorRef.current?.getMarkdown() ?? '';
          editorSnapshotRef.current = { ...editorSnapshotRef.current, body: next };
          setBody(next);
          setSourceBody(next);
        }
        selectionRangeRef.current = null;
        pendingSelectionRef.current = null;
        reviewModeRef.current = 'document';
        setAgentSelection(null);
        setReview(null);
        return;
      }

      writeEditorContent(result);
      reviewBaselineRef.current = null;
      pendingProposalRef.current = null;
      setReview(null);
    },
    [writeEditorContent],
  );

  const resolveSelectionContext = useCallback(
    (selection: EditorSelection): EditorSelectionContext | undefined => {
      try {
        const direct = editorRef.current?.getSelectionContext(selection);
        if (direct !== null && direct !== undefined) {
          return direct;
        }
      } catch (err) {
        console.error('getSelectionContext failed', err);
      }
      const full = editorRef.current?.getMarkdown() ?? '';
      const idx = full.indexOf(selection.markdown);
      if (idx < 0) {
        return undefined;
      }
      const beforeLines = full.slice(0, idx).split('\n');
      const before = beforeLines.slice(0, -1);
      const afterLines = full.slice(idx + selection.markdown.length).split('\n');
      if (afterLines[0] === '') {
        afterLines.shift();
      }
      return {
        before: before.slice(-8),
        after: afterLines.slice(0, 8),
        startLine: beforeLines.length,
      };
    },
    [],
  );

  const handleReviseSelection = useCallback(() => {
    const selection = editorRef.current?.getSelection();
    if (selection === null || selection === undefined || selection.markdown.trim() === '') {
      return;
    }
    reviewBaselineRef.current = null;
    pendingProposalRef.current = null;
    selectionRangeRef.current = selection;
    selectionContextRef.current = resolveSelectionContext(selection) ?? null;
    pendingSelectionRef.current = null;
    setAgentSelection(selection.markdown);
    setAgentOpen(true);
    setHasSelection(false);
  }, [resolveSelectionContext]);

  const handleClearSelection = useCallback(() => {
    selectionRangeRef.current = null;
    selectionContextRef.current = null;
    pendingSelectionRef.current = null;
    setAgentSelection(null);
  }, []);

  const handleCloseAgent = useCallback(() => {
    setAgentOpen(false);
    handleClearSelection();
  }, [handleClearSelection]);

  useEffect(() => {
    if (bodyTab !== 'editor' || isRevisionPreview) {
      setHasSelection(false);
      return;
    }

    let frame = 0;
    const update = () => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(() => {
        if (agentOpen || review !== null) {
          setHasSelection(false);
          return;
        }
        setHasSelection(editorRef.current?.hasSelection() ?? false);
      });
    };

    document.addEventListener('selectionchange', update);
    update();

    return () => {
      cancelAnimationFrame(frame);
      document.removeEventListener('selectionchange', update);
    };
  }, [bodyTab, isRevisionPreview, agentOpen, review]);

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if (!(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'j') {
        return;
      }
      const selection = editorRef.current?.getSelection();
      if (selection === null || selection === undefined) {
        return;
      }
      event.preventDefault();
      handleReviseSelection();
    };

    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [handleReviseSelection]);

  useEffect(() => {
    editorSnapshotRef.current = {
      title,
      slug: slugValue,
      date,
      tags,
      extra: extraFields,
      seo: {
        seo_title: seoTitle,
        description: seoDescription,
        keywords: seoKeywords,
        og_image: seoOgImage,
        canonical: seoCanonical,
        noindex: seoNoindex,
      },
      body,
      commitNote,
    };
  }, [
    body,
    commitNote,
    date,
    extraFields,
    seoCanonical,
    seoDescription,
    seoKeywords,
    seoNoindex,
    seoOgImage,
    seoTitle,
    slugValue,
    tags,
    title,
  ]);

  if (editing && pageQuery.isLoading) {
    return (
      <div className="mx-auto w-full max-w-3xl">
        <EditorSkeleton />
      </div>
    );
  }

  if (editing && pageQuery.data === null) {
    return (
      <div className="mx-auto w-full max-w-xl space-y-4 text-center">
        <Badge variant="outline">{t('editor.notFoundBadge')}</Badge>
        <h1 className="font-heading text-2xl font-bold">{t('editor.notFoundTitle')}</h1>
        <Button asChild variant="glass" size="sm">
          <Link to="/admin/articles">
            <ArrowLeft className="size-3.5" />
            {t('article.backToIndex')}
          </Link>
        </Button>
      </div>
    );
  }

  if (editing && page !== null && !page.can_edit) {
    return (
      <div className="mx-auto flex w-full max-w-xl flex-col items-center gap-4 py-16 text-center">
        <div className="flex size-12 items-center justify-center rounded-2xl bg-destructive/10 text-destructive">
          <Lock className="size-6" />
        </div>
        <h1 className="font-heading text-2xl font-bold">{t('editor.forbiddenTitle')}</h1>
        <p className="text-sm text-muted-foreground">{t('editor.forbiddenDescription')}</p>
        <Button asChild variant="glass" size="sm">
          <Link to="/admin/article/$slug" params={{ slug: page.slug }}>
            <ArrowLeft className="size-3.5" />
            {t('article.backToIndex')}
          </Link>
        </Button>
      </div>
    );
  }

  const messages = errorMessages(saveError);

  const agentDraft: AgentDraft | null =
    editing && page !== null
      ? { slug: page.slug, title: page.title, content: pendingProposalRef.current ?? body }
      : body.trim() !== ''
        ? {
            slug: slugValue.trim() !== '' ? slugValue.trim() : 'untitled',
            title: title.trim() !== '' ? title.trim() : t('agent.untitled'),
            content: pendingProposalRef.current ?? body,
          }
        : null;

  return (
    <>
      <div className="w-full">
        {isRevisionPreview && (
          <div className="glass-control mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-500/20 bg-amber-500/5 px-4 py-3">
            <div className="flex items-center gap-2 text-sm">
              <Undo2 className="size-4 text-amber-600" />
              <span className="text-amber-700 dark:text-amber-400">
                {t('editor.revisionPreview')}: <span className="font-mono text-xs">{revision}</span>
              </span>
            </div>
            <Button asChild variant="outline" size="xs">
              <Link to="/admin/editor/$slug" params={{ slug: slug ?? '' }}>
                <ArrowLeft className="size-3" />
                {t('editor.revisionBackToCurrent')}
              </Link>
            </Button>
          </div>
        )}
        <form
          onSubmit={isRevisionPreview ? e => e.preventDefault() : handleSave}
          className="w-full space-y-4"
        >
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h1 className="font-heading text-2xl font-bold tracking-tight sm:text-3xl">
              {editing ? t('editor.editTitle') : t('editor.newTitle')}
            </h1>
            <div className="flex flex-wrap items-center gap-2">
              <div className="flex items-center gap-2">
                <Switch
                  id="editor-published"
                  checked={published}
                  onCheckedChange={handlePublishedChange}
                  disabled={setFlags.isPending || isRevisionPreview}
                  aria-label={t('editor.statusField')}
                />
                <label htmlFor="editor-published" className="cursor-pointer text-sm font-medium">
                  {published ? t('editor.statusPublished') : t('editor.statusDraft')}
                </label>
              </div>
              <div className="flex items-center gap-2">
                <Switch
                  id="editor-hide-from-search"
                  checked={hideFromSearch}
                  onCheckedChange={handleHideFromSearchChange}
                  disabled={setFlags.isPending || isRevisionPreview}
                  aria-label={t('editor.hideFromSearchField')}
                />
                <label
                  htmlFor="editor-hide-from-search"
                  className="cursor-pointer text-sm font-medium"
                >
                  {t('editor.hideFromSearchField')}
                </label>
              </div>
              {editing &&
                page !== null &&
                user !== null &&
                (isAdmin || page.created_by === user.id) && (
                  <DeletePageMenu
                    pageId={page.id}
                    title={page.title}
                    onDeleted={() => navigate({ to: '/admin/articles' })}
                  >
                    <Button type="button" variant="destructive" size="sm">
                      <Trash2 />
                      {t('editor.delete')}
                    </Button>
                  </DeletePageMenu>
                )}
              {!isRevisionPreview && (
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={handlePreview}
                  disabled={slugValue.trim() === ''}
                >
                  <Eye />
                  {t('editor.preview')}
                </Button>
              )}
              {!isRevisionPreview && (
                <Button type="submit" size="sm" disabled={save.isPending}>
                  {save.isPending ? <Loader2 className="animate-spin" /> : <Save />}
                  {t('editor.save')}
                </Button>
              )}
            </div>
          </div>

          {!editing && <p className="text-sm text-muted-foreground">{t('editor.newHint')}</p>}

          {messages.length > 0 && (
            <div className="rounded-xl border border-destructive/30 bg-destructive/10 p-4 text-sm text-destructive">
              {messages.map(message => (
                <p key={message}>{message}</p>
              ))}
            </div>
          )}

          <Tabs
            value={activeTab}
            onValueChange={v => setActiveTab(v as typeof activeTab)}
            orientation="vertical"
            className="flex flex-col gap-3 sm:flex-row sm:gap-4"
          >
            {/* Vertical rail from `sm` up, a scrollable one-line bar on phones. */}
            <TabsList className="no-scrollbar glass-control w-full flex-row items-stretch justify-start gap-1 overflow-x-auto rounded-2xl p-2 sm:w-fit sm:flex-col sm:overflow-visible max-sm:[&>*]:shrink-0">
              <TabsTrigger value="editor" className="justify-start">
                {t('editor.bodyTitle')}
              </TabsTrigger>
              {editing && page !== null && (
                <TabsTrigger value="revisions" className="justify-start">
                  {t('editor.revisionsTitle')}
                  {revisionsQuery.data && (
                    <span className="ml-1 text-xs text-muted-foreground">
                      ({revisionsQuery.data.items.length})
                    </span>
                  )}
                </TabsTrigger>
              )}
              {editing && page !== null && canManageGrants && (
                <TabsTrigger value="permissions" className="justify-start">
                  {t('editor.grantsTitle')}
                </TabsTrigger>
              )}
            </TabsList>

            <div className="min-w-0 flex-1">
              {/* ── Editor Tab ── */}
              <TabsContent value="editor" className="mt-0 space-y-4">
                {!isRevisionPreview && (
                  <label className="glass-control flex flex-wrap items-center gap-3 rounded-2xl px-4 py-3">
                    <span className="shrink-0 text-sm font-medium">{t('editor.commitNote')}</span>
                    <Input
                      value={commitNote}
                      onChange={event => setCommitNote(event.target.value)}
                      placeholder={t('editor.commitNotePlaceholder')}
                      className="min-w-0 flex-1"
                    />
                  </label>
                )}

                {!isRevisionPreview && editing && page !== null && (
                  <div className="glass-control flex flex-wrap items-center gap-3 rounded-2xl px-4 py-3">
                    <span className="shrink-0 text-sm font-medium">{t('editor.ownerTitle')}</span>
                    <OwnerPicker
                      owner={owner}
                      disabled={!canChangeOwner}
                      onChange={candidate =>
                        setOwner({
                          id: candidate.id,
                          name: candidate.name,
                          username: candidate.username,
                        })
                      }
                    />
                    {!canChangeOwner && (
                      <span className="text-xs text-muted-foreground">
                        {t('editor.ownerLocked')}
                      </span>
                    )}
                  </div>
                )}

                <div className="glass-control overflow-hidden rounded-2xl shadow-[0_10px_24px_-8px_rgba(0,0,0,0.28)] dark:shadow-[0_10px_24px_-8px_rgba(0,0,0,0.6)]">
                  <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border/60 px-4 py-3">
                    <span className="text-sm font-medium">{t('editor.frontmatterTitle')}</span>
                    <SegmentedControl
                      value={frontTab}
                      onChange={switchFrontTab}
                      options={[
                        { value: 'fields', label: t('editor.fieldsTab') },
                        { value: 'raw', label: t('editor.rawTab') },
                      ]}
                    />
                  </div>

                  {frontTab === 'fields' ? (
                    <div className="p-4">
                      <div className="flex flex-wrap items-end gap-3">
                        <label className="flex min-w-0 flex-1 flex-col gap-1.5">
                          <span className="text-xs font-medium text-muted-foreground">
                            {t('editor.titleField')}
                          </span>
                          <Input
                            value={title}
                            onChange={event => setTitle(event.target.value)}
                            placeholder={t('editor.titleField')}
                            className="h-9"
                          />
                        </label>
                        <label className="flex w-full flex-col gap-1.5 sm:w-56">
                          <span className="text-xs font-medium text-muted-foreground">
                            {t('editor.slugField')}
                          </span>
                          <Input
                            value={slugValue}
                            onChange={event => setSlugValue(event.target.value)}
                            placeholder="my-post-slug"
                            className="h-9"
                          />
                        </label>
                      </div>

                      <div className="mt-4 grid grid-cols-1 gap-3 border-t border-border/60 pt-4 sm:grid-cols-3">
                        <label className="flex flex-col gap-1.5">
                          <span className="text-xs font-medium text-muted-foreground">
                            {t('editor.updatedAtField')}
                          </span>
                          <Input
                            value={updatedDate}
                            onChange={event => setUpdatedDate(event.target.value)}
                            placeholder={t('editor.updatedAtHint')}
                          />
                        </label>
                        <label className="flex flex-col gap-1.5">
                          <span className="text-xs font-medium text-muted-foreground">
                            {t('editor.createdAtField')}
                          </span>
                          <Input
                            value={date}
                            onChange={event => setDate(event.target.value)}
                            placeholder="YYYY-MM-DD"
                            readOnly={isRevisionPreview}
                          />
                        </label>
                        <label className="flex flex-col gap-1.5">
                          <span className="text-xs font-medium text-muted-foreground">
                            {t('editor.tagsField')}
                          </span>
                          <TagsInput
                            value={tags}
                            onChange={setTags}
                            placeholder={t('editor.tagsPlaceholder')}
                          />
                          {tags.length === 0 && (
                            <span className="text-[0.65rem] leading-none text-muted-foreground">
                              {t('editor.tagsHint')}
                            </span>
                          )}
                        </label>
                      </div>

                      <div className="mt-4 flex items-center justify-between gap-3 border-t border-border/60 pt-4">
                        <button
                          type="button"
                          onClick={() => setSeoOpen(value => !value)}
                          className="flex items-center gap-2 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground"
                          aria-expanded={seoOpen}
                        >
                          <ChevronDown
                            className={`size-3.5 transition-transform ${seoOpen ? 'rotate-180' : ''}`}
                          />
                          {t('editor.seoTitle')}
                        </button>
                        {seoOpen && (
                          <div className="flex items-center gap-2">
                            <Switch
                              id="editor-seo-noindex"
                              checked={seoNoindex}
                              onCheckedChange={setSeoNoindex}
                              aria-label={t('editor.seoNoindex')}
                            />
                            <label
                              htmlFor="editor-seo-noindex"
                              className="cursor-pointer text-xs text-muted-foreground"
                            >
                              {t('editor.seoNoindex')}
                            </label>
                          </div>
                        )}
                      </div>

                      {seoOpen && (
                        <div className="mt-3 space-y-3 border-t border-border/60 pt-3">
                          <label className="flex flex-col gap-1.5">
                            <span className="text-xs font-medium text-muted-foreground">
                              {t('editor.seoTitleField')}
                            </span>
                            <Input
                              value={seoTitle}
                              onChange={event => setSeoTitle(event.target.value)}
                              placeholder={t('editor.seoTitlePlaceholder')}
                              className="h-8"
                              readOnly={isRevisionPreview}
                            />
                          </label>
                          <label className="flex flex-col gap-1.5">
                            <span className="text-xs font-medium text-muted-foreground">
                              {t('editor.seoDescriptionField')}
                            </span>
                            <textarea
                              value={seoDescription}
                              onChange={event => setSeoDescription(event.target.value)}
                              placeholder={t('editor.seoDescriptionPlaceholder')}
                              className="min-h-20 w-full resize-y rounded-xl border border-input bg-background p-3 text-base outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/50 md:text-sm"
                              readOnly={isRevisionPreview}
                            />
                            <span className="text-[0.65rem] leading-none text-muted-foreground">
                              {t('editor.seoDescriptionCount', { count: seoDescription.length })}
                            </span>
                          </label>
                          <div className="grid gap-3 sm:grid-cols-2">
                            <label className="flex flex-col gap-1.5">
                              <span className="text-xs font-medium text-muted-foreground">
                                {t('editor.seoKeywordsField')}
                              </span>
                              <Input
                                value={seoKeywords}
                                onChange={event => setSeoKeywords(event.target.value)}
                                placeholder={t('editor.seoKeywordsPlaceholder')}
                                className="h-8"
                                readOnly={isRevisionPreview}
                              />
                            </label>
                            <label className="flex flex-col gap-1.5">
                              <span className="text-xs font-medium text-muted-foreground">
                                {t('editor.seoOgImageField')}
                              </span>
                              <Input
                                value={seoOgImage}
                                onChange={event => setSeoOgImage(event.target.value)}
                                placeholder="https://example.com/og.png"
                                className="h-8"
                                readOnly={isRevisionPreview}
                              />
                            </label>
                          </div>
                          <label className="flex flex-col gap-1.5">
                            <span className="text-xs font-medium text-muted-foreground">
                              {t('editor.seoCanonicalField')}
                            </span>
                            <Input
                              value={seoCanonical}
                              onChange={event => setSeoCanonical(event.target.value)}
                              placeholder={t('editor.seoCanonicalPlaceholder')}
                              className="h-8"
                              readOnly={isRevisionPreview}
                            />
                          </label>
                        </div>
                      )}

                      <div className="mt-4 flex items-center justify-between gap-3 border-t border-border/60 pt-4">
                        <button
                          type="button"
                          onClick={() => setExtraOpen(value => !value)}
                          className="flex items-center gap-2 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground"
                          aria-expanded={extraOpen}
                        >
                          <ChevronDown
                            className={`size-3.5 transition-transform ${extraOpen ? 'rotate-180' : ''}`}
                          />
                          {t('editor.extraFieldsTitle')}
                        </button>
                        <Button type="button" variant="outline" size="xs" onClick={addExtraField}>
                          <Plus />
                          {t('editor.addField')}
                        </Button>
                      </div>

                      {extraOpen && (
                        <div className="mt-3 space-y-2">
                          {extraFields.length === 0 && (
                            <p className="text-xs text-muted-foreground">
                              {t('editor.extraFieldsEmpty')}
                            </p>
                          )}
                          {extraFields.map(field => (
                            <div key={field.id} className="flex items-center gap-2">
                              <Input
                                value={field.key}
                                onChange={event =>
                                  updateExtraField(field.id, { key: event.target.value })
                                }
                                placeholder={t('editor.fieldKeyPlaceholder')}
                                className="h-8 w-32"
                                readOnly={isRevisionPreview}
                              />
                              <Input
                                value={field.value}
                                onChange={event =>
                                  updateExtraField(field.id, { value: event.target.value })
                                }
                                placeholder={t('editor.fieldValuePlaceholder')}
                                className="h-8 flex-1"
                                readOnly={isRevisionPreview}
                              />
                              <Button
                                type="button"
                                variant="ghost"
                                size="xs"
                                onClick={() => removeExtraField(field.id)}
                                aria-label={t('editor.removeField')}
                              >
                                <X className="size-4" />
                              </Button>
                            </div>
                          ))}
                        </div>
                      )}
                    </div>
                  ) : (
                    <div className="p-4">
                      <textarea
                        aria-label={t('editor.rawTab')}
                        value={rawFront}
                        onChange={event => {
                          setRawFront(event.target.value);
                          setRawDirty(true);
                        }}
                        readOnly={isRevisionPreview}
                        className="h-64 w-full resize-y rounded-xl border border-input bg-background p-3 font-mono text-base leading-6 outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/50 md:text-sm"
                        spellCheck={false}
                      />
                      {rawError !== null && (
                        <p className="mt-2 text-sm text-destructive">{rawError}</p>
                      )}
                      <p className="mt-2 text-xs text-muted-foreground">{t('editor.rawHint')}</p>
                    </div>
                  )}
                </div>

                <div className="glass-control overflow-hidden rounded-2xl">
                  <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border/60 px-4 py-2">
                    <span className="text-sm font-medium">{t('editor.bodyTitle')}</span>
                    <SegmentedControl
                      value={bodyTab}
                      onChange={switchBodyTab}
                      options={[
                        { value: 'editor', label: t('editor.editorTab') },
                        { value: 'source', label: t('editor.sourceTab') },
                      ]}
                    />
                  </div>

                  <div className={bodyTab === 'editor' ? 'block' : 'hidden'}>
                    {/* with fromNoteId the mount waits for the note, so the
                        prefilled body rides in as the editor's defaultValue */}
                    {(!editing && fromNoteId === undefined) || loaded || noteQuery.isError ? (
                      <MilkdownEditor ref={editorRef} defaultValue={body} onUpload={handleUpload} />
                    ) : (
                      <div className="h-96 animate-pulse bg-muted/40" />
                    )}
                  </div>

                  {bodyTab === 'source' && (
                    <textarea
                      aria-label={t('editor.sourceTab')}
                      value={sourceBody}
                      onChange={event => {
                        setSourceBody(event.target.value);
                        setSourceDirty(true);
                      }}
                      readOnly={isRevisionPreview}
                      className="min-h-[60vh] w-full resize-y bg-transparent p-4 font-mono text-base leading-6 outline-none md:text-sm"
                      spellCheck={false}
                    />
                  )}
                </div>
              </TabsContent>

              {/* ── Revisions Tab ── */}
              <TabsContent value="revisions" className="mt-0">
                {editing && page !== null && (
                  <div className="glass-control overflow-hidden rounded-2xl p-4">
                    {revisionsQuery.isLoading && (
                      <div className="flex items-center justify-center py-6">
                        <Loader2 className="size-4 animate-spin text-muted-foreground" />
                      </div>
                    )}

                    {revisionsQuery.data && revisionsQuery.data.items.length === 0 && (
                      <p className="py-2 text-sm text-muted-foreground">
                        {t('editor.revisionsEmpty')}
                      </p>
                    )}

                    {revisionsQuery.data && revisionsQuery.data.items.length > 0 && (
                      <RevisionGraph
                        revisions={revisionsQuery.data.items}
                        currentRevisionId={page.current_revision_id}
                      >
                        {(rev, { isCurrent }) => {
                          const isDiffExpanded = expandedDiffRevisionId === rev.revision_id;
                          return (
                            <div className="w-full">
                              <div className="flex items-center gap-2">
                                <span className="shrink-0 font-mono text-xs text-muted-foreground">
                                  {rev.revision_id.slice(0, 8)}
                                </span>
                                <span className="min-w-0 flex-1 truncate text-sm text-foreground">
                                  {rev.commit_message}
                                </span>
                                <div className="flex shrink-0 items-center gap-1">
                                  {!isCurrent && (
                                    <>
                                      <Button
                                        type="button"
                                        variant="ghost"
                                        size="xs"
                                        className={`h-5 px-1.5 text-[0.65rem] ${isDiffExpanded ? 'text-primary' : ''}`}
                                        onClick={() =>
                                          setExpandedDiffRevisionId(
                                            isDiffExpanded ? null : rev.revision_id,
                                          )
                                        }
                                      >
                                        {t('editor.revisionDiff')}
                                      </Button>
                                      <Button
                                        type="button"
                                        variant="ghost"
                                        size="xs"
                                        className="h-5 px-1.5 text-[0.65rem]"
                                        asChild
                                      >
                                        <Link
                                          to="/admin/editor/$slug"
                                          params={{ slug: slug ?? '' }}
                                          search={{ revision: rev.revision_id }}
                                        >
                                          {t('editor.revisionView')}
                                        </Link>
                                      </Button>
                                      <Button
                                        type="button"
                                        variant="ghost"
                                        size="xs"
                                        className="h-5 px-1.5 text-[0.65rem] text-amber-600 hover:text-amber-700"
                                        onClick={() => {
                                          setRestorePending(rev.revision_id);
                                          restoreMutation.mutate(rev.revision_id);
                                        }}
                                        disabled={restorePending === rev.revision_id}
                                      >
                                        {restorePending === rev.revision_id ? (
                                          <Loader2 className="size-3 animate-spin" />
                                        ) : (
                                          <RotateCcw className="size-3" />
                                        )}
                                        {t('editor.revisionRestore')}
                                      </Button>
                                    </>
                                  )}
                                  {isCurrent && (
                                    <span className="text-xs font-medium text-primary">
                                      {t('editor.revisionsCurrent')}
                                    </span>
                                  )}
                                </div>
                              </div>
                              <p className="mt-0.5 text-xs text-muted-foreground">
                                {new Date(rev.committed_at).toLocaleString()}
                              </p>
                              {isDiffExpanded && diffQuery.data && (
                                <div className="mt-3 space-y-3 rounded-lg border border-border/40 bg-background/60 p-3">
                                  <div>
                                    <p className="mb-1 text-xs font-medium text-muted-foreground">
                                      {t('editor.revisionDiffTitle')}
                                    </p>
                                    {diffQuery.data.title.some(l => l.type !== 'same') ? (
                                      <RevisionDiff
                                        lines={diffQuery.data.title}
                                        currentId={page.current_revision_id}
                                        revisionId={rev.revision_id}
                                      />
                                    ) : (
                                      <p className="text-xs text-muted-foreground italic">
                                        {t('editor.revisionDiffNoDiff')}
                                      </p>
                                    )}
                                  </div>
                                  <div>
                                    <p className="mb-1 text-xs font-medium text-muted-foreground">
                                      {t('editor.revisionDiffContent')}
                                    </p>
                                    {diffQuery.data.content_md.some(l => l.type !== 'same') ? (
                                      <RevisionDiff
                                        lines={diffQuery.data.content_md}
                                        currentId={page.current_revision_id}
                                        revisionId={rev.revision_id}
                                      />
                                    ) : (
                                      <p className="text-xs text-muted-foreground italic">
                                        {t('editor.revisionDiffNoDiff')}
                                      </p>
                                    )}
                                  </div>
                                </div>
                              )}
                            </div>
                          );
                        }}
                      </RevisionGraph>
                    )}
                  </div>
                )}
              </TabsContent>

              {/* ── Permissions Tab ── */}
              <TabsContent value="permissions" className="mt-0">
                {editing && page !== null && canManageGrants && (
                  <div className="glass-control rounded-2xl p-4">
                    <p className="mb-3 text-xs text-muted-foreground">
                      {t('editor.grantsDescription')}
                    </p>

                    {/* Scrolls on phones instead of squeezing four input columns. */}
                    <div className="overflow-x-auto rounded-xl">
                      <table className="w-full min-w-[34rem] text-sm">
                        <thead>
                          <tr className="text-left text-xs text-muted-foreground">
                            <th className="px-3 py-2 font-medium">{t('editor.grantUsername')}</th>
                            <th className="px-3 py-2 font-medium">
                              {t('editor.grantPermissionField')}
                            </th>
                            <th className="px-3 py-2 font-medium">{t('editor.grantNote')}</th>
                            <th className="px-3 py-2 font-medium" />
                          </tr>
                        </thead>
                        <tbody>
                          <tr>
                            <td className="px-3 py-2">
                              <Input
                                value={grantUsername}
                                onChange={event => setGrantUsername(event.target.value)}
                                placeholder={t('editor.grantPlaceholder')}
                                className="h-8"
                              />
                            </td>
                            <td className="px-3 py-2">
                              <Select
                                value={grantPermission}
                                onValueChange={value =>
                                  setGrantPermission(value as 'edit' | 'view')
                                }
                              >
                                <SelectTrigger
                                  className="h-8 w-full min-w-[6.5rem]"
                                  aria-label={t('editor.grantPermissionField')}
                                >
                                  <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                  <SelectItem value="edit">{t('editor.permissionEdit')}</SelectItem>
                                  <SelectItem value="view">{t('editor.permissionView')}</SelectItem>
                                </SelectContent>
                              </Select>
                            </td>
                            <td className="px-3 py-2">
                              <Input
                                value={grantNote}
                                onChange={event => setGrantNote(event.target.value)}
                                placeholder={t('editor.grantNotePlaceholder')}
                                className="h-8"
                              />
                            </td>
                            <td className="px-3 py-2">
                              <div className="flex justify-end">
                                <Button
                                  type="button"
                                  size="sm"
                                  onClick={handleAddGrant}
                                  disabled={grant.isPending || grantUsername.trim() === ''}
                                >
                                  <UserPlus />
                                  {t('editor.grantAdd')}
                                </Button>
                              </div>
                            </td>
                          </tr>

                          {grantsQuery.data?.map(g => (
                            <GrantRow
                              key={g.username}
                              grant={g}
                              onSave={permission =>
                                grant.mutate({
                                  username: g.username,
                                  permission,
                                })
                              }
                              onRevoke={() => revoke.mutate(g.username)}
                              saving={grant.isPending || revoke.isPending}
                            />
                          ))}
                          {grantsQuery.data?.length === 0 && (
                            <tr>
                              <td colSpan={4} className="py-2 text-sm text-muted-foreground">
                                {t('editor.grantsEmpty')}
                              </td>
                            </tr>
                          )}
                        </tbody>
                      </table>
                    </div>

                    {grantError !== null && (
                      <p className="mt-3 text-sm text-destructive">
                        {grantError.data.error ?? t('editor.grantError')}
                      </p>
                    )}
                  </div>
                )}
              </TabsContent>
            </div>
          </Tabs>
        </form>
      </div>

      {!agentOpen && (
        <button
          type="button"
          onMouseDown={event => event.preventDefault()}
          onClick={() => (hasSelection ? handleReviseSelection() : setAgentOpen(true))}
          className="fixed bottom-4 left-1/2 z-50 flex -translate-x-1/2 items-center gap-2 rounded-full border border-border/60 bg-card px-4 py-2.5 text-sm font-medium text-foreground shadow-[0_8px_32px_-4px_rgba(0,0,0,0.35)] transition-transform hover:scale-105 active:scale-95 sm:bottom-6 dark:bg-muted dark:shadow-[0_8px_32px_-4px_rgba(0,0,0,0.6)]"
          aria-expanded={agentOpen}
        >
          {hasSelection ? <Sparkles className="size-4" /> : <Bot className="size-4" />}
          {hasSelection ? t('editor.reviseSelectionWithAgent') : t('agent.title')}
        </button>
      )}

      {optimizeDialog}

      {review !== null && (
        <ReviewChangesDialog
          open
          before={review.before}
          after={review.after}
          context={review.context}
          onClose={handleReviewClose}
        />
      )}

      {agentOpen && (
        <aside className="fixed bottom-0 left-1/2 z-50 flex w-[calc(100vw-1rem)] max-w-[51.2rem] -translate-x-1/2 flex-col rounded-t-2xl shadow-[0_-8px_40px_-8px_rgba(0,0,0,0.35)] sm:w-[80vw] dark:shadow-[0_-8px_40px_-8px_rgba(0,0,0,0.6)]">
          <SifpressReAgent
            draft={agentDraft}
            editor={editorBridge}
            selection={agentSelection}
            onClearSelection={handleClearSelection}
            surface="solid"
            className="h-[70vh] max-h-[calc(100dvh-1rem)] rounded-b-none"
            onClose={handleCloseAgent}
          />
        </aside>
      )}
    </>
  );
}
