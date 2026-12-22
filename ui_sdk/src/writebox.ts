import { apiRequest } from './api';

/**
 * A writebox note (docs/writebox.md): a personal scratch note. List rows
 * carry `excerpt` instead of the full `content_md`; `WriteboxNote` (the
 * get/create/update result) always has the body.
 *
 * `font_family` is a free-form CSS font-family string the user typed
 * (e.g. `"Comic Code", cursive`); `''` means the app's default font.
 */
export interface WriteboxNoteSummary {
  id: number;
  title: string;
  excerpt: string;
  font_family: string;
  created_by: number;
  created_at: string;
  updated_at: string;
}

export interface WriteboxNote extends Omit<WriteboxNoteSummary, 'excerpt'> {
  content_md: string;
}

export interface WriteboxListResult {
  items: WriteboxNoteSummary[];
  total: number;
  page: number;
  per_page: number;
}

export interface WriteboxNoteInput {
  title?: string;
  content_md?: string;
  font_family?: string;
}

export const writeboxApi = {
  list: (params: { q?: string; page?: number; per_page?: number } = {}) =>
    apiRequest<WriteboxListResult>('writebox.list', {
      params: {
        ...(params.q ? { q: params.q } : {}),
        ...(params.page ? { page: String(params.page) } : {}),
        ...(params.per_page ? { per_page: String(params.per_page) } : {}),
      },
    }),

  get: (id: number) =>
    apiRequest<{ note: WriteboxNote }>('writebox.get', {
      params: { id: String(id) },
    }).then(r => r.note),

  create: (input: WriteboxNoteInput) =>
    apiRequest<{ note: WriteboxNote }>('writebox.create', {
      method: 'POST',
      body: input,
    }).then(r => r.note),

  update: (input: WriteboxNoteInput & { id: number }) =>
    apiRequest<{ note: WriteboxNote }>('writebox.update', {
      method: 'PATCH',
      body: input,
    }).then(r => r.note),

  delete: (id: number) =>
    apiRequest<{ ok: true }>('writebox.delete', {
      method: 'DELETE',
      params: { id: String(id) },
    }),
};
