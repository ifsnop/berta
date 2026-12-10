---
title: "BERTA coverages are checked against PREDICT GeoTIFF exports, classifying pixels by hue"
author: Diego
date: 2026-11-30
branch: review-checker
cost: { minutes: 1, tokens: 1804 }
id: l-782aa066
scope: repo
status: active
src: agent
touches:
  - tests/verify_fixes.php
---

## Decided
Coverage regressions are caught by comparing BERTA's KML with PREDICT's own GeoTIFF export for the same sensor and level, because PREDICT generated the screening data and is the only independent reference. Thresholds (IoU 0.995, agreement 0.998, zero shift) are set between the result with the PREDICT Earth model (IoU 0.9986 for sesolles FL010) and the 6,371 km sphere model (IoU 0.992-0.993), so that an Earth-model regression fails while resampling noise does not.

## Tried and ruled out
Classifying pixels by distance to the two map colours: grey text and a thin red line drawn on the export counted as coverage and showed PREDICT coverage up to 400 km, beyond the 243 km radio horizon. Classifying by hue (coverage purple has R > G, no-coverage blue-grey G > R), excluding neutral pixels and thin lines crossing half the image, leaves only differences within one pixel of the edge.

## Watch out
The export is a resampled stereographic image (WGS84, centred 3.5 W 40.5 N, 618 m pixels), so one-pixel edge differences cannot be explained further; do not tighten thresholds to chase them.

In the code:
- tests/predict_geotiff_compare.php (gt_* functions; CLI runs all cases or --tif/--kml), tests/predict/cases.json, tests/predict/sesolles_1000ft.tif
- tests/verify_fixes.php check_R1
