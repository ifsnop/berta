---
title: Primary radar range must stay in nautical miles to avoid empty coverage
author: Diego
date: 2026-11-28
standing: true
id: l-7629121f
scope: repo
status: active
src: init-sessions
touches:
  - main.php
---

## Watch out
- The primary radar range was stored in metres and then multiplied by 1852 again. That gave NaN and an empty primary radar map. The feet-to-metres constant was also corrected to 0.3048 at the same time.
- In the code: In main.php, the PSR range is stored in NM and converted only once. A range forced with -m must not be overridden for PSR. BERTA_FEET_TO_METERS = 0.3048.

_From past Claude sessions here, Nov 24._
