# Plan: PREDICT screening files (version 2) in KITE Local — single-radar coverage, radial view, azimuth view

Handoff from BERTA (github.com/ifsnop/berta, the PHP tool that computes radar coverage from PREDICT
screening files) to the agent that works on KITE Local (github.com/ifsnop/kite). It explains the file
format, the geometry and the arithmetic needed to draw a radar's coverage at a flight level in real time,
and proposes how to fit it into KITE. Everything here was validated in BERTA against PREDICT's own
exports (section 9). The files next to this one:

- `sesolles-golden.json`: reference values computed with BERTA's code for `sesolles_EGM96_k.scr`
  (radii, geodesic positions, covered intervals per azimuth at seven flight levels, minimum visible
  altitude at sample distances, cone radius). A port is correct when it reproduces them (section 8).
- `make_golden.php`: the script that produced it (run from the BERTA repo).
- The screening itself is in the BERTA repo: `spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr` (7.4 MB, 720
  azimuths, 342,917 nodes; 1.5 MB gzipped).

**Read KITE's rules before starting**: `.claude/rules/00-principles.md` (always), `architecture.md`
(manifest order and the Node extraction ranges), `performance.md`, `persistence-indexeddb.md`, `i18n.md`,
`dialog-close-button.md`, `style-dialogs-ui.md`, `elevation-dem.md` (the route profile chart is the closest
existing pattern: SVG chart, zoom, map arrow), `tunables.md`, `docs-maintenance.md`, `browser-tests.md`.
Where this plan and a KITE rule disagree, the KITE rule wins; say so to the user.

## 1. Scope

In scope:

1. Load a PREDICT screening file, **version 2 only** (`.scr`), as a radar in the tree.
2. Draw its **single-radar coverage at one flight level** on the map, recomputed live while the level
   changes (slider or field). Optional cone of silence.
3. **Radial panel**: for one azimuth, ground distance (X) against altitude (Y): the screening nodes of that
   azimuth, the flight level, the covered stretches, the range limit and the cone. The azimuth can be
   changed (keys, slider, click on the map).
4. **Azimuth panel**: the 360°, azimuth (X) against altitude/FL (Y): the minimum visible altitude in each
   azimuth (definition in 6.3), with the current flight level and the covered azimuths.

