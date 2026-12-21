# Plan for berta-web: level first in KML names

For the agent that works on berta-web. Written from BERTA (2026-12-21); BERTA does not change berta-web.

**Why (owner's request).** A multi-radar KML document is named `Multi 8 radares: fuera_grana_granv_lanze_lapaa_pozos_taboo_tener · FL000 · 3 filtros`.
Google Earth and KITE cut long names at the end, so the flight level, the part that tells the files apart, is lost.
BERTA's `--level-first` names it `FL000 · fuera_grana_granv_lanze_lapaa_pozos_taboo_tener · 3 filtros`.

**What BERTA does** (README, "Typical Workflow"; check W17):
- With `--level-first`, every KML document name starts with its level: `FL100 · barajas · cono`, `FL000 · <set> ·
  options`, and for the minimum coverage altitude map `FL010–400 · altitud mínima ≥1 · <set>`.
- Multi-radar names lose `Multi N radares:`. The set already names the folder, and the description lists the radars.
- File and folder names, cache and progress markers do not change. Without the option nothing changes.
- Older BERTA versions reject the option: update the submodule first.

**Owner's decision.** In berta-web it is an option of each job, **ticked by default**.

## Steps

1. Update the submodule to the `master` that has `--level-first`. `docs/BERTA-INTERFACE.md`: the option in §4 and the
   minimum version in §7. `docs/ARCHITECTURE.md`: a new entry in §8 and the job field in §5.
2. `lib/Queue.php`, `validate()`: a new boolean `level_first`, default `true`, next to `no_legend`. It changes the
   name of every document, single-radar ones included, so it always goes into the fingerprint (unlike `no_legend`,
   which is dropped without multi-radar). A `job.json` without the key, written before, ran without the option: read
   it as `false`.
3. `lib/Berta.php`, `calculationArgs()`: `--level-first` when `level_first` is true.
4. `bin/enqueue.php`: `--no-level-first`, since the option is on by default (as `--legend` is for the legend).
5. Interface: a check box "Nivel primero en el nombre", ticked by default, next to "Omitir leyenda", with a tooltip:
   «El nivel de vuelo al principio del nombre de cada capa, para que Google Earth o KITE no lo corten».
   The job list shows it when it is not ticked, as it does for other options off their default.
6. `public/manual.html`: one line on the option.
7. Tests: `tests/test_berta_contract.php` (BERTA accepts `--level-first`, and a multi-radar KML starts its name with
   the level), `tests/test_queue.php` (default true, passed to BERTA, in the fingerprint: two jobs that differ only in
   it are two jobs), `tests/test_api.php`.

## Acceptance criteria

- A new job, without touching the box, gives `FL000 · <set> · …` names; unticked, the names are as before.
- Two jobs that differ only in this option are not reused for each other.
- Old jobs still show and download as before.
