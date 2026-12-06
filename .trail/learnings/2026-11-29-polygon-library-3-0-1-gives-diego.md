---
title: Polygon library 3.0.1 gives the same coverages as 2.1.1 and is faster for multi-radar; 3.0 was slower
author: Diego
date: 2026-11-29
branch: review-checker
cost: { minutes: 17, tokens: 20121 }
id: l-19da91a2
scope: repo
status: active
replaces: l-fbe35a4c
src: agent
touches:
  - composer.json
  - composer.lock
  - tests/measurements/multi_levels_sampling.php
---

## Decided
The polygon clipping library went from 2.1.1 to 3.0.1, because the owner wanted its robustness fixes and 3.0.1 also recovers the speed: 3.0 alone was slower here, since it normalizes every operand and BERTA chains hundreds of operations per level; 3.0.1 makes ring splitting linear.

A/B on identical code, empty cache, two rounds each (2.1.1 / 3.0 / 3.0.1):
- 9 radars at FL150 multi: 61.2, 60.3 s / 66.4, 66.4 s / 55.7, 56.0 s
- paracuellos1 FL1-400 mono: 22.6, 22.1 s / 23.5, 23.6 s / 22.6, 22.8 s

## Tried and ruled out
Judging results by summing ring areas (outer minus inner) per KML placemark: it showed the per-level union layers changing by thousands of km² between versions and disagreeing with the sum of their cells. That was the method, not the coverage: versions group the same rings differently into polygons and holes. Point sampling with the even-odd rule (the multi-radar sampling measurement, 20,000 points) gives 0 wrong levels and 0 points in two levels for all three versions. Use sampling, not ring-area sums, to compare multi outputs.

## Watch out
Single checker runs move a few percent; compare versions A/B. The checker gives the same status for every item on 3.0.1 (16 fixed). Neither cache records the library version, so clear cache/ once after an upgrade. The sampling measurement still reads the old cache format (plain polygons); with the signed cache it needs ["poligonos"].

In the code:
- composer.json "ifsnop/martinez-rueda-php": "^3.0"; composer.lock at 3.0.1 (fe392ee)
- BERTA only uses Algorithm::union, intersect, difference, unionMany and Polygon::create, none removed in 3.0
- tests/measurements/multi_levels_sampling.php reads cache/<s>/<s>-FL<fl>.json as plain polygons
