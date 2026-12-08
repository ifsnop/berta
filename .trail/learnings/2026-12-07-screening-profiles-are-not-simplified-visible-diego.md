---
title: "Screening profiles are not simplified: visible terrain is kept node by node, so AGL can use the screening plus terrain only in shadows"
author: Diego
date: 2026-12-07
branch: review-checker
cost: { minutes: 16, tokens: 253616 }
id: l-f62e9b18
scope: repo
status: active
src: agent
touches:
  - inc.calculos.php
---

## Decided
For AGL coverage, the plan is to use the PREDICT screening as the minimum visible height and to read DTED terrain only inside shadow segments. BERTA will not compute its own line of sight. In visible stretches the screening nodes are the terrain itself, so any AGL height >= 0 is covered there. In shadow stretches the profile is the straight sight line, and the terrain underneath has to come from DTED.

## Tried and ruled out
- The assumption that the screening is a simplified profile with errors of tens of metres. It is wrong. SRS-ALG-LOS 3.4.7 keeps every visible terrain node ("follow terrain") and replaces each shadowed run with the sight line. 3.7 thins only runs at 0 m AMSL (sea) to 0.1°. The "5-40 nodes per radial" in annex A is about mostly-shadowed LMP sectors, not simplification.
- Stacking AMSL levels every 100 ft and sampling terrain underneath. It uses the same screening information but quantises heights to +-100 ft, right at the low AGL heights that matter, and it needs a raster round trip. It can still serve as an independent check.

## Watch out
- Node spacing in visible stretches depends on how the screening was made: ~25 m (aspontes, sesolles: DTED2-like), 100 m (canchoblanco, erillas, paracuellos1, valdespina), ~220-280 m in the older 360-azimuth files (alcolea, barajas, monflorite, paracuellos2, valladolid).
- v2 files have 720 azimuths (0.5°). The azimuth resolution of AGL output is limited by the screening.
- Classifying a segment as shadow by equal elevation angle needs a tolerance. Heights are written with 1 decimal and angles with 6 decimals, so near the radar the angle error is large.

In the code: perfil_cartesiano() in inc.calculos.php builds the per-azimuth profile; docs/SASSC-PREDICT-SRS-ALG-LOS.md 3.4.7 and 3.7.
