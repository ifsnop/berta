# Flight levels, geopotential height, EGM96 and WGS84

This document explains what height a flight level (FL) stands for, how PREDICT turns it into the geometric
height its line-of-sight geometry needs, how that height relates to the EGM96 and WGS84 vertical references,
and what BERTA does instead. It is written so that any
implementation of BERTA (PHP, MATLAB, …) can reproduce either convention and know how far apart they are.

Sources: `docs/SASSC-PREDICT-SRS-ALG-MISC.md` (sections 4.2 and 4.3, annex A, "EGM96 and Flight Level height
conversion"), `docs/SASSC-PREDICT-SRS-ALG-LOS.md` (vertical reference of the screening output) and the ICAO
Standard Atmosphere (Doc 7488).

*Terminology.* In aeronautical usage, *altitude* is measured from mean sea level and *height* from another
datum, usually the ground. Meteorology and the PREDICT specification say *geopotential height* for what ICAO
calls *geopotential altitude*. In this document both mean a value above mean sea level. BERTA's Spanish
messages say *altitud*.

## 1. Two kinds of height

**Geometric height** `h` is the distance above mean sea level (the EGM96 geoid, section 3), in metres, as a tape
measure would give it. Terrain heights, the heights in PREDICT screening files and every coordinate BERTA
works with (flight-level circle, profile crossings, radio horizon) are geometric.

**Geopotential height** `H` measures potential energy, not distance. Gravity weakens with height, so lifting
a mass one metre at 12 km takes a little less energy than lifting it one metre at sea level. Geopotential
height counts each metre by the gravity there, relative to standard gravity g₀ = 9.80665 m/s²:

```
H = (1/g₀) ∫₀^h g(z) dz
```

With gravity falling off as `1/(r + z)²`, this becomes

```
H = r · h / (r + h)          h = r · H / (r − H)
```

where `r = 6,356,766 m` is the nominal Earth radius of the ICAO Standard Atmosphere. It is not a WGS84 radius,
and it is not the per-azimuth radius `k · R_dir` of the screening geometry. `H` is always slightly smaller
than `h`, and the gap grows roughly with `h²/r`.

## 2. A flight level is a geopotential height

An altimeter measures pressure. The Standard Atmosphere relates pressure to **geopotential** height, because
its hydrostatic equation uses the constant g₀. A flight level is therefore that geopotential height in
hundreds of feet:

```
H_FL = FL · 100 · 0.3048  m        (FL300 → H = 9,144 m)
```

This holds when the pressure at mean sea level is the standard 1013.25 hPa and the temperatures follow the
Standard Atmosphere. To do geometry, PREDICT converts it to a geometric height with the formula in section 1
(SRS-ALG-MISC Equation 4-13, annex A).

**QNH is a separate matter.** With a non-standard sea-level pressure (QNH), PREDICT also shifts the pressure
curve, so FL 0 is no longer at sea level. BERTA does not model QNH, and comparisons with PREDICT always use
standard QNH. QNH corrections make aeronautical sense at low levels near the ground, but they are not applied
at high levels and do not help when comparing coverages. The geopotential-to-geometric conversion applies
**with standard QNH too**: it is part of what a flight level means, not a weather correction.

## 3. Vertical references: EGM96 and WGS84

The geometric height `h` of section 1 needs a zero. There are two in use, and they differ by tens of metres.

- **WGS84 ellipsoidal height** `h_WGS84` is measured from the WGS84 ellipsoid, a smooth mathematical surface.
  GNSS receivers give this height.
- **EGM96 height** `h_EGM96` is measured from the EGM96 geoid. The geoid is the surface of constant
  gravitational potential that matches mean sea level over the open sea. This is the "altitude above mean
  sea level" of maps, terrain models (DTED) and aviation.

The **geoid undulation** `N(lat, lon)` relates them:

```
h_WGS84 = h_EGM96 + N
```

`N` lies between about −105 m and +85 m worldwide. In Spain it is about +50 m, because the geoid is above the
ellipsoid there.

**Why a flight level belongs to EGM96.** The geoid is a surface of constant geopotential: it is where
geopotential height is zero. The Standard Atmosphere measures from mean sea level, so the geometric height
that comes out of a flight level, `h = r·H/(r − H)`, is an EGM96 height. That is why PREDICT names the result
of Equation 4-13 "EGM96 height". Reaching WGS84 takes one more step that is independent of the atmosphere:

```
FL ──× 100 × 0.3048──▶ H        geopotential altitude (ISA, standard QNH)
   ──h = r·H/(r − H)──▶ h_EGM96  geometric altitude above mean sea level
   ──+ N(lat, lon)────▶ h_WGS84  height above the ellipsoid
```

The first two steps are the same everywhere. The third depends on position. A flight level is a single
surface of constant `h_EGM96`, but its `h_WGS84` follows the undulation of the geoid.

**Where each height lives**

| Height | PREDICT | BERTA |
|---|---|---|
| FL / geopotential `H` | User input. Converted with Equations 4-3 and 4-13 | Input (`-s`). By default `H` is used as if it were `h_EGM96`; `--geopotential` converts it |
| `h_EGM96` | DTED terrain and AMXS obstacles as read. Screening files with `HeightReference EGM96` (tower, terrain, every node) | Every height it computes with: radar and terrain, screening nodes, flight-level circle, cone of silence, KML altitudes |
| `h_WGS84` | Internal line-of-sight profile and coverage results ("m above WGS84"). Some outputs, such as the minimum visible height of the Mode-S map grid | Never used for heights. Only latitude and longitude are WGS84 |

- PREDICT works internally in WGS84. When it writes an EGM96 screening, it converts each node with the
  undulation **at that node** (`docs/predict-screening-geometry.md`, section 5). For this it interpolates
  `N` bilinearly on a 15'×15' grid. The worst-case error is 1.25 m, and it is under 0.45 m in 99 % of cases
  (SRS-ALG-MISC 4.3).
- BERTA never needs `N`. Everything it compares is EGM96: the screening heights and the flight level.
  It accepts only `HeightReference EGM96` files. A WGS84 screening would put every height about 50 m too
  high in Spain, so BERTA stops with an error.
- KML coordinates with `altitudeMode` `absolute` are altitudes above sea level. Google Earth takes sea level
  to be the EGM96 geoid, so BERTA's KML altitudes are written in the reference Google Earth expects.

**Orders of magnitude in Spain**

| Effect | Size |
|---|---|
| EGM96 vs WGS84 (undulation `N`) | about 50 m everywhere |
| Geopotential vs geometric (the `--geopotential` option) | 0 m at FL000, 1.5 m at FL100, 23 m at FL400 |
| PREDICT's geoid interpolation | under 0.45 m (99 %), at most 1.25 m |

Mixing up the two vertical references is the largest error of the three, which is why BERTA rejects WGS84
screening files. The geopotential convention comes next, and only at high levels. The geoid interpolation is
the smallest, but at 0–5 ft it is the only candidate left for the ~0.9 m target-height margin seen against
PREDICT (`tests/README.md`).

## 4. What BERTA does

BERTA uses the geopotential value directly as a geometric height:

```
flm = FL · 100 · 0.3048      (calculosFL() in main.php, BERTA_FEET_TO_METERS = 0.3048)
```

The same conversion appears in the KML altitudes (`KML_normalized2KML()` in `inc.guardar.php`), the level
labels (`KML_formato_nivel()`), the multi-radar code (`inc.multiCalculos.php`) and the minimum altitude map
labels (`inc.altitudMinima.php`).

So BERTA puts every flight level slightly **lower** than PREDICT does:

| Level | BERTA (H used as metres) | Geometric height h (PREDICT) | Difference h − H |
|---|---|---|---|
| FL005 | 152.40 m | 152.40 m | 0.004 m |
| FL010 | 304.80 m | 304.81 m | 0.015 m |
| FL050 | 1,524.00 m | 1,524.37 m | 0.37 m |
| FL100 | 3,048.00 m | 3,049.46 m | 1.46 m |
| FL150 | 4,572.00 m | 4,575.29 m | 3.29 m |
| FL200 | 6,096.00 m | 6,101.85 m | 5.85 m |
| FL250 | 7,620.00 m | 7,629.15 m | 9.15 m |
| FL300 | 9,144.00 m | 9,157.17 m | 13.17 m |
| FL350 | 10,668.00 m | 10,685.93 m | 17.93 m |
| FL400 | 12,192.00 m | 12,215.43 m | 23.43 m |

## 5. How much it changes a coverage

A slightly lower target is seen slightly less far, but only where the edge is set by the radio horizon or by
a terrain shadow. Where the edge is set by the radar's maximum range, nothing changes. Over the sea, the range
to the horizon is `√(2·k·R_dir)·(√h_radar + √h_target)`, so a target `Δh` higher reaches about
`√(2·k·R_dir)·Δh / (2·√h_target)` further. For aspontes (radar at 770 m, k = 4/3, R_dir ≈ 6,388 km to the
west):

| Level | Horizon with H | Horizon with h | Edge moves | Edge set by |
|---|---|---|---|---|
| FL100 | 342.42 km | 342.47 km | +55 m | horizon (below 250 NM = 463 km) |
| FL400 | 570.28 km | 570.72 km | +438 m | radar range (463 km): no change |

- Below about FL050 the difference is centimetres and no PREDICT export can show it. That is why the 0–500 ft
  and FL010 references in `tests/predict/` do not detect it.
- At mid and high levels it moves horizon-limited edges by tens of metres, and the edges of terrain shadows
  slightly. Areas change very little, but a pixel-exact comparison with PREDICT at FL200–FL400 could show it.
- It is a difference of convention more than an error. BERTA's default stays as it is. The experimental
  option `--geopotential` uses PREDICT's convention.

## 6. The `--geopotential` option (experimental)

- `alturaNivelMetros()` in `inc.auxiliares.php` is the single place where a flight level becomes metres.
  `calculosFL()`, the KML altitudes, `KML_formato_nivel()` and the minimum altitude map labels all use it.
  The convention is set once per process, from the options, with `usarAlturaGeopotencial()`.
- Single-radar caches get their own file (`<radar>-FL<nnn>[-cono]-geo.json`), and the option is part of the
  fingerprint (`firmaCacheMono()`). Fingerprints without the option are unchanged, so existing caches stay
  valid. The multi-radar cache needs no change, because its key already includes the polygons.
- `-j` passes the option to every worker (`argumentosTrabajador()` in `inc.paralelo.php`).
- Results go to the usual directories; use `-O` to keep them apart from a default run.
- The KML options say «FL como altitud geopotencial ISA, convertida a geométrica (experimental)», and the
  document name ends in `· geopotencial`. The coordinate altitudes are always geometric `h_EGM96`.
- Checked by item O11 of `tests/verify_fixes.php`.

## 7. Summary for implementers

- To match PREDICT, compute the target height of a flight level as
  `h = r·H/(r − H)` with `H = FL·100·0.3048` and `r = 6,356,766 m`, using standard QNH.
- To match BERTA's default, use `h = FL·100·0.3048`.
- Either way, `h` is an EGM96 height (above mean sea level). Compare it with EGM96 terrain and screening
  heights. Add the geoid undulation `N` only if a WGS84 height is needed.
- Use the same `h` everywhere: the flight-level circle, the cone of silence radius (`h − h_radar`), the KML
  altitudes and the labels. A cache keyed on the flight level must also record which convention produced it.
