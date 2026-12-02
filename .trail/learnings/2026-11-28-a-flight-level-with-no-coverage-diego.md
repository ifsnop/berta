---
title: "A flight level with no coverage produces no map file, whether above or below the radar"
author: Diego
date: 2026-11-28
standing: true
id: l-1b265b8e
scope: repo
status: active
src: init-sessions
touches:
  - inc.auxiliares.php
---

## Decided
- Levels the radar range could not reach returned NaN and an empty ring. That empty ring was cached and later crashed the multi-radar simplification step. The owner set one rule for both cases.
- In the code: Use tieneCobertura() in inc.auxiliares.php (false, null, [] and [[]] all count as no coverage) in calculosFL() above and below the radar, and also after the cone is applied. calculaAnguloMaximaCobertura() clamps the acos argument, and init_polygons() skips empty rings. Checker item O7 covers this, including old caches that hold [[]].

_From past Claude sessions here, Nov 24._
