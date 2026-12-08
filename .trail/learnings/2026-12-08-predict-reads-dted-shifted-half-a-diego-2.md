---
title: "PREDICT reads DTED shifted half a post south-east, so terrain must be read with the area registration to match its screenings"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 1, tokens: 67751 }
id: l-8a352e39
scope: repo
status: active
replaces: l-cdc19a66
src: agent
touches:
  - tests/measurements/dted_vs_screening.php
  - composer.json
---

## Decided
- BERTA reads DTED with GridRegistration::Area (ifsnop/dted-php >= 1.1). PREDICT places each post's value at the centre of the cell whose north-west corner is the post's nominal position: half a post east and half a post south. With that reading, DTED2 reproduces the aspontes screening to a median of 0.03 m and a p90 of 0.14 m, with no bias. With the standard reading the median is 2.0 m and grows on slopes.
- Only aspontes is a valid reference: it is the only screening the owner generated with the current PREDICT and this terrain. The other screenings in the repo are not, even when they happen to fit. Ask the owner before using any other one.
- The visible nodes are still crossings with the nominal post lines (96% within 6 m of one, a spread explained by the 6-decimal angles). Only the heights are shifted. PREDICT used DTED2: DTED1 and DTED0 are biased by +5.8 and +7.8 m.

## Tried and ruled out
- Interpolation rules at the nominal posts (bilinear, nearest, highest, lowest or mean corner, linear along the grid line): none goes below a 2 m median.
- Cell-based terrain (SRS-ALG-LOS 3.2.5.3) with the post at any corner or at the centre: no better than 1.1 m.
- A fitted shift lands exactly on +0.50″ latitude and −0.50″ longitude, in steps of 0.05″, for both near nodes and all nodes.

## Watch out
- With one radar, the shift cannot be told apart from a 15 m error in the radar position. What points to the grid is that it comes out at exactly half a post in arc seconds, and that the screening header position matches the .rdb.
- The shift is per level (1″, 3″ or 30″). Only DTED2 was checked.
- Exclude the extension to maximum range and the final wall: they share the last central angle, and both are off the terrain.

In the code: tests/measurements/dted_vs_screening.php (the measurement and its results); composer.json ifsnop/dted-php ^1.1 (GridRegistration::Area).
