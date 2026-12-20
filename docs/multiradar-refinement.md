# Multi-radar coverage by incremental refinement

This document explains how BERTA computes multi-radar coverage: for every flight level, the regions
covered by **exactly** a given set of radars (only alcolea; alcolea and barajas; all three of alcolea,
barajas and monflorite; …). It describes the incremental refinement that replaced the original
"all groups" method, why it avoids unnecessary polygon operations, and how to implement or check it in
another language (the MATLAB version of BERTA, for example).

Reference implementation (PHP): `multi_refinamiento()` and `multicobertura()` in `inc.multiCalculos.php`
(review items X6/S3, Changes 7 and 8).

## 1. The problem

Each radar gives one coverage polygon per flight level (possibly with holes and several parts). From N of
them BERTA must produce:

- **cells**: for every non-empty set of radars G, the region covered by every radar in G and by no other
  radar in the run;
- per coverage level k (mono, double, triple, …), the union of all cells covered by exactly k radars;
- the union of all radars (the `unica` layer).

## 2. The original method and why it was expensive

The original code enumerated **every** non-empty subset of radars, 2^N − 1 of them, and built each
cell as "intersection of the members minus the union of the non-members":

```
for every subset G of the N radars (2^N − 1 subsets):
    cell(G) = ⋂ { P_r : r ∈ G }  −  ⋃ { P_r : r ∉ G }
```

Most of those subsets are empty in practice: radars far apart never overlap, so any group that contains
both is empty, and so is any larger group containing them. The method still paid for all of them. For
9 radars that is 511 groups and **1,323 boolean operations**, about 60–70 s per flight level (around 8
hours for FL1–400).

## 3. Incremental refinement

Radars are added **one at a time**. The current state is a set of cells, each labelled with the exact set
of radars covering it, plus the union of the radars added so far. Adding radar S with polygon P_S:

1. **Every existing cell C is split in two:**
   - `C ∩ P_S`: the part also covered by S. Its label gains S.
   - `C − P_S`: the part not covered by S. Its label does not change.
2. **The new radar's own region** `P_S − U` (U = union of the previous radars) becomes a new cell
   labelled `{S}`.
3. **The union is updated:** `U = U ∪ P_S`.
4. **Empty results are dropped.** If `C ∩ P_S` is empty, S does not touch C at all: C is kept as it is
   and `C − P_S` is not computed (it would be C itself).

```
cells = {}                     # label (sorted radar list) -> polygon
U = empty
for each radar S, in a fixed order (sorted by name):
    next = {}
    for each (label, C) in cells:
        I = intersect(C, P_S)
        if I is empty:
            next[label] = C                    # S does not touch C: no difference needed
        else:
            next[label + S] = I
            D = difference(C, P_S)
            if D is not empty: next[label] = D
    if U is empty:  own = P_S;  U = P_S
    else:           own = difference(P_S, U);  U = union(U, P_S)
    if own is not empty: next[{S}] = own
    cells = next
return cells, U
```

