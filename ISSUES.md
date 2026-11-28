# BERTA — issues

Issues found in the code and maths review of commit `ba079d8` (24 November 2026, bundled `spain.tsk` radar
data), with the proposed fix for each one and what has been fixed since.

- **Live status:** `php tests/verify_fixes.php` tests every item by running BERTA and comparing with an
  independent reference, and writes the result to [`tests/fix-status.md`](../tests/fix-status.md). Use
  `--only=X3,O2` for single items, `--quick` to skip the slow speed tests. See [`tests/README.md`](../tests/README.md).
- **Decisions** (Q items) are recorded in `tests/fix-decisions.json`.
- **When an item is fixed:** move it from *Open* to *Resolved* below, with the commit.
- Line numbers are for commit `5ecd0ea` unless stated otherwise.

**Status — 28 November 2026:** 16 fixed, 14 open, 3 need a decision (E7, Q1, Q2).

Aliases from the maths review: E1 = M1, E2 = M5, S1 = E3, S3 = X6. P3 needs no change.

## Open issues

| ID | Area | Issue | Proposed fix |
| --- | --- | --- | --- |
| [M4](#m4) | Mono | Tolerance constant mixes NM and metres | Change 5a |
| [L1](#l1) | Mono | Above the radar, several crossings per azimuth are merged into one ring (latent) | Change 6A |
| [X3](#x3) | Multi | `unica` layer built, then overwritten: missing from `-2` output | Change 7c |
| [X5](#x5) | Multi | "Inversa" view matches radar names by substring | not in patch |
| [X6](#x6) | Multi | Cost grows as 2^N − 1 radar groups (= S3) | Changes 7 + 8 |
| [O2](#o2) | Output | Multi output name has no radar set: each run replaces the last | not in patch |
| [O5](#o5) | Code | Dead code | partly Change 6, then delete |
| [O6](#o6) | Data | `sesolles.rdb` points to a missing `.scr` | data, not code |
| [E3](#e3) | Maths | Fragile polygon union below the radar (= S1) | Change 6D |
| [E4](#e4) | Maths | Terrain-shadow floor drawn point to point | Change 6B, flag `BERTA_PERFIL_ESCALONADO` |
| [E6](#e6) | Maths | `W += 0.01` workaround instead of robust crossing classification | Change 6C |
| [E7](#e7) | Maths | Capped wall point moved off the range line (needs review) | Change 6A |
| [P1](#p1) | Precision | Approximate vertex formula, plus 20 m sideways offset | Change 6E |
| [P2](#p2) | Precision | Sphere instead of WGS84 | Change 6E, flag `BERTA_ELIPSOIDE_WGS84` |
| [S2](#s2) | Speed | Terrain profile recomputed on every flight level | Changes 6B + 6C |
| [Q1](#q1) | Decision | What are PREDICT's screening points? (decides E4) | manual |
| [Q2](#q2) | Decision | Compare one level with a PREDICT export (decides P2) | manual |

Suggested order: the output files (X3, O2) first, since they lose or overwrite results; then Change 6
(E3, E6, L1, P1, S2 together), Changes 7 + 8 (X6) and finally the dead code (O5).

### Mono-radar

The geometry is correct: vertices are within ~20 m of the exact spherical position (~80 m at 250 NM in
Spain, ~300 m at 60°N), and the area above the radar is within 0.0–0.5% of a shadow-aware reference at
every level tested (paracuellos1, valdespina, erillas, alcolea). Code: `inc.calculos.php` and `calculosFL()`
in `main.php`.

#### M4

**Tolerance constant mixes NM and metres.** `BERTA_INTERSECTION_TOLERANCE_LIMIT_RAD` is 20 NM ÷ the Earth
radius in metres (≈ 20 m, not 20 NM), and the comparison that uses it compares metres with it.

- **Where:** `inc.calculos.php:9`, used at `:435` and `:773`.
- **Effect:** the check is always true. Harmless today, but misleading.
- **Fix:** Change 5a deletes the obsolete constants once Change 6 has removed the code that uses them.

#### L1

**Latent ridge case above the radar.** `calculosFLencimaRadar2()` joins every crossing of the flight level
into one ring. If the line of sight dropped back below the level beyond a ridge, the shadow would be filled
in and replaced by notches.

- **Where:** `inc.calculos.php:176`.
- **Effect:** none with the bundled data (all profiles only rise: no azimuth has more than one crossing).
  The checker builds a ridge profile to trigger it: a point 20 NM out, inside the ridge, shows as covered.
- **Fix:** Change 6A. The star polygon stays when every azimuth has exactly one crossing; otherwise it
  switches to the interval construction already used below the radar.

### Multi-radar

The breakdown is right: in 20,000 sampled points every one landed in the right "exactly k radars" layer,
for a 3-radar and a 9-radar run. Each level is the intersection of a radar group minus the union of all the
others, which is correct. Since Change 9 the polygon cache can no longer return stale results. Code:
`inc.multiCalculos.php`.

#### X3

**The `unica` layer is built, then `$kml` is overwritten.**

- **Where:** `inc.multiCalculos.php:128–129` builds it into `$kml`; `:232`, `:261` and `:297` reassign `$kml`.
- **Effect:** the union of all radars is missing from the output in `-2` mode; it only appears with `-u`.
  Reproduced.
- **Fix:** Change 7c. On its own, without the rest of Change 7, keep the `unica` folder in a separate
  variable and prepend it at line 297:

  ```php
  // before
  $kml = KML_create_folder('multiradar-directa', $kml_directa);
  // after
  $kml = $kml_unica . KML_create_folder('multiradar-directa', $kml_directa);
  ```

#### X5

**The "inversa" view matches radar names with `strpos`.**

- **Where:** `inc.multiCalculos.php:306`.
- **Effect:** a radar's folder also lists groups of radars whose name contains it: under `paracuellos1`
  it lists groups with only `paracuellos1-psr`; the checker shows `barajas` listing `barajasnorte-100`.
- **Fix (not in the patch):** split the group name on `,` and compare whole names, e.g.
  `in_array($sensor, explode(',', $nombre_grupos_radares), true)`.

#### X6

**Radar groups grow as 2^N − 1** (same as S3).

- **Where:** `multicobertura()` and `populate_cache()`.
- **Effect:** 9 radars = 511 groups, 1,323 boolean operations, 57–71 s for one flight level, about 8 h for
  FL1–400.
- **Fix:** Changes 7 + 8 (successive splitting, see [Change 8](#change-8)): 327 operations and 9.3 s for
  9 radars at FL150, with per-group areas identical (largest difference 0.000 km² out of 678,762 km²).
  The checker target is under 30 s.

### Output files, code and data

#### O2

**Multi output is `RESULTADOS/MULTI/<FL>.kml` (or `.kmz`) with no radar set in the name.**

- **Where:** `main.php:417`; the empty `RESULTADOS/MULTI/<FL>/` folder comes from `main.php:382`.
- **Effect:** each multi run replaces the previous one at the same level, whatever radars it used. An empty
  `MULTI/<FL>/` folder is also created.
- **Fix (not in the patch):** put the radar set in the `$filename` passed to `KML_write()` (for example the
  sorted sensor names joined with `_`, or a short hash when the list is long), and remove the
  `crearCarpetaResultados(... . $nivelVuelo)` call at line 382 or write the file into that folder.
  `KML_write()` already adds the level and the extension (O1).

#### O5

**Dead code.**

- **Where:** `inc.calculos.php`: `marchingSquares` (`:905`), `midpoint`, `buildPolygonsFromSegments`,
  `tracePolygon`, `pointKey`, `edgeKey` (about 220 lines, all ending in `die()`); `countSetBits`
  (`inc.auxiliares.php:79`, would crash on its `global` line); `EtaEstimator.php` loaded at `main.php:33`
  but unused.
- **Effect:** noise for readers and PHPStan.
- **Fix:** delete them. After Changes 6–8, also delete `create_unica()`, `populate_cache()`,
  `cache_operation()` and the `cache/polygons/` folder (`inc.multiCalculos.php`), and `getCached()`
  (`inc.auxiliares.php`, only `calcula_vertices_interseccion()` uses it).

#### O6

**`sesolles.rdb` points to `sesolles_EGM96_k.scr`, which is not in the data folder.**

- **Where:** `spain.tsk/radar_data.rbk/`.
- **Effect:** selecting sesolles exits.
- **Fix:** add the screening file or fix the reference in the `.rdb`. Data, not code.

### Maths: errors

No error in the core geometry changes the maps by much. Checked and correct: the maximum coverage angle
(law of cosines on the 4/3-Earth model), the conversion of central angle to ground distance, and the "wall"
beyond the last screening point. The wall assumes the last screening point is the highest-elevation one,
and it is on 99.9% of azimuths.

#### E3

**The union step is fragile** (same as S1). Sectors are widened 20 m sideways and azimuths are rounded to
5 decimals (the "FL22" commit `8206537`) so that the union library copes.

- **Where:** `create_poligonos_cobertura()`, `inc.calculos.php:357`.
- **Effect:** the library once returned an empty result silently, and threw `PolyBoolException` on valid
  barajas input. On real data it misplaces 0.02–0.2% of points below the radar (checker: 13 of 25,000
  sampled points, target ≤ 5). It is also 97% of the time below the radar (0.85–1.7 s per level).
- **Fix:** Change 6D traces the outline directly from the per-azimuth distance intervals: no union, no
  20 m margin, no rounding. 0.00–0.02% wrong points, 0.05–0.15 s per level.

#### E4

**Terrain shadow.** The terrain floor is drawn point to point. Behind a ridge, the real floor is the line of
sight from the radar.

- **Effect:** +0.2–3.8% coverage near radar height, about 0 from FL100 up.
- **Fix:** Change 6B, behind the flag `BERTA_PERFIL_ESCALONADO` (defined in `main.php`, `false`, read by no
  code until Change 6B): the floor follows the highest line of sight so far. Turn it on only after
  answering [Q1](#q1).

#### E6

**`W += 0.01` covers for flight-level circles that pass exactly through a terrain point.**

- **Where:** `inc.calculos.php:184` and `:291`.
- **Effect:** no count errors in 3,600 radar-level runs; the checker finds 2 of 9,000 wrong at exact levels.
- **Fix:** Change 6C decides inside/outside once per point and drops the workaround.

#### E7

**When the wall top is capped, only the y coordinate is replaced**, so the point leaves the range line.

- **Where:** `create_muro()`, `inc.calculos.php:230`.
- **Effect:** triggers in 140 of 1,800 runs for monflorite, but both points stay above FL400, so nothing
  visible. The checker marks it MANUAL: verify in code review.
- **Fix:** Change 6A keeps the point on the ray (`create_muro()` returns a list of points).

### Precision

#### P1

**Vertex formula: the longitude step is approximate**, and every vertex is shifted 20 m sideways for the
union overlap.

- **Where:** `calcula_vertices_interseccion()`, `inc.calculos.php:701`.
- **Effect:** up to 80 m at 250 NM, 300 m at 60°N against an exact sphere (checker: above-radar vertices
  up to 22 m off).
- **Fix:** Change 6E, exact spherical formula `destino()`. Also 2.7× faster (0.31 vs 0.86 µs per vertex).

#### P2

**Sphere instead of the real Earth shape (WGS84).**

- **Effect:** 120–235 m at 50 NM, about 1.1 km at 250 NM. A single local radius (Euler) is not enough:
  diagonal azimuths still err by 180 m.
- **Fix:** Change 6E, Vincenty geodesic behind the flag `BERTA_ELIPSOIDE_WGS84` (+4 ms per level). These
  figures assume PREDICT's distances are true ground distances on a 6,371 km sphere: turn the flag on only
  after answering [Q2](#q2).

P3 (arc drawn as straight chords: ≤ 4.4 m at 0.5° steps, 17.6 m at 1°) needs no change.

### Speed

#### S2

**The terrain profile is recomputed on every flight level**, and every segment is tested against the level.

- **Effect:** FL1–400: paracuellos1 20 s, canchoblanco 88 s, alcolea 8 s (checker: paracuellos1 21.6 s,
  target < 12 s).
- **Fix:** Changes 6B + 6C: profile once per radar, fast skipping of segments that cannot cross the level.
  2.0 s, 5.1 s and 0.6 s with the patch, identical crossing points.

S1 = [E3](#e3) and S3 = [X6](#x6).

### Decisions

#### Q1

Confirm what PREDICT's screening points are: terrain/horizon points, or an already-computed shadow line.
That decides whether to turn on `BERTA_PERFIL_ESCALONADO` ([E4](#e4)). Record the answer in
`tests/fix-decisions.json` as `"Q1"`.

#### Q2

Compare one BERTA level against a PREDICT coverage export, to confirm PREDICT's Earth radius and that its
distances are true ground distances. That decides `BERTA_ELIPSOIDE_WGS84` ([P2](#p2)). Record the answer as
`"Q2"`.

## Pending changes

Pending: **5a, 6 (A–E), 7 and 8**. Their code is in
[`tests/prototype/proposed-fixes.patch`](../tests/prototype/proposed-fixes.patch), which holds only these
pending changes (plus `BERTA_VERSION_CACHE` 1 → 2 in `main.php`, so every single-radar cache is
recomputed) against the current code (`5ecd0ea`). The changes already applied (1, 2, 3, 4, 5b, 5c, 9, 10,
11) are in their commits, see *Resolved*. Apply everything at once from the repository root:

```
git apply tests/prototype/proposed-fixes.patch
```

On a copy of `5ecd0ea` the patch takes the checker from 16 to 24 FIXED with no regressions: M4, L1, X3,
X6, E3, E6, P1 and S2 become fixed, and E4 and P2 become MANUAL (implemented behind their flags, waiting for
Q1 and Q2). X5, O2, O5 and O6 stay open, since the patch does not cover them. If the code changes before
the patch is applied and it no longer applies cleanly, the sections below say where each part goes.

Across all of them, measured on the patched copy (calculation only, both flags off):

| Check | Before | After |
| --- | --- | --- |
| paracuellos1, FL1–400 single-radar | 19.9 s | 1.96 s |
| canchoblanco, FL1–400 single-radar | 88.0 s | 5.1 s |
| alcolea, FL1–400 single-radar | 8.2 s | 0.59 s |
| 9 radars, multi-radar at FL150 (cold cache) | 68 s, 1,323 boolean ops | 9.3 s, 327 ops |
| Crossings vs. independent prototype (9 radars × all azimuths × 400 FL = 1.87 M lists) | — | 0 differences, 0 parity errors |
| Polygons vs. per-azimuth intervals, 8 cases × 5,000 points | 0.02–0.2% wrong below radar | 0.00–0.02% |
| `unica` layer in `-2` output | missing | present |
| Vertex position error vs. exact sphere | up to 80 m at 250 NM | 0 m |

After applying: `php -l` on the changed files, then `vendor/bin/phpstan analyse`, then the checker.
PHPStan goes from 25 findings to 22. The new ones are "always false" notes in `perfil_cartesiano` and
`destino` while `BERTA_PERFIL_ESCALONADO` and `BERTA_ELIPSOIDE_WGS84` are `false`.

### Change 5a

Fixes M4. Delete `inc.calculos.php:6–12` (the two comment lines and the constants
`BERTA_INTERSECTION_TOLERANCE_LIMIT_NM`, `_RAD`, `_M`, `BERTA_MALLA_TOO_SMALL_CHECK` and
`BERTA_INTERSECTION_CACHE_TOLERANCE`). Only the code that Change 6 replaces uses them, so it goes together
with Change 6 (when editing by hand, after it, so the line numbers below still hold).

### Change 6

Fixes L1, E3, E6, E7, P1, P2, S2 and adds E4 (flag). Replaces **`inc.calculos.php:168–825`**: from the
`/**` above `* CASO A` down to the closing `}` of `calcula_vertices_interseccion()`, just before the
Ramer–Douglas–Peucker comment. Parts A–E, pasted in that order, are the new block. It removes
`create_matriz_obstaculos()`, `create_matriz_intersecciones()`, `create_poligonos_cobertura()` and
`calcula_vertices_interseccion()`; nothing else calls them. `calculaCoordenadasCono()`, `polarToLatLon()`
and everything from the Ramer–Douglas–Peucker comment down stay.

- **Part A — `calculosFLencimaRadar2()`, `create_muro()`, `calculosFLdebajoRadar2()`.** Same signatures as
  the functions `calculosFL()` already calls. Above the radar, the star polygon stays when every azimuth
  has exactly one crossing (all 3,600 radar-level cases tested); otherwise it uses the interval
  construction (L1). `create_muro()` returns a list of points, so the capped wall point stays on the range
  line (E7).
- **Part B — `perfil_cartesiano()`.** Each azimuth's terrain profile in the Earth-centred x/y plane, once
  per radar, cached in a `static` keyed by radar name. It also stores per segment the smallest x²+y² along
  it (`min2`), so part C can skip segments that cannot reach the level (S2). With
  `BERTA_PERFIL_ESCALONADO = false` the points are exactly the old ones; with `true`, hidden points are
  dropped and a corner point is added on the previous line of sight (E4).
- **Part C — `calcula_cruces()`, `cruces_segmento()`.** Replace `create_matriz_obstaculos()` +
  `create_matriz_intersecciones()` and return the same format (per azimuth, crossing distances in NM from
  the radar). Truncation at the maximum range angle by binary search (central angles are increasing in
  every bundled file). Each point's sign x²+y²−W² is computed once and shared by the two segments that meet
  there, so the crossing count always has the right parity without `W += 0.01` (E6). A first attempt that
  computed the sign per segment lost a crossing at FL25, where a terrain point sits exactly on the circle.
  One end inside: one root, numerically stable form. Both outside: two roots only if the closest point is
  inside. Both inside: none.
- **Part D — `intervalos_desde_cruces()`, `poligonos_desde_intervalos()`.** Replace
  `create_poligonos_cobertura()`. Crossings are paired into covered intervals ((c0,c1), (c2,c3)… below the
  radar; [0,c0], (c1,c2)… above). The outline is traced from directed edges (arcs per interval, radial
  stretches covered on one side only), chained into rings preferring left turns; radial sides longer than
  `BERTA_SUBDIVISION_RADIAL_NM` (10 NM) are subdivided. Output has the same shape as `getArray()`; holes are
  still sorted out by `KML_normalizePolygonsForKML()` (E3).
- **Part E — `destino()`, `destinoVincenty()`.** Replace `calcula_vertices_interseccion()`: exact
  spherical direct problem (P1), or Vincenty on WGS84 with `BERTA_ELIPSOIDE_WGS84` (P2; checked: 111,319.49 m
  east along the equator gives 1.0000000°, 110,574.39 m north gives 1.0000000°).

**Verify:** `php main.php -r paracuellos1 -s 20 -z -f` gives essentially the same coverage as before, about
16× faster; `-s 100` still gives one polygon with 720 vertices. `tests/measurements/patched_vs_prototype.php`
compares the result with the reference; the checker should report L1, E3, E6, P1, S2 as fixed, and E4 and P2
as MANUAL (implemented, waiting for Q1/Q2 to decide the flag). The `Contorno abierto` error appeared 0 times in a sweep of 10 radars × FL1–400.

### Change 7

Fixes X3 and, with Change 8, X6. `multicobertura()` takes the regions from `multi_refinamiento()` instead
of building all 2^N − 1 groups through `populate_cache()` and `cache_operation()`. Each region is keyed by
the exact set of radars covering it (`"barajas,paracuellos1"`). KML folders (`unica`,
`multiradar-directa`, `multiradar-inversa`, `multiradar-union`) and placemark names stay the same.

- **7a:** replace `inc.multiCalculos.php:126–264`, from `logger(" I> Creando cobertura única/suma");` to the
  closing `}` of the `foreach ($vsr as $numero_solape => $grupo_solape)` loop, just before the
  `// Estructura para meter los kml de los polígonos en carpetas` comment, with the new block from the
  patch. The per-level union calls `MR\Algorithm::unionMany` directly instead of `create_unica()`.
- **7b:** delete the debug line `print "\t" . $nombre_grupos_radares . PHP_EOL;` (`:288`), which prints
  every group name to stdout.
- **7c:** keep the `unica` folder (`:297`), see [X3](#x3).

**Verify:** `rm -rf cache/multi && php main.php -2 -r "barajas paracuellos1 valladolid" -s 100 -z`:
`RESULTADOS/MULTI/100.kml` has a `<name>unica</name>` folder and the log shows
`Refinamiento multiradar: 6 zonas, 12 operaciones`. Repeating it logs `Multicobertura recuperada de la caché`.

### Change 8

New function `multi_refinamiento()`, appended at the end of `inc.multiCalculos.php`. Radars are added one at
a time: adding radar S splits every region P into P∩S and P−S and adds S − (union so far); empty regions are
dropped and the difference is skipped when S does not touch P. The work follows the overlap regions that
exist (93 for 9 radars at FL150), not the 2^N − 1 groups. The disk cache (`cache/multi/`) is keyed by the
SHA-1 of the level, the radar names and the serialized input polygons, so any change to a single-radar
coverage misses the cache.

**Verify:** with `barajas paracuellos1 valladolid alcolea canchoblanco erillas monflorite valdespina
paracuellos2` at FL150, every one of the 93 regions has the same area as the old group; point sampling of
the KML (`tests/measurements/multi_levels_sampling.php`) gives 0 wrong levels.

## Resolved

| ID | Issue | Fixed by |
| --- | --- | --- |
| M1 / E1 | PSR range converted to metres twice, so `acos` was NaN and every `*-psr` radar was empty | Change 2 · `920416b` |
| M2 | Mono cache key was only radar + level: `-c` ignored with a warm cache | Change 11 · `6ffef73` |
| M3 | Mono cache only invalidated by the `.rdb` date, not by the `.scr` | Change 11 · `6ffef73` |
| M5 / E2 | Range too short for the level gave NaN (`acos` without clamp) | Changes 5b + 5c · `a3a0207` |
| M6 | Malformed screenings accepted silently or crashed PHP; forced-range log divided NM by 1852 | Changes 4 + 10 · `d275919` |
| X1 | Polygon cache keyed by `sha1(name . FL)`: another radar set got the previous set's result | Change 9 · `793f786` |
| X2 | Polygon cache ignored `-m`, cone, input dates and operation type | Change 9 · `793f786` |
| X4 | Empty single-radar result reached `ramer_douglas_peucker` and crashed the multi run | Change 5c · `a3a0207` |
| O1 | KMZ name without the flight level (overwritten every level), full path inside the zip, `! $res` never caught errors | `5ecd0ea` |
| O3 | `--screening-file` missing its `:` | `161aa2b` |
| O4 | Help listed `--rascal`, `--no-rascal` and `-p`, which did not work | `f2f3bb1` |
| O7 | Rule added during the fixes: a level without coverage produces no map file, above or below the radar | Change 5c · `a3a0207` |
| E5 | Feet constant was 1/3.2808 instead of 0.3048 (0.15 m at FL400) | Change 1 · `920416b` |
| E8 | Cone radius used a fixed 45°; now the `.rdb` half-angle from the vertical (0° = no cone) | Change 3 · `af810d4` |
| Q3 | `ConeOfSilence` is the half-angle measured from the radar's vertical; 0° means no cone | `502d66e` |

The code of the applied changes is in those commits.

## How the review was checked

Everything ran on a copy of the repo at `ba079d8` with the bundled `spain.tsk` data, PHP 8.3 and PHPStan 2.1.
The scripts behind every number are in `tests/measurements/` (one per measurement, see `tests/README.md`)
and the reference implementation in `tests/prototype/reference.php`.

| Check | What was done | Result |
| --- | --- | --- |
| Syntax | `php -l` on every file | Clean |
| Static analysis | PHPStan level 5 with the dead-code rules | 27 findings: 2 real (duplicate `version` key; call to undefined `generateMatlabFiles`, removed in `9f5719b`), the rest dead code |
| Mono geometry | Vertex formula against an exact spherical calculation | Within ~20 m; ~80 m at 250 NM in Spain |
| Mono area | 4 radars at FL30–FL250 against a shadow-aware reference | Within 0.0–0.5% |
| Mono edge cases | PSR radars, forced range (`-m`), cone (`-c`) | PSR and cone bugs found |
| Multi breakdown | 20,000 random points: single-radar coverage count vs. the layer they land in | 0 mismatches with a cold cache, for 3 and 9 radars |
| Multi caching | Same level re-run with a different radar set | 53% of points on the wrong level (fixed, X1) |
