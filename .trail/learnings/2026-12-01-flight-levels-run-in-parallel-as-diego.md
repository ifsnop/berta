---
title: "Flight levels run in parallel as separate copies of the program with levels interleaved, not threads"
author: Diego
date: 2026-12-01
branch: review-checker
cost: { minutes: 19, tokens: 247595 }
id: l-56bb7bc3
scope: repo
status: active
src: agent
touches:
  - inc.guardar.php
  - inc.leyenda.php
  - inc.multiCalculos.php
  - main.php
  - tests/fix-status.md
  - todo.md
  - inc.auxiliares.php
  - inc.paralelo.php
---

## Decided
- -j N starts N copies of main.php through proc_open. Copy k gets the levels with the usual -s option (-s min+(k-1)·step,max,N·step). This PHP has no threads (NTS). Cost changes little from one level to the next, so interleaving keeps the copies balanced without a job queue.
- The process the user starts is the coordinator. It creates the shared output folder first, because sensores.txt would race otherwise. It labels each copy's log lines [k/N] and counts the finished levels from a marker on stdout. If one copy fails, it stops the others and lists the levels left unfinished.
- Several copies can write to the same paths. Every cache, KML and leyenda.png write goes through escribirAtomico (temporary file, then rename), and folder creation accepts a folder that another copy just created.

## Watch out
- Measured on the 4-core Xeon E-2224 (no hyperthreading), 10 radars, 8 levels: 124 s with -j 1, 64 s with -j 2, 48 s with -j 4. With 4 copies each level is about 45 % slower (all-core turbo, shared 8 MB L3), so expect about 2.6x, not 4x.
- __FILE__ resolves symlinks, so the copies are started with SCRIPT_FILENAME. Otherwise a symlinked workspace would run the repository's code.
- If only the coordinator is killed, a copy would keep computing until it next writes to the closed pipe, up to about 20 s later. A pcntl handler for TERM, INT and HUP stops the copies at once. Ctrl-C already reaches the whole process group.
- Levels below the radars (for example FL1–12) print "No existen coberturas suficientes" with or without -j. That message is not a -j failure, and a race test must use levels that have coverage.
- When testing with pgrep -f or pkill -f, the pattern also matches the test's own shell command line.

In the code: inc.paralelo.php (ejecutarEnParalelo, argumentosTrabajador, ProgresoNiveles, trabajadoresAuto), escribirAtomico in inc.auxiliares.php, crearCarpetaResultados in inc.guardar.php, -j/--trabajador in main.php, checker item S4.
