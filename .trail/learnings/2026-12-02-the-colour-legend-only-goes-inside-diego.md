---
title: "The colour legend only goes inside a KMZ, is drawn without GD, and areas are measured on the WGS84 ellipsoid"
author: Diego
date: 2026-12-02
branch: review-checker
cost: { minutes: 9, tokens: 870488 }
id: l-d298f2a7
scope: repo
status: active
replaces: l-950920b1
src: agent
touches:
  - inc.paralelo.php
  - main.php
  - tests/fix-status.md
  - tests/verify_fixes.php
  - todo.md
  - inc.auxiliares.php
  - inc.guardar.php
  - inc.multiCalculos.php
  - inc.leyenda.php
---

## Decided
- The legend (ScreenOverlay + leyenda.png) is only produced when writing KMZ. With -z, or when PHP lacks ZipArchive, there is no legend. The owner decided this because a PNG next to a loose KML may not travel with it, and the KML would then point to a missing file. With -u there is no legend either: the union is drawn in mono green.
- The PHP here has no GD, so BERTA draws the PNG itself with a built-in bitmap font and a minimal PNG encoder. The colours come from the same function as the polygon styles, so they cannot drift. Swatches keep the polygon alpha. The last row says "4 o más" because level 5 and up reuse the quadruple style.
- Areas (km²) use the authalic latitude on the sphere of radius Rq, taken on the full rings before the RDP simplification. Checked against exact lat/lon quads (1e-11) and an independent raster (5e-6).

## Watch out
- Descriptions use Spanish number format (1.234,5 km²). A parser must swap the separators.
- To simulate a PHP without ZipArchive, set PHP_INI_SCAN_DIR to a copy of conf.d without the zip ini. An empty PHP_INI_SCAN_DIR also drops ctype, which BERTA needs. -d disable_classes does not hide ZipArchive.

In the code: inc.leyenda.php, the !$config['disable-kmz'] condition before KML_leyenda_overlay() in main.php, areaElipsoideKm2 / KML_tabla_resumen_areas in inc.guardar.php.
