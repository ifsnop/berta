# Reading a PREDICT screening file: geometry and Earth model

This document explains how to turn a PREDICT screening file (`.scr`) into coverage positions the way
PREDICT itself defines them. It is written to be language-independent so that any implementation of
BERTA (PHP, MATLAB, …) can reproduce it, and it records the evidence behind each decision.

It answers two questions from the code review (`ISSUES.md`):

- **Q1 — what are the points in a screening file?** The minimum visible height profile already computed
  by PREDICT (terrain shadow and sensor limits included), not raw terrain.
- **Q2 — which Earth radius and distances does PREDICT use?** Each azimuth on its own sphere of radius
  `k · R_dir(latitude, azimuth)` of the WGS84 ellipsoid; central angles are geodesic ground distances
  divided by that radius; positions lie on the WGS84 geodesic. The range limit is a slant range.

Sources: `docs/SASSC-PREDICT-SRS-ALG-LOS.md` (PREDICT V25.04 SRS, cited below as *SRS* with its section
numbers) and `docs/SASSC-PREDICT-SSDD.md` (annex H repeats SRS 4.1.1.3.1). Everything was checked
against `spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr`, a version 2 file produced by PREDICT.

Reference implementation in BERTA (PHP): `radioDireccionalWGS84()`, `perfil_cartesiano()`,
`calcula_cruces()`, `calculaAnguloMaximaCobertura()`, `create_muro()` and `destino()` in
`inc.calculos.php`; header checks in `cargarDatosTerreno()` (`inc.cargarScreening.php`).

## 1. The file

PREDICT can write four output formats (SRS 4.1.1.3.1, table 2). **BERTA only accepts the first one**,
the format used operationally:

| Name | Vertical reference | Earth model | File name |
| --- | --- | --- | --- |
| EGM96 – 4/3 Earth model (best compatible with VERIFication V8) | EGM96 | 4/3 | `Screening_EGM96_k.scr` |
| EGM96 – 3/3 Earth model (experiment) | EGM96 | 3/3 | `Screening_EGM96_1.sld` |
| WGS84 – 3/3 Earth model (experiment) | WGS84 | 3/3 | `Screening_WGS84_1.sld` |
| WGS84 – 4/3 Earth model (experiment) | WGS84 | 4/3 | `Screening_WGS84_k.scr` |

### Header

Version 2 (current PREDICT output):

```
Site EXP_LE_SESOLLES
Version 2
Longitude 2.437613888888889        antenna longitude, decimal degrees, east positive
Latitude 41.77376388888889         antenna latitude, decimal degrees, north positive
CentralAngle k_factor              Earth model: "k_factor" = 4/3 sphere, "1" = 3/3 sphere
HeightReference EGM96              vertical reference of every height: EGM96 (geoid) or WGS84 (ellipsoid)
k_factor 1.333333                  k used for the calculation
TowerHeight 35.0                   antenna height above ground, m
Range 250.0                        range used by PREDICT, NM (the SRS calls it a "minimum range"; it is the
                                   slant range limit, see section 4.3)
TerrainHeight 1661.2135000000321   terrain height at the antenna, m, in HeightReference
720                                number of azimuths in a full circle (720 = 0.5° step)
```

Version 1 (older files, e.g. most of `spain.tsk`): `Site`, `k_factor`, `Method` (135 or 136),
`TowerHeight`, `Range` (0 in method 135 files), `TerrainHeight`, then the azimuth count. Version 1 has no
`CentralAngle` or `HeightReference`; **such files are taken as EGM96 4/3**.

**Validation** (BERTA stops with an error otherwise): `CentralAngle` must be `k_factor` and
`HeightReference` must be `EGM96`. A 3/3 file puts the angles on a different sphere; a WGS84 file puts
every height about 50 m too high in Spain (geoid undulation), and coverage would come out wrong
silently. It is also worth warning when the header latitude/longitude differ from the radar definition
(the radius depends on latitude) or when `Range` differs from the radar range.

*Pitfall when parsing:* the line `CentralAngle k_factor` contains the word `k_factor`. Match header keys
at the start of the line (`^k_factor\s+`), or a search for `k_factor` will read "HeightReference" as k.

### Azimuth blocks

```
AZIMUTH <j>            j = 0, 1, 2, … in order, no gaps; AZIMUTH 0 points north, then clockwise
<n>                    number of nodes
 ( <c> | <h> )         n lines: central angle c (radians) and height h (m)
```

