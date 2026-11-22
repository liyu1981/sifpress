import type { ReactNode } from 'react';
import { createContext, useCallback, useContext, useEffect, useState } from 'react';

export type Theme = 'light' | 'dark' | 'system';

const THEME_KEY = 'theme';

const DEFAULT_THEME: Theme = 'system';

function getSystemTheme(): 'light' | 'dark' {
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}

/**
 * Window/status-bar tint, mirroring PWA_THEME_COLOR in src/pwa.php (the server
 * emits the same two values as media-query metas, so the title bar is right
 * before the bundle runs). A pinned theme has to override both of them: the
 * metas cannot be re-targeted, but they can be made to agree.
 */
const THEME_COLORS = { light: '#f5f5f5', dark: '#0a0a0a' } as const;

export function applyTheme(theme: Theme): void {
  const resolved = theme === 'system' ? getSystemTheme() : theme;

  document.documentElement.classList.toggle('dark', resolved === 'dark');

  const color = THEME_COLORS[resolved];

  for (const meta of document.querySelectorAll('meta[name="theme-color"]')) {
    meta.setAttribute('content', color);
  }
}

interface ThemeContextValue {
  theme: Theme;
  setTheme: (theme: Theme) => void;
}

const ThemeContext = createContext<ThemeContextValue>({
  theme: DEFAULT_THEME,
  setTheme: () => {},
});

function readStoredTheme(): Theme {
  const stored = localStorage.getItem(THEME_KEY);

  return stored === 'light' || stored === 'dark' || stored === 'system' ? stored : DEFAULT_THEME;
}

export function ThemeProvider({ children }: { children: ReactNode }) {
  const [theme, setThemeState] = useState<Theme>(readStoredTheme);

  useEffect(() => {
    applyTheme(theme);
    localStorage.setItem(THEME_KEY, theme);
  }, [theme]);

  useEffect(() => {
    if (theme !== 'system') {
      return;
    }

    const media = window.matchMedia('(prefers-color-scheme: dark)');
    const onChange = () => applyTheme(theme);

    media.addEventListener('change', onChange);

    return () => media.removeEventListener('change', onChange);
  }, [theme]);

  const setTheme = useCallback((next: Theme) => setThemeState(next), []);

  return <ThemeContext.Provider value={{ theme, setTheme }}>{children}</ThemeContext.Provider>;
}

export function useTheme(): ThemeContextValue {
  return useContext(ThemeContext);
}

/**
 * The theme actually painted right now: `theme` with `system` resolved against
 * the OS and followed while it flips. Anything drawn imperatively from a
 * *frozen* palette — canvas backgrounds — must be told this, not the raw
 * stored preference, because it never heals on its own.
 */
export function useResolvedTheme(): 'light' | 'dark' {
  const { theme } = useTheme();
  const [system, setSystem] = useState<'light' | 'dark'>(getSystemTheme);

  useEffect(() => {
    if (theme !== 'system') {
      return;
    }

    const media = window.matchMedia('(prefers-color-scheme: dark)');
    const onChange = () => setSystem(media.matches ? 'dark' : 'light');

    onChange();
    media.addEventListener('change', onChange);

    return () => media.removeEventListener('change', onChange);
  }, [theme]);

  return theme === 'system' ? system : theme;
}
