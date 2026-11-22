import { useQuery } from '@tanstack/react-query';
import { Link, useNavigate } from '@tanstack/react-router';
import {
  ArrowRight,
  Calendar,
  Clock,
  Eye,
  FilePenLine,
  GitCommitHorizontal,
  History,
  Search,
  Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DeletePageMenu } from '@/components/delete-page-menu';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { usePageMeta } from '@/hooks/use-page-meta';
import { useAuth } from 'ui-sdk';
import { estimateReadingMinutes, excerptFromMarkdown, formatDate } from '@/lib/format';
import { frontMatterString, parseFrontMatter } from '@/lib/front-matter';
import type { PageListItem, SearchResult } from 'ui-sdk';
import { pagesApi, settingsApi, sifrontUrl, tagsApi } from 'ui-sdk';

const ARTICLE_PER_PAGE = 20;

function SearchCard({ result, locale }: { result: SearchResult; locale: string }) {
  const { t } = useTranslation();

  return (
    <article className="glass-control group flex flex-col gap-3 rounded-2xl p-6 transition-shadow hover:shadow-lg">
      <div className="flex items-center gap-4 text-xs text-muted-foreground">
        <span className="inline-flex items-center gap-1.5">
          <Calendar className="size-3.5" />
          {formatDate(result.created_at.slice(0, 10), locale)}
        </span>
        {result.updated_at !== result.created_at && (
          <span className="inline-flex items-center gap-1.5">
            <History className="size-3.5" />
            {t('article.updatedAt')} {formatDate(result.updated_at.slice(0, 10), locale)}
          </span>
        )}
        <span className="inline-flex items-center gap-1.5">
          <Clock className="size-3.5" />
          {t('article.reading', { min: estimateReadingMinutes(result.excerpt) })}
        </span>
        {result.status === 'draft' && <Badge variant="outline">{t('article.draft')}</Badge>}
        {result.hide_from_search && (
          <Badge variant="secondary">{t('article.hiddenFromSearch')}</Badge>
        )}
      </div>
      <h2 className="font-heading text-xl leading-snug font-semibold tracking-tight">
        <Link
          to="/admin/article/$slug"
          params={{ slug: result.slug }}
          className="transition-colors hover:text-muted-foreground"
        >
          {result.title}
        </Link>
      </h2>
      <p className="line-clamp-2 text-sm text-muted-foreground">
        {result.excerpt.replace(/<\/?mark>/g, '')}
      </p>
      <Button asChild size="sm" variant="ghost" className="mt-auto self-start">
        <Link to="/admin/article/$slug" params={{ slug: result.slug }}>
          {t('article.readMore')}
          <ArrowRight className="size-3.5 transition-transform group-hover:translate-x-0.5" />
        </Link>
      </Button>
    </article>
  );
}

