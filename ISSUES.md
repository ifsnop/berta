# BERTA — issues

Issues found in the code and maths review of commit `ba079d8` (24 November 2026, bundled `spain.tsk` radar
data), with the proposed fix for each one and what has been fixed since.

- **Live status:** `php tests/verify_fixes.php` tests every item by running BERTA and comparing with an
  independent reference, and writes the result to [`tests/fix-status.md`](tests/fix-status.md). Use
  `--only=X5,O2` for single items, `--quick` to skip the slow speed tests. See [`tests/README.md`](tests/README.md).
- **Decisions** (Q items) are recorded in `tests/fix-decisions.json`.
- **Regression against PREDICT** (item R1): BERTA's coverage is compared with the GeoTIFF exports of PREDICT
  in `tests/predict/` (`php tests/predict_geotiff_compare.php`; add sensors and levels in `cases.json`).
- **When an item is fixed:** move it from *Open* to *Resolved* below, with the commit.
- **Screening files and Earth model:** how BERTA reads a PREDICT `.scr` (what each node is, the radius of
  each azimuth, positions on WGS84) is in [`docs/predict-screening-geometry.md`](docs/predict-screening-geometry.md),
  written so that other implementations (MATLAB) can reproduce it.
- Line numbers are for the code as of 30 November 2026.

**Status — 30 November 2026:** 32 fixed (including the PREDICT regression test R1), 3 open (X5, O2, O5), 1 to confirm in review (E7).

Aliases from the maths review: E1 = M1, E2 = M5, S1 = E3, S3 = X6. P3 needs no change.

## Open issues

