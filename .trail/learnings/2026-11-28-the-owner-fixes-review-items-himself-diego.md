---
title: The owner fixes review items himself and a checker script confirms them by behaviour
author: Diego
date: 2026-11-28
standing: true
id: l-d68f522b
scope: repo
status: active
src: init-sessions
touches:
  - tests/verify_fixes.php
  - tests/fix-status.md
  - tests/fix-decisions.json
---

## Decided
- The owner wanted to apply fixes by hand and have their status survive restarts. So each item is tested by running the program and comparing its output to an independent reference, not by matching specific code.
- In the code: Run `php tests/verify_fixes.php` (add --quick or --only=M1,X3). It rewrites tests/fix-status.md, owner decisions go in tests/fix-decisions.json, and the reference prototypes and measurements are in tests/prototype/ and tests/measurements/. Workflow: propose a fix tested on a copy, wait for the owner to validate it, then apply it on the review-checker branch.

_From past Claude sessions here, Nov 24._
