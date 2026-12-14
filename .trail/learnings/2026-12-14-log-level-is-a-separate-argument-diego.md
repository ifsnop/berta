---
title: "Log level is a separate argument, and -j progress tracking uses stdout markers, not log lines"
author: Diego
date: 2026-12-14
branch: master
cost: { minutes: 26, tokens: 1087090 }
id: l-f8b92541
scope: repo
status: active
src: agent
touches:
  - main.php
  - tests/fix-status.md
  - tests/verify_fixes.php
  - inc.auxiliares.php
  - README.md
  - inc.paralelo.php
---

## Decided
- The owner asked for the level to be passed apart from the text: `logger(NivelLog::X, "texto")`. Embedding " I> " in the string is gone; logger() builds "fecha X> texto" itself, so the line format that tests and scripts grep for (" E>", "^20.. ... [A-Z]>") is unchanged.
- Verbosity: -q errors only (the owner wanted errors kept with -q), default E/N/I plus result lines, -v adds V>, -vv adds D>. No environment variable (the owner said it isn't needed). -q with -v is an argument error.
- NivelLog::Salida is the level the owner asked for "without date": result lines a person reads (areas, minimum-altitude bands, final "Resultados: ..."), printed bare, shown at the default level.
- -j processes receive -q/-v/-vv and filter at source; the coordinator relays whatever arrives.

## Tried and ruled out
- Tracking what each -j process is doing by parsing its " V> Generando nivel/sensor" stderr lines: those are hidden by default now, and the regex ("nivel de vuelo NNN00ft") had already stopped matching the message text, so the wait notice always said "arrancando". Replaced by a BERTA-TRABAJANDO marker on stdout, like BERTA-NIVEL-TERMINADO, independent of verbosity.

## Watch out
- Don't grep or parse log text to drive behaviour; use a stdout marker. Messages can change level and disappear.

In the code: inc.auxiliares.php (NivelLog, nivelLog(), logger()), main.php verbosidadOpciones(), resumenSalida(); inc.paralelo.php BERTA_MARCA_TRABAJANDO, ProgresoNiveles::trabajando(), argumentosTrabajador; checker item O12 in tests/verify_fixes.php.
