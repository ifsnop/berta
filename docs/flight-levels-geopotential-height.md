# Flight levels, geopotential height and geometric height

This document explains what height a flight level (FL) stands for, how PREDICT turns it into the geometric
height its line-of-sight geometry needs, and what BERTA does instead. It is written so that any
implementation of BERTA (PHP, MATLAB, …) can reproduce either convention and know how far apart they are.

Sources: `docs/SASSC-PREDICT-SRS-ALG-MISC.md` (section 4.2 and annex A, "EGM96 and Flight Level height
conversion") and the ICAO Standard Atmosphere (Doc 7488).

## 1. Two kinds of height

**Geometric height** `h` is the distance above mean sea level (the EGM96 geoid), in metres, as a tape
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

## 3. What BERTA does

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

## 4. How much it changes a coverage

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

## 5. The `--geopotential` option (experimental)

- `alturaNivelMetros()` in `inc.auxiliares.php` is the single place where a flight level becomes metres.
  `calculosFL()`, the KML altitudes, `KML_formato_nivel()` and the minimum altitude map labels all use it.
  The convention is set once per process, from the options, with `usarAlturaGeopotencial()`.
- Single-radar caches get their own file (`<radar>-FL<nnn>[-cono]-geo.json`), and the option is part of the
  fingerprint (`firmaCacheMono()`). Fingerprints without the option are unchanged, so existing caches stay
  valid. The multi-radar cache needs no change, because its key already includes the polygons.
- `-j` passes the option to every worker (`argumentosTrabajador()` in `inc.paralelo.php`).
- Results go to the usual directories; use `-O` to keep them apart from a default run.
- Checked by item O11 of `tests/verify_fixes.php`.

## 6. Summary for implementers

- To match PREDICT, compute the target height of a flight level as
  `h = r·H/(r − H)` with `H = FL·100·0.3048` and `r = 6,356,766 m`, using standard QNH.
- To match BERTA's default, use `h = FL·100·0.3048`.
- Use the same `h` everywhere: the flight-level circle, the cone of silence radius (`h − h_radar`), the KML
  altitudes and the labels. A cache keyed on the flight level must also record which convention produced it.