function ArticleCard({ article, locale }: { article: PageListItem; locale: string }) {
  const { t } = useTranslation();
  const { user, isAdmin } = useAuth();
  const frontMatter = parseFrontMatter(article.content_md);
  const cover = frontMatterString(frontMatter.data, 'cover');
  const readingMinutes = estimateReadingMinutes(frontMatter.content);

  return (
    <article className="glass-control group flex flex-col gap-3 overflow-hidden rounded-2xl transition-shadow hover:shadow-lg">
      {cover !== null && (
        <Link
          to="/admin/article/$slug"
          params={{ slug: article.slug }}
          className="relative block aspect-[16/9] w-full overflow-hidden bg-muted"
        >
          <img
            src={cover}
            alt=""
            loading="lazy"
            className="absolute inset-0 size-full object-cover transition-transform duration-500 group-hover:scale-[1.03]"
          />
        </Link>
      )}
      <div className="flex flex-col gap-3 p-6">
        <div className="flex flex-wrap items-center gap-4 text-xs text-muted-foreground">
          <span className="inline-flex items-center gap-1.5">
            <Calendar className="size-3.5" />
            {formatDate(article.created_at.slice(0, 10), locale)}
          </span>
          {article.updated_at !== article.created_at && (
            <span className="inline-flex items-center gap-1.5">
              <History className="size-3.5" />
              {t('article.updatedAt')} {formatDate(article.updated_at.slice(0, 10), locale)}
            </span>
          )}
          <span className="inline-flex items-center gap-1.5">
            <Clock className="size-3.5" />
            {t('article.reading', { min: readingMinutes })}
          </span>
          {article.created_by_name !== '' && <span>{article.created_by_name}</span>}
          {article.status === 'draft' && <Badge variant="outline">{t('article.draft')}</Badge>}
          {article.hide_from_search && (
            <Badge variant="secondary">{t('article.hiddenFromSearch')}</Badge>
          )}
          {article.current_revision_id !== null && article.current_revision_id !== undefined && (
            <span className="inline-flex items-center gap-1.5 font-mono text-[0.65rem] text-muted-foreground/70">
              <GitCommitHorizontal className="size-3" />
              {article.current_revision_id.slice(0, 6)}
            </span>
          )}
        </div>
        <h2 className="font-heading text-xl leading-snug font-semibold tracking-tight">
          <Link
            to="/admin/article/$slug"
            params={{ slug: article.slug }}
            className="transition-colors hover:text-muted-foreground"
          >
            {article.title}
          </Link>
        </h2>
        <p className="line-clamp-2 text-sm text-muted-foreground">
          {excerptFromMarkdown(frontMatter.content)}
        </p>
        {article.tags.length > 0 && (
          <div className="flex flex-wrap gap-1.5">
            {article.tags.map(tag => (
              <Badge key={tag} variant="outline">
                <Link to="/admin/articles" search={{ tag }} className="no-underline">
                  {tag}
                </Link>
              </Badge>
            ))}
          </div>
        )}
        <div className="mt-auto flex flex-wrap items-center gap-2 self-start">
          <Button asChild size="sm" variant="ghost">
            <Link to="/admin/article/$slug" params={{ slug: article.slug }}>
              {t('article.readMore')}
              <ArrowRight className="size-3.5 transition-transform group-hover:translate-x-0.5" />
            </Link>
          </Button>
          <Button asChild size="sm" variant="ghost">
            <a
              href={sifrontUrl(`/article/${article.slug}`)}
              target="_blank"
              rel="noopener noreferrer"
            >
              <Eye />
              {article.status === 'draft' ? t('article.preview') : t('article.viewLive')}
            </a>
          </Button>
          {article.can_edit && (
            <Button asChild size="sm" variant="outline">
              <Link to="/admin/editor/$slug" params={{ slug: article.slug }}>
                <FilePenLine />
                {t('article.edit')}
              </Link>
            </Button>
          )}
          {user !== null && (isAdmin || article.created_by === user.id) && (
            <DeletePageMenu pageId={article.id} title={article.title}>
              <Button size="sm" variant="ghost" className="text-destructive">
                <Trash2 />
                {t('editor.delete')}
              </Button>
            </DeletePageMenu>
          )}
        </div>
      </div>
    </article>
  );
}

