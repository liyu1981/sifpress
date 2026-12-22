import { Link, useNavigate } from '@tanstack/react-router';
import { Menu, NotebookPen, Search, Settings, X } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { kvAttrs, moduleUrl, type SeoSettings, type TagCount } from 'ui-sdk';
import { ThemeToggle } from '@/components/theme-toggle';
import { linkIconPath, useThemeConfig } from '@/lib/theme-config';
import { cn } from '@/lib/utils';

export function Sidebar({ tags, settings }: { tags: TagCount[]; settings?: SeoSettings }) {
  const navigate = useNavigate();
  const config = useThemeConfig();
  const [q, setQ] = useState('');
  const [navOpen, setNavOpen] = useState(false);

  const siteName = settings?.site_name ?? 'Welcome';
  const siteDescription = config.sidebarAbout || settings?.site_description || '';
  const welcome = config.sidebarWelcome || `Welcome, I am ${siteName}`;
  const initial = siteName.trim().charAt(0).toUpperCase() || 'Y';

  function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const query = q.trim();
    navigate({ to: '/', search: query ? { q: query } : {} });
  }

  return (
    <aside className="glass-control glass-control-read flex flex-col gap-6 rounded-2xl p-4 lg:p-6">
      {/*
        Mobile: the nav starts collapsed, showing only the avatar/logo and the
        site name. The toggle reveals the rest; on lg+ everything is always
        visible and this compact bar is hidden.
      */}
      <div className="flex items-center justify-between gap-3 lg:hidden">
        <Link to="/" search={{}} className="flex min-w-0 items-center gap-3">
          {config.sidebarAvatar !== '' ? (
            <img
              {...kvAttrs('sifpress1.sidebar.avatar')}
              src={config.sidebarAvatar}
              alt=""
              className="avatar-frame avatar-frame-sm size-10 shrink-0 -rotate-2 object-cover"
            />
          ) : (
            <span
              {...kvAttrs('sifpress1.sidebar.avatar')}
              className="avatar-frame avatar-frame-sm flex size-10 shrink-0 -rotate-2 items-center justify-center font-serif text-lg text-foreground"
            >
              {initial}
            </span>
          )}
          <span className="truncate font-serif text-lg font-bold text-foreground hover:underline">
            {siteName}
          </span>
        </Link>
        <button
          type="button"
          onClick={() => setNavOpen(open => !open)}
          aria-expanded={navOpen}
          aria-controls="site-nav"
          aria-label={navOpen ? 'Collapse navigation' : 'Expand navigation'}
          className="inline-flex size-9 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
        >
          {navOpen ? <X className="size-5" /> : <Menu className="size-5" />}
        </button>
      </div>

      {/* Full navigation: always visible on lg+, toggled on mobile. */}
      <div id="site-nav" className={cn('flex-col gap-6 lg:flex', navOpen ? 'flex' : 'hidden')}>
        {siteDescription !== '' && (
          <p
            {...kvAttrs('sifpress1.sidebar.about')}
            className="text-sm text-muted-foreground lg:hidden"
          >
            {siteDescription}
          </p>
        )}

        <div className="hidden flex-col items-center lg:flex">
          <Link to="/" search={{}} className="flex flex-col items-center focus:outline-none">
            <div {...kvAttrs('sifpress1.sidebar.avatar')} className="avatar-hang mb-4">
              <div className="avatar-frame p-1.5">
                {config.sidebarAvatar !== '' ? (
                  <img
                    src={config.sidebarAvatar}
                    alt=""
                    className="aspect-[4/5] w-32 rounded-none object-cover"
                  />
                ) : (
                  <div className="flex aspect-[4/5] w-32 items-center justify-center bg-muted font-serif text-4xl text-foreground">
                    {initial}
                  </div>
                )}
              </div>
            </div>
            <h1
              {...kvAttrs('sifpress1.sidebar.welcome')}
              className="text-center font-serif text-xl font-bold text-foreground hover:underline"
            >
              {welcome}
            </h1>
          </Link>
          <p
            {...kvAttrs('sifpress1.sidebar.about')}
            className="mt-1 text-center text-sm text-muted-foreground"
          >
            {siteDescription}
          </p>
        </div>

        {config.pinned.length > 0 && (
          <nav {...kvAttrs('sifpress1.sidebar.pinned')} aria-label="Pinned articles">
            <ul className="flex flex-col gap-1 py-1">
              {config.pinned.map(item => (
                <li key={item.slug}>
                  <Link
                    to="/article/$slug"
                    params={{ slug: item.slug }}
                    className="flex items-center py-0.5 text-sm text-foreground transition-colors hover:text-muted-foreground"
                  >
                    <span className="underline decoration-foreground/40 underline-offset-4 transition-colors hover:decoration-muted-foreground/40">
                      {item.label}
                    </span>
                  </Link>
                </li>
              ))}
            </ul>
          </nav>
        )}

        <form
          onSubmit={onSubmit}
          className="flex items-center gap-2 border-b border-foreground/70 py-1.5"
        >
          <Search className="size-4 shrink-0 text-muted-foreground" />
          <input
            value={q}
            onChange={event => setQ(event.target.value)}
            placeholder="Search ..."
            aria-label="Search"
            className="w-full bg-transparent text-sm text-foreground outline-none placeholder:text-muted-foreground/70"
          />
        </form>

        <nav aria-label="Tags">
          <h2 className="text-xs font-semibold uppercase tracking-widest text-muted-foreground">
            Tags
          </h2>
          <ul className="mt-2 flex flex-col divide-y divide-border">
            {tags.map(tag => (
              <li key={tag.name}>
                <Link
                  to="/"
                  search={{ tag: tag.name }}
                  className="flex items-center justify-between py-2 text-sm text-foreground transition-colors hover:text-muted-foreground"
                >
                  <span>{tag.name}</span>
                  <span className="text-xs text-muted-foreground/60">{tag.count}</span>
                </Link>
              </li>
            ))}
          </ul>
        </nav>

        <div>
          <h2 className="text-xs font-semibold uppercase tracking-widest text-muted-foreground">
            Links
          </h2>
          <ul {...kvAttrs('sifpress1.sidebar.links')} className="mt-2 flex flex-col gap-1">
            {config.links.map(link => (
              <li key={link.label}>
                <a
                  href={link.href}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="flex items-center gap-2 py-0.5 text-sm text-foreground transition-colors hover:text-muted-foreground"
                >
                  <svg
                    viewBox="0 0 24 24"
                    className="size-5 shrink-0 fill-current"
                    style={{ color: link.color ?? undefined }}
                    aria-hidden="true"
                  >
                    <path d={linkIconPath(link.icon)} />
                  </svg>
                  <span className="underline decoration-foreground/40 underline-offset-4 transition-colors hover:decoration-muted-foreground/40">
                    {link.label}
                  </span>
                </a>
              </li>
            ))}
          </ul>
        </div>

        <div className="mt-auto flex items-center justify-between border-t border-border pt-4">
          <ThemeToggle />
          <div className="flex items-center">
            <a
              href={moduleUrl('sifpress/writebox/new')}
              title="New note"
              aria-label="New note"
              className="inline-flex items-center justify-center rounded-md p-2 text-sm text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
            >
              <NotebookPen className="size-4" />
            </a>
            <a
              href={moduleUrl('sifpress/admin')}
              title="Admin"
              aria-label="Admin"
              className="inline-flex items-center justify-center rounded-md p-2 text-sm text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
            >
              <Settings className="size-4" />
            </a>
          </div>
        </div>
      </div>
    </aside>
  );
}
