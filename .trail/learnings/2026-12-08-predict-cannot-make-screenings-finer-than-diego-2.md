---
title: "PREDICT cannot make screenings finer than 0.5° in azimuth, and its GeoTIFF exports use that same azimuth step"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 1, tokens: 8249 }
id: l-ba776ff9
scope: repo
status: active
replaces: l-8788932f
src: agent
touches:
  - inc.calculos.php
  - tests/predict_geotiff_compare.php
  - tests/predict/cases.json
  - tests/verify_fixes.php
---

## Decided
The owner confirmed that PREDICT's finest polar step is 0.5°, which gives 720 radials. The v2 screenings already have 720. Any coverage built from the screening, AMSL or AGL, has 0.5° azimuth resolution: about 0.8 km wide at 50 NM and 1.6 km at 100 NM. PREDICT's GeoTIFF export is built with the same azimuth step as the screening (1° or 0.5°), so comparing BERTA's KML with the GeoTIFF does not show any error from the azimuth bins.

## Tried and ruled out
- Asking PREDICT for more azimuths (for example 0.1°): not possible.
- Splitting the validation into cells on a radial and cells between radials, assuming PREDICT's GeoTIFF came from dense radials. Not needed, because both use the same radials.
- Sampling terrain on extra radials inside a 0.5° wedge while keeping the central radial's minimum visible height. It mixes two different profiles and creates false shadows or false coverage.

## Watch out
- The AGL GeoTIFF the owner generates is checked with the same KML-vs-GeoTIFF pixel comparison already used for EGM96 levels. The only difference is that the reference height is above ground.
- The older screenings have 360 radials (1°). Regenerate them at 0.5° before using them for AGL.

In the code: poligonos_desde_intervalos() in inc.calculos.php (wedge per azimuth); tests/predict_geotiff_compare.php and tests/predict/cases.json (GeoTIFF comparison, check R1 in tests/verify_fixes.php).
