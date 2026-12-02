---
title: "PREDICT screening nodes are an already shaded profile, and each azimuth uses its own WGS84 radius"
author: Diego
date: 2026-11-30
branch: review-checker
cost: { minutes: 38, tokens: 1347941 }
id: l-2d899921
scope: repo
status: active
src: agent
touches:
  - inc.cargarScreening.php
  - spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr
  - tests/measurements/multi_levels_sampling.php
  - composer.json
  - composer.lock
  - tests/fix-status.md
  - docs/predict-screening-geometry.md
  - ISSUES.md
  - inc.calculos.php
  - tests/verify_fixes.php
---

## Decided
A screening node is a node of PREDICT's minimum visible height profile, already shaded and limited by the sensor, so BERTA uses the nodes as given and never applies a staircase floor; the staircase option was removed, because on sesolles it would drop 19,419 real nodes. Each azimuth is computed on a sphere of radius k times the WGS84 directional radius at the radar latitude, and points are placed with the WGS84 direct geodesic problem, because that is how PREDICT writes its central angles (SRS 3.2.2); the WGS84 option was removed too. Heights are EGM96, the same mean-sea-level reference as flight levels, so nothing is converted.

## Tried and ruled out
Checking the radius by profile monotonicity: every candidate radius gives similar small drops, caused by PREDICT converting each node to EGM96 with its local geoid undulation. What settles it is the range wall: the slant distance from the radar to the foot of each azimuth's final wall must be 463,000 m (250 NM, slant). The spread is 1,823 m with 6,371 km and 2.9 m RMS with k·R_dir, once PREDICT's range polygon (a vertex every 2.9 degrees of elevation) is fitted. A horizontal-range reading fits worse (~740 m).

## Watch out
Fixing only the radius or only the WGS84 placement is worse than fixing neither: the two old errors cancel on the axes and add up on diagonals (up to 1.2 km if only one is fixed). In the profile code, do not name the k factor $k: the r2/min2 loop reuses $k as a counter, and it turned the radius into 10^9 m from the second azimuth on. In v2 headers, match keys at the start of the line: "CentralAngle k_factor" also contains k_factor.

In the code:
- inc.calculos.php: radioDireccionalWGS84(), perfil_cartesiano() stores 'Rk' per azimuth, calcula_cruces(), calculaAnguloMaximaCobertura($radar, $flm, $Rk), create_muro(..., $Rk), destino() = Vincenty
- inc.cargarScreening.php: v2 header must be CentralAngle k_factor and HeightReference EGM96 (M7)
- docs/predict-screening-geometry.md: formulas, evidence and test vectors for other implementations (MATLAB)
- tests/verify_fixes.php check_P2 compares sesolles FL300 vertices with the PREDICT model
