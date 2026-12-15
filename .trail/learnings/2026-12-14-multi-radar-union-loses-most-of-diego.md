---
title: "Multi-radar union loses most of a radar because the fast sweep skips the library's coordinate snapping"
author: Diego
date: 2026-12-14
branch: master
cost: { minutes: 19, tokens: 126415 }
id: l-7d46b3b7
scope: repo
status: active
src: agent
touches:
  - README.md
  - inc.agl.php
  - inc.altitudMinima.php
  - inc.auxiliares.php
  - inc.calculos.php
  - inc.cargarCoordenadas.php
  - inc.cargarScreening.php
  - inc.guardar.php
  - inc.multiCalculos.php
  - inc.paralelo.php
---

## Decided
- Cause of "mono área > unión" (aspontes + sesolles FL010: mono 143,536 km², union 101,201 km²): multi_refinar calls MR\Algorithm::segments()/combine()/select*() directly, which skips the InputNormalizer step that the public union()/difference() run first. Coverage rings from calculosFL can have near-coincident vertices (1e-13 deg pinches, zero-width spikes A→B→A' with A' 1e-12 from A). Without snapping, the sweep mis-fills and drops almost a whole radar from the union (−90 to −98% area).
- Measured with the multi_refinar path on 11 radars × 12 levels: 4 of 97 radar/levels broken raw; 0 after InputNormalizer::normalize (tolerance max(detectPrecision, Algorithm::TOLERANCE), 1e-9 deg) or after removing spikes/duplicates. Proposed fix: normalize each radar polygon once in init_polygons (the multi cache key is serialize(mr_polygons), so old wrong cache entries stop matching).

## Tried and ruled out
- Union of two coverages via Algorithm::union() looked right only because its fast path skips the sweep when bounding boxes are disjoint, and because it normalizes; not evidence the sweep is fine.
- "Two rings sharing an edge break segments()": a false lead. polygon(segments(P)) chains internal (true/true) segments too; segments() fills are correct. Always select (selectUnion…) before polygon() when testing.
- Even-odd area from a ring's first vertex (point-in-polygon) is unreliable near touches; use a scanline over all edges to measure coverage area.

## Watch out
- The union feeds the "única" KML layer (only output with -u), the area summary and percentages, and --min-altitude K=1.

In the code: inc.multiCalculos.php init_polygons(), multi_refinar(), multi_refinamiento() cache key; vendor/ifsnop/martinez-rueda-php Algorithm::normalizeInputs(), InputNormalizer.
