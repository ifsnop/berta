---
title: "AGL runs reuse the flight-level pipeline through a process-wide level mode, and refuse to run without DTED under the radar"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 10, tokens: 287850 }
id: l-f4a450b8
scope: repo
status: active
src: agent
touches:
  - inc.agl.php
  - tests/measurements/agl_vs_amsl.php
  - README.md
  - main.php
  - inc.auxiliares.php
  - inc.paralelo.php
---

## Decided
- --agl switches a process-wide mode (like --geopotential). Level names, vertex heights, altitudeMode and file names all follow it, so mono, multi and -j workers need no separate code path. Levels are feet AGL. Names are AGL00500ft for directories, multi files and cache, <radar>-AGL00500ft for mono files, and "500 ft AGL" in KML text.
- -s is required with --agl. The flight-level default (1 to 400, step 1) would silently mean 400 levels from 1 to 400 ft.
- Not combined with --geopotential (it changes flight-level altitudes, which AGL does not use) or --min-altitude (its maps are labelled in FL). Only v2 screenings are accepted.
- The AGL cache signature adds 'agl', BERTA_VERSION_AGL and the DTED root path, but not the DTED contents (14 GB). Flight-level signatures and files do not change: a mono+multi FL run with the cone gave byte-identical files before and after.

## Watch out
- A --dted directory with no tiles does not fail on its own: every point falls back to the geoid (0 m) and the map comes out wrong with no warning. That is why each radar's position must have DTED (radars are on land).
- The cone does not change output file names, for flight levels or for AGL; only the cache and the KML document name show it.

In the code: main.php (--agl, --dted, checks); inc.auxiliares.php usarNivelesAGL, codigoNivel, nombreNivel, textoNivel, modoAltitudKML, firmaCacheMono; inc.agl.php dtedAGL, calculosNivelAGL; inc.paralelo.php trabajadoresAuto and argumentosTrabajador.
