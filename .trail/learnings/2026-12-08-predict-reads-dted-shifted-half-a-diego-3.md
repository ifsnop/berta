---
title: "PREDICT reads DTED shifted half a post south-east, so terrain must be read with the area registration to match its screenings"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 3, tokens: 22723 }
id: l-9c7d98ad
scope: repo
status: active
replaces: l-8a352e39
src: agent
touches:
  - tests/measurements/dted_vs_screening.php
  - composer.json
---

## Decided
- BERTA reads DTED with GridRegistration::Area (ifsnop/dted-php >= 1.1). PREDICT places each post's value at the centre of the cell whose north-west corner is the post's nominal position, half a post east and south. With it, DTED2 reproduces the screenings to a median of 0.02-0.03 m and a p90 of 0.10-0.14 m, with no bias. The standard reading leaves 0.7-2.0 m.
- Valid references are only the screenings the owner generated with the current PREDICT and this terrain: aspontes_EGM96_k, sesolles_EGM96_k and paracuellos1_EGM96_k. Ask before using any other one, even if it fits.
- Node placement needs no correction: a distance scale or an azimuth rotation makes all three worse, with the minimum at 0.

## Tried and ruled out
- A radar position error instead of a grid shift: the fitted shift is exactly +0.50″ lat / −0.50″ lon at all three radars, so its size in metres changes with the cosine of the latitude. A position error would differ from radar to radar.
- Interpolation rules at the nominal posts (none below 2 m) and cell-based terrain (none below 1.1 m).

## Watch out
- Visible nodes are crossings with the nominal post lines; only the heights are shifted. The 6-decimal angles leave nodes up to ±4 m off along the radial, which is most of what remains on steep slopes.
- The shift is per level (1″, 3″, 30″). Only DTED2 was checked; DTED1 and DTED0 are biased by several metres.
- These measurement scripts lose their output when stderr goes to /dev/null. Redirect stdout to a file, or filter the logger lines out of 2>&1.

In the code: tests/measurements/dted_vs_screening.php (the measurement, results in its header); composer.json ifsnop/dted-php ^1.1.
