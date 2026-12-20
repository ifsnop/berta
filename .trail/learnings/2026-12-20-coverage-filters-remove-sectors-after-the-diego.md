---
title: "Coverage filters remove sectors after the cache, use slant range, and each sensor only obeys its own filter files"
author: Diego
date: 2026-12-20
branch: master
cost: { minutes: 42, tokens: 487012 }
id: l-aef9c654
scope: repo
status: active
src: agent
touches:
  - README.md
  - docs/parallel-jobs.md
  - inc.altitudMinima.php
  - inc.paralelo.php
  - main.php
  - tests/fix-status.md
  - tests/verify_fixes.php
  - inc.cargarScreening.php
---

## Decided
- The owner chose: a filter's sectors are removed (not kept), rho is slant range because that is what the radar measures and how BERTA treats its range, and the primary has its own filters (x.filter does not affect x-psr).
- The option is -F/--filter, not -f, because -f already means --force.
- Filters are applied to the single-radar polygons after the cache is read or written, so the cache stays unfiltered and changing a filter does not recompute the radar. berta-web's job fingerprint must therefore include the filter's content and name.
- No command to check or manage filters: berta-web writes the files itself and checks a new one with -l --json on a temporary directory, because that uses the same reader as the calculation.

## Tried and ruled out
- Cutting the azimuth intervals before building the outline: it would round theta to the screening's azimuth step.
- Sectors built independently of each other: two adjacent ones approximate the common edge with different chords and leave rings about 10 cm wide. The limits of every sector are now vertices of all of them.
- Arc vertices every 0.25 degrees: nearly double the cost (95 ms against 55 ms per radar and level) because the polygon library's time grows with the vertices.

## Watch out
- Random points do not find thin leftover rings or errors near a sector's edge. W16 measures ring width (2 x area / perimeter) and samples along the sector sides.

In the code: inc.filtros.php (recortarConFiltro, leerFiltro, seleccionarFiltros), cabeceraScreening() in inc.cargarScreening.php, argumentosTrabajador() in inc.paralelo.php, check_W15 and check_W16 in tests/verify_fixes.php, docs/filters.md.
