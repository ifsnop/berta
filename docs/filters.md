# Coverage filters (`-F`)

A filter removes sectors from the coverage of one radar: a range of slant distances, a range of azimuths and a range
of flight levels. It models a radar that is blanked, or not used, in some directions.

Reference implementation: `inc.filtros.php`. Checker items W15 (files, listing, errors) and W16 (geometry).
§1–§3 are for anyone who uses BERTA. §4 is the contract for programs that manage filters, such as berta-web.

## 1. The file

A filter is a text file in the **same directory as the radar's `.rdb`**, named after the radar:

```
paracuellos1.filter              the plain filter of paracuellos1
paracuellos1.filter-sur          another one, "sur"
paracuellos1-psr.filter-sur      a filter of its primary
```

- The name is `<sensor>.filter` or `<sensor>.filter-<name>`. `<name>` has one or more of `A-Z a-z 0-9 _ -`. A file
  with any other name (`x.filter.bak`, `x.filter-a b`) is not a filter and is ignored.
- `<sensor>` is the sensor name as `-l` gives it. The secondary and the primary are two sensors: `x.filter` does not
  affect `x-psr`, even when both come from `x.rdb`.
- A sensor can have any number of filters. A run uses at most one for each sensor.

One sector per line, six values separated by commas:

```
# rho_ini, rho_fin, theta_ini, theta_fin, fl_ini, fl_fin
20, 60, 350, 30, 0, 100        # 20 to 60 NM, from 350° to 30° through north, FL000 to FL100
0, 300, 100, 140, 0, 400
45.5, 80, 180, 222.5, 50, 50
```

| Field | Unit | Valid values |
|---|---|---|
| `rho_ini`, `rho_fin` | NM, **slant** range from the antenna | 0 or more, `rho_ini` < `rho_fin` |
| `theta_ini`, `theta_fin` | degrees from true north, clockwise | 0 to 360, not the same azimuth |
| `fl_ini`, `fl_fin` | flight level | whole numbers, 0 or more, `fl_ini` ≤ `fl_fin` |

- Numbers: up to 6 digits, no sign and no exponent. `rho` and `theta` accept up to 9 decimals, with a **point**.
- `theta_ini` > `theta_fin` crosses north. The full circle is `0, 360`, and only written that way.
- Both flight levels are included.
- `rho_fin` can be more than the radar's range: the sector then reaches the end of the coverage.
- Sectors can overlap or touch. What any of them contains is removed.
- `#` starts a comment, on its own line or after the values. Blank lines, spaces around the values, CRLF line ends
  and a UTF-8 byte order mark are accepted.
- A file with a wrong line, or with no sector, is an error as a whole: no part of it is used.

## 2. Using filters

```
php main.php -2 -r "barajas paracuellos1 sesolles" -s 0,400,10 -j auto -F "paracuellos1.filter-sur barajas.filter"
```

- `-F` (or `--filter`) takes file names, without a path, separated by spaces in one argument. The order does not
  matter. `-f` is a different option: it ignores the cache.
- These stop the run before anything is computed (`E>`, exit ≠ 0): a filter that does not exist (the message lists
  the ones there are), two filters of the same sensor, a filter of a sensor that is not in `-r`, a malformed file, an
  empty `-F` or one given twice.
- Not available with `--agl`: the levels there are heights above the terrain, not flight levels.
- The filter applies to everything that comes from that radar's coverage: its single-radar files, the multi-radar
  output and the minimum coverage altitude map. It combines with `-c`, `-m` and `--geopotential`.
- A level where the filter removes the whole coverage produces no file, like any level without coverage.
- File names do not change, so use `-O` to keep the output with and without a filter. The name and the description of
  the KML document say which filter was used.

## 3. How the coverage is cut

- `recortarConFiltro()` works on the polygons of the single-radar coverage, after the cache has been read or written.
  **The cache always holds the unfiltered coverage**: trying another filter does not compute the radar again, and
  filters are not part of the cache fingerprint. The multi-radar cache is keyed by the polygons it combines, so it
  needs nothing special.
- Slant range becomes ground distance at each level and azimuth with the same geometry as the radar's range
  (`calculaAnguloMaximaCobertura()`, antenna height and k factor from the screening header). It matters close to the
  radar: at FL400, 10 NM of slant range are about 7.8 NM on the ground for an antenna at 700 m.
- A sector whose `rho_fin` is less than the height difference with the level does not reach it and removes nothing.
- Each sector is a polygon on the WGS84 ellipsoid, subtracted from the coverage like the cone of silence. It is not
  rounded to the azimuths of the screening. Arcs have a vertex every 0.5° (the chord is at most 4 m off at 250 NM).
- The limits of every sector are vertices of all of them. Otherwise two adjacent sectors approximate their common
  edge with different chords and leave rings about 10 cm wide between them.
