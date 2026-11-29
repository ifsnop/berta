---
title: "Single-radar cache is checked by a fingerprint of its inputs, not by file dates"
author: Diego
date: 2026-11-28
standing: true
id: l-ee3fbb2d
scope: repo
status: active
src: init-sessions
touches:
  - inc.auxiliares.php
  - main.php
---

## Decided
- The cache counted as valid whenever it was newer than the radar file. Editing the screening file was ignored, and runs with and without the cone shared one cache file.
- In the code: Each cache file stores {firma, poligonos}. firmaCacheMono() in inc.auxiliares.php hashes the .rdb and .scr contents, the cone flag and BERTA_VERSION_CACHE. Files are named <sensor>-FL<n>-cono.json when -c is used. Bump BERTA_VERSION_CACHE in main.php whenever the calculation changes.

_From past Claude sessions here, Nov 24._
