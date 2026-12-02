---
title: Malformed screening files now stop the run with a clear error
author: Diego
date: 2026-11-28
standing: true
id: l-eadd95d3
scope: repo
status: active
src: init-sessions
touches:
  - inc.cargarScreening.php
---

## Decided
- Bad obstacle lines used to become zero obstacles without any warning. Bad counts or truncated files ended in a PHP fatal error, so wrong maps could be produced silently.
- In the code: In inc.cargarScreening.php, errorScreening() reports the file, record, reason and content, then exits. Required format: 'AZIMUTH <n>' headers running 0..N-1, a positive integer obstacle count, and '( angle | height )' lines with numeric values. Checker item M6a covers five malformed cases.

_From past Claude sessions here, Nov 24._
