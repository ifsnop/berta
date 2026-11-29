---
title: User fixes the BERTA review items (M/X/O/E/P/S codes) by hand
author: Diego
date: 2026-11-28
id: l-67f6b0ab
scope: repo
status: active
touches:
  - tests/verify_fixes.php
  - tests/fix-status.md
  - tests/fix-decisions.json
  - main.php
  - docs/review-and-proposed-fixes.html
  - tests/prototype/reference.php
  - tests/prototype/proposed-fixes.patch
  - tests/README.md
---

## Decided
The user is applying the fixes from the Nov 2026 code + maths review **manually, themselves**; Claude's role is to test whether each item is fixed and report what remains (not to apply the fixes unless asked).

- Checker: `php tests/verify_fixes.php` (full, ~2 min) or `--quick` (skips slow perf tests) or `--only=M1,X3`. It writes the living list to `tests/fix-status.md`. Manual decisions (Q1–Q3) go in `tests/fix-decisions.json`.
- Checks are behavioural (run main.php in `tests/.tmp/` and compare against a reference model inside the script), so they accept fixes implemented differently from the proposal.
- Item definitions and proposed code: `docs/review-and-proposed-fixes.html` (resolved and pending problems in separate sections).
- Reference prototypes (`fx_*`) in `tests/prototype/reference.php`, full Changes 1–8 patch in `tests/prototype/proposed-fixes.patch`, one script per review measurement in `tests/measurements/` (overview in `tests/README.md`). Re-run the relevant measurement instead of rewriting it.
- Baseline on 2026-11-24 (commit ba079d8, unfixed): 27 OPEN, 4 MANUAL, 1 SKIPPED (O1 needs php-zip). The proposed patch alone makes 17 items FIXED; M2, M3, M6a, O2–O6 and X5 are not covered by it.

**Why:** the user wants to verify their own work across sessions.

## Watch out
when the user says they fixed something or asks what's left, run the checker and report from its output; explain any OPEN item using the html doc. See berta-review.

_From Claude Code's memory of this repo, last updated Nov 26._
