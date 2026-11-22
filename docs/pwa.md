# PWA — the admin as an installable app

Status: **shipped**. The admin SPA can be installed (Chrome/Edge desktop and
Android, Safari via "Add to Home Screen"), opens in its own window, and starts
from cache when the network is gone. Nothing about a deployment changes: no new
files on disk, no server configuration, no migration.

---

## 1. What ships

| route (both URL modes) | content |
|---|---|
| `?p=sifpress/pwa/manifest.webmanifest` | `application/manifest+json` |
| `?p=sifpress/pwa/sw.js` | the service worker |
| `?p=sifpress/pwa/icon-192.png` | `any` icon, 192×192 |
| `?p=sifpress/pwa/icon-512.png` | `any` icon, 512×512 |
| `?p=sifpress/pwa/icon-maskable-512.png` | `maskable` icon (full-bleed) |
| `?p=sifpress/pwa/icon-180.png` | `apple-touch-icon` |

`serve_spa()` injects the wiring into the admin document's `<head>`:

```html
<link rel="manifest" href="?p=sifpress/pwa/manifest.webmanifest">
<meta name="theme-color" content="#f5f5f5" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0a0a0a" media="(prefers-color-scheme: dark)">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Sifpress">
<link rel="apple-touch-icon" href="?p=sifpress/pwa/icon-180.png">
<script>navigator.serviceWorker.register("?p=sifpress/pwa/sw.js")…</script>
```

`theme-color` is emitted twice (light + dark media query), so an installed
window's title/status bar is right before any JavaScript runs. `applyTheme()`
in `admin_ui/src/lib/theme.tsx` then rewrites **both** metas to the theme that
is actually painted: a pinned light/dark choice can disagree with the OS, and
the metas can only be made to agree with each other, not re-targeted.

`serve_spa()` also emits `X-Sifpress-Shell: <build signature>`, which is how the
worker tells one build's shell from the next (§4).

Everything is generated per request by `src/pwa.php` — the artifact is still one
file, and every URL goes through `route_path()`, so an install works in both URL
modes and at any mount depth (`/`, `/app/`, `/tools/myapp/`).

## 2. Which URL gets registered, and why scope follows

A service worker's default scope is the directory of its own script URL, and
the manifest declares exactly that directory:

| mode | document | worker script | scope |
|---|---|---|---|
| `?p=` | `/app/index.php?p=…` | `/app/index.php?p=sifpress/pwa/sw.js` | `/app/` |
| clean paths | `/app/sifpress/admin/…` | `/app/sifpress/pwa/sw.js` | `/app/sifpress/` |

Consequences:

- **Clean paths are the good case**: the scope stops below `sifpress/`, so the
  public site is *outside* the installed app — a link there opens the browser.
- **Query mode cannot express that.** The whole app is one document path, so
  the smallest scope the browser will give us is the mount. That is safe rather
  than tidy: the fetch handler only ever answers admin navigations and versioned
  ui-sdk chunks and passes everything else to the network untouched (§3), so a
  sifront visit through that scope behaves exactly as it did without a worker.

The manifest's `start_url` is the admin landing route
(`sifpress/admin/sifront`), so an installed app resumes in the admin, not on the
public front page.

The registration deliberately passes **no** `scope`, and the worker response
carries no `Service-Worker-Allowed` header: the browser derives the scope from
the script URL it actually fetched, so it can never disagree with a
proxy-rewritten mount the way a server-computed scope could. The manifest still
declares the scope above, because it has to be a literal URL there.

## 3. Cache policy

| request | behaviour |
|---|---|
| non-GET, cross-origin, the worker itself | untouched |
| `?p=sifpress/api` (all actions) | **untouched** |
| admin navigation (`sifpress/admin…`) | network first → cached shell → offline page |
| `?p=sifpress/asset/js/*.mjs` | cache first (content-versioned, `immutable`) |
| everything else (sifront pages, bundles, assets, oauth, seo, favicon) | untouched |

Two rules are deliberate:

- **The API is never intercepted.** Sessions, grants and per-user rows never
  land in Cache Storage, so a shared device cannot hand one user's response to
  the next. Offline is read-the-shell only; nothing pretends a write succeeded.
- **Everything unknown is transparent.** The handler returns without
  `respondWith()` for routes it does not serve, i.e. the browser does its
  normal thing — which is what keeps the query-mode `/app/` scope harmless.

Install precaches what the app cannot boot without: the admin document plus the
two module bundles the shell loads eagerly (`ui-sdk.mjs`,
`ui-sdk-markdown.mjs`, with their `v=` content hashes). The heavy lazy chunks
(pele, KaTeX, highlight.js) are cached on first use instead of on install — a
visitor who never opens a diagram should not pay for it. A single unavailable
URL never fails the install.

## 4. Updates

