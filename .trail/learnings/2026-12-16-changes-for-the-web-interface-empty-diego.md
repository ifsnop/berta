---
title: "Changes for the web interface: empty radar directories list nothing, single-radar layout is a switch, and a sensor's own .rdb wins over another file's primary"
author: Diego
date: 2026-12-16
branch: log-niveles
cost: { minutes: 8, tokens: 90449 }
id: l-62e3e8ba
scope: repo
status: active
src: agent
touches:
  - docs/parallel-jobs.md
  - inc.altitudMinima.php
  - inc.auxiliares.php
  - inc.cargarScreening.php
  - inc.multiCalculos.php
  - main.php
  - tests/fix-status.md
  - tests/verify_fixes.php
  - inc.cargarCoordenadas.php
  - inc.paralelo.php
---

## Decided
- Carried out the four items berta-web asked for (plan written from the berta-web session, now deleted, checker items W7–W10).
- A radar directory with no .rdb is not an error for -l (`[]` with --json, one "no radars" line without). In a calculation the requested sensor then does not exist, so it fails with E> and exit 255 like an unknown radar. The leftover die() calls on the dead recording_details.par path now log E> and exit -1 too.
- `--mono-layout level|sensor|both` (default both) picks MONO/<level>/, MONO/<sensor>/ or both. It is passed to the -j processes and accepted, without effect, with -2 alone.
- With `level` there is no per-radar folder, so the per-radar minimum-altitude map goes straight into MONO/ (its name already carries the radar) and its working files into MONO/.altitud-minima-<radar>/, removed at the end.
- When two .rdb give the same sensor name (x.rdb with a primary gives x-psr, as does x-psr.rdb), the .rdb named like the sensor wins, with an N> naming both. The find output is sorted, so even an unresolved tie no longer depends on directory order.

## Watch out
- With -j the duplicate-name N> appears once per process (coordinator plus each worker): each one loads the radar list.
- W10 passes on the old code only by finding no N>: the old pick happened to be right in those cases, so do not drop the warning check.

In the code: getRadars() and fusionarSensores() in inc.cargarCoordenadas.php; rutasMono() and the -l block in main.php; altitudMinimaDirectoriosMono() in inc.altitudMinima.php; BERTA_MONO_ORGANIZACIONES in inc.auxiliares.php; argumentosTrabajador in inc.paralelo.php; check_W7..W10 in tests/verify_fixes.php.
