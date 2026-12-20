---
title: "FL000 ran out of memory because rounding left millimetre gaps at every sea node; gaps under 1 m are closed, and -j now hands out levels one at a time"
author: Diego
date: 2026-12-20
branch: web-ronda3
cost: { minutes: 26, tokens: 162360 }
id: l-e01b5112
scope: repo
status: active
src: agent
touches:
  - main.php
  - inc.calculos.php
  - inc.paralelo.php
  - inc.multiCalculos.php
---

## Decided
- Cause (sierraespuna FL000, 266,649 rings, out of memory): the screening's sea nodes have heights like -6e-12 m, so r² − W² is 0 or ±1 ulp. A node with r² − W² ≥ 0 counts as outside, and the two chords meeting there dip inside the circle, so each such node leaves a gap of ~0.5 mm between two covered stretches of the azimuth. Each gap became a hole ring ~900 m × 1 mm. 407,342 gaps, 99.9 % under 1 m. Dense sea nodes (15-28 m apart) make it worse: the gap is about ulp / chord length.
- The owner decided: close gaps shorter than 1 m (BERTA_HUECO_MINIMO_M) when merging an azimuth's intervals, for every level and radar. sierraespuna: 134 rings, area +0.0035 %; PREDICT cases unchanged (aspontes FL000 IoU 0.9507). The plan's 11-radar run went from out of memory at 356 s to 57 s. Cache version bumped to 3.
- -j: the coordinator hands out levels one at a time over each worker's stdin, instead of a fixed interleaved share, so a slow level holds back only itself. A worker reports BERTA-NIVEL-TERMINADO when it asks for its next level (inside the level generator), otherwise both sides wait forever.
- --progress gets BERTA-MULTI <fl> <step> <steps> for the multi-radar part: steps = 2 × radars with coverage, one per refinement radar, the rest spread over coverage degrees, never repeating.

## Tried and ruled out
- A synthetic flat sea with heights exactly 0 and nodes 425 m apart: no gaps. It needs PREDICT-like heights (-6e-12) and nodes ~20 m apart (checker W13 builds that).
- The December fix for coastal radars only made KML ring nesting fast; the gaps and the multi-radar cost at FL000 were left open then.

## Watch out
- BERTA_RETRASO_NIVEL=fl:seconds slows one level on purpose; it exists only for checker W12.

In the code: BERTA_HUECO_MINIMO_M and BERTA_VERSION_CACHE in main.php; interval merge in poligonos_desde_intervalos() (inc.calculos.php); nivelesAProcesar(), ejecutarEnParalelo() ($darNivel), ProgresoNiveles::marcaMulti() and BERTA_MARCA_MULTI in inc.paralelo.php; $avance in multicobertura() and $alAvanzar in multi_refinar() (inc.multiCalculos.php); checks W11-W13.
