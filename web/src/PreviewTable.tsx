import { useEffect, useState } from 'react';
import { fetchRows } from './api';
import { ACTIONS, REASONS, type Filters, type PreviewRow, type Summary } from './types';

const PER_PAGE = 50;

export function PreviewTable({ summary }: { summary: Summary }) {
  const [filters, setFilters] = useState<Filters>({ action: '', reason: '', q: '' });
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [rows, setRows] = useState<PreviewRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Debounce the free-text search so we do not query on every keystroke.
  useEffect(() => {
    const t = setTimeout(() => {
      setFilters((f) => (f.q === search ? f : { ...f, q: search }));
      setPage(1);
    }, 300);
    return () => clearTimeout(t);
  }, [search]);

  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    setError(null);
    fetchRows(summary.id, filters, page, PER_PAGE)
      .then((r) => {
        if (!cancelled) {
          setRows(r.rows);
          setTotal(r.total);
        }
      })
      .catch((e: Error) => !cancelled && setError(e.message))
      .finally(() => !cancelled && setLoading(false));
    return () => {
      cancelled = true;
    };
  }, [summary.id, summary.applied, filters, page]);

  const pages = Math.max(1, Math.ceil(total / PER_PAGE));
  const setFilter = (patch: Partial<Filters>) => {
    setFilters((f) => ({ ...f, ...patch }));
    setPage(1);
  };

  return (
    <section className="card">
      <h2>Rows</h2>
      <p className="muted">
        {summary.applied
          ? 'Each row shows how it was classified when the file was previewed.'
          : 'Each row shows what will happen and why.'}
      </p>
      <div className="filters">
        <label>
          Action
          <select value={filters.action} onChange={(e) => setFilter({ action: e.target.value })}>
            <option value="">All</option>
            {ACTIONS.map((a) => (
              <option key={a} value={a}>
                {a} ({summary.actions[a]})
              </option>
            ))}
          </select>
        </label>
        <label>
          Reason
          <select value={filters.reason} onChange={(e) => setFilter({ reason: e.target.value })}>
            <option value="">All</option>
            {REASONS.map((r) => (
              <option key={r} value={r}>
                {r}
              </option>
            ))}
          </select>
        </label>
        <label className="grow">
          Search email, course or any original value
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="e.g. user15 or CS101" />
        </label>
      </div>

      {error && <div className="banner error">{error}</div>}

      <div className="tablewrap" aria-busy={loading}>
        <table>
          <thead>
            <tr>
              <th>Row</th>
              <th>Action</th>
              <th>Reason</th>
              <th>Why / what changes</th>
              <th>Person</th>
              <th>Course</th>
              <th>Role</th>
              <th>Status</th>
              <th>Starts (UTC)</th>
              <th>Ends (UTC)</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.line} className={r.action}>
                <td title={`file line ${r.file_line}`}>{r.line}</td>
                <td>
                  <span className={`badge ${r.action}`}>{r.action}</span>
                </td>
                <td>
                  <code>{r.reason}</code>
                </td>
                <td>{r.detail}</td>
                <td>{r.email ?? <span className="muted">{r.raw[0]}</span>}</td>
                <td>{r.course_code}</td>
                <td>{r.role}</td>
                <td>{r.status}</td>
                <td>{r.starts_at?.replace('T', ' ').replace('Z', '')}</td>
                <td>{r.ends_at?.replace('T', ' ').replace('Z', '')}</td>
              </tr>
            ))}
            {!loading && rows.length === 0 && (
              <tr>
                <td colSpan={10} className="muted">
                  No rows match these filters.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>

      <div className="pager">
        <button onClick={() => setPage((p) => Math.max(1, p - 1))} disabled={page <= 1 || loading}>
          ← Previous
        </button>
        <span>
          Page {page} of {pages} · {total.toLocaleString()} rows
        </span>
        <button onClick={() => setPage((p) => Math.min(pages, p + 1))} disabled={page >= pages || loading}>
          Next →
        </button>
      </div>
    </section>
  );
}
