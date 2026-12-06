---
title: "At sea level, a segment's crossing must be chosen by the sign change, not by the root closest to the segment"
author: Diego
date: 2026-12-06
branch: review-checker
cost: { minutes: 5, tokens: 39914 }
id: l-dfc964dd
scope: repo
status: active
replaces: l-4cf9a220
src: agent
touches:
  - main.php
  - tests/README.md
  - inc.calculos.php
  - tests/predict/cases.json
  - tests/predict_geotiff_compare.php
  - tests/verify_fixes.php
---

## Decided
- At FL000 the sea nodes (height 0) sit exactly on the flight-level circle, and r² − W² comes out as +1 ulp, 0 or −1 ulp at random. For a segment going from outside to inside, both roots then fell within [0,1]. Picking "the root closest to [0,1]" sometimes chose the far end, which left a whole segment (about 11 km) uncovered in that 0.5° azimuth: radial gaps against PREDICT.
- f(t) is a convex parabola, so a segment entering the circle crosses at the smaller root and one leaving it at the larger root. Each point's side is still worked out once.
- aspontes has PREDICT regression cases at 0, 3 and 5 ft. Only the 0 ft case catches this bug (old code: IoU 0.930). The 3 and 5 ft cases use "height_ft" and tests/predict/berta_altura.php, because main.php -s only takes whole flight levels.

## Watch out
- At all three heights PREDICT reaches further at the sea edge, as if the target were about 0.9 m higher (0.8/0.9/1.0 m at 0/3/5 ft). A higher radar, another k-factor, fixed-size cells and a geoid/ellipsoid mix were each ruled out by the numbers. It is unexplained and accepted in the thresholds. Do not change BERTA to match it, and do not tighten the thresholds to chase it. Details are in tests/README.md, "aspontes a 0, 3 y 5 ft".
- Compare PREDICT exports with the spain.tsk (EGM96) screening. The ../radar_db 2011 screening gives IoU 84 % for aspontes FL000.

In the code: cruces_segmento in inc.calculos.php; tests/predict/cases.json, tests/predict/berta_altura.php, gt_berta_kml_altura in tests/predict_geotiff_compare.php, check_R1 in tests/verify_fixes.php.
