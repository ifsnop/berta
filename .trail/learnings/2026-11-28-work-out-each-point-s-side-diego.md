---
title: "Work out each point's side once, or exact flight levels break"
author: Diego
date: 2026-11-28
standing: true
id: l-81286c6e
scope: repo
status: active
src: init-sessions
touches:
  - tests/prototype/reference.php
---

## Watch out
- With the exact 0.3048 constant, the more robust geometry prototype failed at exactly FL25 and FL50. The same vertex was classified by two slightly different floating-point expressions on neighbouring segments.
- In the code: In the crossing/geometry code (Change 6, tests/prototype/reference.php), compute each vertex's sign once and reuse it for both adjacent segments. Test at FL25 and FL50.

_From past Claude sessions here, Nov 24._
