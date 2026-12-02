---
title: Holes that touch their outer ring were turned into filled polygons when writing KML
author: Diego
date: 2026-11-30
branch: review-checker
cost: { minutes: 19, tokens: 640722 }
id: l-4bb8ad53
scope: repo
status: active
src: agent
touches:
  - ISSUES.md
  - docs/predict-screening-geometry.md
  - inc.calculos.php
  - inc.cargarScreening.php
  - inc.multiCalculos.php
  - main.php
  - tests/README.md
  - tests/fix-decisions.json
  - tests/fix-status.md
  - tests/measurements/crossing_parity.php
---

## Decided
Ring nesting for KML is decided with the first vertex of the inner ring that is not on the candidate container's border, because a hole can touch its outer ring at vertices: in a multi-radar union the triple zone is a hole of the level-2 union touching it where the two double cells meet. Using the first vertex put that touching point through point-in-polygon, which answered "outside", so the hole became a second outer polygon and the triple zone showed up as double coverage (7.6% of points for paracuellos1 + alcolea + monflorite at FL150).

## Tried and ruled out
Blaming the polygon library upgrade or the 2026 multi-radar rewrite: the library returns the correct outer ring plus hole (even-odd test excludes every triple point), and the pre-patch code with library 2.1.1 shows the same 1,521 wrong points. Mono outputs were not affected (2,055 rings, 10 radars, FL5-400: no parent changes).

## Watch out
A synthetic test must put the touching vertex where ray casting answers "outside" (the top edge for a +lon ray); one on the bottom edge passes even with the old code.

In the code:
- inc.guardar.php: KML_normalizePolygonsForKML() uses anilloDentroDe() and puntoSobreBorde() (tolerance 1e-10 deg); interiorPoint() removed
- tests/verify_fixes.php: check_X7 (synthetic hole plus the three-radar case at FL100/150/200)
