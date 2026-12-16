# Decisions

Every ambiguity or inconsistency I found in the brief, and what I did about it. Where the brief contradicts
itself I say so. Each decision is localised in code so it can be changed quickly.

## Identity and the shape of the data

1. **What identifies an enrolment?** The brief defines duplicates by *email + course + role* but conflicts by
   *email + course* with different roles. I treat **(person, course)** as the identity (one enrolment per person
   per course, enforced by a unique constraint) and `role` as an attribute. Consequence: the same person+course
   with a different role *in one file* is a `conflict`; a role change *between* imports is an `update`.
2. **People are separate from enrolments.** The email identifies a person; names live on `people`. A person's
   name comes from their freshest surviving row (highest `source_updated_at`, ties to the earlier row) and an older
   source never overwrites a newer stored name. Names only come from rows that are actually imported.
3. **"Never overwrite stored data with older data"** is applied per enrolment (stored `source_updated_at` newer than
   the row's means `skip` / `stale_source`) and per person for names. Equal timestamps with different data are an
   `update` (the file is the source of truth). A row identical to storage except for a newer `source_updated_at` is
   an `update` too, because a stored value changes.

## Validation

4. **Required fields.** The brief lists columns but never says which may be empty. I require all nine,
   including `ends_at` and both names. This follows the sample file (a row with an empty `last_name` is clearly meant
   to fail). Cost: open-ended enrolments and single-name people are rejected. One list in `RowValidator` changes this.
5. **No reason code for "unknown role/status/course value".** The allowed reasons are a closed list. I use
   `missing_field` for an unusable (not just empty) required value and put the specifics in `detail`.
   Case and whitespace are forgiven (`Student `, `ACTIVE`).
6. **Check order.** The brief lists `invalid_email` before `missing_field`, but an empty email is a missing field, so:
   missing_field -> invalid_email -> role/status/course (missing_field) -> bad_date -> ends_before_start. First failure wins.
7. **Email** is trimmed and lowercased. Plus-tags and dots are *not* stripped (different mailboxes). Non-ASCII
   (internationalised) addresses are rejected rather than half-supported. `john@example.com@example.com` (in the
   sample) is `invalid_email`.
8. **Names:** NFC, whitespace collapsed, control characters removed. Only a name that is entirely upper or entirely lower
   case is re-cased (`O'BRIEN` -> `O'Brien`, `mary-jane` -> `Mary-Jane`); mixed case is trusted (`McDonald`, `de la Cruz`).
   Known limitation: `MCDONALD` becomes `Mcdonald` and `van der Berg` typed in lower case becomes `Van Der Berg`;
   there is no way to know without a dictionary.
9. **Dates.** Without an offset a value is Pacific/Auckland local time, converted to UTC. An explicit `Z`/offset is honoured
   because "files come from several exporting systems". Date-only values mean local midnight. Impossible dates
   (`02-30`) and **local times that do not exist** (the spring-forward hour, e.g. 2026-09-27 02:30) are `bad_date`.
   **Ambiguous local times** (the repeated autumn hour) resolve to the first (daylight-time) instant, chosen
   explicitly because PHP's own choice is not something to depend on. Years outside 1900-2100 are `bad_date`.
   `ends_at == starts_at` is allowed; only strictly earlier is `ends_before_start`.
10. **Row numbers.** `line` is the 1-based data row, header excluded, as specified. Blank lines are ignored and
    do not consume a number. Because that can differ from the editor's line number, previews, text output and
    `rejects.csv` also carry `file_line` (the physical line, counting quoted newlines). The strict
    `--format=json` shape does not include it.
11. **Malformed CSV rows** (wrong column count, unterminated quote) become `skip` / `missing_field` with the real problem in
    `detail`, and the import carries on with the remaining rows. A broken *header* (missing or duplicate columns, empty
    file, UTF-16) is a fatal file error. Delimiter (`,` `;` tab `|`) is sniffed from the header; bytes that are not
    valid UTF-8 are read as Windows-1252; extra columns such as `notes` are ignored.

## In-file rules

12. **`duplicate_in_file` and `stale_source` contradict "file is the truth".** The brief says the first
    occurrence wins, so a later duplicate is skipped *even if it is newer*. I followed it literally and flag that a
    newer later row losing is surprising. `stale_source` is used for both senses: a later in-file duplicate with an
    older timestamp (as specified) and a row older than the stored value (the "never overwrite" rule). `detail`
    says which. Duplicates are compared with the first occurrence, not the previous one.
13. **Conflicts** apply to every valid row of the email+course group, including repeated rows. Invalid rows take no part
    (the brief says so), so a pair where one row is invalid is not a conflict.
14. **Reason for update/unchanged:** the list has no other code, so both use `ok`; `detail` carries what changes
    (`changed: status, ends_at`).

## "The file is the source of truth"

15. **Deletion.** Taken literally, enrolments missing from the file are deleted, and people left without enrolments
    are deleted with them. This is the most dangerous reading, so: (a) the preview shows what would go and the UI
    requires looking at it; (b) a row that is present but *invalid, skipped or conflicting* still protects its
    enrolment (a typo in a date must not delete a student); (c) **safety limit:** an import that would delete more
    than `SYNC_MAX_PRUNE_PERCENT` (25%) of stored enrolments, or a file with no identifiable enrolments at all, is
    refused unless explicitly confirmed (`--allow-large-prune`, UI checkbox); (d) `--no-prune` / the UI toggle turns it off.
    The brief does not say whether a file covers all courses or one. I assumed all, which a per-course export would
    break; this is the first thing I would ask about. A rows with an unparsable email cannot protect anything.

## Idempotency and concurrency

16. **Idempotent by construction:** unchanged rows are not written at all (not even `updated_at`); a test compares
    the table before and after a second import.
17. **Concurrent imports are serialised** with a PostgreSQL transaction-level advisory lock. A second import *fails
    fast* (CLI exit 3, HTTP 409) rather than queueing, because a queued HTTP request would time out and a retry is
    cheap. Parsing and staging happen outside the lock; classification and writes happen inside it, so decisions use
    the latest data. Locks vanish if the process dies, and a failure rolls back everything.
18. **Preview vs apply.** Between preview and apply the database can change. Apply therefore re-classifies the stored
    upload under the lock and reports what it actually did. The file is verified against its SHA-256.

## Architecture

19. **Staging table + set-based SQL** rather than loading rows into PHP arrays: 200,000 rows cannot be held in 128M
    of PHP memory with their classification, and the duplicate/conflict rules are naturally window functions. PHP keeps
    one chunk of 500 rows. Measured: 200,000 rows (~25 MB CSV) dry-run in about 17 s and apply in about 20 s on a
    laptop-class VM, flat memory. The staging table is `UNLOGGED` (rebuildable scratch data).
20. **Dry run without a trace.** The dry run does everything, including creating the schema if missing, inside
    a transaction that is rolled back, so it works on an empty database and provably modifies nothing. (The API's
    *preview* does persist scratch rows in `import_rows`/`import_batches`, and purges them after a TTL, because
    a UI must page through them over several requests. They never touch people or enrolments.)
21. **JSON output** is exactly `{"rows":[...]}`. Deletions are therefore not in that shape (they are not rows); they
    appear in text output and in the API/MCP summary. A real (non-dry) run prints the same shape.
22. **`rejects.csv`** contains every `skip` and `conflict` row with original values plus `reason`/`detail`, including
    rows skipped as stale, so the reader can filter by reason. The brief says "rows that need fixing" without defining
    them.
23. **No framework, no Composer.** The HTTP layer is ~150 lines and the test runner ~150 lines. This keeps the setup to
    `docker compose up` and made it possible to run everything with no package registry access.
24. **MCP:** tokens are random, in memory, bound to the SHA-256 of the file content, single-use, one hour. A changed file
    or a replay is refused. The token proves a preview was *requested*; it cannot prove anyone read it.

## Not done / known gaps

* **No authentication** on the API or UI; the brief does not ask for it. Do not expose the API publicly as is.
* The UI has no automated tests; it is type-checked in strict mode and was smoke-tested through the Vite proxy.
* Built and tested with PHP 8.3 and PostgreSQL 16 in my environment. The code avoids 8.4-only features and the
  Docker image is 8.4, but run `docker compose up` once to confirm before relying on it.
* CSV formula injection in `rejects.csv` (values starting `=`, `+`, `@`) is not neutralised, because rejects must
  round-trip unmodified so they can be fixed and re-uploaded.
* `source_updated_at` has no timezone guarantee beyond the brief. Files mixing local and offset values per row are handled per row.
