export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const;

export interface Removal {
  email: string;
  course_code: string;
  role: string;
}

export interface Summary {
  id: string;
  filename?: string;
  applied: boolean;
  total_rows: number;
  actions: Record<Action, number>;
  /** keys look like "skip:invalid_email" */
  reasons: Record<string, number>;
  prune: boolean;
  existing_enrolments: number;
  removals: number;
  removal_sample: Removal[];
  prune_blocked: string | null;
  removed: number | null;
  people_removed: number | null;
}

export interface PreviewRow {
  line: number;
  file_line: number;
  action: Action;
  reason: string;
  detail: string | null;
  email: string | null;
  first_name: string | null;
  last_name: string | null;
  course_code: string | null;
  role: string | null;
  status: string | null;
  starts_at: string | null;
  ends_at: string | null;
  source_updated_at: string | null;
  raw: string[];
}

export interface RowsPage {
  total: number;
  rows: PreviewRow[];
  page: number;
  per_page: number;
}

export interface Filters {
  action: string;
  reason: string;
  q: string;
}
