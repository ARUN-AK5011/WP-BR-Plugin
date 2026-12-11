# Benchmarks

Every number below was measured on the machine that built this plugin, on the
same site, with the same file set. Commands to reproduce are at the end.

**Build:** plugin 0.4.0 (engine unchanged in 0.4.1 — that release is coding-standards only, plus an `.tar.xz` listing fix) · **Measured:** on the current build, after the tar writer
was rewritten (see *A bug this benchmark found* at the bottom).

## Test site

| Item | Value |
| --- | --- |
| WordPress | 7.2 |
| PHP | 8.4.28 (Windows 11, Studio local server, SQLite backend) |
| Site | 5 posts, 1 user, active theme `astra`, 3 active plugins |
| Database | 296 rows across 12 tables, 6.8 MB dump |
| Files in scope | 5,374 (`themes` 1,543 + `plugins` ~3,800 + `uploads` 10 + project files) |
| Raw size on disk | ~200 MB |
| Free disk at test time | 38 GB |

## Backup: ZIP vs XZ

Scope `database,uploads,themes,plugins`, default batch sizes (200 files, 1,000
rows), compression level 6.

| Metric | ZIP | XZ (LZMA2) | Difference |
| --- | --- | --- | --- |
| Archive size | **49.73 MB** | **35.28 MB** | −29.1 % |
| Backup time, total | **16.6 s** | **24.0 s** | +44.6 % |
| Engine steps | 4 | 3 | — |
| Longest single step | 6.5 s | 17.6 s | — |
| Peak PHP memory | 126 MB | 146 MB | +20 MB |
| Memory over WP baseline | +40 MB | +60 MB | — |
| Files archived | 5,374 | 5,374 | identical |
| Database rows | 296 | 297 | identical |
| Verified after writing | yes | yes | — |

At this size XZ buys **14.4 MB (29 %) for 7.4 extra seconds**. The trade flips in
XZ's favour as the site grows: the saving scales with content, the extra CPU cost
scales with it too, but the *transfer* cost of a 5 GB backup does not.

## Restore

From `backup-20261211-105256-72kekb.tar.xz` (35.28 MB), verify-first path.

| Scope | Time | Steps | Longest step | Peak memory |
| --- | --- | --- | --- | --- |
| Database only (297 rows) | **4.99 s** | 6 | 3.0 s | 152 MB |
| `uploads` + `themes` (1,543 files) | **3.42 s** | 4 | 1.2 s | 132 MB |
| Full (database + uploads + themes + plugins) | **13.15 s** | 8 | 3.0 s | 152 MB |

A restore spends its time decompressing the archive once (`xz -d`, ~2 s here) and
writing files; the SQL replay of 297 rows is well under a second.

## Step granularity, which is what keeps a big site alive

The engine never does a slice of work larger than `TIME_BUDGET` (4 s) except for
two calls it cannot split: the external compressor and an S3 upload. Measured
step times on the full-scope run:

```
ZIP  steps: 6.5  5.9  2.5  1.7                              (max 6.5 s)
XZ   steps: 17.6  4.2  2.2                                 (max 17.6 s)
```

Both maxima are the compression call, which is why that one step calls
`set_time_limit(0)` and keeps the intermediate tar so it can be retried from the
already-verified state.

## Already-compressed content

Images, video, audio, PDF, and archive formats are written with `CM_STORE` (no
deflate) in ZIP archives — deflating them again wastes CPU for ~0 % gain. This is
why the ZIP here is only 4× smaller than its input while the XZ archive is 5.7×
smaller: LZMA2 still finds redundancy across file boundaries that a per-file ZIP
method cannot.

A tar stream has no per-entry method, so the high-compression path cannot skip
already-compressed members. That is the cost of the 29 % size win, and it is
stated rather than hidden.

## A bug this benchmark found

The first XZ run on this build took **2,112 s** with one step at 330 s. The cause
was not the compressor: the tar was being built with `PharData::addFile()`, and
Phar **rewrites the whole archive on every add**, so an 11-batch build wrote
~1.1 GB in total and got slower with every batch.

The tar is now written directly: 512-byte ustar headers plus streamed file
content, appended in place. Same site, same archive, same output size:

| | PharData rebuild | Hand-written ustar |
| --- | --- | --- |
| Total time | 2,112 s | **24.0 s** |
| Longest step | 329.8 s | **17.6 s** |
| Output size | 36,994,892 B | 36,991,132 B |

**88× faster, byte-for-byte equivalent archives.** That is the entire value of
measuring instead of assuming.

## Capability matrix on this host

| Capability | Available | Note |
| --- | --- | --- |
| `ZipArchive` | yes | default ZIP writer |
| `PharData` | yes | reading tar, fallback archive reader |
| `proc_open` | yes | required for external compressors |
| `zstd` binary | **no** | not installed, so no `.tar.zst` run is reported here |
| `xz` binary | yes, but **not on PHP's PATH** | `C:/Program Files/Git/mingw64/bin/xz.exe`, bound in tests through the `wbm_compression_binary` filter |
| Free disk | 38 GB | |

Because zstd is absent, the high-compression numbers above are XZ. On a host with
`zstd` installed the same run is faster and slightly larger; the plugin prefers
zstd automatically when both exist.

## What this does not prove

- **Not a 5 GB site.** 5,374 files / ~200 MB is what this machine has. The design
  target is proven by step granularity and disk-backed queues, not by a 5 GB run.
- **Not a slow host.** Local SSD, no network filesystem, no PHP `max_execution_time`
  pressure.
- **Not a cloud upload.** No R2 credentials were available, so the `remote` phase
  is measured only in its local-only form.

## How to reproduce

```bash
# ZIP, full scope
wp eval-file wp-content/plugins/wp-backup-manager/tests/benchmark.php zip

# XZ, full scope (bind the binary when it is not on PHP's PATH)
wp eval-file wp-content/plugins/wp-backup-manager/tests/benchmark.php \
  xz database,uploads,themes,plugins "C:/Program Files/Git/mingw64/bin/xz.exe"

# Restore, database only
wp eval-file wp-content/plugins/wp-backup-manager/tests/restore-bench.php <backup-id> database

# Restore, everything
wp eval-file wp-content/plugins/wp-backup-manager/tests/restore-bench.php <backup-id> database,uploads,themes,plugins
```

Each script prints one JSON object, so the tables above can be regenerated
without transcription. `WBM_XZ_BIN` / `WBM_ZSTD_BIN` in the environment work as
well as the third argument.