**Why it is correct.** By induction: after adding the first k radars, each cell is exactly the region
covered by its label's radars and by none of the other k − |label| radars. Splitting each cell by P_S
keeps that property for k + 1 radars, and `P_S − U` is exactly the region covered by S alone among them.
Cells never overlap and together they cover U. The result does not depend on the order in which radars
are added (only the labels' internal order, which is sorted).

**Why it is cheaper.** The work follows the number of overlap regions that **actually exist**, not the
2^N − 1 possible ones. Each step costs at most 2 operations per existing cell plus 2 for the own region
and the union, and cells that S does not touch cost a single intersection.

## 4. Measured cost

9 radars at FL150 (alcolea, barajas, canchoblanco, erillas, monflorite, paracuellos1, paracuellos2,
valdespina, valladolid), added in alphabetical order:

| Radar added | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Cells after it | 1 | 3 | 6 | 12 | 15 | 25 | 43 | 67 | 93 |
| Operations in the step | 0 | 4 | 8 | 14 | 16 | 31 | 49 | 83 | 122 |
| Time of the step | 0.0 s | 0.1 s | 0.4 s | 0.7 s | 0.5 s | 1.4 s | 1.3 s | 3.1 s | 2.4 s |

| Method | Groups or cells | Boolean operations | Time per level |
| --- | --- | --- | --- |
| All 2^N − 1 groups (original) | 511 groups | 1,323 | ~60–70 s |
| **Incremental refinement** | **93 cells** | **327** | **~10 s** |

The cost of a step grows with the number of cells that already exist, which is why the last radars take
longest. A good order (radars that overlap little first) can keep the intermediate cell count lower, but
any order gives the same cells.

## 5. Results

Checked against the original method on the same 9 radars: every one of the 93 cells has the same area as
the corresponding original group (largest difference 0.000 km² out of 678,762 km²). Point sampling of the
written KML gives 0 points on the wrong coverage level and 0 points in two levels
(`tests/measurements/multi_levels_sampling.php`; checker items X1, X2, X6, X7).

## 6. From cells to the KML layers

`multicobertura()` builds the output from the cells:

- **`unica`**: the union U.
- **`multiradar-directa`**: the cells grouped by level k = number of radars in the label.
- **`multiradar-inversa`**: for each radar, the cells whose label contains it. The label is split into
  whole radar names, because a substring test would put `paracuellos1-psr` cells under `paracuellos1`
  (review item X5).
- **`multiradar-union`**: per level k, the union of its cells (they do not overlap, so this only merges
  touching borders).

When rings are written to KML, a hole may touch its outer ring at a vertex: the triple-coverage zone is a
hole of the level-2 union that touches it where two double cells meet. Ring nesting must therefore be
decided with a vertex that is **not** on the candidate container's border, or the hole is turned into a
filled polygon (review item X7, `anilloDentroDe()` in `inc.guardar.php`).

### Input normalization

The PHP implementation does not call the library's public `intersect()`/`difference()`/`union()`: it runs
one sweep (`MR\Algorithm::combine()` of `segments()`) per pair and selects both results from it. Those
internal pieces skip the input normalization that the public operations do first
(`Algorithm::normalizeInputs()`: snap vertices closer than a tolerance, insert vertices that lie on an
edge). Coverage outlines can contain near-coincident vertices: pinches about 1e-13° wide, or zero-width
spikes A→B→A′ with A′ about 1e-12° from A. Without normalization the sweep fills the wrong side and drops
almost a whole radar. Aspontes + sesolles at FL010 gave a union of 101,201 km² instead of 143,587 km²,
and 4 of 97 single-radar levels tested lost 90–98 % of their area.

`normalizarEntradasBarrido()` therefore normalizes **all** radar polygons in one call before refining,
with the library's own function: `Algorithm::normalizeInputs($polygons)`. That function became public in
martinez-rueda-php 3.1, which BERTA requires (`composer.json`, and `main.php` stops with an error if an older
version is installed). Because BERTA's coordinates have full precision, the tolerance is
`Algorithm::TOLERANCE` (1e-12°), so no vertex moves further than that. Normalizing all radars together
also merges near-coincident vertices from different radars. This happens once per level, and only on a cache
miss: 18 ms of the 2.1 s for 9 radars at FL150. Cells and unions produced by the sweep are not normalized again. Later
public calls on them (`unionMany()` for the per-degree layers) normalize by themselves. Checker
item X8 tests that the per-degree areas add up to the union.

## 7. Cache and progress

- **Cache:** the result of a level is stored, gzip-compressed (`.ser.gz`), in `cache/multi/` under the SHA-1 of a cache version
  (`BERTA_MULTI_CACHE_VERSION`), the flight level, the radar names and the serialized input polygons. Any change to a single-radar coverage (new screening,
  forced range `-m`, cone `-c`, a fix in the maths) gives a different key, so stale results are never
  reused; `-f` does not need to clear it.
- **Progress:** the refinement logs when it starts, at most one progress line every
  `BERTA_PROGRESO_SEGUNDOS` (5 s) with the radar and cell being processed, and a summary with cells,
  operations and time. A cache hit logs one line.

## 8. Checklist for another implementation

- [ ] Radars are added in a fixed order and labels are sorted, so the same input gives the same labels.
- [ ] Each cell is split into `C ∩ P_S` and `C − P_S`; when the intersection is empty the cell is kept
      and the difference is skipped.
- [ ] The new radar's own region is `P_S − U`, computed before updating `U = U ∪ P_S`.
- [ ] Empty polygons are discarded at every step.
- [ ] Labels are compared as sets of whole radar names, never as substrings.
- [ ] Hole nesting in the output ignores vertices that lie on the container's border.
- [ ] With the 9 radars at FL150 the result has 93 cells after 327 boolean operations.
