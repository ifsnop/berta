---
title: Polygon library 3.0.1 gives the same coverages as 2.1.1 and is faster for multi-radar; 3.0 was slower
author: Diego
date: 2026-11-29
branch: review-checker
cost: { minutes: 2, tokens: 9298 }
id: l-1b522ee5
scope: repo
status: active
replaces: l-19da91a2
src: agent
touches:
  - tests/measurements/multi_levels_sampling.php
  - composer.lock
  - composer.json
---

## Decided
The polygon clipping library went from 2.1.1 to 3.0.1, because the owner wanted its robustness fixes and 3.0.1 also recovers the speed: 3.0 alone was slower here, since it normalizes every operand and BERTA chains hundreds of operations per level; 3.0.1 makes ring splitting linear. A/B, identical code, empty cache (2.1.1 / 3.0 / 3.0.1): 9 radars FL150 multi 60-61 s / 66 s / 56 s; paracuellos1 FL1-400 22-23 s in all three.

## Tried and ruled out
Comparing multi outputs by summing ring areas (outer minus inner) per placemark: it showed thousands of km² of change in the per-level unions, but versions only group the same rings differently into polygons and holes. Point sampling with the even-odd rule gives 0 wrong levels for all three versions. Compare multi outputs by sampling.

## Watch out
Single checker runs move a few percent; compare versions A/B. Neither cache records the library version, so clear cache/ once after an upgrade.

In the code:
- composer.lock at ifsnop/martinez-rueda-php 3.0.1 (fe392ee), composer.json "^3.0"
- tests/measurements/multi_levels_sampling.php (CONO=1 for runs with -c)
