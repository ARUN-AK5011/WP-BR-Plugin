# WP Backup Manager

A backup and restore plugin for WordPress, written from scratch: no UpdraftPlus,
no BackWPup, no Composer libraries. It archives the database and `wp-content`,
verifies every file with a checksum, and restores without letting a broken
archive touch the site first.

- **Two archive formats** — ZIP (opens anywhere) and a high-compression tar
  (Zstandard, falling back to XZ) for storage savings.
- **Scheduled backups run on their own**, through WP-Cron or a real system cron.
- **Three ways to drive it** — the admin screens, WP-Cron, `wp backup-manager`.

---

## 1. Where backups are stored

**Locally, on the same server, by default:**

```
<wordpress>/wp-content/uploads/backups/
├── backup-20261211-070123-czxdbw.zip   ← the archive (the backup itself)
├── .htaccess                            ← deny rules (Apache)
├── web.config                           ← deny rules (IIS)
└── index.php                            ← blocks directory listing
```

The database holds only an index of those files, in the `wp_wbm_backups` table
(one row per backup: filename, date, size, method, status, file count, manifest).

| Question | Answer |
| --- | --- |
| Can I change the folder? | Yes — *Settings → Storage → Local directory*, relative to the site root. |
| Can I download a backup? | Yes — *History → Download*, streamed through `admin-post.php` behind a nonce. |
| Are backups deleted with the plugin? | No. Uninstall removes settings and the index, never the archives. |
| Is the folder web-accessible? | On Apache/IIS the deny rules block it. On nginx or PHP's built-in server they do not — see *Known limits*. |

**Cloud copy (optional, second destination):** a backup can be written locally
*and* uploaded to any S3-compatible bucket — Cloudflare R2 (recommended), AWS S3,
Backblaze B2, DigitalOcean Spaces, Wasabi, MinIO. The local copy is always the
working copy; the upload happens **after** the archive is verified, so a failed
upload leaves you a valid local backup plus a notice on the record.

Nothing is uploaded unless you say so: *Create Backup → D. Backup storage →
Local + cloud copy*, or the same choice per schedule.

> Naming note: **R2 is Cloudflare's**, not AWS's. AWS's object store is S3. Both
> speak the same API and both work here — only the endpoint changes.

### Connecting Cloudflare R2

1. Cloudflare dashboard → **R2** → create a bucket (e.g. `my-site-backups`).
2. **R2 → API → Manage API tokens → Create token**: permission *Object Read &
   Write*, scoped to that bucket. Copy the Access Key ID and Secret.
3. Copy the **Account ID** from the bucket page and build the endpoint:
   `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`.
4. *Settings → Storage*: enable **Cloud copy**, then fill in

   | Field | R2 value |
   | --- | --- |
   | Bucket | `my-site-backups` |
   | Region | `auto` |
   | Endpoint | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |
   | Object prefix | `backups/` |
   | Access key ID / Secret | from the API token |

5. Save, then press **Test connection** — it performs a signed `ListObjectsV2`
   with `max-keys=1` and reports the bucket and region back.

Prefer not to store credentials in the database? Define them in `wp-config.php`
and they take precedence over the saved values:

```php
// wp-config.php
define( 'WBM_S3_ENDPOINT', 'https://<ACCOUNT_ID>.r2.cloudflarestorage.com' );
 define( 'WBM_S3_REGION',   'auto' );
 define( 'WBM_S3_BUCKET',   'my-site-backups' );
 define( 'WBM_S3_KEY',      '...' );
 define( 'WBM_S3_SECRET',   '...' );   // never in a committed file
 define( 'WBM_S3_PREFIX',   'backups/' );
```

```ini
# same values in a local dev env file, for testing only
WBM_S3_REGION=auto
WBM_S3_BUCKET=my-site-backups
WBM_S3_ENDPOINT=https://<ACCOUNT_ID>.r2.cloudflarestorage.com
WBM_S3_KEY=...
WBM_S3_SECRET=...
WBM_S3_PREFIX=wbm-tests/
```

---

## 2. Create a backup

*WP Backup Manager → Create Backup*, choose what to include, press the button.

```
choose scope → confirm → job starts → 7 stages → archive + manifest → done
```

A tar archive is written by hand — 512-byte ustar headers plus streamed file
content — rather than through `PharData`, which rewrites the whole archive on
every add and turned a batched build quadratic (2,112 s → 24 s on this site).

| Stage | What happens | Written to |
| --- | --- | --- |
| 1. Initialize | job state saved, workspace created | `wbm_active_job` option, `backups/.work-<id>/` |
| 2. Database | 250 rows per batch | `.work-<id>/database.sql` |
| 3. Files | tree scanned, each file hashed | `.work-<id>/*.queue` |
| 4. Compress | 200 files per step appended | `backups/backup-<date>-<id>.zip` |
| 5. Manifest | index of files + SHA-256 written into the archive | same archive |
| 6. Verify | archive re-read, every checksum compared | reads only |
| 7. Finalize | row marked `completed`, retention applied, workspace deleted | DB + cleanup |

