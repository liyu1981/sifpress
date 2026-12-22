import { useQuery } from '@tanstack/react-query';
import { createRootRoute, Link, Outlet, useNavigate, useRouterState } from '@tanstack/react-router';
import { ChevronDown, Download, Home, Loader2, LogOut } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { AmbientBackground } from '@/components/ambient-background';
import { MigrationScreen } from '@/components/migration-screen';
import { ThemeToggle } from '@/components/theme-toggle';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Toaster } from '@/components/ui/sonner';
import { useInstallPrompt, useOnlineStatus } from '@/lib/pwa';
import { useAuth } from 'ui-sdk';
import { appBaseUrl, DEMO_PAGE_SLUG, systemApi } from 'ui-sdk';
import { ChangePasswordPage } from '@/pages/change-password';
import { LoginPage } from '@/pages/login';

declare const APP_VERSION: string;

/** Server-rendered flag (<meta name="app-maintenance">) that migrations are pending. */
function serverNeedsMigration(): boolean {
  return document.querySelector('meta[name="app-maintenance"]') !== null;
}

function AppHeader() {
  const { t } = useTranslation();
  const { user, logout } = useAuth();
  const { canInstall, install } = useInstallPrompt();
  const navigate = useNavigate();
  const activeClass = 'bg-accent text-accent-foreground';

  async function handleLogout() {
    await logout();
    navigate({ to: '/admin' });
  }

  return (
    <header className="apple-panel sticky top-2 z-10 -mx-2 flex flex-wrap items-center justify-between gap-x-2 gap-y-1 rounded-2xl px-3 py-2 sm:top-4 sm:-mx-4 sm:px-6">
      <nav className="no-scrollbar -mx-1 order-2 flex w-full min-w-0 items-center gap-1 overflow-x-auto px-1 sm:order-none sm:mx-0 sm:w-auto sm:overflow-visible sm:px-0 max-sm:[&>*]:shrink-0">
        <Button asChild variant="ghost" size="sm" title={t('nav.front')}>
          <a href={appBaseUrl()}>
            <Home className="size-4" />
            <span className="hidden sm:inline">{t('nav.front')}</span>
          </a>
        </Button>
        <Button asChild variant="ghost" size="sm">
          <Link
            to="/admin/sifront"
            activeOptions={{ exact: true }}
            activeProps={{ className: activeClass }}
          >
            {t('nav.sifront')}
          </Link>
        </Button>
        <Button asChild variant="ghost" size="sm">
          <Link
            to="/admin/articles"
            activeOptions={{ exact: true }}
            activeProps={{ className: activeClass }}
          >
            {t('nav.article')}
          </Link>
        </Button>
        {user !== null && (
          <>
            <Button asChild variant="ghost" size="sm">
              <Link
                to="/admin/assets"
                activeOptions={{ exact: true }}
                activeProps={{ className: activeClass }}
              >
                {t('nav.assets')}
              </Link>
            </Button>
            <Button asChild variant="ghost" size="sm">
              <Link
                to="/admin/account-admin"
                activeOptions={{ exact: true }}
                activeProps={{ className: activeClass }}
              >
                {t('nav.account')}
              </Link>
            </Button>
            <Button asChild variant="ghost" size="sm">
              <Link to="/admin/writebox" activeProps={{ className: activeClass }}>
                {t('nav.writebox')}
              </Link>
            </Button>
            <Button asChild variant="ghost" size="sm">
              <Link
                to="/admin/kvs"
                activeOptions={{ exact: true }}
                activeProps={{ className: activeClass }}
              >
                {t('nav.kvs')}
              </Link>
            </Button>
            <Button asChild variant="ghost" size="sm">
              <Link
                to="/admin/settings"
                activeOptions={{ exact: true }}
                activeProps={{ className: activeClass }}
              >
                {t('nav.settings')}
              </Link>
            </Button>
          </>
        )}
      </nav>
      <div className="ml-auto flex shrink-0 items-center gap-1">
        {canInstall && (
          <Button
            variant="ghost"
            size="sm"
            onClick={() => void install()}
            title={t('pwa.installHint')}
          >
            <Download className="size-4" />
            <span className="hidden sm:inline">{t('pwa.install')}</span>
          </Button>
        )}
        <ThemeToggle />
        {user !== null && (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <button
                type="button"
                className="flex items-center gap-2 rounded-full py-1 pr-2 pl-1 text-sm text-muted-foreground transition-colors outline-none focus-visible:ring-2 focus-visible:ring-ring/50 hover:bg-muted"
                aria-label={t('nav.accountMenu')}
              >
                <img
                  src={user.avatar_url}
                  alt=""
                  className="size-7 shrink-0 rounded-full bg-muted object-cover"
                />
                <span className="hidden max-w-32 truncate sm:inline">
                  {user.name || user.username}
                </span>
                <ChevronDown className="size-3.5 shrink-0" />
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-56">
              <DropdownMenuItem asChild>
                <Link to="/admin/account">{t('nav.myAccount')}</Link>
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => void handleLogout()}>
                <LogOut />
                {t('nav.logout')}
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        )}
        {user === null && (
          <Button asChild variant="ghost" size="sm">
            <Link to="/admin/login">{t('nav.login')}</Link>
          </Button>
        )}
      </div>
    </header>
  );
}

