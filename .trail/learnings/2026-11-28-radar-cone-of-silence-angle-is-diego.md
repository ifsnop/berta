---
title: "Radar cone of silence angle is measured from straight up, and 0 degrees means no cone"
author: Diego
date: 2026-11-28
standing: true
id: l-5bae196d
scope: repo
status: active
src: init-sessions
touches:
  - tests/fix-decisions.json
---

## Decided
- The proposed fix read the cone angle as an elevation angle and divided height by its tangent. The owner confirmed the definition is a half-angle from the radar's vertical, so that proposal was withdrawn.
- In the code: ConeOfSilence from the .rdb: hole radius = height above radar × tan(angle), never h/tan. A 0° cone must give no hole and no crash. Checker item E8 expects 2,220 m at FL150 for a 30° cone. The answer is recorded as Q3 in tests/fix-decisions.json.

_From past Claude sessions here, Nov 24._
