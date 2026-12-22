---
title: "Coverage filters remove sectors after the cache, use distance over the ground, and each sensor only obeys its own filter files"
author: Diego
date: 2026-12-22
branch: filtros-distancia-suelo
cost: { minutes: 20, tokens: 248865 }
id: l-737035c9
scope: repo
status: active
replaces: l-aef9c654
src: agent
touches:
  - inc.filtros.php
  - inc.guardar.php
  - inc.auxiliares.php
  - inc.altitudMinima.php
  - inc.paralelo.php
  - tests/verify_fixes.php
  - docs/filters.md
  - docs/berta-web-level-first-plan.md
---

## Decided
- The owner chose: a filter's sectors are removed (not kept), and the primary has its own filters (x.filter does not affect x-psr).
- rho is distance over the ground (WGS84 geodesic from the radar), the same at every level. The first version read it as slant range, like the radar's range; the owner corrected it on 2026-12-22 because the distances in real filters are ground distances. The radar's own range and -m stay slant, as in PREDICT.
- The option is -F/--filter, not -f, because -f already means --force.
- Filters are applied to the single-radar polygons after the cache is read or written, so the cache stays unfiltered and changing a filter does not recompute the radar. berta-web's job fingerprint must therefore include the filter's content and name.
- No command to check or manage filters: berta-web writes the files itself and checks a new one with -l --json on a temporary directory, because that uses the same reader as the calculation.
- The level goes first in a KML document's name only with `--level-first`; without it the names stay exactly as before. Google Earth and KITE cut long names at the end, so with 8 radars the flight level was lost. berta-web turns it on by default for its jobs.
- With that option, multi-radar names drop `Multi N radares:`, and the minimum coverage altitude map is `FL010–400 · altitud mínima ≥1 · <set>` (owner's choice).

## Tried and ruled out
- rho as slant range: measured on barajas at FL400, a 26 NM limit cut at 25.22 NM over the ground and an 85 NM one at 84.71, and a 0-5 NM sector removed nothing.
- Cutting the azimuth intervals before building the outline: it would round theta to the screening's azimuth step.
- Sectors built independently of each other: two adjacent ones approximate the common edge with different chords and leave rings about 10 cm wide. The limits of every sector are now vertices of all of them.
- Arc vertices every 0.25 degrees: nearly double the cost (95 ms against 55 ms per radar and level).

## Watch out
- Output made with a filter before 2026-12-22 is cut slightly too close to the radar, and berta-web jobs made with one must not be reused. Filter files and caches need no change.
- Random points do not find thin leftover rings or errors near a sector's edge. W16 measures ring width (2 x area / perimeter) and samples along the sector sides; its 0-5 NM sector at FL350 tells ground range from slant range.
- The level-first option must reach the `-j` workers, which write the single-radar files; W17 fails with `-j 2` otherwise.
- The minimum altitude map builds its name itself, not through the function that names the other documents.

In the code: inc.filtros.php (recortarConFiltro, leerFiltro, seleccionarFiltros), KML_nombre_documento() in inc.guardar.php, nivelPrimero() in inc.auxiliares.php, altitudMinimaMapa() in inc.altitudMinima.php, argumentosTrabajador() in inc.paralelo.php, check_W15, check_W16 and check_W17 in tests/verify_fixes.php, docs/filters.md, docs/berta-web-level-first-plan.md.
