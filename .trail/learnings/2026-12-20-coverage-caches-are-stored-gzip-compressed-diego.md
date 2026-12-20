---
title: "Coverage caches are stored gzip-compressed at level 1: 3x smaller for under 1% of a run"
author: Diego
date: 2026-12-20
branch: cache-gzip
cost: { minutes: 7, tokens: 37632 }
id: l-adcba234
scope: repo
status: active
replaces: l-d7bf6625
src: agent
touches:
  - README.md
  - docs/multiradar-refinement.md
  - inc.auxiliares.php
  - inc.multiCalculos.php
  - main.php
  - tests/fix-status.md
  - tests/measurements/multi_levels_sampling.php
  - tests/measurements/multi_refinement_speed.php
  - tests/verify_fixes.php
---

## Decided
- The owner chose gzip level 1 for both caches (single-radar JSON and multi-radar serialize), and deleted the old cache folder. Old uncompressed files are never read again.
- Level 1 because higher levels save only ~3 points more and compress 3-9x slower. This PHP has only zlib (no zstd, lz4 or brotli extensions).
- A cache file that cannot be decompressed or decoded is treated as missing: recomputed and rewritten, never an error.

## Tried and ruled out
- Measured (2026-12-20) on real files: single-radar JSON to 43 % (2.3x), multi-radar serialize to 22 % (4.5x). Decompression (200-280 MB/s) is 4-5x faster than json_decode/unserialize. 8 radars, -2 -s 10,400,10: 13 MB instead of 43 MB, about +0.3 s cold and +0.2 s warm, below run-to-run variation (up to 7 s). Output identical.
- A custom binary format instead of JSON/serialize: not worth the code for the remaining <1 %.

## Watch out
- Anything that reads cache files directly (checker items, tests/measurements scripts) must gzdecode them; O11 broke silently on that until fixed.
- Of the owner's 661 MB cache, 133 MB were single-radar files without the fingerprint in the name, unread since the web-support change. Multi-radar names are hashes, so stale ones cannot be told apart: clearing the folder on a format change is the simple cleanup.

In the code: escribirCache(), leerCache(), BERTA_CACHE_GZIP_NIVEL and ficheroCacheMono() in inc.auxiliares.php; the cache read/write in main.php; multi_refinamiento() in inc.multiCalculos.php; check_O14 in tests/verify_fixes.php.