- Cost: about 55 ms per radar and level with three sectors, only for radars with a filter.

## 4. Contract for berta-web

berta-web lets its users add, change, delete and choose filters. BERTA has no commands to manage them: **a filter is a
file, and berta-web writes, replaces and deletes it.** BERTA lists the filters, checks them and uses the chosen ones.

### 4.1 Listing: `-l --json`

Every sensor has one more key, `filtros`, sorted by name. It is `[]` when the sensor has none:

```json
{
  "nombre": "paracuellos1",
  "filtros": [
    {"nombre": "paracuellos1.filter-mal", "error": "línea 2: rho_ini (60) debe ser menor que rho_fin (20)", "sectores": []},
    {"nombre": "paracuellos1.filter-sur", "error": null,
     "sectores": [{"rho_ini_nm": 20, "rho_fin_nm": 60, "theta_ini": 350, "theta_fin": 30, "fl_ini": 0, "fl_fin": 100}]}
  ]
}
```

- `nombre` is the file name, and what `-F` takes. The file is in the directory of the sensor's `rdb`.
- `error` is `null` for a usable filter. Otherwise it is a text in Spanish to show the user, which starts with
  `línea N: ` when one line is to blame (N counts from 1, comments and blank lines included). `sectores` is then `[]`.
  Only the first error of a file is given. A malformed filter does not make `-l` fail.
- `sectores` is in file order. Numbers are JSON numbers: a whole `rho` or `theta` comes without decimals.
- Comments are not in the JSON. To keep them, edit the text of the file and not the list of sectors.
- The other keys do not change. Listing the 150 real sensors still takes 0.07 s.

### 4.2 Checking a filter before saving it

There is no separate command: `-l --json` on a temporary directory checks it with the code of the calculation.

1. Make a temporary directory with the sensor's `.rdb` (a copy or a symbolic link) and the new filter, under its final name.
2. Run `php berta/main.php -l --json -d <temporary directory>`.
3. Find the sensor, and the filter in its `filtros`. `error: null` means it can be saved. If the filter is not in the
   list, its file name is not valid.

Then write it to its final directory atomically (temporary file and `rename`).

### 4.3 Adding, changing, deleting

| Action | Files |
|---|---|
| Add | Write `<sensor>.filter-<name>` next to the project's `.rdb` of that sensor. |
| Change | Replace the file. To rename it, rename the file. |
| Delete | Delete the file. |

- Check `<name>` against `^[A-Za-z0-9_-]+$` before building a path with it. File names are case-sensitive.
- To write a file from a form: one line per sector, the six values in the order of §1, with a decimal point whatever
  the locale and no exponent.
- Renaming a sensor means renaming its filters too, and those of its `-psr`. Deleting a sensor leaves its filters
  without an owner: BERTA ignores them, so delete them as well.
- BERTA only looks in the directory of the `.rdb`, as given by `rdb` in the listing. If the `.rdb` is a symbolic
  link, it does not look next to the real file.

### 4.4 Calculating: `-F`

```
setsid php berta/main.php -r "barajas paracuellos1" … -d <job>/input -F "paracuellos1.filter-sur"
```

- One argument with the chosen names separated by spaces, at most one per sensor and only for sensors in `-r`. With no
  filter chosen, **leave the option out**: an empty `-F` is an error.
- **The job's input snapshot must hold a copy of each chosen filter**, next to the `.rdb` in `radar_data.rbk/`. Copy
  it, do not link it: every `-j` process reads the file, so it must not change while the job waits or runs.
- **The job's fingerprint must include the content of the chosen filters and their names.** BERTA's cache ignores
  filters, but the output does not: without this, a job would be answered with one made with another filter. The name
  counts because it is written in the KML.
- Errors are those of §2: `E>` on stderr, exit ≠ 0, nothing on stdout and no output files.
- Output paths, progress markers and cache are the same as without filters. Expect fewer KMZ files when a filter
  removes a whole level.

### 4.5 Filters travel with the sensor (owner's decision, 2026-12-20)

- Adding, changing or deleting a filter of a SASSC sensor first copies the sensor into the project, exactly like
  changing its range. The SASSC directory is never written to.
- Copying a sensor into a project, for whatever reason, also copies **all its filters**: those of every sensor that
  comes from that `.rdb` (`x.filter*` and `x-psr.filter*`). A modified sensor therefore offers the filters it had.
- From then on the project's copies are independent of SASSC's. berta-web does not merge the two lists: a project
  sensor has the filters that BERTA lists in the project's directory.
- Choosing a filter changes nothing, so a SASSC filter can be used without copying the sensor.

BERTA rejects unknown options: update the submodule before passing `-F`. When this is in `master`, the summary of §4
goes into berta-web's `docs/BERTA-INTERFACE.md`. The steps are in
[berta-web-filters-plan.md](berta-web-filters-plan.md).