When the destination is **Local + cloud**, one more phase runs between *verify*
and *finalize*: the archive is uploaded (`upload_file()`, single PUT up to 8 MB,
multipart above it) and the record then reads `Local + cloud: <bucket>`. A failed
upload does not fail the backup — it stays local, with the error stored on the
record.

Each stage is a separate short request (~2.5 s of work), so a large site does not
depend on one long PHP call. If the browser closes, the next step continues from
the saved offsets — the run is resumable, not restarted.

**Scope:** database, `wp-content/uploads`, `themes`, `plugins`, `mu-plugins`, and
optionally `wp-config.php`. Anything can be dropped, plus custom exclude patterns
(`cache/`, `*/vendor/`, `*.log`, `wp-content/upgrade/`).

---

## 3. Restore a backup

*WP Backup Manager → Restore* — pick a listed backup or drop in a `.zip`,
`.tar.zst`, `.tar.xz`.

```
verify every checksum → snapshot the current database → extract to a workspace
→ move files into place → replay rows → rewrite URLs → done
```

Two guarantees:

1. **Nothing is touched before verification passes.** A checksum mismatch stops
   the restore and names the file.
2. **There is always a way back.** `backups/pre-restore-<id>.sql` captures the
   current database before the first change. It is deleted when the restore
   succeeds, kept when it fails, and pruned after a day.

Restores replay rows through `$wpdb` and never re-run `CREATE`/`DROP`, so a
restore cannot destroy a table it does not understand. The plugin's own options
and its index table are excluded from restores and re-created afterwards.

Serialized data is rewritten properly: values are `unserialize`d, URLs and paths
replaced, then `serialize`d again so PHP's length prefixes stay correct.

---

## 4. Schedules

*Scheduled Backups* — one row per schedule: scope, compression, time of day,
retention, enabled. Each schedule is a WP-Cron event; the run itself continues in
the background through cron ticks.

Real cron instead of WP-Cron (recommended on busy sites):

```php
// wp-config.php
define( 'DISABLE_WP_CRON', true );
```

```cron
*/5 * * * * cd /path/to/wordpress && wp cron event run --due-now --quiet
```

---

## 5. Command line

```bash
wp backup-manager info                                   # PHP, extensions, binaries, storage, cron
wp backup-manager backup --scope=database,themes --method=zip --label="Nightly"
wp backup-manager backup --scope=database --method=xz
wp backup-manager list --format=table
wp backup-manager verify  bkp-20261211-070123-z8fi
wp backup-manager restore bkp-20261211-070123-z8fi --scope=database --yes
wp backup-manager delete  bkp-20261211-070123-z8fi --yes
wp backup-manager schedule
wp backup-manager schedule sch-nightly --run
```

The CLI steps the same job classes the admin screens use, so behaviour, state and
error messages are identical.

---

## 6. Compression

| Method | File | Needs | When to use |
| --- | --- | --- | --- |
| ZIP (deflate) | `.zip` | `ZipArchive`, or `PharData` as fallback | Default. Fast, opens anywhere. |
| Zstandard | `.tar.zst` | `zstd` binary + `proc_open` + Phar | Fastest high compression, if installed. |
| XZ (LZMA2) | `.tar.xz` | `xz` binary + `proc_open` + Phar | Smallest archive; the most portable high-compression tool. |

Level is configurable (ZIP 1–9, ZSTD 1–19, XZ 0–9, default 6). Images, video,
audio, PDF and other already-compressed formats are **stored, not deflated** in
ZIP archives.

If no high-compression tool exists, the choice stays visible but a ZSTD/XZ run
becomes ZIP **with a notice on the backup record** — never silently.

Measured on this build (5,374 files, ~200 MB in scope, level 6): ZIP **49.73 MB in
16.6 s**, XZ **35.28 MB in 24.0 s** — 29 % smaller for 45 % more time. Details in
[`docs/BENCHMARKS.md`](docs/BENCHMARKS.md).

---

## 7. Install

1. Copy `wp-backup-manager/` into `wp-content/plugins/`.
2. Activate it in **Plugins** (PHP 8.1+, WordPress 6.4+).
3. Open **WP Backup Manager** (requires `manage_options`).
4. Optional: *Settings → Storage* for cloud credentials, *Settings → Performance*
   for batch sizes.

---

## 8. Security model

- `manage_options` on every screen, AJAX endpoint and form handler.
- A nonce on every POST, AJAX call and download link.
- Sanitize on input, escape on output, `ABSPATH` guard in every PHP file.
- Archive filenames are validated (`backup-<id>.(zip|tar.zst|tar.xz)`) and
  resolved with `realpath()` inside the storage directory — no path traversal.
- Cloud secrets are stored sealed (AES-256-GCM, key from `wp-config` salts) and
  are write-only in the UI.
- No public URL to an archive; downloads only through the nonce-checked handler.

---

## 9. Known limits

- **The cloud upload is implemented but not yet verified against a live bucket**
  (no R2 credentials in this environment). The signing, multipart, download and
  delete paths are self-tested; the live test is one **Test connection** away.
- **Retention deletes both copies** — local file and bucket object.
- **Restore from the cloud** (list bucket → download → verify → restore) is not
  wired into the Restore screen yet; download the object with any S3 client and
  upload it there instead.
