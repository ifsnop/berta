---
title: "BERTA's AGL matches PREDICT's minimum AGL height map to a few metres once PREDICT's grid is fine enough"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 2, tokens: 11685 }
id: l-ef0de1b3
scope: repo
status: active
src: agent
touches:
  - inc.agl.php
---

## Decided
- PREDICT's "2.5D" minimum AGL height export uses 20 colours: 00ff00 → cyan → blue → d700ff, then ff0000. They are 500 ft (152.4 m) bands from 0 to 10,000 ft, whatever the vertical step of the calculation. Black means invisible, above 10,000 ft, or slightly negative AGL (visible terrain, or the chord between widely spaced sea nodes dipping below sea level). Those black points are covered at any h ≥ 0.
- On a fine grid (sesolles-AGL-zoom.tiff, 64 m pixels, about 25 km around the radar on Montseny) BERTA's gap V − T falls in PREDICT's band at 96.4% of 467k land samples, and always within ±1 band. The band boundaries fit 2-4 m from nominal. Of the mismatches, 80% are within 10 m of a boundary. The cyan dome around the radar is the screening's minimum elevation ray, and BERTA reproduces it.
- The coarse export (CRSA at level-0 resolution, 1153 m pixels) cannot check land AGL finely: each cell keeps the maximum minimum visible height over 900 m, and in mountains PREDICT spans a median of 2 bands per 3x3 pixels. Land 60-65% same band, sea 92%.

## Tried and ruled out
- On the coarse map, cell terrain from DTED0, or the cell's mean or minimum terrain: no better than DTED2 at the cell centre.
- A single-level "500ft-AGL" export (sesolles_500ft-AGL.tiff) was not AGL: it matched BERTA's AMSL FL005 (IoU 99.7%) and covered no terrain above about 150 m.

## Watch out
- To validate AGL, use a fine CRSA over a small area with pixels close to the cell size; the coarse 2.5D map only confirms the sea geometry.

In the code: inc.agl.php (perfil_agl gives V − T along each radial, the value compared with PREDICT's bands).
