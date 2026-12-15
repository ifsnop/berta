---
title: "Web interface support: cache files carry the fingerprint in their name, a relative screening path is looked up next to the .rdb first, and -2 alone writes no s…"
author: Diego
date: 2026-12-15
branch: web-support
cost: { minutes: 4, tokens: 29215 }
id: l-b80c4660
scope: repo
status: active
replaces: l-afd6c035
src: agent
touches:
  - README.md
  - docs/parallel-jobs.md
  - inc.auxiliares.php
  - inc.cargarCoordenadas.php
  - inc.cargarScreening.php
  - inc.multiCalculos.php
  - inc.paralelo.php
  - main.php
  - tests/measurements/multi_levels_sampling.php
  - tests/measurements/multi_refinement_speed.php
---

## Decided
- berta-web (separate repo, BERTA as a git submodule) runs BERTA as a program, using `--progress`, `-l --json`,
  `--cache-dir` and `-k F --rdb-dir DIR --json`.
- The single-radar cache file name ends in the first 8 characters of its fingerprint, so a project's redefinition
  of a SASSC sensor under the same name keeps its own cache instead of making both recompute on every switch.
- A relative `screening:` path is looked up next to the .rdb (link dir, then real dir), then from the current
  directory (old behaviour), then by file name next to the .rdb, so jobs can symlink or copy .rdb files.
- The owner decided that `-2` without `-1` writes no single-radar output: no MONO/ files, no monoradar folder in
  the multi-radar KML, and with --min-altitude only the per-set map. The coverages are still computed (they feed
  the multi-radar). Without `-2`, single-radar stays the default.

## Watch out
- Old cache files without the fingerprint are never read again; they can be deleted.
- Tests that read MONO/ files after a `-2` run must pass `-1` too (O9 does).

In the code: directorioCache(), ficheroCacheMono(), resolverScreening() in inc.auxiliares.php; $monoPedida in
programaPrincipal() (main.php); checker items W1–W6 in tests/verify_fixes.php.
