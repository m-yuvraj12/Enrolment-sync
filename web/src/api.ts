import type { Filters, RowsPage, Summary } from './types';

export class ApiError extends Error {
  constructor(
    message: string,
    public readonly code: string,
    public readonly status: number,
  ) {
    super(message);
  }
}

async function request<T>(url: string, init?: RequestInit): Promise<T> {
  let res: Response;
  try {
    res = await fetch(url, init);
  } catch {
    throw new ApiError('Cannot reach the server. Is the API running?', 'network', 0);
  }
  const text = await res.text();
  let body: unknown = null;
  try {
    body = text ? JSON.parse(text) : null;
  } catch {
    // Not JSON (for example a proxy error page); fall through with a generic message.
  }
  if (!res.ok) {
    const err = (body as { error?: { code?: string; message?: string } } | null)?.error;
    throw new ApiError(err?.message ?? `Request failed (${res.status})`, err?.code ?? 'error', res.status);
  }
  return body as T;
}

export function uploadPreview(file: File, prune: boolean): Promise<Summary> {
  const form = new FormData();
  form.append('file', file);
  form.append('prune', prune ? '1' : '0');
  return request<Summary>('/api/previews', { method: 'POST', body: form });
}

export function fetchRows(id: string, f: Filters, page: number, perPage: number): Promise<RowsPage> {
  const p = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  if (f.action) p.set('action', f.action);
  if (f.reason) p.set('reason', f.reason);
  if (f.q) p.set('q', f.q);
  return request<RowsPage>(`/api/previews/${id}/rows?${p}`);
}

export function applyPreview(id: string, allowLargePrune: boolean): Promise<Summary> {
  return request<Summary>(`/api/previews/${id}/apply`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ allow_large_prune: allowLargePrune }),
  });
}

export const rejectsUrl = (id: string): string => `/api/previews/${id}/rejects.csv`;
