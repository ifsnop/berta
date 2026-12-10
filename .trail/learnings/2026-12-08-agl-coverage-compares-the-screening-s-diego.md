---
title: "AGL coverage compares the screening's sight line with PREDICT's terrain at every grid crossing, built once per radar"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 26, tokens: 154603 }
id: l-7177d9a8
scope: repo
status: active
src: agent
touches:
  - tests/measurements/dted_vs_screening.php
  - inc.agl.php
  - tests/measurements/agl_vs_amsl.php
  - inc.calculos.php
  - main.php
---

## Decided
- A target at h metres AGL is covered where the gap V − T between the screening's minimum visible height and the terrain is at most h, within slant range and outside the cone. Both are checked per point, because the target altitude T + h changes along the radial.
- The points are the screening nodes plus every crossing of the radial with the nominal DTED2 post lines. T is read from the DTED there, with PREDICT's half-post reading. Visible nodes are not treated specially: there the DTED matches the screening to 0.03 m, and reading it also makes obstacle nodes count from the ground.
- V is taken on the chord of each profile segment, as calcula_cruces() does. Over a 20 km shadow, interpolating linearly in height would be about 6 m off.
- The terrain profile does not depend on the level. It is built once per radar (about 20 s cold, 16.5 M points, packed as float32). Each level then takes 0.5-1.5 s, because blocks of 256 points whose smallest gap exceeds h are skipped, with only their end points evaluated so the edges stay exact.

## Tried and ruled out
- Reading DTED only in "shadow" segments: shadows are 98-99% of every radial (terrain stops being visible after a few tens of km), so nothing is saved.
- A global terrain ceiling to skip far shadows: only 37-63% of the shadow length has a sight line under 3500 m.
- Asking the DTED for 90-radial sectors at once, sorted by tile or not: no faster. Calling Tile::elevation() directly with the current tile: slower, because sea points fall back one by one.
- Fewer than about 20 open tiles: a radial crosses 8-15 tiles across the three levels, and with 12 tiles the cache thrashes and the build takes twice as long.

## Watch out
- Beyond the screening's last node AGL coverage stops, while AMSL continues with create_muro().
- tests/measurements/agl_vs_amsl.php is the oracle: at any point, AGL at h must equal AMSL at T + h. It checks the logic, not PREDICT; that needs the AGL GeoTIFFs.

In the code: inc.agl.php (perfil_agl, intervalos_agl, calculosAGL; BERTA_AGL_BLOQUE, maxOpenTiles 24 in dted_predict); tests/measurements/agl_vs_amsl.php.
