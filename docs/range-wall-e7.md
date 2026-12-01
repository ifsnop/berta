# The range wall at the end of a screening profile (review item E7)

This document explains how BERTA closes each azimuth's visibility profile with a vertical "wall" at the
range limit, the bug the review found in it (E7), how it was fixed, and how to check an implementation.
It is written so that other implementations of BERTA (MATLAB, …) can review and reproduce it. It
complements [`predict-screening-geometry.md`](predict-screening-geometry.md), which defines the
per-azimuth geometry used here.

Reference implementation (PHP): `create_muro()` and its caller `calcula_cruces()` in `inc.calculos.php`.

## 1. What the wall is

A screening file gives, for each azimuth, PREDICT's minimum visible height profile (see
[section 2 of the geometry document](predict-screening-geometry.md#2-what-each-node-is-q1)). Older files
end at the last visible terrain node. Beyond that node the floor of visibility is the **sight line from the
radar through the last node** (SRS-ALG-LOS 3.4.7). Nothing is visible beyond the radar's range, so the
profile is closed with a **vertical wall at the range limit** of the flight level, up to a maximum height.

All coordinates are in the Cartesian plane of the azimuth, on its sphere of radius `Rk = k · R_dir`:

```
radar        A = (xa, ya) = (0, Rk + TowerHeight + TerrainHeight)
last node    B = (xb, yb) = ((Rk + h) sin c, (Rk + h) cos c)
range line   y = m · x,  m = tan(π/2 − α_max)         the radial at the maximum central angle α_max
top radius   R_top = Rk + MAX_WALL_HEIGHT              MAX_WALL_HEIGHT = 32,714.4 m (BERTA_MAX_WALL_HEIGHT)
```

`α_max` is the central angle where the slant range reaches the flight level (law of cosines, see
[section 3.1 of the geometry document](predict-screening-geometry.md#31-range-limit-of-a-flight-level)).
The range line is the straight line from the sphere's centre with that central angle, so "vertical"
means "along that radial".

```
                 top  T = (R_top cos a, R_top sin a), a = atan(m)
                  |
                  |   wall (along the range line y = m·x)
                  |
   A ------------ F   foot: where the sight line A→B meets the range line
      \     B  /
       terrain
```

## 2. Algorithm

```
function wall(A, B, m, Rk):
    dx = xb − xa;  dy = yb − ya
    den = dy − m·dx
    if den == 0: return []                  # sight line parallel to the range line: no wall
    t = (m·xa − ya) / den                   # A + t·(B − A) lies on y = m·x
    if t < 1: return []                     # the range line comes before the last node: no wall
    F = (xa + t·dx, ya + t·dy)              # foot of the wall
    R_top = Rk + MAX_WALL_HEIGHT
    if |F| ≥ R_top: return [F]              # foot already at or above the top: nothing else to add
    a = atan(m)
    T = (R_top·cos a, R_top·sin a)          # top, on the same range line
    return [F, T]
```

The caller appends the returned points to the profile and computes their crossings with the flight-level
circle like any other segment (last node → F → T). It does this **only when the last node is at most
30 km high**: profiles from current PREDICT already end in PREDICT's own wall, whose top is about 32.7 km
high (SRS-ALG-LOS 3.6), and must not get a second one.

```
if height(last node) ≤ 30000:
    for each point P in wall(A, B, m, Rk): add the segment previous → P to the crossing computation
```

## 3. The bug (E7) and the fix

The original code (commit `ba079d8`) built the top like this:

```
xil = R_top · cos(a);  yil = R_top · sin(a)
if yi > yil: yil = yi          # only y is replaced; xil is kept
return (xi, yi, xil, yil)
```

When the foot was already above the top, it raised the top's **y only**, keeping its x. The resulting point
`(xil, yi)` is **off the range line**, so the last segment of the wall was slanted instead of vertical.

The fix (Change 6A of the review) keeps every wall point on the range line:

- foot below the top: return the foot and the top, both on `y = m·x`;
- foot at or above the top: return the foot only, since no flight level reaches above it.

The PHP function also returns an empty list instead of `false`, and handles `den = 0`, which divided by
zero before.

**Visible effect:** none with the bundled data. The case "foot above the top" happens in 140 of 1,800
azimuth/level combinations for monflorite, always with both points above FL400, so no flight level crosses
the slanted segment. That is why the automatic checker cannot observe the fix and keeps E7 as MANUAL: it
has to be confirmed by reading the code.

## 4. Test vectors

`Rk = 8,500,000 m`, radar at `A = (0, 8,501,700)` (1,700 m above the sphere), `MAX_WALL_HEIGHT = 32,714.4 m`.

**Case 1: foot below the top.** Last node at `c = 0.010 rad`, `h = 2,500 m` → `B = (85,023.5829, 8,502,074.8785)`;
`α_max = 0.030 rad` → `m = 33.323332733`.

| Point | x (m) | y (m) | Height (m) | Central angle (rad) | y − m·x |
| --- | --- | --- | --- | --- | --- |
| F (foot) | 255,161.3040 | 8,502,825.0349 | 6,652.74 | 0.030000000 | 0 |
| T (top) | 255,943.0365 | 8,528,874.9665 | 32,714.40 | 0.030000000 | 0 |

The old code gives the same points here.

**Case 2: foot above the top.** Last node at `c = 0.010 rad`, `h = 9,000 m` → `B = (85,088.5818, 8,508,574.5535)`;
`α_max = 0.040 rad` → `m = 24.986665244`.

| Point | x (m) | y (m) | Height (m) | Central angle (rad) | y − m·x |
| --- | --- | --- | --- | --- | --- |
| F (foot), the only point returned | 341,353.2312 | 8,529,278.9185 | 36,106.89 | 0.040000000 | 0 |
| old code's second point | 341,217.5677 | 8,529,278.9185 | — | — | **3,389.78 m off the line** |

An implementation is correct if, for both cases, every returned point satisfies `y − m·x ≈ 0` (to about
1e−6 m) and has central angle `α_max`, and case 2 returns a single point.

## 5. Review checklist

- [ ] The top is `(R_top·cos a, R_top·sin a)` with `a = atan(m)`, so it lies on `y = m·x`, like the foot.
- [ ] When the foot is at or above `R_top`, only the foot is returned; no point is moved off the line.
- [ ] `den = 0` (parallel lines) and `t < 1` (range before the last node) return no wall, without errors.
- [ ] `R_top` uses the radius of the azimuth (`k · R_dir`), the same one as the rest of its geometry.
- [ ] The wall is added only when the last node is at most 30 km high (no second wall on PREDICT's).
- [ ] The test vectors of section 4 are reproduced.
