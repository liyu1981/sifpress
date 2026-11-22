/**
 * ------------------------------------------------------------
 * PWA — the admin SPA as an installable app
 *
 * Four things make the admin installable, and the artifact serves all of
 * them itself (no files on disk, no server configuration):
 *
 *   ?p=sifpress/pwa/manifest.webmanifest   application/manifest+json
 *   ?p=sifpress/pwa/sw.js                  the service worker
 *   ?p=sifpress/pwa/icon-192.png           icons, embedded as base64 by
 *   ?p=sifpress/pwa/icon-512.png           build.php (PWA_ICONS region)
 *   ?p=sifpress/pwa/icon-maskable-512.png
 *   ?p=sifpress/pwa/icon-180.png           apple-touch-icon
 *
 * Every URL above is emitted through route_path(), so an install works in
 * both URL modes and at any mount depth. The manifest and the service worker
 * are therefore generated per request; only the icons are static.
 *
 * **Scope.** A service worker's default scope is the directory of its script
 * URL, and the manifest declares exactly that directory:
 *
 *   query mode   /app/index.php?p=sifpress/pwa/sw.js  ->  scope /app/
 *   clean paths  /app/sifpress/pwa/sw.js              ->  scope /app/sifpress/
 *
 * Clean-path scope deliberately stops below sifpress/, so the public site is
 * never inside the app's scope. Query mode cannot express that (the whole app
 * is one document path), so its worker covers /app/ — which is safe because
 * the fetch handler only ever answers admin navigations and versioned ui-sdk
 * chunks, and passes everything else to the network untouched.
 *
 * **What is cached.** The admin document (the inlined shell — identical for
 * every visitor, no session data) and the versioned immutable ui-sdk modules
 * it boots with. API traffic (`?p=sifpress/api`) is never intercepted, so no
 * response that depends on a session or a grant is ever written to disk.
 * See docs/pwa.md for the full rationale and the offline/update behaviour.
 * ------------------------------------------------------------
 */

/** Browser UI tint; the admin background token (oklch(0.96 0 0)) and its dark. */
const PWA_THEME_COLOR = '#f5f5f5';
const PWA_THEME_COLOR_DARK = '#0a0a0a';

/** Landing route of the admin SPA: what the installed app opens. */
const PWA_START_ROUTE = 'sifpress/admin/sifront';

/*
 * Icon bytes, base64 PNG keyed by size (see assets/pwa/). build.php embeds
 * them, so the artifact keeps serving icons with no file next to it.
 */
// ___BEGIN_PWA_ICONS___
const PWA_ICONS = [];
// ___END_PWA_ICONS___

/**
 * Scope the manifest declares: the directory the worker script is served from,
 * which is also the browser's default scope for a registration without an
 * explicit one. Clean paths therefore stop the scope below `sifpress/`; query
 * mode can only reach the mount directory.
 */
function pwa_scope_path(): string
{
    return pretty_urls_enabled()
        ? mount_path() . '/sifpress/'
        : mount_path() . '/';
}

/** Build signature of the admin shell: changes when the inlined bundle does. */
function pwa_shell_signature(): string
{
    static $signature = null;

    if ($signature !== null) {
        return $signature;
    }

    $html = defined('EMBEDDED_HTML') ? EMBEDDED_HTML : '';

    return $signature = substr(md5($html), 0, 12);
}

/** Service worker cache name; changes whenever the shell or ui-sdk changes. */
function pwa_cache_name(): string
{
    $version = defined('UI_SDK_VERSION') ? (string) UI_SDK_VERSION : '';

    return 'sifpress-admin-' . substr(md5(pwa_shell_signature() . $version), 0, 12);
}

/**
 * URLs the worker fetches during install so the app still boots offline: the
 * admin document plus the two module bundles every admin page loads. The
 * heavier lazy chunks (pele, KaTeX, highlight.js) are cached on first use
 * instead — precaching them would cost megabytes for features a given visitor
 * may never open.
 *
 * The URLs are relative on purpose (`?p=...` in query mode): a service worker
 * global resolves them against its own script URL, which is the artifact
 * document in query mode and never carries a mount or host assumption.
 */