export function ArticleIndexPage({ tag, page }: { tag?: string; page: number }) {
  const { t, i18n } = useTranslation();
  const { has, user } = useAuth();
  const navigate = useNavigate();

  const settings = useQuery({
    queryKey: ['seo-settings'],
    queryFn: settingsApi.get,
  });

  usePageMeta({
    title: tag
      ? `#${tag} — ${t('article.indexTitle')} — ${settings.data?.site_name ?? 'Sifpress'}`
      : `${t('article.indexTitle')} — ${settings.data?.site_name ?? 'Sifpress'}`,
    description: settings.data?.site_description ?? '',
    siteName: settings.data?.site_name ?? undefined,
  });

  const [query, setQuery] = useState('');
  const q = query.trim();

  type StatusFilter = 'all' | 'published' | 'draft';
  const [filter, setFilter] = useState<StatusFilter>('all');
  const [showHidden, setShowHidden] = useState(false);
  const canSeeDrafts = has('pages.write');

  const statusOptions: { value: StatusFilter; label: string }[] = [
    { value: 'all', label: t('article.filterAll') },
    { value: 'published', label: t('article.filterPublished') },
    { value: 'draft', label: t('article.filterDraft') },
  ];

  const list = useQuery({
    queryKey: ['pages', { tag, filter, page, showHidden, user: user?.id ?? null }],
    queryFn: () =>
      pagesApi.list({
        per_page: ARTICLE_PER_PAGE,
        page,
        tag,
        include_hidden: showHidden,
        ...(filter !== 'all' ? { status: filter } : {}),
      }),
  });

  const search = useQuery({
    queryKey: ['pages', 'search', q, page, showHidden, user?.id ?? null],
    queryFn: () =>
      pagesApi.search(q, {
        page,
        per_page: ARTICLE_PER_PAGE,
        include_hidden: showHidden,
      }),
    enabled: q.length >= 3,
  });

  const allTags = useQuery({
    queryKey: ['tags'],
    queryFn: () => tagsApi.list({ include_hidden: true }),
  });

  const searching = q.length >= 3;

  function selectTag(next: string | undefined) {
    navigate({
      to: '/admin/articles',
      search: next !== undefined ? { tag: next } : {},
    });
  }

  function goToPage(next: number) {
    navigate({
      to: '/admin/articles',
      search: {
        ...(tag !== undefined ? { tag } : {}),
        ...(next > 1 ? { page: next } : {}),
      },
    });
  }

  function pager(total: number) {
    const pages = Math.max(1, Math.ceil(total / ARTICLE_PER_PAGE));

    if (pages <= 1) {
      return null;
    }

    return (
      <div className="flex items-center justify-between pt-2">
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={page <= 1}
          onClick={() => goToPage(page - 1)}
        >
          {t('article.prev')}
        </Button>
        <span className="text-sm text-muted-foreground">{t('article.page', { page, pages })}</span>
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={page >= pages}
          onClick={() => goToPage(page + 1)}
        >
          {t('article.next')}
        </Button>
      </div>
    );
  }

  return (
    <div className="mx-auto w-full max-w-5xl">
      <header className="mb-6 space-y-2">
        <h1 className="font-heading text-2xl font-bold tracking-tight sm:text-3xl">
          {t('article.indexTitle')}
        </h1>
        <p className="text-sm text-muted-foreground">{t('article.indexDescription')}</p>
      </header>

      <div className="grid items-start gap-6 lg:grid-cols-[16rem_1fr]">
        <aside className="min-w-0 lg:sticky lg:top-24">
          <div className="space-y-4">
            {has('pages.write') && (
              <Button asChild variant="glass" size="sm" className="w-full">
                <Link to="/admin/editor/new">
                  <FilePenLine />
                  {t('article.newPage')}
                </Link>
              </Button>
            )}

            <section className="glass-control rounded-2xl p-4">
              <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                {t('article.searchTitle')}
              </h2>
              <div className="relative">
                <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  type="search"
                  value={query}
                  onChange={event => {
                    setQuery(event.target.value);
                    if (page !== 1) {
                      goToPage(1);
                    }
                  }}
                  placeholder={t('article.searchPlaceholder')}
                  className="pl-8"
                />
              </div>
            </section>

            {canSeeDrafts && (
              <section className="glass-control rounded-2xl p-4">
                <div className="flex items-center justify-between gap-3">
                  <label
                    htmlFor="article-show-hidden"
                    className="cursor-pointer text-sm font-medium"
                  >
                    {t('article.showHidden')}
                  </label>
                  <Switch
                    id="article-show-hidden"
                    checked={showHidden}
                    onCheckedChange={next => {
                      setShowHidden(next);
                      if (page !== 1) {
                        goToPage(1);
                      }
                    }}
                    aria-label={t('article.showHidden')}
                  />
                </div>
              </section>
            )}

            {!searching && canSeeDrafts && (
              <section className="glass-control rounded-2xl p-4">
                <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                  {t('article.visibilityField')}
                </h2>
                <div className="flex flex-wrap gap-1 lg:flex-col">
                  {statusOptions.map(option => (
                    <button
                      key={option.value}
                      type="button"
                      onClick={() => {
                        setFilter(option.value);
                        if (page !== 1) {
                          goToPage(1);
                        }
                      }}
                      className={`rounded-full px-3 py-1.5 text-left text-sm font-medium transition-colors lg:rounded-lg ${
                        filter === option.value
                          ? 'bg-accent text-accent-foreground'
                          : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                      }`}
                    >
                      {option.label}
                    </button>
                  ))}
                </div>
              </section>
            )}

            {!searching && allTags.data !== undefined && allTags.data.length > 0 && (
              <section className="glass-control rounded-2xl p-4">
                <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                  {t('article.tagField')}
                </h2>
                <div className="flex max-h-32 flex-wrap gap-1.5 overflow-y-auto lg:max-h-none lg:overflow-visible">
                  <button
                    type="button"
                    onClick={() => selectTag(undefined)}
                    className={`rounded-full px-2.5 py-1 text-xs font-medium transition-colors ${
                      tag === undefined
                        ? 'bg-accent text-accent-foreground'
                        : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                    }`}
                  >
                    {t('article.allTags')}
                  </button>
                  {allTags.data.map(item => (
                    <button
                      key={item.name}
                      type="button"
                      onClick={() => selectTag(item.name)}
                      className={`rounded-full px-2.5 py-1 text-xs font-medium transition-colors ${
                        tag === item.name
                          ? 'bg-accent text-accent-foreground'
                          : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                      }`}
                    >
                      {item.name}
                      <span className="ml-1 text-muted-foreground/70">{item.count}</span>
                    </button>
                  ))}
                </div>
              </section>
            )}
          </div>
        </aside>

        <main className="min-w-0">
          {searching ? (
            search.isLoading ? (
              <p className="text-sm text-muted-foreground">{t('article.searching')}</p>
            ) : search.data && search.data.items.length > 0 ? (
              <>
                <div className="space-y-4">
                  {search.data.items.map(result => (
                    <SearchCard key={result.slug} result={result} locale={i18n.language} />
                  ))}
                </div>
                {pager(search.data.total)}
              </>
            ) : (
              <p className="text-sm text-muted-foreground">{t('article.searchEmpty')}</p>
            )
          ) : list.isLoading || list.data === undefined ? (
            <div className="space-y-6" aria-busy="true">
              {Array.from({ length: 3 }, (_, i) => (
                <div key={i} className="glass-control animate-pulse rounded-2xl">
                  <div className="space-y-3 p-6">
                    <div className="h-3 w-1/3 rounded bg-muted" />
                    <div className="h-5 w-3/4 rounded bg-muted" />
                    <div className="h-3 w-full rounded bg-muted" />
                    <div className="h-3 w-5/6 rounded bg-muted" />
                  </div>
                </div>
              ))}
            </div>
          ) : list.data.items.length === 0 ? (
            <div className="glass-control rounded-2xl p-8 text-center">
              <p className="text-sm text-muted-foreground">{t('article.empty')}</p>
              {has('pages.write') && (
                <Button asChild variant="glass" size="sm" className="mt-4">
                  <Link to="/admin/editor/new">{t('article.newPage')}</Link>
                </Button>
              )}
            </div>
          ) : (
            <>
              <div className="space-y-4">
                {list.data.items.map(article => (
                  <ArticleCard key={article.slug} article={article} locale={i18n.language} />
                ))}
              </div>
              {pager(list.data.total)}
            </>
          )}
        </main>
      </div>
    </div>
  );
}
