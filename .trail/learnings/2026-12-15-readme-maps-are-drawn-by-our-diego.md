---
title: "README maps are drawn by our own script from real BERTA output, not Google Earth screenshots kept in a side branch"
author: Diego
date: 2026-12-15
branch: master
cost: { minutes: 6, tokens: 103443 }
id: l-d604e7fe
scope: repo
status: active
src: agent
touches:
  - tests/measurements/readme_maps.php
  - main.php
  - README.md
---

## Decided
- The README pictures used to be Google Earth screenshots kept in a separate "assets" branch, linked with ../assets/... paths. The README stopped linking them in March 2021 and the branch was deleted on 2026-12-15, at the owner's request.
- New pictures live in docs/ and are drawn from a real BERTA run. The script runs main.php in a temp dir, paints the KMZ polygons with the KML's own styles over a Natural Earth basemap and adds the legend PNG from inside the KMZ. Anyone can regenerate them, using only radars tracked in the repo.

## Tried and ruled out
- Screenshots or rendering with GD, a browser, Google Earth or matplotlib: none of them are installed on the work machine. The renderer is pure PHP and reuses the PNG encoder and bitmap font of the legend code.

## Watch out
- Coast and borders are drawn on top of the coverage at 70 % opacity. Under the polygons they disappear, and green looks darker over sea than over land.
- Radar labels closer than 20 px are joined (barajas and paracuellos1 are 4 km apart).
- The min-altitude example logs an E> at FL010, because none of the three radars cover that level. That is expected: no map is written for it.

In the code:
- php tests/measurements/readme_maps.php writes docs/multiradar-coverage.png and docs/min-altitude-map.png.
- php tests/measurements/readme_maps.php --basemap ne_10m_land.geojson ne_10m_admin_0_boundary_lines_land.geojson rebuilds tests/measurements/data/iberia-basemap.json (clipped to -14,32,10,48 and simplified to 0.004 deg).
