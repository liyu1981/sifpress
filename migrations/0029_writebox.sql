-- Writebox: personal scratch notes (docs/writebox.md).
--
-- Deliberately NOT part of `pages`: no slug, no SEO, no tags, no search
-- index, no public surface. `font_family` is a free-form CSS font-family
-- string chosen by the user (empty = the app's default font). Every note
-- belongs to its author
-- (`created_by` is never client-settable), and the list API only ever
-- returns the caller's own notes. Last-writer-wins: no revisions.
CREATE TABLE writebox_notes (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    title       TEXT    NOT NULL DEFAULT '',
    content_md  TEXT    NOT NULL DEFAULT '',
    font_family TEXT    NOT NULL DEFAULT '',
    created_by  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at  TEXT    NOT NULL DEFAULT (datetime('now')),
    updated_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX idx_writebox_author ON writebox_notes(created_by, updated_at DESC);