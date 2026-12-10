---
title: "PREDICT reads DTED shifted half a post south-east, so terrain must be read with the area registration to match its screenings"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 24, tokens: 160109 }
id: l-cdc19a66
scope: repo
status: active
src: agent
touches:
  - composer.json
  - composer.lock
  - tests/measurements/dted_vs_screening.php
---

## Decided
- BERTA reads DTED with GridRegistration::Area (ifsnop/dted-php >= 1.1). PREDICT places each post's value at the centre of the cell whose north-west corner is the post's nominal position: half a post east and half a post south. With that reading, DTED2 reproduces the heights of the v2 screenings (aspontes, sesolles) to a median of 0.03 m and a p90 of 0.11-0.14 m, with no bias. With the standard reading the median is 1.6-2.0 m and grows on slopes.
- The visible nodes are still crossings with the nominal post lines: 96% fall within 6 m of one, a spread explained by the 6-decimal angles. Only the heights are shifted.
- PREDICT used DTED2 for the v2 screenings. DTED1 and DTED0 are biased by +6 m and +8 to +12 m.

## Tried and ruled out
- Interpolation rules at the nominal posts (bilinear, nearest, highest, lowest or mean corner, linear along the grid line): all leave a median around 2 m. In some nodes the height is above all four surrounding posts.
- Cell-based terrain (SRS-ALG-LOS 3.2.5.3) with the post at any corner or at the centre of its cell: worse than bilinear with the half-post shift.
- A fitted shift: a search in steps of 0.05″ lands exactly on +0.50″ latitude and −0.50″ longitude, the same for both radars.

## Watch out
- The 9 v1 screenings (alcolea, barajas, canchoblanco, erillas, monflorite, paracuellos1/2, valdespina, valladolid) match no DTED level, shifted or not (medians 1.4-15 m). They came from another tool or other terrain. AGL needs current v2 screenings.
- The shift is per level (1″, 3″ or 30″). Only DTED2 could be checked, because no v2 screening was built from DTED1 or DTED0.
- Exclude the extension to maximum range and the final wall: they share the last central angle, and both are off the terrain.

In the code: tests/measurements/dted_vs_screening.php (the measurement and its results); composer.json ifsnop/dted-php ^1.1 (GridRegistration::Area).
