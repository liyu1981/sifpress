import { useEffect, useState } from 'react';

/**
 * `beforeinstallprompt` is not in lib.dom yet, and the event is only ever
 * delivered once the browser has decided the app is installable (manifest
 * served, service worker registered) — so the install button appears on its
 * own timetable.
 */
interface InstallPromptEvent extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

/** Live connectivity, for the offline banner (the app shell itself boots offline). */
export function useOnlineStatus(): boolean {
  const [online, setOnline] = useState(() => navigator.onLine);

  useEffect(() => {
    const update = () => setOnline(navigator.onLine);

    window.addEventListener('online', update);
    window.addEventListener('offline', update);

    return () => {
      window.removeEventListener('online', update);
      window.removeEventListener('offline', update);
    };
  }, []);

  return online;
}

/**
 * Install prompt of the admin PWA (see src/pwa.php). Chrome/Edge/Android fire
 * `beforeinstallprompt` when the app qualifies; Safari never does, so the
 * button simply stays hidden and installation goes through "Add to Home
 * Screen" in the share sheet.
 */
export function useInstallPrompt(): {
  canInstall: boolean;
  install: () => Promise<void>;
} {
  const [prompt, setPrompt] = useState<InstallPromptEvent | null>(null);

  useEffect(() => {
    const onPrompt = (event: Event) => {
      event.preventDefault();
      setPrompt(event as InstallPromptEvent);
    };
    const onInstalled = () => setPrompt(null);

    window.addEventListener('beforeinstallprompt', onPrompt);
    window.addEventListener('appinstalled', onInstalled);

    return () => {
      window.removeEventListener('beforeinstallprompt', onPrompt);
      window.removeEventListener('appinstalled', onInstalled);
    };
  }, []);

  async function install(): Promise<void> {
    if (prompt === null) {
      return;
    }

    /* The event is single-use: drop it as soon as it has been shown. */
    const event = prompt;
    setPrompt(null);
    await event.prompt();
    await event.userChoice;
  }

  return { canInstall: prompt !== null, install };
}