- **Archives are reachable by URL on servers that ignore `.htaccess`** (nginx,
  PHP's built-in server). Apache/IIS are covered by shipped rules; the plugin
  probes its own storage URL and shows a red banner on every screen when an
  archive answers `200`, with the exact nginx rule to add. Moving storage
  outside the web root is not supported yet.
- **Uploads above `upload_max_filesize` are rejected, not chunked.**
- **The high-compression step is one blocking call** to the external binary
  (`set_time_limit(0)`, tar kept so it can retry).
- **URL migration** is implemented for host, scheme and path, serialized data
  included, but tested on same-host restores only.
- `wp-config.php` can be archived but is never overwritten by a restore.

---

## 10. Project layout

```
wp-backup-manager/
├── wp-backup-manager.php    bootstrap, constants, hooks, activation
├── uninstall.php            removes settings, cron events, index table, temp dirs
├── admin/
│   ├── views/               the six screens (dashboard, create, restore,
│   │                        schedules, history, settings) + partials
│   ├── css/admin.css
│   └── js/admin.js          polling, upload progress, confirm dialogs
├── includes/
│   ├── class-wbm-*.php      screen controllers, AJAX, cron, CLI, data models
│   └── engine/
│       ├── class-wbm-storage.php        protected directory, workspaces
│       ├── class-wbm-inventory.php      file scanning, excludes, queues
│       ├── class-wbm-database.php       batched SQL dump
│       ├── class-wbm-sql-import.php     INSERT-only parser for restores
│       ├── class-wbm-archive.php        ZIP / tar.zst / tar.xz, verify, extract
│       ├── class-wbm-backup-job.php     backup state machine
│       ├── class-wbm-restore-job.php    restore state machine
│       ├── class-wbm-restore-database.php  row replay, table mapping, snapshot
│       ├── class-wbm-url-rewrite.php    serialization-safe URL rewriting
│       └── class-wbm-s3.php             S3 client (SigV4, multipart)
└── tests/run-tests.php      38 assertions, runs inside WordPress
```

Docs: [benchmarks](docs/BENCHMARKS.md) · [design notes](docs/DESIGN-NOTES.md) ·
[requirements audit](docs/REQUIREMENTS.md)

---

## 11. Tests

```bash
wp eval-file wp-content/plugins/wp-backup-manager/tests/run-tests.php
```

Covers archive writing, manifest contents, checksum-mismatch rejection, path
traversal refusal, exclude matching, the SQL parser, serialized URL rewriting and
the registry. Current state: **38 passed, 0 failed**.

Two more harnesses live beside it, both printing one JSON object so runs are
comparable:

```bash
# method, scope, optional compressor binary
wp eval-file wp-content/plugins/wp-backup-manager/tests/benchmark.php zip database,uploads,themes,plugins

# <id|filename> [scope] — defaults to the newest completed backup
wp eval-file wp-content/plugins/wp-backup-manager/tests/restore-bench.php
```

The numbers they produced are in [`docs/BENCHMARKS.md`](docs/BENCHMARKS.md).

## 12. Coding standards

`phpcs.xml` uses the full `WordPress` ruleset with the text domain and the
`wbm`/`WBM` prefixes configured. Against PHPCS 3.13.2 with WPCS 3.0.0:

```bash
# one-time setup, no Composer needed
curl -L -o phpcs.phar  https://github.com/PHPCSStandards/PHP_CodeSniffer/releases/download/3.13.2/phpcs.phar
curl -L -o phpcs.zip   https://github.com/WordPress/WordPress-Coding-Standards/archive/refs/tags/3.0.0.zip
curl -L -o utils.zip   https://github.com/PHPCSStandards/PHPCSUtils/archive/refs/tags/1.1.0.zip
curl -L -o extra.zip   https://github.com/PHPCSStandards/PHPCSExtra/archive/refs/tags/1.4.0.zip
unzip -q phpcs.zip -d vendor-phpcs && unzip -q utils.zip -d vendor-phpcs && unzip -q extra.zip -d vendor-phpcs

php phpcs.phar \
  --runtime-set installed_paths "vendor-phpcs/WordPress-Coding-Standards-3.0.0,vendor-phpcs/PHPCSUtils-1.1.0,vendor-phpcs/PHPCSExtra-1.4.0" \
  --standard=wp-content/plugins/wp-backup-manager/phpcs.xml \
  wp-content/plugins/wp-backup-manager
```

Result on this build: **0 errors, 0 warnings across 39 files.**

Seven clusters are excluded in `phpcs.xml`, each with the reason written next to
it. They are deliberate, not papered over: raw `fopen`/`fread`/`fwrite` handles
(WP_Filesystem cannot stream a multi-gigabyte archive), `proc_open` for the
external zstd/xz binaries, `$wpdb->prefix` table names with placeholder-bound
values, nonce checks that happen in `authorize()` rather than inline, exception
messages that are operator diagnostics rather than markup, alignment inside doc
blocks, and unprefixed variables inside admin view templates (PHPCS cannot see
that they are included into function scope).
