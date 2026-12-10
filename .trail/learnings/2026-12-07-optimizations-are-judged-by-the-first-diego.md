---
title: "Optimizations are judged by the first run; multi-radar refinement now skips, shares and clips sweeps, and PHP restarts itself with the JIT"
author: Diego
date: 2026-12-07
branch: review-checker
cost: { minutes: 13, tokens: 81280 }
id: l-bba75708
scope: repo
status: active
replaces: l-69eec9a9
src: agent
touches:
  - tests/measurements/multi_refinement_speed.php
  - main.php
  - inc.multiCalculos.php
  - inc.paralelo.php
---

## Decided
- The owner judges speed-ups by the first (cold) run: running the same calculation twice is not a use case, so caching more intermediate results is not a goal.
- Multi-radar refinement: a cell is only operated on when its box touches the radar's box; one combine() sweep gives P∩S and P−S (and S−union with union∪S); the radar is clipped to the cell's box with Sutherland–Hodgman first. Same 854 zones and areas as before. 30 peninsular radars at FL200, cold: 256 s → 26.5 s without JIT, 19.6 s with JIT (refinement 239 s → 6.9 s).
- OPcache is loaded but off in CLI, so main.php restarts itself with the JIT through pcntl_exec; -j processes get the options directly. BERTA_JIT=0 disables it. It also speeds the single-radar calculation (FL1–400 sweep 4.1 s → 2.3 s).

## Tried and ruled out
- Freeing or shrinking terrain memory: it does not speed a first run. A single level ends anyway, and a sweep would have to reload terrain every level. Memory only matters if it limits -j auto, which needs ~45+ radars on a 16 GB machine.
- Restricting "only this radar" to the union of neighbouring radars (24 s instead of 4 s), and chaining cells as PolySegments (combine is 90% of the cost).

## Watch out
- Terrain memory is very uneven per radar (barajas 2.6 MB, sierraespuna 506 MB) because screening profiles are PHP arrays; BERTA_MEMORIA_POR_RADAR (60 MB) is an average.
- Remaining cold cost at 30 radars with JIT: single-radar phase ~7 s, union per coverage degree ~3.8 s.

In the code: multi_refinar(), recortarACaja(), cajaPoligono() in inc.multiCalculos.php; relanzarConJit() and BERTA_OPCIONES_JIT in inc.paralelo.php; tests/measurements/multi_refinement_speed.php compares with the previous loop.