| ID | Area | Issue | Proposed fix |
| --- | --- | --- | --- |
| [X5](#x5) | Multi | "Inversa" view matches radar names by substring | compare whole names |
| [O2](#o2) | Output | Multi output name has no radar set: each run replaces the last | radar set in the file name |
| [O5](#o5) | Code | Dead code | delete |
| [E7](#e7) | Maths | Capped wall point moved off the range line | fixed in code; confirm in review |

#### X5

**The "inversa" view matches radar names with `strpos`.**

- **Where:** `inc.multiCalculos.php:200`.
- **Effect:** a radar's folder also lists groups of radars whose name contains it: under `paracuellos1`
  it lists groups with only `paracuellos1-psr`; the checker shows `barajas` listing `barajasnorte-100`.
- **Fix:** split the group name on `,` and compare whole names, e.g.
  `in_array($sensor, explode(',', $nombre_grupos_radares), true)`.

#### O2

**Multi output is `RESULTADOS/MULTI/<FL>.kml` (or `.kmz`) with no radar set in the name.**

- **Where:** `main.php:411`; the empty `RESULTADOS/MULTI/<FL>/` folder comes from `main.php:376`.
- **Effect:** each multi run replaces the previous one at the same level, whatever radars it used. An empty
  `MULTI/<FL>/` folder is also created.
- **Fix:** put the radar set in the `$filename` passed to `KML_write()` (for example the sorted sensor names
  joined with `_`, or a short hash when the list is long), and remove the
  `crearCarpetaResultados(... . $nivelVuelo)` call at line 376 or write the file into that folder.
  `KML_write()` already adds the level and the extension (O1).

#### O5

**Dead code.**

- **Where:**
  - `inc.calculos.php`: `marchingSquares` (`:632`), `midpoint`, `buildPolygonsFromSegments`, `tracePolygon`,
    `pointKey`, `edgeKey` (about 220 lines, all ending in `die()`);
  - `inc.multiCalculos.php`: `create_unica` (`:61`), `populate_cache` (`:242`), `cache_operation` (`:333`), no
    longer called since Changes 7 and 8, and the `cache/polygons/` folder they wrote;
  - `inc.auxiliares.php`: `getCached` (`:12`, only the removed `calcula_vertices_interseccion()` used it) and
    `countSetBits` (`:79`, would crash on its `global` line);
  - `EtaEstimator.php`, loaded at `main.php:27` but unused.
- **Effect:** noise for readers and PHPStan.
- **Fix:** delete them, and `cache/polygons/` wherever BERTA runs.

#### E7

**When the wall top was capped, only the y coordinate was replaced**, so the point left the range line.

- **Where:** `create_muro()`, `inc.calculos.php:163`.
- **Status:** Change 6A rewrote `create_muro()` to return a list of points with the capped point on the
  range line. It had no visible effect before (140 of 1,800 runs for monflorite, both points above FL400),
  so the checker cannot observe the fix and reports MANUAL: confirm in code review.

## Screening interpretation and Earth model (Q1, Q2, E4, P2)

Answered with the PREDICT specification (`docs/SASSC-PREDICT-SRS-ALG-LOS.md`) and the PREDICT screening of
sesolles; details, formulas, evidence and test vectors in
[`docs/predict-screening-geometry.md`](docs/predict-screening-geometry.md).

- **Q1:** a screening node is a node of PREDICT's minimum visible height profile, already processed: hidden
  terrain removed and replaced by straight sight lines, plus the sensor limits (minimum elevation ray,
  slant-range wall, maximum height) and sea-level thinning (SRS 3.4.7, 3.6, 3.7, 4.1.1.3.1).
  **E4 does not apply:** applying a staircase floor would shade an already shaded profile (on sesolles it
  would drop 19,419 real nodes), so the `BERTA_PERFIL_ESCALONADO` option was removed.
- **Q2:** PREDICT computes each azimuth on a sphere of radius `k · R_dir(radar latitude, azimuth)`, `R_dir`
  being the WGS84 radius of curvature in that direction; a node's central angle times that radius is the
  geodesic ground distance, and positions lie on the WGS84 geodesic (SRS 3.2.2, 3.2.2.3). The range is
  slant. On sesolles, the slant distance to the range wall is 463,000 m with a spread of 1,823 m using a
  6,371 km sphere and 2.9 m RMS using `k · R_dir` (once PREDICT's 2.9° range polygon is accounted for).
  Against PREDICT's own coverage export of sesolles at 1,000 ft, BERTA agrees on 99.95 % of pixels (IoU
  99.86 %, no shift); with the old 6,371 km sphere it was 99.75 % (IoU 99.31 %). That comparison is now
  the regression test R1 (`tests/predict/`, `tests/predict_geotiff_compare.php`).
- **Vertical reference:** EGM96 heights are above mean sea level, the same reference as BERTA's flight
  levels: no conversion. The sea is at exactly 0 m in the sesolles screening.
- **P2 (fixed):** BERTA used `distance = angle · k · 6,371 km` and placed points on a sphere. Both are
  replaced: one radius `k · R_dir` per azimuth in the whole 2D calculation (`perfil_cartesiano()`,
  `calcula_cruces()`, `calculaAnguloMaximaCobertura()`, `create_muro()`), and `destino()` always solves
  the WGS84 direct geodesic problem (the `BERTA_ELIPSOIDE_WGS84` option was removed). The two old errors
  partly cancelled on the axes and added up on diagonals: 340 m at 100 NM and 830 m at 250 NM on a 45°
  azimuth from sesolles; fixing only one of them would have been worse (up to 1.2 km).
- **M7 (fixed):** a version 2 screening is now rejected unless `CentralAngle k_factor` and
  `HeightReference EGM96`; BERTA warns when its position or range differ from the `.rdb`.

## Resolved

| ID | Issue | Fixed by |
| --- | --- | --- |
| M1 / E1 | PSR range converted to metres twice, so `acos` was NaN and every `*-psr` radar was empty | Change 2 · `920416b` |
| M2 | Mono cache key was only radar + level: `-c` ignored with a warm cache | Change 11 · `6ffef73` |
| M3 | Mono cache only invalidated by the `.rdb` date, not by the `.scr` | Change 11 · `6ffef73` |
| M4 | Tolerance constant mixed NM and metres (20 NM ÷ Earth radius in metres) | Change 5a · 30 Nov 2026 |
| M5 / E2 | Range too short for the level gave NaN (`acos` without clamp) | Changes 5b + 5c · `a3a0207` |
| M6 | Malformed screenings accepted silently or crashed PHP; forced-range log divided NM by 1852 | Changes 4 + 10 · `d275919` |
| M7 | Screening v2 header (`CentralAngle`, `HeightReference`) read but not validated; duplicate `version` key | `9570030` (key) · 30 Nov 2026 |
| L1 | Above the radar, several crossings per azimuth were joined into one ring (latent ridge case) | Change 6A · 30 Nov 2026 |
| X1 | Polygon cache keyed by `sha1(name . FL)`: another radar set got the previous set's result | Change 9 · `793f786` |
| X2 | Polygon cache ignored `-m`, cone, input dates and operation type | Change 9 · `793f786` |
| X3 | `unica` layer built, then overwritten: missing from `-2` output | Change 7c · 30 Nov 2026 |
| X4 | Empty single-radar result reached `ramer_douglas_peucker` and crashed the multi run | Change 5c · `a3a0207` |
| X6 / S3 | Multi-radar groups grew as 2^N − 1 (9 radars: 1,323 operations, ~60 s per level) | Changes 7 + 8 · 30 Nov 2026 |
| X7 | Per-level union showed the triple zone as double (paracuellos1 + alcolea + monflorite, FL150: 7.6% of points). `KML_normalizePolygonsForKML()` tested ring nesting with the first vertex; a hole touching its outer ring there became a second outer polygon and was filled. Present before the 2026 changes; now decided with the first vertex not on the candidate's border | `anilloDentroDe()` · 30 Nov 2026 |
| O1 | KMZ name without the flight level (overwritten every level), full path inside the zip, `! $res` never caught errors | `5ecd0ea` |
| O3 | `--screening-file` missing its `:` | `161aa2b` |
| O4 | Help listed `--rascal`, `--no-rascal` and `-p`, which did not work | `f2f3bb1` |
| O6 | `sesolles.rdb` pointed to a missing `.scr` | data · `2501f6f` |
| O7 | Rule added during the fixes: a level without coverage produces no map file, above or below the radar | Change 5c · `a3a0207` |
| E3 / S1 | Fragile polygon union below the radar (20 m overlap, rounded azimuths): 0.02–0.2% of points wrong | Change 6D · 30 Nov 2026 |
| E4 | Staircase terrain floor: not applicable, the PREDICT screening already includes the shadow (Q1) | option removed · 30 Nov 2026 |
| E5 | Feet constant was 1/3.2808 instead of 0.3048 (0.15 m at FL400) | Change 1 · `920416b` |
| E6 | `W += 0.01` workaround instead of a robust inside/outside classification | Change 6C · 30 Nov 2026 |
| E8 | Cone radius used a fixed 45°; now the `.rdb` half-angle from the vertical (0° = no cone) | Change 3 · `af810d4` |
| P1 | Approximate vertex formula (up to 80 m at 250 NM) plus 20 m sideways offset | Change 6E · 30 Nov 2026 |
| P2 | Earth model: 6,371 km sphere instead of PREDICT's `k · R_dir` per azimuth and WGS84 positions | 30 Nov 2026, see above |
| S2 | Terrain profile recomputed on every level: paracuellos1 FL1–400 took ~22 s, now ~4 s with KML | Changes 6B + 6C · 30 Nov 2026 |
| Q1 | What are PREDICT's screening points? Minimum visible height profile, already processed | `tests/fix-decisions.json` |
| Q2 | Which Earth radius and distances? `k · R_dir` per azimuth, WGS84 geodesic distances, slant range | `tests/fix-decisions.json` |
| Q3 | `ConeOfSilence` is the half-angle measured from the radar's vertical; 0° means no cone | `502d66e` |

## Applied changes

All the changes proposed in the review are applied; each one is in its commit.

| Change | What it did |
| --- | --- |
| 1 | Feet constant 0.3048 (E5) |
| 2 | PSR range kept in NM; `-m` no longer overridden for PSR (M1) |
| 3 | Cone radius from the `.rdb` half-angle (E8) |
| 4, 10 | Forced-range log in NM; malformed screenings stop with `E>` (M6) |
| 5a | Obsolete constants removed (M4) |
| 5b, 5c | `acos` clamp; a level without coverage writes no file; empty rings skipped in multi (M5, X4, O7) |
| 6A–E | New single-radar block: profile once per radar (S2), robust crossings (E6), outline traced from the per-azimuth intervals with no polygon union (E3), several crossings above the radar (L1), wall point on the range line (E7), exact positions (P1) |
| 7, 8 | Multi-radar by incremental refinement, `unica` layer kept (X3, X6) |
| 9 | Polygon cache keyed on input content (X1, X2) |
| 11 | Mono cache per cone variant, signed with its input data (M2, M3) |
| P2 | Radius `k · R_dir` per azimuth and WGS84 positions everywhere, cone included |
| M7 | Screening v2 header validated |

Measured results (calculation only unless stated):

| Check | Before the review fixes | Now |
| --- | --- | --- |
| paracuellos1, FL1–400 single-radar, with KML | ~22 s | ~4 s |
| 9 radars, multi-radar at FL150 (cold cache) | ~60–70 s, 1,323 boolean ops | ~12 s, 327 ops |
| Crossings vs. independent reference (10 radars × all azimuths × 400 FL = 2.16 M lists) | — | 0 differences, 0 parity errors |
| Polygons vs. per-azimuth intervals, 8 cases × 5,000 points | 0.02–0.2% wrong below radar | 0.00% |
| Multi-radar layers vs. point sampling (9 radars, 20,000 points) | 53% wrong with a warm cache from another radar set | 0% |
| Vertex position vs. PREDICT model (sesolles FL300) | up to ~900 m | 0.00 m |
| PHPStan findings | 27 | 16 (debug `if`s and the dead code of O5) |

Caches: `BERTA_VERSION_CACHE` is 2, so single-radar caches from before these changes are recomputed
automatically. Multi-radar results now go to `cache/multi/`; `cache/polygons/` can be deleted.

## How the review was checked

Everything ran on a copy of the repo at `ba079d8` with the bundled `spain.tsk` data, PHP 8.3 and PHPStan 2.1.
The scripts behind every number are in `tests/measurements/` (one per measurement, see `tests/README.md`)
and the reference implementation in `tests/prototype/reference.php`.

| Check | What was done | Result |
| --- | --- | --- |
| Syntax | `php -l` on every file | Clean |
| Static analysis | PHPStan level 5 with the dead-code rules | 27 findings: 2 real (duplicate `version` key, fixed in `9570030`; call to undefined `generateMatlabFiles`, removed in `9f5719b`), the rest dead code |
| Mono geometry | Vertex formula against an exact spherical calculation | Within ~20 m; ~80 m at 250 NM in Spain |
| Mono area | 4 radars at FL30–FL250 against a shadow-aware reference | Within 0.0–0.5% |
| Mono edge cases | PSR radars, forced range (`-m`), cone (`-c`) | PSR and cone bugs found |
| Multi breakdown | 20,000 random points: single-radar coverage count vs. the layer they land in | 0 mismatches with a cold cache, for 3 and 9 radars |
| Multi caching | Same level re-run with a different radar set | 53% of points on the wrong level (fixed, X1) |
