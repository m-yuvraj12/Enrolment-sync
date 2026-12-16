import { useState } from 'react';
import { ApiError, applyPreview, rejectsUrl, uploadPreview } from './api';
import { PreviewTable } from './PreviewTable';
import { SummaryPanel } from './SummaryPanel';
import type { Summary } from './types';

type Stage = 'upload' | 'preview' | 'done';

export function App() {
  const [stage, setStage] = useState<Stage>('upload');
  const [summary, setSummary] = useState<Summary | null>(null);
  const [prune, setPrune] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<{ message: string; code: string } | null>(null);
  const [confirmLarge, setConfirmLarge] = useState(false);

  const fail = (e: unknown) => {
    if (e instanceof ApiError) setError({ message: e.message, code: e.code });
    else setError({ message: 'Something went wrong.', code: 'error' });
  };

  const onFile = async (file: File | undefined) => {
    if (!file) return;
    setBusy(true);
    setError(null);
    try {
      setSummary(await uploadPreview(file, prune));
      setConfirmLarge(false);
      setStage('preview');
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  const onApply = async () => {
    if (!summary) return;
    setBusy(true);
    setError(null);
    try {
      setSummary(await applyPreview(summary.id, confirmLarge));
      setStage('done');
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  const reset = () => {
    setStage('upload');
    setSummary(null);
    setError(null);
    setConfirmLarge(false);
  };

  const blocked = stage === 'preview' && summary?.prune_blocked != null;
  const rejected = summary ? summary.actions.skip + summary.actions.conflict : 0;

  return (
    <main>
      <header>
        <h1>Enrolment Sync</h1>
        <ol className="steps" aria-label="Progress">
          <li className={stage === 'upload' ? 'current' : 'done'}>1. Upload</li>
          <li className={stage === 'preview' ? 'current' : stage === 'done' ? 'done' : ''}>2. Preview</li>
          <li className={stage === 'done' ? 'current' : ''}>3. Result</li>
        </ol>
      </header>

      {error && (
        <div className="banner error" role="alert">
          {error.message}
          {error.code === 'busy' && stage === 'preview' && ' You can press Apply again in a moment.'}
        </div>
      )}

      {stage === 'upload' && (
        <section className="card">
          <h2>Upload an SIS export</h2>
          <p className="muted">
            Nothing is written to the database until you have reviewed the preview and pressed Apply.
          </p>
          <label className="check">
            <input type="checkbox" checked={prune} onChange={(e) => setPrune(e.target.checked)} />
            The file is the source of truth: remove enrolments that are not in it
          </label>
          <input
            type="file"
            accept=".csv,text/csv"
            disabled={busy}
            onChange={(e) => onFile(e.target.files?.[0])}
            aria-label="CSV file"
          />
          {busy && <p>Reading and checking the file… large files can take a little while.</p>}
        </section>
      )}

      {summary && stage !== 'upload' && (
        <>
          <SummaryPanel summary={summary} stage={stage} />

          {stage === 'preview' && summary.prune_blocked && (
            <div className="banner warn" role="alert">
              <strong>Large deletion.</strong> {summary.prune_blocked}
              <label className="check">
                <input type="checkbox" checked={confirmLarge} onChange={(e) => setConfirmLarge(e.target.checked)} />
                I have reviewed the list of enrolments to be removed and want to proceed
              </label>
            </div>
          )}

          <div className="actions">
            {stage === 'preview' && (
              <button className="primary" onClick={onApply} disabled={busy || (blocked && !confirmLarge)}>
                {busy ? 'Applying…' : 'Apply import'}
              </button>
            )}
            {rejected > 0 && (
              <a className="button" href={rejectsUrl(summary.id)} download="rejects.csv">
                Download rejects.csv ({rejected} rows)
              </a>
            )}
            <button onClick={reset} disabled={busy}>
              {stage === 'done' ? 'Import another file' : 'Cancel'}
            </button>
          </div>

          <PreviewTable summary={summary} />
        </>
      )}
    </main>
  );
}
