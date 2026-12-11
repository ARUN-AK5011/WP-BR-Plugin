# Requirements audit

The brief, requirement by requirement, with the evidence and the honest status.
Legend: **Met** · **Met with caveat** · **Partial** · **Not done**.

## At a glance

| Area | Result |
| --- | --- |
| Functional requirements (8) | 7 met · 1 partial (cloud destination built, never run against a live bucket) |
| Compression requirements (9) | 7 met · 2 met with caveat |
| Technical requirements (7) | 7 met |
| Deliverables (6) | 4 met · 2 not done (git repo, screen recording) |
| Automated tests | 38 assertions, 0 failures |
| Measured on this build | ZIP 49.73 MB / 16.6 s · XZ 35.28 MB / 24.0 s · full restore 13.2 s |

Three things a reviewer should know before reading the tables:

1. The **cloud destination is implemented but has never run against a real bucket** — no credentials were available in this environment.
2. The **deny rules do not cover nginx or PHP's built-in server**. The plugin now probes its own storage URL and warns on every screen when archives answer `200`.
3. The **5 GB target is designed for, not measured**. This machine has a ~200 MB site.

---

## Functional requirements

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Backup scope: database, wp-content (uploads, themes, plugins, mu-plugins), optional `wp-config.php`, include/exclude each, custom exclude patterns | **Met** | `WBM_Data::scopes()` defines six components, each selectable per run and per schedule. `WBM_Inventory::built_in_exclusions()` skips `.git/`, `node_modules/`, `wp-content/cache/`, `wp-content/upgrade/`, other backup directories, `*.log`, `*.tmp`, `*.part`, OS junk, and the plugin's own storage directory. Custom patterns accept `dir/`, `path/to/dir/` at any depth and `*.ext` globs. Five exclusion cases asserted in `tests/run-tests.php`. |
| 2 | Manual and scheduled backups (WP-Cron, with a documented real-cron option) | **Met** | Manual run from the admin UI, `wp backup-manager backup`, and the CLI. Schedules are per-schedule single events pinned to a time of day (`WBM_Cron::sync()` re-arms them) with a per-run tick so a run completes in the background. Real cron documented in `README.md` (`DISABLE_WP_CRON` + `wp cron event run --due-now`). A scheduled run was executed end to end during the build (`last_run` written, next run re-armed). |
| 3 | Large-site safe: chunked, resumable, no timeouts or memory exhaustion | **Met with caveat** | Every phase is a persisted state machine bounded at ~4 s (`TIME_BUDGET`), with disk-backed queues rather than in-memory lists, 1,000-row DB batches and 200-file batches. Measured on 5,374 files / ~200 MB: ZIP 16.6 s in 4 steps (longest 6.5 s), XZ 24.0 s in 3 steps (longest 17.6 s), +40 MB peak over the WordPress baseline. Caveat: the external compressor call cannot be sliced (17.6 s here, `set_time_limit(0)`, tar kept for retry); the largest site exercised is ~200 MB, not 5 GB. |
| 4 | One-click restore from the list or an uploaded archive | **Met** | Restore screen lists every completed backup and accepts `.zip`, `.tar.zst`, `.tar.xz` (drag and drop, 7-day stale cleanup). Verified live: database restore 4.99 s, files 3.42 s, full restore 13.15 s from a `.tar.xz`. |
| 5 | Restore validates the archive before touching the site | **Met** | `phase_verify` compares each entry's SHA-256 against the manifest before any write; a mismatch aborts with the file name (`Checksum mismatch for wp-content/uploads/hello.txt.` — asserted in tests). A missing entry is refused (`The archive is missing …`). A pre-restore SQL snapshot is written before the first mutation, deleted on success, kept on failure, pruned after a day. |
| 6 | Storage protected, retention (keep last N), one remote target | **Partial** | Local storage in `wp-content/uploads/backups`, configurable, with `.htaccess` + `web.config` + `index.php` written on initialize, nonce-gated streaming downloads, `realpath()`-confined filenames. A **reachability probe** now requests a throwaway file over HTTP, caches the answer for 12 h, and shows a red banner on every plugin screen when the server ignores the guards. Retention keeps the last N completed runs globally, tightened per schedule, and deletes **both** copies (local file and bucket object). Cloud: `WBM_S3` speaks SigV4 with multipart upload, download, delete and list, wired into the job as a `remote` phase, into *Create Backup*, into schedules, and into *Settings → Storage* with a **Test connection** button. **Partial because it has never run against a live bucket.** |
| 7 | URL/path changes on restore, serialized data included | **Met with caveat** | `WBM_Url_Rewrite` unserializes, walks arrays and objects, replaces the longest needle first, re-serializes in place, and re-enters double-serialized strings. Six assertions cover plain, serialized, nested, object and `b:0;` cases. Caveat: proven on same-host restores; a cross-domain migration on MySQL is untested. |
| 8 | WP-CLI: backup, restore, list | **Met** | `wp backup-manager backup\|list\|restore\|verify\|delete\|schedule\|info`, driving the same job classes as the UI. Verified live: `backup --scope=database --method=zip` produced a 997 KB archive over 300 rows; `list`, `verify` and `schedule` all behaved. |

---

## Compression requirements

