---
title: "Compressing the coverage caches with gzip level 1 costs under 1% of a run and shrinks them 3x; most of the old cache folder is unreadable leftovers"
author: Diego
date: 2026-12-20
branch: master
cost: { minutes: 13, tokens: 388783 }
id: l-d7bf6625
scope: repo
status: active
src: agent
touches:
  - README.md
  - docs/parallel-jobs.md
  - inc.paralelo.php
  - main.php
  - tests/fix-status.md
  - tests/verify_fixes.php
  - inc.multiCalculos.php
---

## Tried and ruled out
- Measured on 2026-12-20 (owner asked to study compressing the caches; not decided or implemented yet). This PHP has only zlib: no zstd, lz4 or brotli extensions, so gzencode/gzdecode is the practical choice.
- Real cache files: single-radar JSON gzip-1 to 43 % (2.3x), multi-radar serialize gzip-1 to 22 % (4.5x). Level 6/9 saves only 3 more points and compresses 3-9x slower. Decompression (200-280 MB/s) is 4-5x faster than json_decode (54 MB/s) or unserialize (29 MB/s) already are.
- 8 radars, -2 -s 10,400,10, empty cache: 42 MB of cache, about +0.3 s cold (0.4 %) and +0.2 s warm (0.8 %) estimated from throughput. Whole-run timings vary up to 7 s between identical runs, so they cannot show the cost. Output identical.
- A custom binary format instead of JSON/serialize: not worth the code for the remaining <1 %.

## Watch out
- Of the owner's 661 MB cache, 133 MB were 4,825 single-radar files without the fingerprint in the name (never read since the web-support change); only 16 were current. Multi-radar .ser names are hashes, so stale ones cannot be told apart: deleting cache/ when changing format is the simple cleanup.

In the code: single-radar cache read/write around json_decode/escribirAtomico in main.php; multi_refinamiento() in inc.multiCalculos.php. Benchmark script was a throwaway in the session scratchpad.
