---
title: "The multiradar colour legend is drawn by BERTA itself, without GD, and areas are measured on the WGS84 ellipsoid"
author: Diego
date: 2026-12-01
branch: review-checker
cost: { minutes: 11, tokens: 177827 }
id: l-950920b1
scope: repo
status: active
src: agent
touches:
  - inc.guardar.php
  - inc.multiCalculos.php
  - main.php
  - inc.leyenda.php
---

## Decided
- The ScreenOverlay legend needs a PNG, and the PHP here has no GD. BERTA draws the image itself with a small built-in bitmap font and a minimal PNG encoder (zlib + crc32). That adds no dependency, and the swatch colours come from the same function as the polygon styles, so the legend stays in step if a colour changes. A static PNG in the repo was dropped because its colours could drift from the styles.
- The swatches keep the polygon alpha, so Google Earth blends them with the map just as it blends the polygons. The legend says "4 o más" for the last row because level 5 and up reuse the quadruple style.
- No legend with -u: the union is drawn in the mono green, and a legend there would suggest single coverage.
- Areas (km²) use the authalic latitude and the sphere of radius Rq, and are taken on the full rings before the RDP simplification. Checked against exact lat/lon quads (1e-11), and against an independent row raster with M·N·cosφ (5e-6). Each degree's area is the sum of its cells, which do not overlap. It matches the drawn union polygon of that degree to 0.000 %.

## Watch out
- With -z (plain KML), leyenda.png is written next to the KML and shared by every flight level of the set. With KMZ it goes inside the zip.
- Descriptions use Spanish number format (1.234,5 km²). A script that parses them must swap the separators.

In the code: inc.leyenda.php (KML_leyenda_png, KML_leyenda_overlay), areaElipsoideKm2 / KML_tabla_resumen_areas in inc.guardar.php, KML_write($adjuntos), multicobertura in inc.multiCalculos.php.
