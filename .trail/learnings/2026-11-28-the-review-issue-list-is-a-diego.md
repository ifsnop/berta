---
title: "The review issue list is a markdown file, not the HTML report"
author: Diego
date: 2026-11-28
branch: review-checker
cost: { minutes: 1, tokens: 0 }
id: l-bc8c3d4c
scope: repo
status: active
src: agent
touches:
  - tests/prototype/proposed-fixes.patch
  - tests/verify_fixes.php
  - tests/fix-status.md
---

## Decided
The review list is a markdown issue file, because the owner said the HTML report was not useful in that format (hard to read and edit outside a browser, and its "applied" checkboxes only lived in one browser). The HTML was deleted. Item definitions, current line numbers, proposed fixes and the resolved table now live in the markdown file. When an item is fixed, move it from Open to Resolved there with its commit, otherwise the file and the checker drift apart.

## Watch out
An older learning still says to explain open items "using the html doc": that file no longer exists. The code for pending Changes 5a, 6, 7 and 8 was not copied into the markdown because it is already in the patch (checked identical to what the HTML showed), and hundreds of pasted lines would bury the issue list.

In the code:
- docs/issues.md (replaces docs/review-and-proposed-fixes.html)
- tests/prototype/proposed-fixes.patch holds the code of every proposed change (against ba079d8)
- tests/verify_fixes.php and tests/fix-status.md point to docs/issues.md
