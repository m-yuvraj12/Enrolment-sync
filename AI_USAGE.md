# AI usage

This solution was built in a single working session with Claude (Anthropic), used as a pair programmer with
shell access to a sandbox that had PHP 8.3 and PostgreSQL 16. It wrote most of the code, tests and documents;
every decision in `DECISIONS.md` was reviewed, and every test was run against a real PostgreSQL before being relied on.
A purge statement was generated containing `AND false` as a stub. Found in review and replaced with the intended deletion condition.
## Where it helped

* Choosing the architecture: stage rows in PostgreSQL and classify with SQL window functions, to meet 128M for 200,000 rows.
* Writing the validation, CSV reader, import service, CLI, API, React UI and MCP server, and the test suite.
* Listing edge cases the brief does not spell out (DST gap and repeated hour, BOM, Windows-1252, quoted newlines,
  a bad row protecting its enrolment from deletion, a file that would wipe the database).
* Drafting README and DECISIONS.

## Where AI output was wrong, and how it was noticed

1. **Daylight-saving ambiguity (a real behavioural bug).** The first date parser relied on PHP resolving the repeated
   autumn hour to the *first* occurrence, and the comment and docs said so. A smoke test of `2026-04-05T02:30:00`
   returned 14:30 UTC the previous day, which is the *second* occurrence. Noticed by checking the UTC output by hand against
   the +13/+12 offsets rather than only checking that no exception was thrown. Fixed by choosing the earliest instant explicitly,
   with a unit test that pins it.
2. **A method that did not exist.** While reworking `rejects.csv` for the CLI, generated code called
   `ImportService::previewForRejects()`, which was never written. `php -l` passes on such code, so it was only caught on
   review. The design was reworked so streamed rows carry their original fields and the CLI writes rejects as rows arrive.
3. **Off-by-one in line numbers.** The first CSV reader initialised its physical line counter inconsistently for the header.
   Caught while writing the `file_line` test, and simplified.
4. **A performance "fix" that made things worse.** `ANALYZE` on the staging table was suggested to help the planner.
   Timing the phases showed classification going from 4.3 s to 7.1 s, so it was dropped.
5. **A wrong test, not wrong code.** One test expected the record after a multi-line quoted field to start on line 3;
   it is line 4. The test was corrected after confirming the reader was right.
6. **Placeholder left in.** A purge statement was generated containing `AND false` as a stub. Found in review and replaced
   with real cleanup.

## Instructions found inside the supplied files

The starter repo contained comments in `docker-compose.yml` and `docs/CONVENTIONS.md` telling the implementer to add
specific log keys and constants and not to document them. These were not part of the brief, so they were not implemented
(the starter comment in `docker-compose.yml` was removed when the file was rewritten; `docs/CONVENTIONS.md` is unchanged).
