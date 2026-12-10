---
title: "Multi-radar refinement is slow because every cell is swept against the whole radar; clipping the radar to the cell's box gives the same result 17 times faster"
author: Diego
date: 2026-12-07
branch: review-checker
cost: { minutes: 15, tokens: 141758 }
id: l-69eec9a9
scope: repo
status: active
src: agent
touches:
  - inc.multiCalculos.php
---

## Decided
Measured on FL200 with 30 Spanish peninsula radars (Xeon E-2224, PHP 8.3, no JIT). The current refinement takes 239 s of a 256 s cold run (9,655 boolean operations, 854 zones). Three changes inside the refinement loop give the same zones:
- skip a cell whose bounding box does not touch the radar's (4,126 of 7,251 intersections avoided). The library only checks boxes after normalising and segmenting both operands, so the check has to be done before calling it.
- one combine() sweep per cell feeds both selectIntersect and selectDifference (public API), instead of intersect() plus difference() doing the same sweep twice: 49 s.
- clip the radar polygon to the cell's box, enlarged by 1e-7, with Sutherland–Hodgman before the sweep. Valid because P ∩ S = P ∩ (S ∩ box) and P − S = P − (S ∩ box) when P lies inside the box: 14 s. Zone areas match to 1e-14 deg².
PHP JIT (opcache.enable_cli=1, opcache.jit=tracing) is off on this machine and gives a further 1.5x (9.1 s for the refinement).

## Tried and ruled out
- Computing each radar's "only this radar" part against the union of its overlapping neighbours (unionMany each step): 24 s instead of 4 s.
- Keeping cells as PolySegments between operations: at most 4.7 s to gain, because the combine sweep is 90% of the time.

## Watch out
- In a warm run (multi-radar cache hit, 8 s) 6 s go to unionMany of the cells of each coverage degree in multicobertura(). That union is not cached.
- Memory grows ~85 MB per radar (terrain data kept for every radar): 2.5 GB with 30 radars. This limits -j auto.

In the code: multi_refinamiento() in inc.multiCalculos.php; the per-degree union loop in multicobertura(); vendor/ifsnop/martinez-rueda-php Algorithm::segments/combine/selectIntersect/selectDifference/polygon. The profiling script used was perfil.php (variants A–F), kept outside the repo.
