---
title: "The checker's coverage sampling skips points within 10 m of a sector edge, and timing checks are not judged when the machine is loaded"
author: Diego
date: 2026-12-09
branch: review-checker
cost: { minutes: 47, tokens: 701288 }
id: l-cdd1f7d0
scope: repo
status: active
src: agent
touches:
  - tests/fix-status.md
  - inc.calculos.php
  - docs/kite-screening/PLAN.md
  - docs/kite-screening/make_golden.php
  - docs/kite-screening/sesolles-golden.json
  - spain.tsk/radar_data.rbk/paracuellos1.rdb
  - spain.tsk/radar_data.rbk/paracuellos1_EGM96_k.scr
  - tests/README.md
  - tests/predict/berta_agl_bandas.php
---

## Decided
- E3 found 1 wrong point in 25,000 after paracuellos1 moved to its EGM96_k screening. It was a drawing tolerance, not a coverage error: the point was 1.98 m inside its azimuth sector, 23.7 km from the radar, and the polygon's radial side, a straight line in lat/lon between points at most 10 NM apart, is 2.78 m off the true geodesic there. The worst case over 250 NM is 7.2 m. So the sampling in E3 and E6 does not judge points within 10 m of a sector boundary or an interval end, and reports how many it skipped (about 6%: sectors are only ~440 m wide at 50 km). A 20 m error like E3's original bug is still caught.
- Timing checks (S2, S4, X6) look at the one-minute load average before measuring. Above 75% of the cores (BERTA_CHECK_MAX_LOAD overrides the limit), a time over target leaves the item FIXED with "timing not judged (load X on N cores)". The owner asked for this because shared-machine load made S4 nearly fail (6.7 s against a 6.8 s limit).
- E8 needed no change: it derives the expected cone radius from the screening's antenna altitude. The 2219 → 2220 m change came from the new paracuellos1 screening.

## Watch out
- The checker's reference ref_cruces still picks "the root closest to [0, 1]" for a single crossing, the rule BERTA dropped because it fails on sea nodes at FL000. No current check samples FL000, so it does not show.

In the code: tests/verify_fixes.php (BORDE_TOLERANCIA_M and mismatch_below; carga_alta and res_tiempo).
