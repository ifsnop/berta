---
title: "Minimum coverage altitude maps are built by subtracting the levels below, with tiny slivers kept"
author: Diego
date: 2026-12-02
branch: review-checker
cost: { minutes: 48, tokens: 190777 }
id: l-52b0507f
scope: repo
status: active
src: agent
touches:
  - main.php
  - todo.md
  - inc.guardar.php
  - tests/fix-status.md
  - inc.leyenda.php
  - inc.altitudMinima.php
---

## Decided
- Each band is that level's coverage minus the union of all lower levels, so bands never overlap and their union is the whole coverage. It uses exact polygon operations, not a raster. Checked with 20,000 random points against the per-level mono KMLs: 0 mismatches, and the areas add up to 1e-8.
- Accumulating levels is sequential, so each level (or each -j process) saves its coverage as a serialized polygon in a hidden work folder inside the output. One final pass builds the map. The main process empties that folder before the run, because workers may hold a single level and must never clear it.
- When fewer than 2 radars reach a level there is no multi calculation, but with K = 1 that one radar's coverage still counts. Otherwise those points would land in a higher band.
- Slivers under 0.01 km² (83 of 1,240 pieces with 10 radars, mostly below FL050) are kept: filtering them would leave false gaps.

## Watch out
- The colour ramp is linear from the lowest to the highest level of the sweep. Most of the area is covered below FL200, so low levels look alike. A non-linear ramp is pending in todo.md.
- The final pass costs about 0.6 s per level with 10 radars (25 s for 40 levels) and does not run in parallel.

In the code: inc.altitudMinima.php, the at-least-K output of multicobertura, the --altitud-minima handling in main.php, checker item O9.