- The worker script is served `Cache-Control: no-cache` with an `ETag`, so the
  browser's update check is one conditional request, usually a `304`.
- The cache name is `sifpress-admin-<hash(EMBEDDED_HTML + UI_SDK_VERSION)>`, so a
  new build installs a new worker, which precaches into a new cache;
  `activate` deletes the old `sifpress-admin-*` caches and claims the clients.
- The shell is **network first**, so a deploy is live on the next online
  navigation. It is re-written into Cache Storage only when the
  `X-Sifpress-Shell` signature differs from the stored copy — the document is
  megabytes, and rewriting it on every navigation would churn the disk for
  nothing.

## 5. Offline UX

- An installed app starts from the cached shell, and the router reads the route
  from the URL, so the last screen re-renders without a network. TanStack Query
  then fails its requests, which is what the offline banner says:
  `pwa.offline` under the header, driven by `useOnlineStatus()`
  (`admin_ui/src/lib/pwa.ts`).
- A navigation with no usable cache (fresh install, cleared storage) gets a
  self-contained offline page instead of Chrome's dinosaur. It picks the copy
  from `Accept-Language` (English / Chinese) and follows
  `prefers-color-scheme`.
- `useInstallPrompt()` exposes `beforeinstallprompt`, and the header shows an
  **Install** button while the browser is offering one. Safari never fires that
  event; there the same install happens through the share sheet, so no button
  appears (and none is needed).

## 6. Icons

They are static (not derived from the configured favicon — the server has no
SVG rasteriser), rendered from the compact mascot that `seed_favicon()` seeds,
and embedded as base64 by `build.php` into the `PWA_ICONS` region of
`src/pwa.php`, so the artifact serves them with no file next to it.

- `assets/pwa/icon.svg` — rounded tile, mark at 78 %, the `any` icons.
- `assets/pwa/icon-maskable.svg` — full-bleed, mark at 62 % (inside the
  maskable safe zone), also used for `apple-touch-icon` (iOS applies its own
  corner radius).
- `assets/pwa/icon-{180,192,512}.png`, `assets/pwa/icon-maskable-512.png` — the
  committed renders (~4 KB total).

Regenerate after editing an SVG (any rasteriser works; this repo has no image
dependency):

```bash
cd assets/pwa
SHARP_PATH=/path/to/sharp node render.mjs     # or:
rsvg-convert -w 512 -h 512 icon.svg > icon-512.png
```

`php build.php` fails with a clear message if an icon is missing, and `dist/` is
what ships — the PNGs are inputs, not artifacts.

## 7. Files

- `src/pwa.php` — manifest, worker template, icon serving, head tags, shell
  signature, cache name.
- `src/spa.php` — injects the head tags and `X-Sifpress-Shell`.
- `src/router.php` — dispatches `sifpress/pwa/*` before the SPA catch-all;
  unknown icon sizes are a 404, not a route.
- `build.php` — embeds the icons into the `PWA_ICONS` region.
- `admin_ui/src/lib/pwa.ts`, `admin_ui/src/routes/__root.tsx`,
  `admin_ui/src/lib/i18n.ts` — offline banner and install button.
- `assets/pwa/` — SVG sources, rendered PNGs, `render.mjs`.

## 8. Verifying without a browser

```bash
php build.php
php -S 127.0.0.1:5000 dist/index.php          # router form, so clean paths work
curl -s 'http://127.0.0.1:5000/sifpress/pwa/manifest.webmanifest' | jq .
curl -s -D - -o /dev/null 'http://127.0.0.1:5000/sifpress/pwa/sw.js'   # ETag, scope
curl -s 'http://127.0.0.1:5000/sifpress/admin/sifront' | grep -o 'rel="manifest"[^>]*'
```

The worker itself was exercised in a stubbed SW global (install precache,
network-first shell + signature, cache-first chunks, API/sifront/worker
passthrough, activate pruning) in both URL modes; that harness is throwaway —
the checks live in this doc's §3 table, which is what the handler implements.

## 9. Deliberately not done

- **No push notifications / background sync / offline writes.** The admin is
  not an offline-first editor; a queue would need conflict handling in the API.
- **No per-site icon.** The icons are the Sifpress mark; a site's own favicon
  would need server-side SVG rasterising (or an operator-uploaded PNG set).
- **No "install" prompt for iOS.** Safari has no `beforeinstallprompt`; the
  share sheet is the only path, and a custom modal is not worth it.
- **Shortcut names are English.** The manifest is generated without a request
  language; everything else in the UI is i18n'd (`pwa.*` keys).
- **The admin's "Front" link still opens in the app window in query mode**,
  because the whole mount is in scope there. Clean paths fix it by construction
  (out-of-scope link → browser); in query mode the alternative is a `target=
  "_blank"` on that one link, which would change behaviour for every visitor,
  so it stays as it is.
