---
title: "PREDICT cannot make screenings finer than 0.5° in azimuth, so 720 radials is the limit"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 1, tokens: 2792 }
id: l-8788932f
scope: repo
status: active
src: agent
touches:
  - inc.calculos.php
---

## Decided
The owner confirmed that PREDICT's finest polar step is 0.5°, which gives 720 radials. The v2 screenings already have 720, so a denser screening cannot be requested. Any coverage built from the screening, AMSL or AGL, has 0.5° azimuth resolution. That is about 0.8 km wide at 50 NM and 1.6 km at 100 NM.

## Tried and ruled out
- Asking PREDICT for more azimuths (for example 0.1°) to sharpen AGL coverage in mountains: not possible.
- Sampling terrain on extra radials inside a 0.5° wedge while keeping the central radial's minimum visible height. It mixes two different profiles and creates false shadows or false coverage.

## Watch out
- PREDICT's grid GeoTIFF traces radials to every cell, so it does not have this limit. When validating, report cells crossed by a screening radial (same profile, so differences are BERTA errors) separately from cells between radials (the cost of the 0.5° wedge).
- If the wedge turns out to be too coarse, the fallback is BERTA's own line of sight from DTED, only for the radials in between, checked against the 720 screening radials.
- The older screenings have 360 radials (1°). Regenerate them at 0.5° before using them for AGL.

In the code: poligonos_desde_intervalos() in inc.calculos.php gives each azimuth j the wedge [j·step − step/2, j·step + step/2].
