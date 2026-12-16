# Enrolment Sync

Loads SIS enrolment exports (CSV) into PostgreSQL. One import core is shared by a **web UI**, a **CLI**,
a small **HTTP API** and an optional **MCP server**.

```
Upload -> Parse -> Validate -> Diff preview -> Apply
```

Every row ends up as `create`, `update`, `unchanged`, `skip` or `conflict` with a reason code, and nothing is
written until you apply. See [DECISIONS.md](DECISIONS.md) for how the ambiguities in the brief were resolved
and [AI_USAGE.md](AI_USAGE.md) for how AI tools were used.

## Quick start

```bash
docker compose up          # PostgreSQL 16, the PHP API (:8080) and the Vite UI (:5173)
```

Open <http://localhost:5173>, upload `sample/enrolments_sample.csv`, review the preview, apply.
The API container creates the schema on start. The first run installs the UI's npm packages, so give it a minute.

CLI inside the containers:

```bash
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv
```

### Without Docker

Needs PHP 8.4 (extensions `pdo_pgsql`, `mbstring`, `intl`), PostgreSQL 16 and Node 22 for the UI.
There are no Composer dependencies.

```bash
export DB_HOST=localhost DB_NAME=sync DB_USER=sync DB_PASSWORD=sync
php bin/sync create-schema
php -d memory_limit=128M -d upload_max_filesize=512M -d post_max_size=512M \
    -S 127.0.0.1:8080 -t public public/index.php        # API
cd web && npm install && npm run dev                      # UI on :5173, proxies /api to :8080
```

## CLI

```
php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--no-prune]
                    [--allow-large-prune] [--rejects=<path>] [--verbose]
php bin/sync create-schema
```

| Option | Meaning |
| --- | --- |
| `--dry-run` | Classify only. The database is not modified (the work happens in a transaction that is rolled back, so it also works on a database with no schema yet). |
| `--format=json` | Prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}` and nothing else on stdout. Errors go to stderr. `line` is the 1-based data row, header excluded. |
| `--format=text` | Human summary, every skipped or conflicting row with its reason, and what would be deleted (default). `--verbose` lists every row. |
| `--no-prune` | Do not delete enrolments that are missing from the file. |
| `--allow-large-prune` | Confirm a deletion above the safety limit (see Configuration). |
| `--rejects=<path>` | Write `rejects.csv`: skipped and conflicting rows, original values plus `reason` and `detail`. |

Exit codes: `0` ok, `1` error (unreadable/malformed file, database error), `2` bad arguments,
`3` another import is running, `4` blocked by the delete safety limit.

## HTTP API

| Method and path | Purpose |
| --- | --- |
| `POST /api/previews` (multipart `file`, `prune=1\|0`) | Upload and preview. Writes nothing to people or enrolments. Returns a summary and an `id`. |
| `GET /api/previews/{id}` | Summary. |
| `GET /api/previews/{id}/rows?action=&reason=&q=&page=&per_page=` | Paged, filterable rows. |
| `GET /api/previews/{id}/rejects.csv` | Download rejects. |
| `POST /api/previews/{id}/apply` (JSON `{"allow_large_prune":false}`) | Apply the previewed file. |
| `GET /api/health` | Liveness. |

Errors are `{"error":{"code","message"}}` with 400 (usage), 404, 409 (another import running / delete limit), 422 (bad file), 503 (database).
Previews are kept for `SYNC_PREVIEW_TTL_HOURS` and then purged.

## MCP server (optional)

`bin/mcp-server` speaks MCP over stdio with two tools: `preview_import` and `apply_import`.
`apply_import` is refused unless it carries the single-use token that `preview_import` returned for the same,
unchanged file. Example client configuration:

```json
{ "mcpServers": { "enrolment-sync": {
    "command": "docker",
    "args": ["compose", "exec", "-T", "api", "php", "bin/mcp-server"]
} } }
```

## Tests

```bash
docker compose exec api php tests/run.php          # everything
php tests/run.php --filter=prune                    # a subset by name
SYNC_SKIP_SLOW=1 php tests/run.php                  # skip the 200,000 row test (~35 s)
```

The runner is dependency-free (`tests/harness.php`). Integration tests use a separate database,
`sync_test` (override with `TEST_DB_NAME`; the name must contain "test"), which is created if missing and
**wiped before each test**. They cover: normalisation and validation, DST edge cases, CSV oddities,
every reason code, idempotency, never-overwrite-newer, pruning and its safety limit, concurrent imports
(a held lock and four parallel processes), the CLI contract, the HTTP API over real HTTP, the MCP token rules,
and a 200,000 row import under `memory_limit=128M`.

Frontend: `cd web && npm run typecheck` (strict TypeScript) and `npm run build`.

## Configuration

All settings are environment variables (`.env.example` lists them; docker compose reads a `.env` file).

| Variable | Default | Meaning |
| --- | --- | --- |
| `DB_HOST` `DB_PORT` `DB_NAME` `DB_USER` `DB_PASSWORD` | `localhost` `5432` `sync` `sync` (empty) | PostgreSQL connection |
| `SYNC_STORAGE_DIR` | `var` | Where uploaded files for previews are kept |
| `SYNC_MAX_PRUNE_PERCENT` | `25` | An import that would delete more than this share of stored enrolments is refused unless confirmed |
| `SYNC_PREVIEW_TTL_HOURS` | `24` | How long previews and their uploads are kept |
| `SYNC_TIMEZONE` | `Pacific/Auckland` | Local time of the exporting institution |
| `API_PORT` `WEB_PORT` `DB_PUBLISHED_PORT` | `8080` `5173` `5432` | Host ports used by docker compose |

## How it works

* `src/Csv/CsvReader` streams the file (BOM, `;`/tab delimiters, Windows-1252, quoted newlines, short rows).
* `src/Validation/*` normalises and validates one row at a time.
* `src/Import/ImportService` writes each parsed row to a staging table, then **PostgreSQL classifies the whole file
  with set-based SQL** (in-file duplicates and conflicts, comparison with stored data). PHP never holds more than a
  few hundred rows, which is why 200,000 rows fit in 128M.
* Apply runs in one transaction behind a PostgreSQL advisory lock. Rows are re-classified under the lock, so the
  result reflects the database as it is at that moment, not as it was at preview time.
* `src/Cli`, `src/Http`, `src/Mcp` are thin adapters over `ImportService`.

```
bin/            sync (CLI), mcp-server
public/         HTTP API entry point
src/            application code (PSR-4, strict types)
web/            React + TypeScript (Vite) UI
tests/          dependency-free test runner and tests
docker/php/     PHP 8.4 image (pdo_pgsql, intl)
```
