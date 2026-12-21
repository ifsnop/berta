---
title: "Coverage filters remove sectors after the cache, use slant range, and each sensor only obeys its own filter files"
author: Diego
date: 2026-12-20
branch: master
cost: { minutes: 84, tokens: 1340022 }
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
  - docs/berta-web-filters-plan.md
  - docs/filters.md
---

## Decided
- The owner chose: a filter's sectors are removed (not kept), rho is slant range because that is what the radar measures and how BERTA treats its range, and the primary has its own filters (x.filter does not affect x-psr).
- The option is -F/--filter, not -f, because -f already means --force.
- Filters are applied to the single-radar polygons after the cache is read or written, so the cache stays unfiltered and changing a filter does not recompute the radar. berta-web's job fingerprint must therefore include the filter's content and name.
- No command to check or manage filters: berta-web writes the files itself and checks a new one with -l --json on a temporary directory, because that uses the same reader as the calculation.
- The level goes first in a KML document's name only with `--level-first`; without it the names stay exactly as
  before (`barajas · FL100 · cono`, `Multi 8 radares: <set> · FL000 · ...`). The owner asked for an option, and
  berta-web turns it on by default for its jobs.
- Reason: Google Earth and KITE cut long names at the end, so with 8 radars the flight level, the only part that
  tells the layers apart, was lost.
- With the option, multi-radar names drop `Multi N radares:` (the set already names the folder and the description
  lists the radars), and the minimum coverage altitude map is `FL010–400 · altitud mínima ≥1 · <set>` (owner's
  choice: sweep, then what it is, then the set).

## Tried and ruled out
- Cutting the azimuth intervals before building the outline: it would round theta to the screening's azimuth step.
- Sectors built independently of each other: two adjacent ones approximate the common edge with different chords and leave rings about 10 cm wide. The limits of every sector are now vertices of all of them.
- Arc vertices every 0.25 degrees: nearly double the cost (95 ms against 55 ms per radar and level) because the polygon library's time grows with the vertices.

## Watch out
- Random points do not find thin leftover rings or errors near a sector's edge. W16 measures ring width (2 x area / perimeter) and samples along the sector sides.

In the code: inc.filtros.php (recortarConFiltro, leerFiltro, seleccionarFiltros), cabeceraScreening() in inc.cargarScreening.php, argumentosTrabajador() in inc.paralelo.php, check_W15 and check_W16 in tests/verify_fixes.php, docs/filters.md.
- The option must reach the `-j` workers, which write the single-radar files; W17 fails with `-j 2` otherwise.
- The minimum altitude map builds its name itself, not through `KML_nombre_documento()`, because its default order
  ("<set> · altitud mínima · FL010–400") puts the sweep after the label.

In the code: `KML_nombre_documento()` in inc.guardar.php, `nivelPrimero()` in inc.auxiliares.php,
`altitudMinimaMapa()` in inc.altitudMinima.php, `argumentosTrabajador()` in inc.paralelo.php, check_W17 in
tests/verify_fixes.php, docs/berta-web-level-first-plan.md.