function pwa_precache_urls(): array
{
    $urls = [route_path(PWA_START_ROUTE)];
    $chunks = defined('UI_SDK_CHUNKS') && is_array(UI_SDK_CHUNKS) ? UI_SDK_CHUNKS : [];
    $version = defined('UI_SDK_VERSION') ? (string) UI_SDK_VERSION : '';
    $eager = ['ui-sdk.mjs', 'ui-sdk-markdown.mjs'];

    foreach ($eager as $file) {
        if (array_key_exists($file, $chunks)) {
            $urls[] = route_path('sifpress/asset/js/' . $file, ['v' => $version]);
        }
    }

    return $urls;
}

/**
 * Offline page the worker serves when a navigation misses both the network
 * and its cache (first visit, never precached successfully). Self-contained,
 * theme-aware, and as short as it can be — it is only ever seen once.
 */
function pwa_offline_html(): string
{
    $zh = str_starts_with(strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')), 'zh');
    $title = $zh ? '当前离线' : 'You are offline';
    $body = $zh
        ? 'Sifpress 需要网络连接才能加载管理后台。请检查连接后重试。'
        : 'Sifpress needs a network connection to load the admin. Check your connection and try again.';
    $retry = $zh ? '重试' : 'Try again';

    return '<!doctype html>'
        . '<html lang="' . ($zh ? 'zh-CN' : 'en') . '">'
        . '<head>'
        . '<meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . APP_NAME . ' — ' . $title . '</title>'
        . '<style>'
        . ':root{color-scheme:light dark}'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'padding:2rem;background:#f5f5f5;color:#0a0a0a;'
        . 'font:400 1rem/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;'
        . 'text-align:center}'
        . 'h1{margin:0 0 .5rem;font-size:1.375rem;font-weight:600}'
        . 'p{margin:0 0 1.5rem;max-width:26rem;color:#6b7280}'
        . 'button{font:inherit;font-weight:500;padding:.55rem 1.2rem;border-radius:99rem;'
        . 'border:1px solid #d4d4d4;background:#fff;color:inherit;cursor:pointer}'
        . '@media (prefers-color-scheme:dark){'
        . 'body{background:#0a0a0a;color:#fafafa}p{color:#a1a1a1}'
        . 'button{background:#171717;border-color:#3f3f3f}'
        . '}'
        . '</style>'
        . '</head>'
        . '<body>'
        . '<main><h1>' . $title . '</h1><p>' . $body . '</p>'
        . '<button type="button" onclick="location.reload()">' . $retry . '</button></main>'
        . '</body>'
        . '</html>';
}

/**
 * The service worker. Generated per request because the cache name, the shell
 * URL and the precache list depend on the URL mode (and, for the cache name,
 * on the build).
 *
 * Cache policy, in order of the checks in the fetch handler:
 *
 * - non-GET, cross-origin, the worker itself, and the API: untouched.
 * - admin navigations: network first, cached shell as the fallback, so a
 *   deploy is picked up on the next online visit and an offline start still
 *   renders the SPA (the router reads the route from the URL). The shell is
 *   re-cached only when its build signature (`X-Sifpress-Shell`, emitted by
 *   serve_spa()) differs from the stored copy.
 * - `sifpress/asset/js/*`: cache first — those URLs are content-versioned and
 *   served `immutable`, so the cache can never go stale.
 * - everything else (sifront pages, bundles, assets, oauth, favicon): the
 *   network, exactly as if no worker were installed.
 */
function pwa_service_worker_source(): string
{
    static $source = null;

    if ($source !== null) {
        return $source;
    }

    $js = <<<'JS'
/*
 * Sifpress admin service worker.
 *
 * Generated by src/pwa.php — do not edit the served copy. The constants below
 * are interpolated per request: only the server knows the URL mode (`?p=` vs
 * clean paths), the mount point and the current build.
 */
const CACHE = __CACHE__;
const SHELL = __SHELL__;
const PRECACHE = __PRECACHE__;
const OFFLINE_HTML = __OFFLINE__;

const SCOPE_PATH = new URL(self.registration.scope).pathname;

/**
 * Route of a request, the way src/urlmode.php resolves one: `?p=` wins,
 * otherwise the path below the worker's scope, re-prefixed with `sifpress/`
 * (the scope always ends inside the module namespace).
 */
function routeOf(url) {
  const p = url.searchParams.get('p');

  if (p !== null && p !== '') {
    return p.replace(/^\/+/, '');
  }

  if (SCOPE_PATH !== '/' && url.pathname.startsWith(SCOPE_PATH)) {
    return 'sifpress/' + url.pathname.slice(SCOPE_PATH.length).replace(/^\/+/, '');
  }

  return url.pathname.replace(/^\/+/, '');
}

function isAdminRoute(route) {
  return route === 'sifpress/admin' || route.startsWith('sifpress/admin/');
}

self.addEventListener('install', (event) => {
  event.waitUntil(
    (async () => {
      const cache = await caches.open(CACHE);

      /* One unavailable URL must not fail the whole install. */
      await Promise.all(
        PRECACHE.map(async (url) => {
          try {
            const response = await fetch(new Request(url, { cache: 'reload' }));

            if (response.ok) {
              await cache.put(url, response);
            }
          } catch (error) {
            /* retried on the next navigation / next install */
          }
        }),
      );

      await self.skipWaiting();
    })(),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      for (const key of await caches.keys()) {
        if (key !== CACHE && key.startsWith('sifpress-admin-')) {
          await caches.delete(key);
        }
      }

      await self.clients.claim();
    })(),
  );
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

async function shellResponse(request) {
  const cache = await caches.open(CACHE);

  try {
    const response = await fetch(request);
    const type = response.headers.get('content-type') || '';
    const signature = response.headers.get('x-sifpress-shell');
    const cached = await cache.match(SHELL);

    /*
     * Only the shell, and only when this build is not already stored: the
     * document is several megabytes, so rewriting it on every navigation
     * would churn Cache Storage for nothing.
     */
    if (
      response.ok &&
      type.includes('text/html') &&
      (cached === undefined || cached.headers.get('x-sifpress-shell') !== signature)
    ) {
      await cache.put(SHELL, response.clone());
    }

    return response;
  } catch (error) {
    const cached = await cache.match(SHELL);

    if (cached) {
      return cached;
    }

    return new Response(OFFLINE_HTML, {
      status: 200,
      headers: { 'Content-Type': 'text/html; charset=utf-8' },
    });
  }
}

async function cachedFirst(request) {
  const cache = await caches.open(CACHE);
  const cached = await cache.match(request);

  if (cached) {
    return cached;
  }

  const response = await fetch(request);

  if (response.ok) {
    await cache.put(request, response.clone());
  }

  return response;
}

self.addEventListener('fetch', (event) => {
  const request = event.request;

  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);

  if (url.origin !== self.location.origin) {
    return;
  }

  const route = routeOf(url);

  /* The worker script itself and all API traffic go straight to the network. */
  if (route === 'sifpress/pwa/sw.js' || route === 'sifpress/api') {
    return;
  }

  if (request.mode === 'navigate') {
    if (isAdminRoute(route)) {
      event.respondWith(shellResponse(request));
    }

    return;
  }

  if (route.startsWith('sifpress/asset/js/')) {
    event.respondWith(cachedFirst(request));
  }
});
JS;

    $source = strtr($js, [
        '__CACHE__' => json_encode(pwa_cache_name(), JSON_UNESCAPED_SLASHES),
        '__SHELL__' => json_encode(route_path(PWA_START_ROUTE), JSON_UNESCAPED_SLASHES),
        '__PRECACHE__' => json_encode(
            pwa_precache_urls(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ),
        '__OFFLINE__' => json_encode(
            pwa_offline_html(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
        ),
    ]);

    return $source;
}

function handle_pwa_manifest(): never
{
    $shortcut = static fn (string $name, string $route): array => [
        'name' => $name,
        'url' => route_path($route),
    ];

    $manifest = [
        'name' => APP_NAME . ' Admin',
        'short_name' => APP_NAME,
        'description' => 'Write, publish and manage the content of your ' . APP_NAME . ' site.',
        'lang' => 'en',
        'start_url' => route_path(PWA_START_ROUTE),
        'scope' => pwa_scope_path(),
        'display' => 'standalone',
        'theme_color' => PWA_THEME_COLOR,
        'background_color' => PWA_THEME_COLOR,
        'icons' => [
            [
                'src' => route_path('sifpress/pwa/icon-192.png'),
                'sizes' => '192x192',
                'type' => 'image/png',
                'purpose' => 'any',
            ],
            [
                'src' => route_path('sifpress/pwa/icon-512.png'),
                'sizes' => '512x512',
                'type' => 'image/png',
                'purpose' => 'any',
            ],
            [
                'src' => route_path('sifpress/pwa/icon-maskable-512.png'),
                'sizes' => '512x512',
                'type' => 'image/png',
                'purpose' => 'maskable',
            ],
        ],
        'shortcuts' => [
            $shortcut('Articles', 'sifpress/admin/articles'),
            $shortcut('Assets', 'sifpress/admin/assets'),
            $shortcut('Settings', 'sifpress/admin/settings'),
        ],
    ];

    $json = json_encode(
        $manifest,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );

    header('Content-Type: application/manifest+json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    /* Mode-dependent (start_url / scope), so never stored for long. */
    header('Cache-Control: no-cache');

    echo $json === false ? '{}' : $json;
    exit;
}

function handle_pwa_service_worker(): never
{
    $source = pwa_service_worker_source();
    $etag = '"' . substr(md5($source), 0, 16) . '"';
    $ifNoneMatch = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    /** @var list<string> $candidates */
    $candidates = array_map('trim', explode(',', $ifNoneMatch));

    header('Content-Type: text/javascript; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    /*
     * The browser bypasses the HTTP cache for update checks only after 24h,
     * so revalidation has to be cheap: `no-cache` + ETag means one conditional
     * request (usually a 304) per navigation.
     */
    header('Cache-Control: no-cache');
    header('ETag: ' . $etag);

    if (in_array($etag, $candidates, true) || in_array('W/' . $etag, $candidates, true)) {
        http_response_code(304);
        exit;
    }

    header('Content-Length: ' . strlen($source));

    echo $source;
    exit;
}

/** Icon key for a `pwa/icon-*.png` route, or null when the name is unknown. */
function pwa_icon_key(string $inner): ?string
{
    $map = [
        'pwa/icon-180.png' => '180',
        'pwa/icon-192.png' => '192',
        'pwa/icon-512.png' => '512',
        'pwa/icon-maskable-512.png' => '512-maskable',
    ];

    return $map[$inner] ?? null;
}

function handle_pwa_icon(string $key): never
{
    $icons = defined('PWA_ICONS') && is_array(PWA_ICONS) ? PWA_ICONS : [];
    $encoded = $icons[$key] ?? '';
    $png = $encoded === '' ? false : base64_decode($encoded, true);

    if ($png === false || $png === '') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo 'icon not found';
        exit;
    }

    header('Content-Type: image/png');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . strlen($png));

    echo $png;
    exit;
}

/**
 * Head tags that make the admin installable, injected into the served shell
 * by serve_spa(). The registration script is inlined so it needs no build-time
 * knowledge of the URL mode; without a service worker the app still works, it
 * just is not installable.
 */
function pwa_head_tags(): string
{
    $manifest = route_path('sifpress/pwa/manifest.webmanifest');
    $worker = route_path('sifpress/pwa/sw.js');

    $tags = '<link rel="manifest" href="' . seo_esc($manifest) . '">'
        . '<meta name="theme-color" content="' . PWA_THEME_COLOR . '"'
        . ' media="(prefers-color-scheme: light)">'
        . '<meta name="theme-color" content="' . PWA_THEME_COLOR_DARK . '"'
        . ' media="(prefers-color-scheme: dark)">'
        . '<meta name="mobile-web-app-capable" content="yes">'
        . '<meta name="apple-mobile-web-app-capable" content="yes">'
        . '<meta name="apple-mobile-web-app-title" content="' . seo_esc(APP_NAME) . '">'
        . '<meta name="apple-mobile-web-app-status-bar-style" content="default">'
        . pwa_apple_icon_tag();

    return $tags . '<script>' . pwa_register_script($worker) . '</script>';
}

/**
 * `apple-touch-icon` for the admin shell, unless the site already configures
 * one (`favicon` settings, emitted later by serve_spa) — an operator's own
 * artwork wins over ours.
 */
function pwa_apple_icon_tag(): string
{
    $configured = '';

    if (!db_needs_migration()) {
        $configured = (string) setting_get('apple_touch_icon_asset_id', '');
    }

    if ($configured !== '' && $configured !== '0') {
        return '';
    }

    $icon = route_path('sifpress/pwa/icon-180.png');

    return '<link rel="apple-touch-icon" href="' . seo_esc($icon) . '">';
}

/**
 * Registration script. The scope is left to the browser's default (the
 * worker's own directory) on purpose: it is derived from the real script URL,
 * so it cannot disagree with a proxy-rewritten mount the way a
 * server-computed scope could.
 */
function pwa_register_script(string $worker): string
{
    $script = json_encode($worker, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

    return 'if("serviceWorker" in navigator){'
        . 'window.addEventListener("load",function(){'
        . 'navigator.serviceWorker.register(' . $script . ').catch(function(){});'
        . '});}';
}
