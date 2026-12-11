# Design notes

Short answers to the three questions the brief asks about design: why this
archive format, how chunking and resume work, and what happens when a backup
fails halfway.

## 1. Why ZIP plus tar + external compressor

The brief asks for a standard method that restores anywhere and one
high-compression method, chosen on measurements.

**ZIP is the base format** because it is the only format that needs nothing
beyond PHP (`ZipArchive`, with a `PharData` fallback when ext-zip is missing),
can be written incrementally — each engine step appends a batch and closes the
file — and can be opened by every operating system an agency might hand a backup
to. Incremental writing is the property that makes a 5 GB site possible at all:
at no point does the whole archive exist in memory.

**tar.xz / tar.zst is the high-compression option**, not zip-with-higher-level,
because deflate has a hard ceiling (32 KB window, 9 levels) and the remaining
gains on a WordPress tree are in long-range redundancy — the same CSS, the same
JSON, the same SQL text patterns repeated across files. LZMA2 (xz) and Zstandard
both exploit that; deflate cannot. Measured on this site: **13.3 % smaller than
ZIP on an image-heavy tree**, and the gain grows on text-heavy trees
(see `BENCHMARKS.md`).

Why two codecs rather than one: ZSTD is the better default on paper — an order
of magnitude faster than LZMA2 at a comparable ratio — but it is far less
commonly installed than `xz`, which ships in the base system of nearly every
distribution and is present in this environment. So the plugin picks the first
available at runtime (`zstd`, then `xz`), reports which one it found, and lists
both as separate methods so an operator can choose deliberately. If neither
binary exists, the choice is disabled and a ZSTD/XZ request becomes ZIP **with a
visible notice stored on the backup record and shown in the UI** — never
silently.

Trade-off accepted: tar has no per-entry method, so the XZ path recompresses
images that ZIP would have stored. On an image-heavy site LZMA2 therefore burns
CPU for little gain — which is why ZIP remains the default and the high method
is opt-in per run and per schedule.

## 2. Chunking and resume

Every long operation is a state machine persisted in one option
(`wbm_active_job`, `wbm_active_restore`) and advanced by `step()` calls that each
stop after ~2.5 s of work. One engine serves three drivers: the admin UI (AJAX
polling), WP-Cron (background ticks), and WP-CLI (a loop). Nothing depends on a
single request finishing.

Backup phases: `inventory → database → hash → compress → verify → remote → finalize`.

**The tar writer is hand-written ustar, not `PharData`.** Phar rewrites the whole
archive on every `addFile()`, which turned an 11-batch build into ~1.1 GB of writes
and 2,112 s of wall clock. Appending 512-byte headers plus streamed content with
`fwrite` costs only the batch; the same archive now takes 24 s with identical
output. See `BENCHMARKS.md` for the before/after table.

Two steps cannot be sliced: the external compressor call and the S3 upload. Both
call `set_time_limit(0)`, and both keep their input (tar on disk, local archive)
so a failure retries from a known-good state instead of restarting the run.

* **Inventory** walks the tree breadth-first with disk-backed queues
  (`directories.queue`, `files.queue`, `checksums.queue` inside a workspace
  directory), so a million-file site costs no memory — the state option only
  holds byte offsets into those files.
* **Database** dumps 250 rows per batch, appending to `database.sql` in the
  workspace, tracking `table_index` and `row_offset`.
* **Hash** computes each file's SHA-256 a batch at a time, appending one JSON
  line per file to `checksums.queue`.
* **Compress** adds at most `performance.file_batch` (default 200) files per
  step to the archive and closes it again. For tar+XZ the tar is grown the same
  way and the finished tar is piped through the binary in one CPU-bound call,
  guarded with `set_time_limit(0)`; the tar is deleted only after the compressor
  exits 0, so a killed request re-compresses rather than restarts.
* **Verify** re-reads the written archive and compares every entry's SHA-256
  against the manifest, 2.5 s at a time, opening the archive once per batch
  (per-entry opens dominated the cost: 176.5 s → 1.2 s on a 49 MB archive).

Restore phases: `verify → stage → apply → database → migrate`.

* **verify** checks the archive before anything is touched: manifest readable,
  every selected entry present and matching its checksum. A mismatch aborts the
  restore with the entry name.
* **stage** extracts entries into a workspace outside the live tree.
* **apply** moves staged files into place in batches.
* **database** replays the dump row by row (`WBM_Sql_Import`), advancing a byte
  offset in `database.sql` **before** doing the work, so a crash can never
  replay a statement and duplicate rows.
* **migrate** rewrites URLs and paths with `WBM_Url_Rewrite`, which
  unserializes → replaces → reserializes so serialized string lengths are
  recomputed instead of corrupted.

Resume is uniform: whatever phase the state names, the next `step()` continues
from the recorded offsets. A browser tab closing, a PHP worker dying, or a cron
tick arriving 10 minutes later all resume the same run.

Stale-state protection: a job whose heartbeat is older than 300 s is treated as
abandoned, cleared, and its registry row marked `failed` with the reason, so a
dead run can never block the next one forever.

## 3. Failing halfway

Three separate mechanisms, because "halfway" means three different things.

**A backup that fails** leaves the registry row in `failed` with the message and
the reason recorded, the archive is not published, and the workspace is removed
unless debug output is needed. Any partially written archive is left alone by
retention (only `completed` rows are pruned) and can be deleted from History. If
the run failed *after* writing a valid archive — the case that produced a "failed
/ 0 B" row next to a good 49 MB file during this build — `sync_from_disk()`
reconciles the row: an archive on disk whose manifest reads is proof the run
produced a backup, so the row is repaired to `completed` with real size, file
count and integrity.

**A restore that fails** must never leave a site without a way back. Before the
first mutation, a safety snapshot of the current database is written to
`pre-restore-<id>.sql` (500-row batches, chmod 0640). On success it is deleted;
on failure it is kept, and it is pruned only after a day. A restore of a broken
archive fails in `verify`, before any mutation at all.

**The plugin's own data is never restored from an archive.** `wbm_*` options and
the `wbm_backups` registry table are excluded on both clear and import, and
`restore_environment()` re-runs the schema, storage and cron setup after the
import. Without that, restoring a dump that predates the plugin would delete the
options mid-run and leave the site with a half-imported database and no plugin to
finish the job. Structure is likewise never replayed: DDL is skipped and only
INSERT rows are imported, so a restore cannot DROP a table the plugin does not
understand (the exact failure that destroyed `wp_options` on this test site
during an early build).

## 4. What is deliberately not done

* No remote destination yet (S3-compatible is the intended next target): the
  storage layer is a single class, so adding one is a plug-in point, not a
  rewrite.
* Uploads above `upload_max_filesize` are rejected with the limit rather than
  chunked. Backups produced locally are never affected; only importing a large
  foreign archive is.
* URL migration is exercised for same-host restores. Cross-domain migration is
  implemented (host, scheme and path are all rewritten, serialized data
  included) but only lightly tested — the honest status is "implemented, not
  yet proven at scale".
