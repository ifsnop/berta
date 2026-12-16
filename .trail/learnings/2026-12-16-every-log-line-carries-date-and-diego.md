---
title: "Every log line carries date and level; the final results line is detail (-v) and areas, minimum altitude and generated sensor files are info"
author: Diego
date: 2026-12-16
branch: master
cost: { minutes: 6, tokens: 55363 }
id: l-563c6ac6
scope: repo
status: active
src: agent
touches:
  - inc.auxiliares.php
  - main.php
  - tests/verify_fixes.php
  - docs/parallel-jobs.md
---

## Decided
- The owner asked for every log line to have a date and a level letter, like the rest of the log. The undated "result" level is gone.
- "Resultados: monoradar en …; multiradar en …" is detail (V>), so it only appears with -v. "Áreas FLnnn (km²)", "Altitud mínima …" and "Generado fichero >…<" are info (I>), shown by default.
- Nothing outside the checker read the undated line: berta-web uses --progress / --json, and -j tracking uses stdout markers.

## Watch out
- Parsers of these lines must allow for the "date X> " prefix (and "[k/n]" with -j). The checker's area regex now matches " I> Áreas …".

In the code: NivelLog and logger() in inc.auxiliares.php (Salida case removed); resumenSalida() in main.php; check_O12 and check_X8 in tests/verify_fixes.php; docs/parallel-jobs.md.
