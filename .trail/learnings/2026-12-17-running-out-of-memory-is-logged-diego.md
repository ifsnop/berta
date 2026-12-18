---
title: Running out of memory is logged with PHP and system memory; a -j process killed by the OOM killer is reported by the coordinator
author: Diego
date: 2026-12-17
branch: memoria-log
cost: { minutes: 29, tokens: 216404 }
id: l-9b8e5a92
scope: repo
status: active
src: agent
touches:
  - README.md
  - inc.altitudMinima.php
  - inc.auxiliares.php
  - inc.cargarCoordenadas.php
  - inc.paralelo.php
  - main.php
  - tests/fix-status.md
  - tests/verify_fixes.php
---

## Decided
- The owner wanted an E> line when BERTA runs out of memory: memory PHP had reserved, the system memory at start and at that moment, and what was being computed. Both cases are covered: PHP's memory_limit or a failed malloc (shutdown function in the process itself), and a -j process killed by SIGKILL (written by the coordinator, with the worker's last VmRSS). Without -j a SIGKILL leaves no trace; nothing can be done there.
- PHP errors go to stderr (display_errors=stderr): with display_errors=1 the CLI printed fatal errors on stdout, breaking --progress and -l --json readers. log_errors is turned off when it has no file of its own, otherwise every error came out twice on stderr.
- BERTA_MEMORY_LIMIT in the environment overrides the 5G limit (inherited by -j processes); the checker uses 8M to provoke the error.

## Watch out
- proc_close() returns the raw wait status for a signalled child (9 for SIGKILL), indistinguishable from an exit code. The signal is only known from proc_get_status() called before proc_close(); a signalled worker now gets code 128 + signal.
- The memory handler keeps a 2 MB reserve and lifts memory_limit before logging; without it, the E> itself could fail to allocate.

In the code: memoriaSistema(), vigilarMemoria(), contextoCalculo(), memoriaProceso(), textoProcesoMuerto() and the close of each worker in ejecutarEnParalelo(), all in inc.paralelo.php; ini settings at the top of main.php; check_O13 and berta()'s $env/$vigilar in tests/verify_fixes.php.
