# Parallel flight levels (`-j N`): coordinator and worker processes

This document explains how `-j N` computes several flight levels at once: how the levels are handed out, how
the process the user starts (the **coordinator**) hands out the levels and talks to the processes it launches (the **workers**),
how the results are written, and what happens when something fails.

Reference implementation: `ejecutarEnParalelo()`, `argumentosTrabajador()`, `ProgresoNiveles` and
`trabajadoresAuto()` in `inc.paralelo.php`, and the end of `programaPrincipal()` in `main.php`.
Checker item S4 runs it.

## 1. Overview

```
                 php main.php -r "..." -s 10,400,10 -j 4
                                   │
                          coordinator (main.php)
          checks options, creates shared folders, queues the levels
                                   │ proc_open × 4
        ┌──────────────┬───────────┴──┬──────────────┐
     worker 1/4     worker 2/4     worker 3/4     worker 4/4      php main.php ... --trabajador=k/4
        │ stdin: next level    │ stdout: markers    │ stderr: log lines
        └──────────────┴───── pipes ┴──────────────┘
                                   │
                coordinator: progress, relayed log, waits
                                   │
         results on disk (KML/KMZ, caches, minimum-altitude levels)
                                   │
          coordinator: minimum-altitude map, "Resultados: ..." line (-v)
```

- Each flight level can be computed without the others, so levels are shared between N separate PHP
  processes. These are processes, not threads: this PHP is NTS and has no threads, and a process that
  crashes cannot corrupt the others.
- Every worker runs **the same `main.php`** with the user's options and the internal option
  `--trabajador=k/N`. It computes the levels the coordinator writes to its stdin, one at a time. Apart from
  that and the markers below, a worker behaves like a normal single-process run.
- The coordinator does not compute any level itself.
- There is no shared memory. The only message from the coordinator to a worker is the number of its next
  level, on the worker's stdin. The workers inherit the working directory, read the same radar data and
  write their results straight to disk.

## 2. How the levels are handed out

The coordinator keeps the levels of `-s` in a queue, in order. It writes one level to each worker's stdin
when it starts, and the next one each time that worker reports `BERTA-NIVEL-TERMINADO`. When the queue is
empty it closes the worker's stdin, and the worker ends (`nivelesAProcesar()` reads `false`).

Levels cost very different amounts: FL000 over the sea used to take minutes while the others took
seconds. Until 2026-12, each worker got a fixed interleaved share (`-s min+(k−1)·step,max,N·step`), so a
slow level held back the 5–10 cheap levels behind it while the other workers sat idle. With the queue, a
slow level holds back only itself.

A worker marks a level finished when it asks for the next one, not when the next one starts. Otherwise the
coordinator would wait for the marker while the worker waited for its next level.

`BERTA_RETRASO_NIVEL=fl:seconds` in the environment makes one level slow on purpose. Checker item W12 uses
it to check the hand-out.

`-j N` never starts more processes than there are levels. `-j auto` (`trabajadoresAuto()`) uses one
process per core (`nproc`), but no more than the number of levels and no more than fits in 80 % of the
available memory (`MemAvailable`):

- 60 MB per radar and process (`BERTA_MEMORIA_POR_RADAR`), and at least 150 MB per process;
- with `--agl`, also 300 MB per radar for the terrain profile and 650 MB for the open DTED tiles.

## 3. Launching the workers

`argumentosTrabajador()` rebuilds the command line from the parsed configuration. These options are
passed on:

| Option | Passed as |
|---|---|
| radars, radar data | `-r "…"`, `-d DIR` |
| levels | `-s min,max,step` (the whole sweep; the levels to compute come on stdin) |
| mode | `-1`, `-2`, `-u` |
| maths | `-m NM`, `-c`, `-F "filters"`, `--geopotential`, `--agl --dted DIR` |
| output | `-z`, `--no-legend`, `--level-first`, `--mono-layout ORDER` (always), `-O DIR` (always, so every worker writes to the same folder), `-f` |
| cache | `--cache-dir DIR` (always) |
| minimum-altitude map | `--min-altitude=K` |
| log level | `-q`, `-v` or `-vv` (nothing at the default level) |
| role | `--trabajador=k/N` |