function RootLayout() {
  const { t } = useTranslation();
  const { status, user } = useAuth();
  const online = useOnlineStatus();
  const pathname = useRouterState({
    select: state => state.location.pathname,
  });

  useEffect(() => {
    const url = window.location.pathname + window.location.search;
    if (typeof window.gtag === 'function') {
      window.gtag('event', 'page_view', { page_path: url });
    }
    if (typeof window.plausible === 'function') {
      window.plausible('pageview', { url });
    }
  }, [pathname]);

  const migration = useQuery({
    queryKey: ['system', 'status'],
    queryFn: systemApi.status,
    staleTime: 60_000,
  });

  /*
   * Prefer the API's fresh answer; when it is unavailable, fall back to the
   * server-rendered app-maintenance flag. This guarantees a fresh/empty
   * database never falls through to the login UI.
   */
  const needsMigration = migration.data?.migrate_required ?? serverNeedsMigration();

  if (needsMigration) {
    return <MigrationScreen />;
  }

  if (status === 'loading') {
    return (
      <div className="ambient-bg min-h-dvh w-full">
        <AmbientBackground />
        <div className="relative z-10 flex min-h-dvh items-center justify-center">
          <Loader2 className="size-8 animate-spin text-muted-foreground" />
        </div>
      </div>
    );
  }

  const needsAuth = pathname.startsWith('/admin') && pathname !== '/admin/login';

  let content: ReactNode;

  if (user !== null && user.must_change_password) {
    content = <ChangePasswordPage />;
  } else if (user === null && needsAuth) {
    content = <LoginPage next={pathname} />;
  } else {
    content = <Outlet />;
  }

  return (
    <div className="ambient-bg min-h-dvh w-full overflow-x-clip">
      <AmbientBackground />
      <Toaster />
      <div className="relative z-10 mx-auto flex w-full max-w-5xl flex-col gap-4 px-4 py-8 sm:gap-6 sm:px-6 sm:py-12">
        <AppHeader />
        {!online && (
          <div
            role="status"
            className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-2 text-sm text-amber-900 dark:text-amber-200"
          >
            {t('pwa.offline')}
          </div>
        )}
        <main className="animate-in slide-in-from-bottom-3 duration-500 ease-out">{content}</main>

        <footer className="mt-auto flex flex-wrap items-center justify-between gap-2 border-t border-border/60 pt-6 pb-2 text-sm text-muted-foreground">
          <span>
            {t('footer.poweredBy', { version: APP_VERSION })}
            <span aria-hidden="true"> · </span>
            <a
              href="https://github.com/liyu1981/sifpress"
              target="_blank"
              rel="noopener noreferrer"
              className="text-foreground transition-colors hover:text-muted-foreground hover:underline"
            >
              GitHub
            </a>
          </span>
          <Link
            to="/admin/article/$slug"
            params={{ slug: DEMO_PAGE_SLUG }}
            className="text-foreground transition-colors hover:text-muted-foreground hover:underline"
          >
            {t('footer.demoPage')}
          </Link>
        </footer>
      </div>
    </div>
  );
}

export const Route = createRootRoute({
  component: RootLayout,
});
