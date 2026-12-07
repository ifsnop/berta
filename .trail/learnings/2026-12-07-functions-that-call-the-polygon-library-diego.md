---
title: "Functions that call the polygon library must load composer's autoload themselves, because the checker loads some include files on their own"
author: Diego
date: 2026-12-07
branch: review-checker
cost: { minutes: 13, tokens: 95195 }
id: l-de447a46
scope: repo
status: active
src: agent
touches:
  - README.md
  - inc.multiCalculos.php
  - inc.paralelo.php
  - main.php
  - tests/README.md
  - tests/fix-status.md
  - tests/measurements/multi_refinement_speed.php
  - inc.guardar.php
  - tests/verify_fixes.php
---

## Decided
- The include file that writes KML now loads vendor/autoload.php itself (require_once). The checker's X7 unit test runs `php -r 'require "inc.guardar.php"; ...'` with nothing else loaded, so a call into the polygon library there was a fatal "class not found" until the file loaded the autoloader. Fixing the include file was chosen over changing the checker, which the owner uses to confirm fixes.
- Duplicate geometry helpers were replaced by the polygon library's own, made public for this in martinez-rueda-php 3.0.2: Algorithm::polygonBounds, Algorithm::boundsOverlap, GJTools::signedArea. Their results matched the old helpers exactly (854 zones, 729,316 box pairs, 1,693 rings) and the KML output is byte-identical.

## Watch out
- GJTools::signedArea takes the first value of each point as x. BERTA rings are [lat, lon], so it returns the area with the sign flipped: negative means counter-clockwise in the KML (lon, lat) plane. ensureCCW/ensureCW compare against the flipped sign.
- composer is not installed globally on this machine; a composer.phar was used.

In the code: inc.guardar.php (top: require_once + use MR; ensureCCW, ensureCW, KML_normalizePolygonsForKML); inc.multiCalculos.php multi_refinar(); tests/verify_fixes.php check_X7.
