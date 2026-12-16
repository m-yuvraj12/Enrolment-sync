import { ACTIONS, type Summary } from './types';

const EXPLAIN: Record<string, string> = {
  create: 'new enrolments',
  update: 'stored enrolments that change',
  unchanged: 'already match the file',
  skip: 'rows not imported',
  conflict: 'ambiguous rows, not imported',
};

export function SummaryPanel({ summary, stage }: { summary: Summary; stage: 'preview' | 'done' | 'upload' }) {
  const done = stage === 'done';
  const reasons = Object.entries(summary.reasons).filter(([k]) => /^(skip|conflict):/.test(k));
  return (
    <section className="card">
      <h2>
        {done ? 'Import applied' : 'Preview'}
        {summary.filename ? <span className="muted"> — {summary.filename}</span> : null}
      </h2>
      <p className="muted">
        {summary.total_rows.toLocaleString()} rows in the file.{' '}
        {done ? 'These are the changes that were made.' : 'Nothing has been written yet.'}
      </p>
      <div className="tiles">
        {ACTIONS.map((a) => (
          <div key={a} className={`tile ${a}`}>
            <div className="count">{summary.actions[a].toLocaleString()}</div>
            <div className="label">{a}</div>
            <div className="hint">{EXPLAIN[a]}</div>
          </div>
        ))}
        {summary.prune && (
          <div className={`tile remove ${summary.removals > 0 ? 'active' : ''}`}>
            <div className="count">{(done ? (summary.removed ?? 0) : summary.removals).toLocaleString()}</div>
            <div className="label">{done ? 'removed' : 'to remove'}</div>
            <div className="hint">enrolments not in the file</div>
          </div>
        )}
      </div>

      {reasons.length > 0 && (
        <p className="reasons">
          {reasons.map(([k, n]) => (
            <span key={k} className="chip">
              {k.replace(':', ' / ')}: {n.toLocaleString()}
            </span>
          ))}
        </p>
      )}

      {summary.prune && summary.removals > 0 && !done && (
        <details open={summary.prune_blocked != null}>
          <summary>
            {summary.removals.toLocaleString()} stored enrolment(s) are not in this file and will be deleted
          </summary>
          <ul className="removals">
            {summary.removal_sample.map((r) => (
              <li key={`${r.email}|${r.course_code}`}>
                {r.email} — {r.course_code} ({r.role})
              </li>
            ))}
            {summary.removals > summary.removal_sample.length && (
              <li className="muted">…and {(summary.removals - summary.removal_sample.length).toLocaleString()} more</li>
            )}
          </ul>
        </details>
      )}
      {!summary.prune && <p className="muted">Removal is switched off: enrolments missing from the file are kept.</p>}
    </section>
  );
}