Out of scope (say no if it comes up, or ask the user): unions of several radars (multi-radar coverage),
version 1 screenings, AGL heights (they need DTED terrain, which a screening file does not carry), QNH
(levels are standard-pressure altitudes, as in PREDICT's exports), primary-radar (PSR) range variants,
KML export of BERTA's styles.

## 2. The file format

Plain text, one record per line. Skip empty lines; accept `\r\n`. Example (sesolles):

```
Site EXP_LE_SESOLLES
Version 2
Longitude 2.437613888888889
Latitude 41.77376388888889
CentralAngle k_factor
HeightReference EGM96
k_factor 1.333333
TowerHeight 35.0
Range 250.0
TerrainHeight 1661.2135000000321
720
AZIMUTH 0
285
 ( 0.000124 | 1604.2 )
 ( 0.000248 | 1560.9 )
 ...
AZIMUTH 1
...
```

### 2.1 Header (11 records, in this order)

| Record | Meaning |
| --- | --- |
| `Site <name>` | site name (free text, may contain `_`) |
| `Version 2` | format version. Anything else: reject (version 1 has no position) |
| `Longitude <deg>` | antenna longitude, decimal degrees, east positive |
| `Latitude <deg>` | antenna latitude, decimal degrees, north positive |
| `CentralAngle k_factor` | Earth model of the angles. Must be `k_factor` (the 4/3 sphere); `1` (3/3 sphere) is a PREDICT experiment: reject |
| `HeightReference EGM96` | vertical reference of every height. Must be `EGM96` (mean sea level, case-insensitive). `WGS84` puts heights ~50 m too high in Spain: reject |
| `k_factor <k>` | refraction factor (1.333333) |
| `TowerHeight <m>` | antenna height above the ground, metres |
| `Range <NM>` | maximum **slant** range used by PREDICT, nautical miles (250.0) |
| `TerrainHeight <m>` | ground altitude at the antenna, metres above mean sea level |
| `<count>` | number of azimuth blocks in the full circle (720 → 0.5° step) |

Match each key **at the start of the record** (`/^k_factor\s+/`): the record `CentralAngle k_factor` also
contains the word `k_factor`, and a loose search reads it as k. Reject the file if a key is missing or out of
order, or a number is not finite.

The antenna altitude used everywhere is `hA = TowerHeight + TerrainHeight` (sesolles: 1696.2135 m).

### 2.2 Azimuth blocks

```
AZIMUTH <j>      j = 0, 1, 2, …, count − 1, in this order, no gaps
<n>              number of nodes, integer > 0
 ( <c> | <h> )   n records: central angle c (RADIANS) and altitude h (metres, EGM96 = AMSL)
```

- **Block `j` is azimuth `az_j = j · 360° / count`**, clockwise from north. The index is not degrees: with
  720 blocks, block 90 is 45°.
- Each block covers the sector `[az_j − step/2, az_j + step/2]`, with `step = 360° / count`.
- The node pattern is `/\(\s+(\S+)\s+\|\s+(\S+)\s+\)/` with both values numeric. BERTA's checks, to copy:
  the block header must be exactly `AZIMUTH <integer>` and the expected index; the count must be a positive
  integer; each node must match and be numeric; the file must not end early. Add, for hostile input
  (KITE principle 5): `c` finite, `0 ≤ c < π/2`, **non-decreasing** within a block (equal values are
  allowed: the wall, 3.4), `h` finite within, say, [−1000, 100000] m; and caps on the file size, the
  azimuth count and the total number of nodes (for example 64 MB, 36,000 and 5 million; sesolles has 720
  and 342,917).
- **A malformed screening is rejected as a whole**, with the record number and its content. Unlike a KML
  (where one bad placemark can be skipped), one wrong azimuth gives a coverage that looks plausible and
  is wrong. BERTA learned this the hard way: bad node records used to become (0, 0) without a warning.
- Warn (not reject) if `Range` ≤ 0.

### 2.3 What the nodes are

**They are not terrain.** They are PREDICT's *minimum visible altitude profile* for that azimuth, already
processed: terrain the radar cannot see has been removed (shadows are the straight sight line over the
crest), the sensor limits are merged in (minimum elevation ray near the radar, slant range, maximum
height) and sea-level runs are thinned to one node every 0.1° of central angle. Consequences:

- **Use the nodes as they are.** Do not recompute a horizon, a shadow or a "staircase".
- A target at ground distance `d` and altitude `h` on that azimuth is visible when `h` is at or above the
  profile at `d` (and within range, and outside the cone): that is the whole coverage computation.
- Current PREDICT files end each block with a **wall**: the last two nodes share the same central angle (at
  the slant range limit), the last one at about 32.7 km of altitude. Nothing exists beyond it.
- Heights in the file and flight levels are both altitudes above mean sea level: compare them directly.

## 3. Geometry of one azimuth

PREDICT computes every azimuth on its own sphere, whose radius matches the WGS84 ellipsoid's curvature at
the radar in that direction, enlarged by k for refraction. **Use that radius per azimuth, and WGS84 for
positions. Do not use KITE's 6,371 km sphere (`destPoint`, `EARTH_R`) for anything in this feature**: with
a fixed sphere the coverage edge moves by up to 0.8 km at 250 NM on the diagonals, and fixing only the
radius or only the positioning makes it worse (they partly cancel).

### 3.1 Radius of each azimuth

```
a  = 6378137                    WGS84 semi-major axis (m)
f  = 1 / 298.257223563          WGS84 flattening
e2 = f · (2 − f)
φ  = radar latitude (rad)       from the header
α  = az_j (rad)

w  = 1 − e2 · sin²φ
M  = a · (1 − e2) / (w · √w)                  meridian radius of curvature
N  = a / √w                                   prime-vertical radius of curvature
Rdir(α) = 1 / (cos²α / M + sin²α / N)         Euler's directional radius
R  = k · Rdir(α)                              radius of this azimuth's sphere
```

`R` is used for **everything** of that azimuth: the radar point, the nodes, the flight-level circle, the
range limit, the wall and the conversion of angles to ground distance.

### 3.2 Cartesian plane of the azimuth

Origin at the sphere's centre, y axis through the radar:

```
radar           P0 = (0, R + hA)
node (c, h)     P  = ((R + h) · sin c, (R + h) · cos c)
flight level    circle of radius W = R + H,   H = FL · 100 · 0.3048  (metres AMSL; exact international foot)
a point (x, y)  central angle = atan2(x, y);  ground distance d = R · atan2(x, y)   (metres)
                altitude of the point = √(x² + y²) − R
```

**Insert the radar as the first point** of every block, `(c = 0, h = hA)`: the segment to the first node is
the minimum elevation ray. **Consecutive points are joined by straight lines in this plane** (not by
linear interpolation of altitude against distance). `d` is the geodesic distance on WGS84 from the radar
along azimuth `α`.

### 3.3 Range limit of a flight level

The range `S = Range · 1852` m is slant (what the radar measures). The farthest central angle reachable at
altitude H, from the triangle (centre, radar, target):

```
rA = R + hA,  rF = R + H
cos αmax = (rA² + rF² − S²) / (2 · rA · rF)        clamp to [−1, 1]
αmax = acos(...)                                    0 → the level is out of range: no coverage
```

Keep only the points with `c ≤ αmax` (angles are sorted: binary search).

### 3.4 The wall (only for files without one)

If the last kept point is below 30 km of altitude (`√(x²+y²) − R ≤ 30000`), the profile was cut before
PREDICT's own wall (older files, or a level whose `αmax` falls before the last node). Beyond that point the
floor is the sight line from the radar through it; close it with a wall on the range line:

```
A = P0 = (0, R + hA);  B = last kept point;  m = tan(π/2 − αmax)       (range line y = m·x)
dx = xB − xA; dy = yB − yA; den = dy − m·dx
if den == 0 → no wall
t = (m·xA − yA) / den
if t < 1 → no wall                                  (the range line comes before B)
F = (xA + t·dx, yA + t·dy)                          foot of the wall
Rtop = R + 32714.4
if |F| ≥ Rtop → append [F]
else → append [F, (Rtop·cos(atan m), Rtop·sin(atan m))]
```

The appended points are treated as more profile points for the crossings below.

### 3.5 Crossings with the flight level

For each segment of the kept profile (plus the wall points), find where it crosses the circle of radius W.
**Classify every point once** as inside (`x² + y² < W²`) or outside and reuse that value for both segments
that share the point. Then the number of crossings always has the right parity. With an epsilon, or with
each segment classifying its ends on its own, a point that sits on the circle is counted twice or never
(BERTA had a `W += 0.01` hack for this; it went away when classification moved to the points).

For a segment P1→P2, with `f1 = |P1|² − W²` and `f2 = |P2|² − W²` (from the shared classification):

```
D = P2 − P1;  A = D·D;  B = 2·(P1·D);  C = f1                 |P1 + t·D|² − W² = A t² + B t + C
if A == 0 → nothing
if (f1 < 0) != (f2 < 0):                                       one end inside, one outside: one crossing
    s  = √max(0, B² − 4AC)
    q  = −0.5 · (B + sign(B)·s)                                (sign(0) = +1; numerically stable roots)
    t1 = q / A;  t2 = (q != 0) ? C / q : t1
    t  = (f1 ≥ 0) ? min(t1, t2) : max(t1, t2)                  entering → smaller root, leaving → larger
    clamp t to [0, 1]
elif f1 ≥ 0:                                                   both outside: 0 or 2 crossings
    tv = −B / (2A)
    if 0 < tv < 1 and C − B²/(4A) < 0:
        s = √(B² − 4AC);  t = (−B − s)/(2A), (−B + s)/(2A)
(both inside: no crossing)
each t → point P1 + t·D → ground distance d = R · atan2(x, y)
```

The "entering → smaller root" rule matters: choosing "the root closest to [0, 1]" failed on sea nodes at
FL000, whose `|P|² − W²` is ±1 ulp; both roots fell inside and the wrong one sometimes won, leaving a
whole azimuth without coverage (radial gaps against PREDICT).

**Fast rejection** (what makes it real time): precompute per segment `min2` = the minimum of `x² + y²` over
the segment (the foot of the perpendicular from the origin if it falls inside, else the smaller end). If
both ends are inside, or both are outside and `min2 ≥ W²`, the segment cannot cross: skip it. Most
segments are skipped.

### 3.6 Covered intervals

Crossings come out in order of distance. With `d0, d1, d2, …` for one azimuth:

- **Level at or above the radar** (`H ≥ hA`, the radar is inside the circle): covered `[0, d0], [d1, d2], …`
  (prepend 0 and pair them).
- **Level below the radar**: covered `[d0, d1], [d2, d3], …`.
- Drop pairs whose end is not greater than the start. BERTA's reference data also drops intervals shorter
  than 1 cm.

### 3.7 Cone of silence (optional)

Above the radar, the zone around the vertical that the antenna does not cover. The angle is a **half-angle
measured from the vertical**, and **0° means no cone** (it is not an elevation angle: BERTA got this
wrong once). Only for `H > hA`:

```
cone radius (ground) = (H − hA) · tan(halfAngle)          metres
```

Remove `[0, cone radius]` from every azimuth's intervals (clip the intervals; no polygon boolean needed).
BERTA uses 45° when the radar definition (`.rdb`, which KITE does not have) gives it; for KITE the angle is
user input, 0 (off) by default. For level 100 and 45° at sesolles: 1351.79 m.

### 3.8 Ground distance to latitude/longitude

A point at ground distance `d` on azimuth `α` is the **direct geodesic problem on WGS84** (Vincenty), from
the header position:

```
b = a(1 − f);  U1 = atan((1 − f) tan φ1);  σ1 = atan2(tan U1, cos α1)
sin αe = cos U1 sin α1;  cos²αe = 1 − sin²αe;  u² = cos²αe (a² − b²) / b²
A = 1 + u²/16384 (4096 + u² (−768 + u² (320 − 175 u²)))
B = u²/1024 (256 + u² (−128 + u² (74 − 47 u²)))
σ = d / (b A); repeat (at most 100 times) until |Δ| < 1e−12:
    cos2σm = cos(2σ1 + σ)
    Δσ = B sin σ (cos2σm + B/4 (cos σ (−1 + 2 cos²2σm) − B/6 cos2σm (−3 + 4 sin²σ)(−3 + 4 cos²2σm)))
    σ = d / (b A) + Δσ
φ2 = atan2(sin U1 cos σ + cos U1 sin σ cos α1, (1 − f) √(sin²αe + (sin U1 sin σ − cos U1 cos σ cos α1)²))
λ  = atan2(sin σ sin α1, cos U1 cos σ − sin U1 sin σ cos α1)
C  = f/16 cos²αe (4 + f (4 − 3 cos²αe))
L  = λ − (1 − C) f sin αe (σ + C sin σ (cos2σm + C cos σ (−1 + 2 cos²2σm)))
λ2 = λ1 + L
```

Checks: 111,319.4908 m east from (0, 0) gives longitude 1.0000000°; 110,574.3886 m north gives latitude
1.0000000°. Positions are cheap but not free: memoise by `(boundary index, distance)` while building one
level's rings.

For clicks on the map (choosing the azimuth under the cursor, 6.2) you also need the **inverse** problem
(Vincenty inverse: distance and initial azimuth from the radar to a point). A spherical bearing can be
0.1–0.2° off at 250 NM, enough to pick the neighbouring 0.5° block. Test it as the round trip of the
direct one.

## 4. From intervals to map polygons

Each azimuth `j` contributes, for each interval `[s, e]`, an annular sector between the sector boundaries
`az_j − step/2` and `az_j + step/2`. Drawing 720 × n separate wedges gives seams and thousands of layers.
Port BERTA's ring builder instead (`poligonos_desde_intervalos`, `inc.calculos.php`), which produces the
outline without polygon booleans:

1. Per azimuth, sort and merge touching intervals.
2. Work in a plane `(u = boundary index k, v = distance)`: boundary `k` sits between azimuth `k−1` and `k`
   (indices modulo count). Emit directed edges with the covered region on their left:
   - for each interval `[s, e]` of azimuth `j`: an inner arc `(j, s) → (j+1, s)` and an outer arc
     `(j+1, e) → (j, e)`;
   - for each boundary `k`: cut it at every interval end of its two neighbours; for each piece `[a, b]`
     covered on exactly one side, a radial edge, `(k, a) → (k, b)` if only the left azimuth (k−1) covers it,
     `(k, b) → (k, a)` if only the right one does.
3. Chain the edges into rings. Key each vertex by `k|v`; at a vertex with several outgoing edges, prefer
   turning left: if you arrived going in direction 0 (+u), try 1 (+v), 0, 3; from 1: 2, 1, 0; from 2: 3, 2,
   1; from 3: 0, 3, 2 (directions: 0 = +u, 1 = +v, 2 = −u, 3 = −v).
4. Convert to lat/lon: vertex `(k, v)` is at distance `v` on azimuth `k·step − step/2` (3.8); `v ≤ 0` is the
   radar itself. **Subdivide radial edges longer than 10 NM** (Leaflet joins vertices with straight lines in
   Web Mercator, not along the geodesic). Arcs need no subdivision (at 0.5° and 250 NM the chord is 4 m
   inside the arc).
5. The result is a list of rings (outer boundaries and holes, unordered). Draw them as **one** `L.polygon`
   with all rings: canvas fills with the even-odd rule, so holes come out right without classifying them.

BERTA also has a simple "star" shortcut above the radar when every azimuth has exactly one interval
`[0, d]`; the general builder covers it, so a port can skip the shortcut.

## 5. Real-time computation

- **Parse once, precompute once per radar** (independent of the level), in typed arrays, one flat array
  per quantity with per-azimuth offsets: `R` per azimuth; per point `x`, `y`, `c`, `r2 = x²+y²`; per
  segment `min2`. Sesolles: ~344k points × 5 Float64 ≈ 14 MB.
- **Per level** (slider `input` event, coalesced with `requestAnimationFrame`): `αmax` and binary search per
  azimuth, crossings with the rejection test, intervals, cone clip, rings, positions, `setLatLngs` on the
  existing polygon (do not recreate the layer). BERTA's PHP does a full FL1–FL400 sweep of a 720-azimuth
  radar in about 3.5 s including file writing, so a JS port should stay well under one frame for the
  crossings. Measure on sesolles, as KITE's `performance.md` asks, and keep the slider responsive.
- **A level with no coverage** (range does not reach it, or everything below the profile) gives no
  polygon; show the reason, do not draw an empty ring. (BERTA's rule: a level without coverage produces no
  map.)
- Do not cache per level: recomputing is cheap and caching invites stale results.

## 6. User interface

All texts in Spanish inside `tr()`, with the English dictionary updated (`i18n.md`). New windows follow
`dialog-close-button.md` and the floating window pattern (`.dlg-float`, movable, resizable).

### 6.1 Radar node and map layer

- Import: dropping or opening a `.scr` (detect by extension and by `Version 2` in the second record).
  Result: one tree node for the radar (name from `Site`), with a summary (azimuths, nodes, range, antenna
  altitude) and any warnings. Rejection message with the record number.
- Controls for that radar (in its properties window or a small panel): flight level (slider plus field,
  integer FL, 0–450 by default; the slider must not cap what the field accepts), cone half-angle (0 = off),
  and optionally a range override in NM (default: the header's `Range`).
- The coverage polygon is the node's layer: style like any polygon (KITE's style dialog), hit-testing as
  usual.

### 6.2 Radial panel (distance vs altitude)

A floating window with an SVG chart, following the route profile chart (`63-route-profile.js`: units,
zoom with wheel anchored at the cursor, drag to pan, "Ver todo", reading box, map arrow).

- **X**: ground distance from the radar (KITE's distance unit), from 0 to the end of the profile (the wall).
  **Y**: altitude AMSL (KITE's altitude unit), with a secondary FL scale if it fits.
- **Draw**:
  - the profile of the selected azimuth: the radar point, the nodes and the wall. **Sample the straight
    Cartesian segments** (every few hundred metres, or per pixel): a sight line over a shadow is straight in
    the azimuth's plane but curves upward in (d, h). Joining the nodes with straight SVG lines would draw the
    shadows wrongly, and some segments are tens of km long. The altitude at distance d on a segment P1→P2,
    with `c = d / R` and `E = P2 − P1`: `r = (x1·Ey − y1·Ex) / (sin c · Ey − cos c · Ex)`, altitude `r − R`;
  - the area below the profile shaded as "not visible";
  - the flight level as a horizontal line, with the covered intervals of this azimuth highlighted on it
    (same numbers as the map);
  - the range limit: the altitude at which the slant range ends at each distance, i.e. the circle of radius
    S around the radar in the plane, `|P − P0| = S`, as a curve (beyond it nothing is covered);
  - with the cone on: the cone line `h = hA + d / tan(halfAngle)` (above it, near the radar, not covered);
  - nodes as small marks when zoomed in enough (sesolles has ~480 per azimuth).
- **Reading under the cursor**: distance, minimum visible altitude there (and as FL), and whether the
  current level is covered there.
- **Selecting the azimuth**: field/slider (in degrees, snapping to blocks: show both the block index and its
  degrees), arrow keys ±1 block, wrap 359.5 → 0, and click on the map (inverse geodesic from the radar; 3.8).
  The map shows the selected radial (a polyline subdivided with the direct problem) and, while the cursor
  is on the chart, an arrow at that distance, like the route profile.

### 6.3 Azimuth panel (azimuth vs altitude/FL)

A second floating window, X = azimuth 0–360° (one column per block), Y = altitude/FL.

"Minimum altitude in each azimuth" needs a distance to be meaningful: the minimum over the whole radial is
always next to the radar. **Proposed definition (confirm with the user)**: the minimum visible altitude
`V(az, d*)` at a chosen ground distance `d*`, the profile altitude at `d*` (formula in 6.2). It answers "at
what level does this radar see a target `d*` away, in each direction". `d*` is a field (KITE's distance
unit) and follows the cursor of the radial panel while it is over the chart.

- **Draw**:
  - `V(az, d*)` as a step line (one value per block);
  - the upper limits at `d*`: the slant range, and the cone if on. The covered band at `d*` is between
    `V` and the lowest upper limit;
  - azimuths where `d*` lies beyond the wall: gap (nothing visible at any altitude);
  - the current flight level as a horizontal line, with the azimuths where it is covered at `d*`
    highlighted;
  - the selected azimuth as a vertical marker; clicking a column selects that azimuth in the radial panel
    and on the map.
- An option worth offering, if the user wants it: several distances at once (e.g. 20/40/60/80 NM) as
  separate lines, a classic radar "minimum altitude by azimuth" diagram.

## 7. Persistence and tree (decide with the user before coding)

KITE's principle 4 makes every `TREE_SCHEMA` bump a decision for the user. A proposal:

- A new node type for the radar (`screening`), bumping `TREE_SCHEMA` and reading the previous version as
  is (only a type is added, like the `cog`, `arcgis` and `screenOverlay` exceptions).
- Keep the **original file bytes** as a `Blob` (like COG rasters in the `rasters` store), and re-parse on
  load (sesolles: 7.4 MB of text, parsed in well under a second). That keeps the values exact without a
  packed format. Saved per node: level, cone angle, range override, selected azimuth, `d*`, style.
- Export: the coverage at the current level can go out as an ordinary polygon (KML/GeoJSON); the screening
  itself is not exported.

Alternative with no schema change: session-only (nothing saved). Simpler, but the user loses the radar on
reload.

## 8. Tests

Node tests of the pure functions (KITE extracts script ranges; mind the ranges listed in `architecture.md`
when choosing the file's place in the manifest, e.g. not between `52-measure.js` and `60-elevation.js`):

1. **Parser**: the sesolles header (values in `sesolles-golden.json` → `header`), 720 blocks, 342,917
   nodes; each rejection with its record number: version 1, `CentralAngle 1`, `HeightReference WGS84`,
   a missing key, a block out of order, a count of 0, a non-numeric node, decreasing angles, a truncated
   file, the size caps. Put the screening in `tests/fixtures/` gzipped (1.5 MB; Node's `zlib` reads it).
2. **Radii and positions**: `radius` (k·Rdir at 0°, 45°, 90°) to 1e−6 m, and `vincenty` to 1e−9°.
3. **Intervals**: `intervals` holds, for FL 0, 10, 50, 100, 150, 250 and 400, every azimuth's covered
   intervals in metres (BERTA rounded to 1 mm, intervals shorter than 1 cm dropped), plus `αmax` for four
   azimuths. For FL 50 and above, require the same number of intervals per azimuth and ends within 0.01 m.
   **For FL 0 and FL 10 compare the covered length per azimuth (within 1 m)**, not the structure: the
   sesolles sea nodes sit exactly at 0 m, PHP's and V8's `sin`/`cos` can differ in the last bit, and a node
   on the circle may then flip side. Same answer for the user, different interval split.
4. **Minimum visible altitude**: `minAltitude` gives `V(d)` for 8 azimuths at 9 distances (null beyond the
   last node), to 1 mm.
5. **Cone**: `cone` (FL100, 45°) → 1351.7865 m; with 0° nothing is removed; below the radar never.
6. **Rings**: the rings of a level cover exactly the intervals: sample points at the middle of each
   interval (inside) and just beyond its ends (outside) and run them through a point-in-polygon test with the
   even-odd rule. Also: no level without coverage produces a polygon.
7. **Against PREDICT**: KITE already has `tests/fixtures/sesolles_1000ft.tif`, PREDICT's own coverage of
   this radar at 1,000 ft (FL010; RGB GeoTIFF, stereographic on WGS84 centred at 3.5° W 40.5° N, 618 m
   pixels). BERTA rasterizes its FL010 polygon onto the same grid and gets 99.95% pixel agreement and IoU
   99.86% with zero shift. Pixel classes are read by hue: coverage purple has R − G > 5, no-coverage blue-grey
   has G − R > 5; anything else (text, map lines) is ignored. A KITE test with IoU ≥ 0.995 proves the whole
   chain end to end.
8. A browser test (Playwright) for import, slider, panels and azimuth selection, as `browser-tests.md`
   describes.

## 9. Lessons from BERTA (pitfalls that cost time)

- **Radius**: a fixed 6,371 km sphere (BERTA before review item P2) was 340 m off at 100 NM and 833 m at
  250 NM on the diagonals. Use `k · Rdir(φ, α)` per azimuth and Vincenty, both.
- **Block index ≠ degrees**: `az = j · 360 / count`.
- **Header parsing by line start**, or `k_factor` is read from the `CentralAngle` line.
- **Do not reuse a loop variable named k** for the refraction factor: BERTA once overwrote k with a counter,
  giving radii of 10⁹ m.
- **Classify points once** for the crossings (3.5); no epsilons, no `W += 0.01`.
- **Entering/leaving root rule** for the single-crossing case (3.5).
- **Range is slant**, not ground distance (a ground-range model is ~740 m off at 250 NM).
- **Cone angle from the vertical, 0 = no cone.**
- **Nodes are the visibility profile**, not terrain: no extra shadow pass.
- **Straight Cartesian segments**: on the map this is already handled by the crossings; on the radial chart
  segments must be sampled (6.2).
- **A level without coverage draws nothing** (no empty ring: an empty ring once crashed BERTA's later steps).
- PREDICT draws the slant-range circle as a polygon with a vertex every ~2.9° of elevation, so at the range
  limit PREDICT's coverage can be up to ~150 m short of the exact circle that BERTA (and this plan) uses.
  Expected, not a bug.

## 10. Suggested phases

Each phase ends with `node tests/run-all.js` green and its own PR (KITE's rules on docs, README, "Novedades"
and captures apply to every phase that changes something visible).

1. **Pure core** (no UI): parser and validation, per-azimuth precomputation, `αmax`, wall, crossings,
   intervals, cone, ring builder, Vincenty direct and inverse, `V(d)`. Node tests 1–6 against
   `sesolles-golden.json`.
2. **Map**: import of `.scr`, radar node, coverage polygon with the level slider and the cone field; test 7
   (GeoTIFF IoU); persistence as decided in section 7.
3. **Radial panel**, with azimuth selection from the panel, keys and map.
4. **Azimuth panel**, linked to the radial panel and the map.
5. Docs (manual, security study if import surfaces change, README, DEVELOPMENT roadmap), captures,
   "Novedades".

## 11. Questions for the user before starting

1. Azimuth panel: is "minimum visible altitude at a chosen distance d*" (6.3) what is wanted, or another
   quantity (for example, the lowest level covered anywhere along the azimuth beyond some distance)?
2. Persistence: new node type with the file kept as a Blob (section 7), or session only?
3. Cone of silence: off by default with a user-set half-angle, or always 45° as BERTA's generated radar
   definitions?
4. Levels: FL only, or also arbitrary altitudes in feet/metres (BERTA's reference tests also use 3 ft and
   5 ft)?
