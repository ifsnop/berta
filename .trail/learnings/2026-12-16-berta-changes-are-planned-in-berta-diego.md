---
title: "BERTA changes are planned in BERTA's repo, never made from berta-web; docs are in English; no sensor-list cache"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 5, tokens: 79072 }
id: l-35ae0ef6
scope: repo
status: active
replaces: l-3bd7e19b
src: agent
touches:
  - BERTA-WEB-PLAN.md
---

## Decided (owner, 2026-12-16)
- berta-web never changes BERTA, not even in the submodule. Needed changes are written in ../berta/BERTA-WEB-PLAN.md
  and the agent that works on BERTA carries them out; berta-web marks them pending (ARCHITECTURE §8.2) until a
  submodule update brings them. BERTA is kept at its latest master.
- All project documentation is in English (docs/, README, CLAUDE.md, commits, plans for BERTA). UI texts stay Spanish.
- No cache of the sensor list: -l --json is run on every request (150 real sensors in 0.07 s), so the list always
  matches the disk. radar_db holds the real SASSC data.
- Each job chooses whether the single-radar output is grouped by level or by sensor; BERTA will get a switch for it
  (plan item I) and the ZIP is salida/ as it is.
- Listing an empty directory is not an error: BERTA should return [] (plan item G).

## Watch out
- Until items G–I land: -l on an empty dir prints "ERROR …" on stdout with exit 0, so a non-JSON stdout is an error;
  a calculation with no .rdb also exits 0; BERTA writes both MONO layouts, so the ZIP filters the chosen one.
- A SIGTERM-cancelled BERTA exits 255 like a failure; decide from the cancel file. Use setsid as the first
  proc_open argument so pid == pgid.

In the code: docs/BERTA-INTERFACE.md §1–§4, docs/ARCHITECTURE.md §5.4, §6, §8.2, docs/PLAN.md phase 0 table.
