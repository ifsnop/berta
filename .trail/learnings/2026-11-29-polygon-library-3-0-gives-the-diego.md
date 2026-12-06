---
title: Polygon library 3.0 gives the same coverages as 2.1.1 but runs 7 to 9 percent slower here
author: Diego
date: 2026-11-29
branch: review-checker
cost: { minutes: 16, tokens: 32209 }
id: l-fbe35a4c
scope: repo
status: active
src: agent
touches:
  - composer.json
  - composer.lock
---

## Decided
The polygon clipping library was raised from 2.1.1 to 3.0 at the owner's request, who expected notable speed and robustness gains. Measured on BERTA it is slower, because 3.0 normalizes every operand before each boolean operation and BERTA chains hundreds of them per level.

## Tried and ruled out
Trusting one checker run: the timings move a few percent between runs, so the versions were compared A/B on identical code, empty cache, two rounds each. 9 radars at FL150 multi: 60.1/60.5 s with 2.1.1 vs 65.3/66.3 s with 3.0. paracuellos1 FL1-400: 21.9/22.5 s vs 24.0/23.6 s.

## Watch out
Results barely change: the checker gives the same status for every item (16 fixed), the 503 per-group multi layers are identical, and only the four per-level union layers 3-6 change area, by at most 42 km² of 64,500 (0.07%). In both versions the per-level union areas differ from the sum of their cells by thousands of km² (levels 1-7, only level 8 matches); that predates 3.0 and was not investigated. Neither cache records the library version, so results computed with 2.1.1 stay valid in cache/ after the upgrade: clear cache/ once.

In the code:
- composer.json "ifsnop/martinez-rueda-php": "^3.0"; composer.lock at 3.0 (885b75e)
- BERTA only uses Algorithm::union, intersect, difference, unionMany and Polygon::create, none removed in 3.0
- 3.0 accepts precision: 0.0 to skip input normalization (the 2.x behaviour), not tried here