The azimuth of block `j` is `az_j = j · 360° / count` (SRS 4.1.1.3.1: "this index value does not equal
the azimuth degree value" — with 720 azimuths, block 90 is 45°).

## 2. What each node is (Q1)

**The nodes are PREDICT's *lower visibility profile* (minimum visible height) for that azimuth, already
processed** (SRS 4.1.1.3.1: "for each visible node in the visibility profile"). PREDICT built it by
(SRS 3.4):

1. fusing terrain layers, the geoid and obstacles into a terrain profile;
2. removing every terrain node the radar cannot see (its elevation angle is lower than the highest one
   so far) and, where terrain becomes visible again, adding the point where the sight line meets the
   terrain (SRS 3.4.7). **In shadow areas the profile is the straight sight line**;
3. fusing it with the sensor's own limits: the minimum elevation angle ray, the slant maximum range
   and a maximum height (SRS 3.4.2, 3.5, 3.6);
4. thinning sea-level runs to one node every 0.1° of central angle (SRS 3.7).

Consequences for an implementation:

- **Use the nodes as they are.** Do not recompute a horizon or a "staircase" floor: the shadow is already
  applied. (BERTA's former `BERTA_PERFIL_ESCALONADO` option did that and was removed; on sesolles it
  would have dropped 19,419 real nodes and inserted false corners.)
- **Join consecutive nodes with straight lines in the Cartesian plane of the azimuth** (section 3), not
  with linear interpolation of height (SRS 3.2.4.1).
- **Start at the radar.** Insert the antenna, `(c = 0, h = TowerHeight + TerrainHeight)`, as the first
  point; the segment to the first node reproduces the minimum elevation ray.
- **End of the profile.** Two cases:
  - Files with the PREDICT wall (sesolles, current PREDICT): the last two nodes share the same central
    angle, at the slant range limit, the last one at the maximum height (about 32.7 km). Nothing to add.
  - Files without it (older method 136/135 files, or a truncated azimuth): beyond the last node the floor
    is the sight line from the radar through that node (SRS 3.4.7, end). Extend that line until it meets
    the range limit of the flight level, then add a vertical wall to the maximum height
    (`BERTA_MAX_WALL_HEIGHT` = 32,714.4 m). BERTA does this only when the last node is below 30 km
    (`create_muro()`; details, the E7 fix and test vectors in [`range-wall-e7.md`](range-wall-e7.md)).
- Only visible nodes are written; invisible sections are not.

Evidence in sesolles (720 azimuths, 342,917 nodes): the first node of every azimuth is at −5.0°
elevation (−5.09° to −4.93°), the minimum elevation ray; 3,883 nodes are at exactly 0 m, spaced
≤ 0.1000° — the SRS 3.7 rule; all 720 azimuths end in a vertical wall at the range limit up to
32,713–32,724 m. Seen from the radar, nodes never drop below the previous horizon by more than a few
metres (median 0.10 m, p99 4.5 m), as explained in section 5.

## 3. Geometry of one azimuth (Q2)

PREDICT works on a "conformal sphere" chosen per radial so that its curvature matches the WGS84
ellipsoid at the radar in the direction of the radial, enlarged by k to model refraction (SRS 3.2.2,
3.2.2.3). In BERTA terms, for azimuth block `j`:

```
a  = 6378137 m                 WGS84 semi-major axis
f  = 1 / 298.257223563         WGS84 flattening
e² = f (2 − f)
φ  = radar latitude (rad), α = az_j (rad)

M  = a (1 − e²) / (1 − e² sin²φ)^(3/2)      radius of curvature of the meridian (north–south)
N  = a / (1 − e² sin²φ)^(1/2)               radius of curvature of the prime vertical (east–west)
R_dir(α) = 1 / ( cos²α / M + sin²α / N )    Euler's directional radius
R'   = k · R_dir(α)                         radius of this azimuth's sphere
```

Every 2D step of that azimuth uses **this** `R'`:

```
radar        (x, y) = (0, R' + TowerHeight + TerrainHeight)
node (c, h)  (x, y) = ((R' + h) · sin c, (R' + h) · cos c)
flight level circle of radius W = R' + FL_m          (FL_m = FL · 100 ft · 0.3048, altitude AMSL)
crossing of a segment with that circle at (x, y):  central angle = atan2(x, y)
ground distance of a crossing:  d = central angle · R'   (metres; / 1852 for NM)
```

`d` is the geodesic distance on the WGS84 ellipsoid from the radar along azimuth `α` (SRS 3.2.2.3:
"(2) and (3) are equal by convention").

### 3.1 Range limit of a flight level

The radar range is a **slant** range `S` (the distance the radar measures; 250 NM = 463,000 m). On the
azimuth's sphere, the farthest central angle reachable at the flight level follows from the law of
cosines in the triangle (sphere centre, radar, target):

```
r_A = R' + TowerHeight + TerrainHeight,   r_F = R' + FL_m
cos α_max = (r_A² + r_F² − S²) / (2 r_A r_F)      clamp to [−1, 1]; α_max = 0 means no coverage
```

Truncate the profile at `α_max` and, if the last kept node is below 30 km, add the wall on the line
`y = x · tan(π/2 − α_max)` (section 2).

### 3.2 Crossings and coverage

For each segment of the profile (and of the wall), compute its crossings with the flight-level circle.
Classify each point once as inside (`x² + y² < W²`) or outside so that consecutive segments agree; then
the number of crossings has the right parity (odd above the radar, even below). The covered intervals
along the azimuth are, in ground distance: `[0, d0], (d1, d2), …` above the radar and `(d0, d1),
(d2, d3), …` below it.

## 4. From ground distance to latitude/longitude

A point at ground distance `d` on azimuth `α` is the **direct geodesic problem on WGS84**: start at the
radar, leave with azimuth `α`, travel `d` metres along the geodesic. BERTA uses Vincenty's formulae
(`destino()`):

```
b = a (1 − f)
U1 = atan((1 − f) tan φ1);  σ1 = atan2(tan U1, cos α1)
sin αe = cos U1 sin α1;  cos²αe = 1 − sin²αe;  u² = cos²αe (a² − b²) / b²
A = 1 + u²/16384 (4096 + u² (−768 + u² (320 − 175 u²)))
B = u²/1024 (256 + u² (−128 + u² (74 − 47 u²)))
σ = d / (b A); repeat until |Δσ| < 1e−12:
    cos 2σm = cos(2 σ1 + σ)
    Δσ = B sin σ (cos 2σm + B/4 (cos σ (−1 + 2 cos² 2σm) − B/6 cos 2σm (−3 + 4 sin² σ)(−3 + 4 cos² 2σm)))
    σ = d / (b A) + Δσ
φ2 = atan2(sin U1 cos σ + cos U1 sin σ cos α1, (1 − f) √(sin²αe + (sin U1 sin σ − cos U1 cos σ cos α1)²))
λ  = atan2(sin σ sin α1, cos U1 cos σ − sin U1 sin σ cos α1)
C  = f/16 cos²αe (4 + f (4 − 3 cos²αe))
L  = λ − (1 − C) f sin αe (σ + C sin σ (cos 2σm + C cos σ (−1 + 2 cos² 2σm)))
λ2 = λ1 + L
```

Checks: 111,319.4908 m east along the equator gives 1.0000000° of longitude; 110,574.3886 m north from
the equator gives 1.0000000° of latitude.

The cone of silence (a circle of horizontal radius `(FL_m − radar altitude) · tan(cone half-angle)`
around the radar) uses the same direct problem.

## 5. Vertical reference

Heights in an EGM96 screening (tower, terrain and every node) are above the EGM96 geoid, i.e. above mean
sea level. BERTA's flight levels are altitudes above mean sea level. **Both are in the same reference;
no conversion is needed.** In sesolles the sea comes out at exactly 0 m, which a WGS84 file would put
at about +50 m.

PREDICT computes the profile with ellipsoidal (WGS84) heights and converts each node to EGM96 with the
geoid undulation *at that node* (SRS 4.1.1.3.1). The heights in the file are therefore the sea-level
altitude of the sight line at each node. Because the undulation varies a few metres along a radial, a
node can sit a few decimetres to a few metres below the previous horizon when re-evaluated from the
radar; this is expected and is not hidden terrain.

## 6. Why the radius matters, and why k does not fix it

A BERTA version that converts `c` with a fixed sphere, `d_old = c · k · 6,371,000`, makes two errors:

1. **Angle to distance.** The relative error is `6,371,000 / R_dir(α) − 1`, between +0.11 % (north–south)
   and −0.26 % (east–west) in Spain. **k cancels**: PREDICT and BERTA both multiply by k; what differs is
   the radius k multiplies. k models refraction, not the shape of the Earth.
2. **Placement.** Putting the point on a sphere instead of on the WGS84 geodesic.

Error in metres for a radar at sesolles (41.77° N):

| Distance | Azimuth | Effect 1 only | Effect 2 only | Old model (both) vs PREDICT |
| --- | --- | --- | --- | --- |
| 100 NM | 0° | +210 | 183 | 27 |
| 100 NM | 45° | −136 | 373 | **340** |
| 100 NM | 90° | −482 | 482 | 9 |
| 250 NM | 0° | +525 | 356 | 169 |
| 250 NM | 45° | −340 | 943 | **833** |
| 250 NM | 90° | −1,206 | 1,203 | 56 |

On the north–south and east–west axes the two errors almost cancel; on diagonals they add up. **Fixing
only one of them makes things worse** (Vincenty with `d_old` is off by up to 1.2 km at 90°). Both must
change together: `d = c · k · R_dir(α)` and the WGS84 direct problem.

## 7. Validation against PREDICT data

The wall that ends each azimuth in sesolles is, by construction (SRS 3.6.5), where the profile reaches
the slant range limit of 463,000 m. Recomputing the slant distance from the radar to the foot of the wall
for all 720 azimuths:

| Model | Slant distance − 463,000 m (spread over azimuths) |
| --- | --- |
| sphere of 6,371 km × k | 1,823 m |
| √(MN) × k, or M × k | 1,820–1,823 m |
| ground (horizontal) distance instead of slant | ~740 m |
| **k · R_dir(α), slant** | **126 m** |

The remaining 126 m is not noise: it follows exactly the chords of a polygon with a vertex every 2.9°
of elevation, which is how PREDICT draws the slant range circle ("evenly spaced elevation angles along
the circle", SRS 3.3.1). With that polygon the residual is 2.9 m RMS. So PREDICT's range is slant, and
its geometry uses `k · R_dir(α)`. A consequence: at the range limit PREDICT's coverage can be up to
~150 m short of the exact slant circle between polygon vertices, while BERTA uses the exact circle.

### 7.1 Against a PREDICT coverage export

PREDICT's own coverage of sesolles at 1,000 ft (`tests/predict/sesolles_1000ft.tif`: RGB GeoTIFF, 618 m
pixels, stereographic projection on WGS84 centred at 3.5° W 40.5° N) was compared pixel by pixel with BERTA's
KML for FL010, rasterized on the same grid (`tests/predict_geotiff_compare.php`):

| Model | Agreement | IoU | Only BERTA / only PREDICT (pixels) |
| --- | --- | --- | --- |
| **k · R_dir per azimuth, WGS84 positions (BERTA now)** | **99.95 %** | **99.86 %** | 72 / 285 |
| 6,371 km sphere (BERTA before P2) | 99.75 % | 99.31 % | 744 / 1,009 |

The best alignment between both is a shift of (0, 0) pixels, areas differ by −0.08 %, and the remaining
differences lie within one pixel of the edge (resolution and resampling of the export). On the sea sides
both coverages end at 243 km, the radio horizon of a radar at 1,697 m and a target at 305 m on a 4/3 Earth:
√(2R'·1,697) + √(2R'·305) ≈ 170 + 72 km. This comparison runs as an automatic regression test (checker item
R1); more sensors and levels can be added in `tests/predict/cases.json`.

To read such an export: classify pixels by hue (coverage purple has R > G, no-coverage blue-grey has G > R)
rather than by distance to the two colours, because map overlays (grey text, a thin red line) would
otherwise count as coverage.

## 8. Test vectors

Radar: latitude 41.77376388888889°, longitude 2.437613888888889°, k = 1.333333, 720 azimuths.

```
e²            = 0.006694379990141
M             = 6,363,778.7771 m
N             = 6,387,633.0028 m
R_dir(0°)     = 6,363,778.7771 m     k · R_dir = 8,485,036.2482 m
R_dir(45°)    = 6,375,683.5778 m     k · R_dir = 8,500,909.3118 m
R_dir(90°)    = 6,387,633.0028 m     k · R_dir = 8,516,841.8745 m
```

| Block j | Azimuth | c (rad) | d = c · k · R_dir (m) | Latitude (°) | Longitude (°) | Old model off by |
| --- | --- | --- | --- | --- | --- | --- |
| 0 | 0° | 0.010000 | 84,850.3625 | 42.537656411 | 2.437613889 | 6 m |
| 90 | 45° | 0.020000 | 170,018.1862 | 42.846743784 | 3.908314808 | 313 m |
| 180 | 90° | 0.030000 | 255,505.2562 | 41.732683966 | 5.509368096 | 17 m |
| 540 | 270° | 0.054332 | 462,737.0527 | 41.639160914 | −3.120162626 | 56 m |

An implementation is correct if it reproduces these values to about 1e−9° (0.1 mm).

## 9. Porting checklist

- [ ] Header keys matched at the start of the line; v2 files rejected unless `CentralAngle k_factor` and
      `HeightReference EGM96`; v1 files taken as EGM96 4/3.
- [ ] Block index → azimuth: `j · 360 / count` (not `j` degrees).
- [ ] One radius per azimuth, `k · R_dir(radar latitude, azimuth)`, used for the radar point, the nodes,
      the flight-level circle, `α_max`, the wall and the angle-to-distance conversion. Do not reuse a loop
      variable for k (BERTA once overwrote `k` with a loop counter, giving radii of 10⁹ m).
- [ ] Nodes used as given, joined by straight Cartesian segments; radar inserted as the first point.
- [ ] Wall added only when the last kept node is below 30 km.
- [ ] Positions with the WGS84 direct geodesic problem, never with a sphere.
- [ ] Heights compared with flight levels directly (both AMSL).
- [ ] Test vectors of section 8 reproduced.
