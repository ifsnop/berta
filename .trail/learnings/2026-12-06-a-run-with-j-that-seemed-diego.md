---
title: "A run with -j that seemed frozen was one copy stuck nesting tens of thousands of KML rings, not the coordinator"
author: Diego
date: 2026-12-06
branch: review-checker
cost: { minutes: 23, tokens: 175892 }
id: l-bca8d7c9
scope: repo
status: active
src: agent
touches:
  - inc.guardar.php
  - main.php
  - inc.paralelo.php
  - inc.calculos.php
---

## Decided
- The hang after FL360 with -j 8 was copy 1/8 nesting the rings of solorzano at FL000 for its KML: 91,760 rings (16 MB cache). The containment step tested every ring against every larger ring (quadratic) and would have taken days. Nesting now uses a grid over the rings' bounding boxes and a latitude band index for rings over 64 points. The result is byte-identical to the old code (aspontes FL000, several mono caches, and three random 5,040-ring subsets of solorzano). solorzano FL000 went from never finishing to 1.75 s.
- The coordinator now reports which copies it is waiting for when no level has finished for 60 s. It gives the level, sensor and last log line, and logs "Proceso k/N terminado".
- -r drops repeated radars with a warning.

## Tried and ruled out
- Raising the log level: logger() has no levels and already prints everything. The missing piece was the coordinator not saying whom it waited for.
- An infinite loop in the coverage maths: alcolea FL000 (the first stale cache in copy 1's way) computes in 0.01 s. The ring tracing loops are bounded.

## Watch out
- Coastal radars at FL000 (solorzano, aspontes) produce thousands of tiny rings, because the sea in the screening sits exactly at the level's height. FL000 with all 12 radars still takes about 2.5 min and 1.6 GB, mostly in multi-radar refinement. Whether FL000 should be special-cased is the owner's call, not decided.
- memory_limit is -1 here, so runaway work shows up as a slow process, not as a fatal error.
- pgrep -f / pkill -f patterns match your own shell. Anchor them on the php binary: "^/usr/bin/php[0-9.]* .*trabajador=2/2".

In the code: KML_normalizePolygonsForKML, indiceBandasAnillo, anilloDentroDeIndexado in inc.guardar.php; BERTA_AVISO_ESPERA_SEGUNDOS and $avisarEspera in inc.paralelo.php (ejecutarEnParalelo); -r parsing in main.php.
