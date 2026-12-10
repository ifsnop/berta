---
title: Coverage comparisons always use standard QNH; geopotential flight levels are an experimental opt-in
author: Diego
date: 2026-12-07
branch: review-checker
cost: { minutes: 17, tokens: 60585 }
id: l-e4b4b02a
scope: repo
status: active
replaces: l-3b2fca00
src: agent
touches:
  - docs/flight-levels-geopotential-height.md
  - README.md
  - inc.auxiliares.php
  - inc.paralelo.php
---

## Decided
- PREDICT reference images are always exported with standard QNH (1013.25 hPa), and BERTA does not model QNH. The owner's reasoning: QNH corrections make aeronautical sense at low levels near the ground, but they are not applied at high levels and are meaningless for comparing coverages.
- Flight levels stay at FL × 100 × 0.3048 m by default. PREDICT's geopotential-to-geometric conversion, h = r·H/(r − H) with r = 6,356,766 m, applies even with standard QNH. It is available only through the experimental option --geopotential, never as the default. With the option, results go to the usual directories, and the user chooses another directory with -O.

## Watch out
- Every flight level must become metres through alturaNivelMetros(). Converting with BERTA_FEET_TO_METERS somewhere else silently ignores the option.
- The option adds a '-geo' cache file and an extra fingerprint field, but only when it is on. That keeps every existing default cache valid; do not add the field unconditionally.

In the code: alturaNivelMetros, usarAlturaGeopotencial and firmaCacheMono in inc.auxiliares.php; argumentosTrabajador in inc.paralelo.php; checker item O11; docs/flight-levels-geopotential-height.md.