The command is `PHP_BINARY [JIT options] main.php …`. If the coordinator runs with the OPcache JIT
(see "Performance" in the README), the workers get the same `-d opcache.*` options
(`BERTA_OPCIONES_JIT`) and do not need to restart themselves.

Each worker is started with `proc_open()` with three pipes: its stdin (descriptor 0), where the
coordinator writes its levels, and its stdout (1) and stderr (2), which are set to non-blocking.

Before launching, the coordinator does the setup that must happen once:

- checks the options and radars;
- creates the cache folder and the multi-radar output folder (`directorioMultiradar()`, which also writes
  `sensores.txt`);
- with `--min-altitude`, deletes the per-level files a previous run may have left.

## 4. The channels

### stdout: markers for the coordinator

A worker writes one line per event, always, whatever the log level:

| Line | When | Coordinator uses it for |
|---|---|---|
| `BERTA-TRABAJANDO <fl>` | a level starts | the wait notice (level being computed) |
| `BERTA-TRABAJANDO <fl> <sensor>` | a radar of that level starts | the wait notice (radar being computed) |
| `BERTA-NIVEL-TERMINADO <fl>` | a level is finished | progress, the list of finished levels, and to give the worker its next level |
| `BERTA-MULTI <fl> <step> <steps>` | the multi-radar part of a level advances | relayed only with `--progress` |

Any other stdout line is copied to the coordinator's stdout as it is.

With `--progress`, the process the user started (with or without `-j`) also writes these markers to its own
stdout, for other programs such as berta-web. It starts with `BERTA-NIVELES <levels> <processes>`, then
relays every `BERTA-TRABAJANDO`, `BERTA-MULTI` and `BERTA-NIVEL-TERMINADO` line. With `-j`, the lines of
several levels are interleaved. The workers themselves are not given `--progress`: they always write the
markers.

`BERTA-MULTI` covers the multi-radar part of a level, which comes after its last sensor and is the longest
part. `steps` is twice the number of radars with coverage at that level. Step 0 is written at the start,
one step per radar added in the refinement (`multi_refinar()`), and the rest spread over the coverage
degrees (the `unionMany()` of each layer). The last step equals `steps`. Steps never go back or repeat;
when the refinement comes from the cache it jumps straight to the number of radars.

The markers are the only interface between the processes. The coordinator does not depend on log text,
which changes with `-q`/`-v` and with wording. Until commit b353dc4 (log levels), the wait notice parsed `V>` log lines
and said "arrancando" (starting) even when a worker was busy, because its regular expression no longer
matched the message.

### stderr: the worker's log

The worker's log lines are already filtered by its own `-q`/`-v`/`-vv`. The coordinator relays each line to
its own stderr and adds the worker's tag after the date (`etiquetarLinea()`):

```
2026-12-14 21:53:38.855 [1/2] N> El screening >…paracuellos1_EGM96_k.scr< se calculó con un alcance de 250NM …
2026-12-14 21:53:39.102 [2/2] I> Áreas FL090 (km²): mono 44702.8, doble 34204.1; unión 78906.9
```

Lines without a date (a PHP warning, for example) get the tag at the start. The coordinator also keeps the last
line of each worker and when it arrived, for the wait notice.

### Reading loop

The coordinator waits on all open pipes with `stream_select()` and a timeout of 1 s. For each readable
pipe it reads up to 64 KB, appends it to that pipe's buffer and handles every complete line. When a pipe
reaches end of file, any partial last line is handled and the pipe is closed. When both pipes of a worker
are closed, `proc_close()` gives its exit code. The loop ends when no pipe is left open.

## 5. Progress and wait notices

- `ProgresoNiveles` in the coordinator counts `BERTA-NIVEL-TERMINADO` markers. It logs
  `I> Progreso: n/total niveles (último FLxxx), tiempo, quedan ~…` at most every `BERTA_PROGRESO_SEGUNDOS`,
  and on the last level. At the end it logs `I> Fin: … (N procesos)`.
- In a worker the same class writes the markers instead of logging (`--trabajador` is set). It logs
  neither progress nor the final summary.
