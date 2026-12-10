---
title: "The checker's coverage sampling skips points within 10 m of a sector edge, and timing checks are not judged when the machine is loaded"
author: Diego
date: 2026-12-10
branch: review-checker
cost: { minutes: 3, tokens: 504627 }
id: l-d093f97e
scope: repo
status: active
replaces: l-cdd1f7d0
src: agent
touches:
  - tests/README.md
  - tests/fix-status.md
  - tests/verify_fixes.php
---

## Decided
- E3 found 1 wrong point in 25,000 after paracuellos1 moved to its EGM96_k screening. It was a drawing tolerance, not a coverage error: the point was 1.98 m inside its azimuth sector, and the polygon's radial side (straight in lat/lon between points at most 10 NM apart) is 2.78 m off the geodesic there; 7.2 m at worst over 250 NM. So E3 and E6 do not judge samples within 10 m of a sector boundary or an interval end, and report how many they skip (about 6%). A 20 m error like E3's original bug is still caught.
- Timing checks (S2, S4, X6) read the one-minute load before measuring. Above 75% of the cores (BERTA_CHECK_MAX_LOAD) a time over target leaves the item FIXED with "timing not judged". Asked by the owner: shared-machine load made S4 nearly fail.
- E8 needed no change: it derives the cone radius from the screening's antenna altitude.
- The checker's own reference (ref_cruces) now uses BERTA's entering/leaving root rule for a single crossing. With "the root closest to [0, 1]" the reference itself was wrong at FL000: 34 of 720 azimuths in aspontes and 64 in sesolles, up to 52 km of covered length. Now it matches BERTA exactly there.

In the code: tests/verify_fixes.php (BORDE_TOLERANCIA_M, mismatch_below, carga_alta, res_tiempo, ref_cruces).
