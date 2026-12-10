---
title: "The review issue list is a markdown file at the repo root, and the patch holds only the pending fixes"
author: Diego
date: 2026-11-29
branch: review-checker
cost: { minutes: 3, tokens: 490233 }
id: l-a0a11b44
scope: repo
status: active
replaces: l-89544e29
src: agent
touches:
  - ISSUES.md
  - tests/README.md
  - tests/fix-status.md
  - tests/prototype/proposed-fixes.patch
  - tests/prototype/reference.php
  - tests/verify_fixes.php
---

## Decided
The review list is a markdown issue file at the repository root, because the owner said the HTML report was not useful in that format, and then moved the file out of docs/ to the root himself (the docs folder is gone). When an item is fixed, move it from Open to Resolved there with its commit, otherwise the file and the checker drift apart.

The proposed-fixes patch holds only the fixes still pending, because the owner does not want already-resolved fixes in it. It is generated against the current code, not the review's base commit, so it applies with git apply: the old patch against ba079d8 no longer applied, because the fixes for X4/M5 and X1/X2 changed code inside the blocks it replaces. When a pending change gets applied, regenerate the patch without it.

## Watch out
Older learnings still point to the HTML report or to docs/issues.md: neither exists. Links inside ISSUES.md are relative to the root (tests/..., not ../tests/...). The code for pending changes is not copied into the markdown, because it is in the patch and hundreds of pasted lines would bury the issue list. Change 7a's block starts three lines before "Creando cobertura única/suma" (the multi_refinamiento() call); cutting at the log line leaves $refinado undefined.

In the code:
- ISSUES.md (was docs/issues.md, which replaced docs/review-and-proposed-fixes.html)
- tests/verify_fixes.php writes "Details of every item and fix: `ISSUES.md`" into tests/fix-status.md
- tests/prototype/proposed-fixes.patch: Changes 5a, 6, 7, 8 plus BERTA_VERSION_CACHE 1 -> 2, base 5ecd0ea; checked on a copy: checker 16 -> 24 FIXED, no regressions, PHPStan 25 -> 22 findings