- If no level has finished for `BERTA_AVISO_ESPERA_SEGUNDOS` (60 s), the coordinator logs one line per
  running worker, and repeats it every 60 s:

  ```
  I> Esperando al proceso 2/2 (3 niveles pendientes): FL020, sensor aspontes; último mensaje hace 1,1 s: «…»
  ```

  A stuck worker shows up here: the level and radar come from `BERTA-TRABAJANDO`, and the time of its last
  line shows how long it has been silent.

## 6. Writing the results

The workers write to the same folders at the same time, so every write must be safe against the others:

- **Files** (KML/KMZ, single-radar and multi-radar caches, minimum-altitude levels) are written with
  `escribirAtomico()`. It writes to `<file>.tmp<pid>` and then `rename()`s it, so readers never see a
  half-written file. Two workers writing the same cache key write the same content, and the last rename
  wins.
- **Folders** are created with `crearCarpetaResultados()`. If `mkdir()` fails because another worker has
  just created the folder, that is not an error.
- **Caches** are shared. A level computed by one worker is never recomputed by another, because each level
  belongs to exactly one worker. A radar's terrain profile (with `--agl`) is read once per radar and per
  worker.

### Minimum-altitude map (`--min-altitude`)

The map stacks levels from the lowest one, which is sequential work. Each worker saves the coverage of
each of its levels in `<output>/.altitud-minima/[kK-]FLnnn.ser`. When all workers have finished
successfully, the coordinator builds the maps (`altitudMinimaGenerar()`) from those files. Then it prints
the final `Resultados: …` line (`V>`, only with `-v`).

## 7. Failures and signals

| Event | What happens |
|---|---|
| A worker exits with a code other than 0 | The coordinator logs `E> El proceso k/N ha terminado con error (código c), se paran los demás`, stops the others (`proc_terminate()`), lists `E> Niveles sin terminar (n): …` (every level of the sweep without a `BERTA-NIVEL-TERMINADO` marker, handed out or still in the queue) and exits with −1. No minimum-altitude map is built. |
| A worker hits PHP's `memory_limit` (or malloc fails) | Its shutdown function (`vigilarMemoria()`) recognises the fatal error and logs `E> Sin memoria calculando FLnnn, sensor s: …` with PHP's reserved and peak memory, the limit, and the system's memory at start and now. The worker exits with 255 and the row above applies. |
| A worker is killed by a signal it was not sent by the coordinator (SIGKILL: usually the OOM killer) | The coordinator reads the signal with `proc_get_status()` before `proc_close()` (which would return the signal number as if it were an exit code) and logs `E> El proceso k/N ha muerto por la señal 9 (SIGKILL), probablemente … (OOM killer), calculando …; tamaño del proceso: último …, máximo …; sistema: …`. The size is the worker's `VmRSS`, read from `/proc` every 0.5 s. Then the others are stopped as above. |
| The coordinator gets SIGTERM, SIGINT or SIGHUP | With `pcntl`, a handler stops all running workers, logs `E> Interrumpido (señal s), procesos parados` and exits with −1. Ctrl-C also reaches the workers directly, because they are in the same process group. |
| The coordinator dies without the handler (`kill -9`) | A worker notices when it writes its next `BERTA-NIVEL-TERMINADO` marker and the write or `fflush()` fails because the pipe is closed, or when its stdin reaches end of file. It then exits instead of computing more levels. |
| `proc_open()` fails | The coordinator logs `E> No se pudo lanzar el proceso k/N`, stops the workers already started and exits with −1. |

The coordinator's exit code is 0 only when every worker exited with 0.

## 8. Checklist when changing this code

- [ ] A new user option that changes the results or the output must be passed on in
      `argumentosTrabajador()`. Otherwise the workers compute something different from what was asked.
- [ ] The coordinator must not read log text to decide anything. Use a stdout marker, written with
      `fflush()`.
- [ ] Shared files are written with `escribirAtomico()` and folders created with
      `crearCarpetaResultados()`.
- [ ] Work that must happen once (cleaning old files, the minimum-altitude map, the final summary) runs
      only in the coordinator (`null === $config['trabajador']`).
- [ ] `-j 1` and `-j N` must produce identical files. Checker item S4 compares them.
- [ ] A worker must write `BERTA-NIVEL-TERMINADO` before it reads its next level from stdin, or the run
      deadlocks.