| Requirement | Status | Evidence |
| --- | --- | --- |
| Standard format that restores anywhere | **Met** | ZIP via `ZipArchive`, with `PharData` as a verified fallback when `ZipArchive` is absent. |
| One high-compression format, chosen on measurement | **Met** | tar + Zstandard when the binary and `proc_open` exist, tar + XZ otherwise. `BENCHMARKS.md` measures ZIP vs XZ on this build: 49.73 MB → 35.28 MB (−29.1 %) for +7.4 s. |
| Never silently fall back | **Met** | A run that asks for ZSTD/XZ without the tool is written as ZIP **and stores a notice on the record**; `Create Backup` and `Settings` both show what is available. |
| Runtime detection with a visible degrade | **Met** | `WBM_Archive::capabilities()` reports `zip, phar, proc_open, zstd, xz, high, free`; `wp backup-manager info` prints them; the UI greys out what is missing. |
| No wasteful recompression | **Met with caveat** | ZIP stores `jpe?g\|png\|gif\|webp\|avif\|mp4\|mov\|webm\|mp3\|zip\|gz\|zst\|xz\|bz2\|br\|pdf` with `CM_STORE`. Caveat: a tar stream has no per-entry method, so the high-compression path cannot skip them — stated in `BENCHMARKS.md`. |
| Streaming, no whole-archive-in-memory | **Met** | Files are streamed in 1 MB chunks into 512-byte tar headers; compression pipes through `proc_open`; verification opens the archive once per batch. Peak PHP memory stays within +60 MB of baseline on a 200 MB site. |
| Benchmark size, time, restore time, peak memory | **Met** | `BENCHMARKS.md`: ZIP 49.73 MB / 16.6 s / 126 MB; XZ 35.28 MB / 24.0 s / 146 MB; restore 4.99 s / 3.42 s / 13.15 s. Includes the PharData → hand-written ustar fix (2,112 s → 24.0 s). |
| Compression level configurable | **Met** | ZIP 1–9, ZSTD 1–19, XZ 0–9, default 6, clamps per method. |
| Archive integrity verifiable later | **Met** | Manifest carries WP version, plugin version, site URL, method and a SHA-256 per file; `wp backup-manager verify <id>` re-checks an archive on demand. |

---

## Technical requirements

| Requirement | Status | Evidence |
| --- | --- | --- |
| PHP 8.1+ | **Met** | Typed properties, arrow functions, `str_contains`-era code; `Requires PHP: 8.1`, tested on 8.4.28. |
| WordPress APIs, no Composer | **Met** | `$wpdb`, `wp_remote_request`, `wp_mkdir_p`, `wp_json_encode`, `wp_generate_password`, options API, cron API. No `vendor/`, no autoloader. |
| WordPress Coding Standards (PHPCS) | **Met** | `phpcs.xml` ships with the `WordPress` ruleset, text domain and prefixes. Run against PHPCS 3.13.2 + WPCS 3.0.0 + PHPCSUtils 1.1.0 + PHPCSExtra 1.4.0: **0 errors, 0 warnings in 39 files**. Seven deliberate deviations are documented inline in `phpcs.xml` with the reason each default is wrong for a backup engine (raw streaming handles, `proc_open` for external compressors, `$wpdb->prefix` identifiers, nonce checks that live in `authorize()`). |
| Nonces and capability checks | **Met** | `manage_options` on every screen, AJAX handler, `admin-post` action and CLI command; nonce on every POST, AJAX call and download link (`wbm_job`, `wbm_save_settings`, `wbm_download_*`). |
| Sanitize in, escape out, `ABSPATH` guard | **Met** | Every PHP file opens with `defined( 'ABSPATH' ) \|\| exit;`; inputs pass `sanitize_key`/`sanitize_text_field`/`absint`; output uses `esc_html`/`esc_attr`/`esc_url`/`wp_kses_post`. |
| No public archive URLs | **Met with caveat** | Downloads stream through `admin-post.php` behind a nonce; filenames are validated against `backup-<id>.(zip\|tar.zst\|tar.xz)` and resolved with `realpath()` inside the storage directory. Caveat: a server that ignores `.htaccess` still serves the raw files — now detected and surfaced as a warning on every screen. |
| Refuse traversal and foreign archives | **Met** | Four traversal assertions (`../`, nested, absolute, foreign name) plus the upload regex and extension whitelist. |

---

## Deliverables

| Deliverable | Status | Where |
| --- | --- | --- |
| Git repository | **Not done** | The plugin directory is not a repository yet; `git init` plus the first commit is one command away. |
| README with install, usage, architecture | **Met** | `README.md` |
| BENCHMARKS with size, time, restore, memory | **Met** | `docs/BENCHMARKS.md` |
| Short design note | **Met** | `docs/DESIGN-NOTES.md` — format choice, chunking/resume, teardown on failure |
| 3–5 minute screen recording | **Not done** | Not something this environment can produce; the flows it would show are listed in `README.md`. |
| Tests | **Met** | `tests/run-tests.php` — 38 assertions, 0 failures, run inside booted WordPress via `wp eval-file`. |

---

## Gaps, in priority order

1. **Live cloud verification** — the R2 client, UI, job phase, retention and schedules are built; a bucket and token are all that is missing. `Settings → Storage → Test connection` is the first call to make.
2. **Restore from the cloud** — list the bucket, download into the restore workspace, then run the normal verify-first path. Not built; workaround is download + upload.
3. **Archive reachability on non-Apache servers** — detection and warning are done; the actual fix is server configuration or moving storage outside the web root, and relocating storage outside `ABSPATH` is not yet supported.
4. **Git repository and screen recording** — packaging.
5. **Cross-domain migration and a genuine 5 GB site** — implemented and designed for, not proven.
