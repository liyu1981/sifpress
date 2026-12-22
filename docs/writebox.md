# Writebox — design plan

Status: **plan** (no code yet). A scratchpad for "arbitrary things in the
user's mind", living in the admin UI, written with the same Markdown editor
as articles, with per-note customized fonts.

## 1. What it is / isn't

**Is**: a personal (optionally shared) quick-notes space in the admin SPA.
Each note is Markdown, edited with the existing Milkdown editor, stored
versioned, and rendered with a user-chosen font.

**Isn't**: not an article. No slug, no SEO, no tags, no sifront exposure, no
public route. It must never leak into `pages.list`, the sitemap, or search.

## 2. Storage: new table, not `pages`

Deliberately **not** reusing the `pages` table:

- `pages` carries slug/SEO/tags/flags/search-index machinery that writebox
  does not want, and every `pages.*` handler would need a "not a writebox"
  filter — a leak risk in the opposite direction (notes showing up publicly).
- Ownership semantics differ: a writebox note is *always* owned by its
  author (like a private journal), whereas pages have grants/transfer.

New migration `0029_writebox.sql`:

```sql
CREATE TABLE writebox_notes (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    title       TEXT    NOT NULL DEFAULT '',
    content_md  TEXT    NOT NULL DEFAULT '',
    font_family TEXT    NOT NULL DEFAULT '',   -- free-form CSS font stack, '' = app default
    created_by  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at  TEXT    NOT NULL DEFAULT (datetime('now')),
    updated_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_writebox_updated ON writebox_notes(updated_at DESC);
CREATE INDEX idx_writebox_author  ON writebox_notes(created_by);
```

**No revisions.** Writebox is a scratchpad: last-writer-wins saves, no
revision stack, no commit messages. `updated_at` is the only history signal.

## 3. Backend API (`src/api.php`)

Five handlers under a `writebox.*` namespace, permission `pages.write`
(anyone who may author content may keep notes; no new permission needed):

| Action | Semantics |
|---|---|
| `writebox.list` | `{q?, limit, offset}` — own notes only (phase 1); title + excerpt + timestamps, **not** full content |
| `writebox.get` | one note incl. `content_md` + `font_family` |
| `writebox.create` | title/content/font; returns the note |
| `writebox.update` | id + title/content/font; bumps `updated_at`; **author-or-admin only** (enforced server-side, `created_by` is never client-settable) |
| `writebox.delete` | author-or-admin |

Listing rule: phase 1 shows only your own notes (`created_by = me`).
Sharing (grant rows like `page_grants`) is explicitly out of scope for v1.

No FTS in v1 — `LIKE` on title+content is fine for a personal scratchpad.

## 4. Frontend (`admin_ui`)

- **Route**: `/admin/writebox` (list) and `/admin/writebox/$id` (editor),
  file-based routes in `src/routes/admin/writebox/`, nav entry in `AppHeader`.
- **One-click composer**: `?p=sifpress/writebox/new` (also as a clean path)
  is a router-level 302 to `/admin/writebox/new`, an SPA route that creates
  the note on mount (StrictMode-guarded) and replaces the URL with the editor
  route. Unauthenticated visitors hit the login gate (`next=` round-trip) and
  land in the fresh editor after sign-in — this is the URL a sifront links to
  for "write a new note". The list page's "New note" button is a link to the
  same route, so creation has exactly one path.
- **List page** (`src/pages/writebox.tsx`): card grid of notes (title,
  first-line excerpt, updated time, font badge), search box, "New note"
  button. TanStack Query over `writebox.list`.
- **Editor page**: reuse `MilkdownEditor` from `@/lib/md-editor/editor`
  **as-is** — same schema, same plugins, same `getMarkdown`/`setMarkdown`
  handle. Differences from the article editor: no front matter, no slug, no
  publish controls, and **debounced autosave** (see §6) instead of the
  explicit-save + review flow.
- **i18n**: `writebox.*` keys in `src/lib/i18n.ts` (en + zh), route title via
  `usePageTitle`.

## 5. Customized fonts

Per-note `font_family`: a **free-form CSS font-family string** the user types
in the note's font dialog (e.g. `"Comic Code"`, `Georgia, cursive`). No
font packages, no curated registry, no uploaded font files — whatever the
visitor's system (or anything already on the page) resolves.

- **Mechanics**: the editor's fonts are already CSS-variable driven
  (`--crepe-font-default` / `--crepe-font-title` in `index.css`). The
  writebox editor sets a `fontFamily` inline style (and the variables on a
  scoped wrapper) from the note's `font_family`, so WYSIWYG editing shows the
  chosen font with zero editor changes. List cards preview the same string.
- Default `font_family = ''` means "inherit the app font" (today's look).
- **Validation** (`validate_writebox_font()` in `src/api.php`): ≤ 200 chars,
  only word chars, spaces, quotes, dots, commas, dashes — it is interpolated
  into a CSS value, so braces/semicolons/urls are refused.
- The dialog shows a live preview of the typed string and a "use default"
  reset.

## 6. Autosave

Debounced autosave, not the article editor's explicit-save + review dialog:

- `writebox.update` fires on a debounce after the document goes dirty
  (~1.5s idle; trailing-edge only), via TanStack Query mutation.
- A small status indicator in the header: *Saving… / Saved <time> / Save
  failed — retry*. On failure, keep the debounce armed and retry with
  backoff; the editor never blocks on save.
- New note: the "New note" button calls `writebox.create` immediately (empty
  title/body) and routes to `/admin/writebox/$id`; every later change is an
  `update`. (Chosen over create-on-first-autosave for a stable URL and a
  simpler editor; the cost is an empty row if the user bounces instantly.)
- Navigating away with unsaved changes just flushes the pending save
  (no confirm dialog — nothing can be lost that isn't in the document).
- `MilkdownEditor` gained an optional `onDocumentChange` callback (ProseMirror
  `updateListener` via `editorViewOptionsCtx`) so autosave hosts get change
  events without polling; the article editor ignores it.
- Concurrent-edit rule is moot for personal notes (owner-only in v1): the
  last debounced write wins.

## 7. Explicitly out of scope (v1)

- Sharing/grants, public rendering, sifront exposure
- Full-text search, tags, folders
- Revisions / version history (decided: plain saves only)
- Uploaded/custom font files (only a typed font-family string)
- Mobile/PWA-specific work (it inherits the responsive admin shell for free)

## 8. Implementation order

1. Migration `0029_writebox.sql` + the five `writebox.*` handlers + ui-sdk
   typed API objects (`writeboxApi`, types) in `ui_sdk/src/pages.ts` or a
   new `ui_sdk/src/writebox.ts`.
2. List route + page; nav entry; i18n keys.
3. Editor route reusing `MilkdownEditor`; debounced autosave + delete.
4. Font dialog (typed string + live preview) + scoped inline font wiring.

## 9. Resolved decisions

- **Autosave**: debounced trailing-edge `writebox.update` (§6); no explicit
  save button, no review dialog.
- **Revisions**: none — last-writer-wins, `updated_at` only.
- **Fonts**: user types any CSS font-family string per note (dialog with live
  preview); no font packages, no uploaded font files.