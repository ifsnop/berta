---
title: "Web interface support: cache files carry the fingerprint in their name, and a relative screening path is looked up next to the .rdb first"
author: Diego
date: 2026-12-15
branch: web-support
cost: { minutes: 21, tokens: 287314 }
id: l-afd6c035
scope: repo
status: active
src: agent
touches:
  - inc.auxiliares.php
  - inc.cargarCoordenadas.php
  - inc.multiCalculos.php
  - inc.cargarScreening.php
  - inc.paralelo.php
  - tests/verify_fixes.php
---

## Decided
- berta-web (separate repo, BERTA as a git submodule) runs BERTA as a program. It needs: `--progress` (the
  process the user starts relays the -j markers on its own stdout, plus a first `BERTA-NIVELES <levels> <processes>`),
  `-l --json`, `--cache-dir`, and `-k F --rdb-dir DIR --json`.
- The single-radar cache file name now ends in the first 8 characters of its fingerprint. A web project can
  redefine a SASSC sensor under the same name (other range or screening). With the old name, both definitions
  shared one file and each run recomputed the other's levels. Correctness was never at risk (the fingerprint is
  checked on read), only cold-run time.
- A relative `screening:` path is looked up next to the .rdb (link dir, then real dir), then from the current
  directory (the old behaviour, SASSC .rdb files say ./spain.tsk/...), then by file name next to the .rdb. So a
  job can symlink SASSC .rdb files or copy project ones and run BERTA from its own directory.
- `-k` now validates the whole screening with cargarDatosTerreno() before writing anything.

## Watch out
- `-2` does not turn off single-radar output: mode monoradar defaults to true and nothing clears it. The web
  plan's -1 checkbox only filters the download for now; the owner has not decided whether to change BERTA.
- Old cache files without the fingerprint are never read again; they can be deleted.
- The multi-radar cache path was hardcoded to "cache/multi" relative to the current directory; it now follows
  directorioCache().

In the code: directorioCache(), ficheroCacheMono(), resolverScreening() in inc.auxiliares.php;
listaSensoresJson() in inc.cargarCoordenadas.php; crearRdbFromScreeningV2() in inc.cargarScreening.php;
ProgresoNiveles in inc.paralelo.php; checker items W1–W5 in tests/verify_fixes.php.
