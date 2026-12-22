# Plan for berta-web: coverage filters

For the agent that works on berta-web. Written from BERTA (2026-12-20) after reading berta-web at `1f78069`; BERTA does
not change berta-web. The contract is [filters.md](filters.md) §4, and the file format is §1. Names of berta-web's
classes and files below are those of that commit.

**Goal (owner's request).** Users can add, change, delete and choose filters for the sensors. A filter removes sectors
(ground range, azimuth, flight levels) from a sensor's coverage. A job uses at most one filter per sensor.

**Owner's decisions.** Adding, changing or deleting a filter of a SASSC sensor copies the sensor into the project, like
changing its range. Filters travel with the sensor: a modified sensor also offers the filters it had. The secondary and
the primary of one radar have separate filters. A saved selection keeps the filter chosen for each of its sensors: a
sensor and its filter go together (2026-12-20).

## 1. Update BERTA and the contract

1. Update the submodule to the `master` that has `-F` and run the usual checks (`docs/BERTA-INTERFACE.md` §1).
2. `docs/BERTA-INTERFACE.md`: `filtros` in §2, `-F` in §4, filters in the snapshot and in the job's fingerprint, and
   the minimum version in §7. `docs/ARCHITECTURE.md`: §3 (files), §4.1–§4.3, §5.1, §6, §7 and a new §8.5.
3. `tests/test_berta_contract.php`: `filtros` is in every sensor; a valid and a malformed filter; `-F` with an unknown
   filter exits with an error.

## 2. Project files (`lib/Projects.php`)

1. Take the copy of a SASSC sensor out of `setRange()` into one method, for the range and the filters: write the `.rdb`
   (screening by its absolute path), copy all the filters of its sensors, and note the origin in `project.json`. Take
   the file names from the `filtros` of every SASSC sensor with the same `base`, malformed ones included. Copy the
   filters first and write the `.rdb` last, so a sensor never shows without them.
2. `saveFilter($project, $sensor, $name, $sectors or $text, $replace)`: validate the name (`^[A-Za-z0-9_-]+$`, or empty
   for the plain filter), check the content with BERTA in a directory under `data/tmp` (filters.md §4.2), copy the
   sensor if it is SASSC's, and write with `Files::writeAtomic()`. Check **before** copying: a rejected filter must not
   leave the sensor modified. 409 if it exists and `$replace` is false; 422 with BERTA's `error` if it is malformed.
3. `deleteFilter($project, $sensor, $name)`: copy the sensor first if it is SASSC's, then delete the file from the project.
4. `renameSensor()`: rename the filters of the `.rdb`'s sensors too, `x-psr` included.
5. `deleteSensor()`: delete the filters as well. The SASSC sensor that shows again has its own. `reset()` already
   deletes all of `sensors/`.
6. `uploadScreening()` with replace: the filters of the sensor with that name stay. If the upload hides a SASSC sensor,
   its filters are not copied: it is a new sensor, not a modified one.

Take care with an `x-psr.rdb` next to `x.rdb`: in that directory `x-psr.filter*` belongs to `x-psr.rdb`, so renaming or
deleting `x` must not touch those filters. Go by the `base` of each listed sensor and not by the file name pattern.

## 3. Jobs (`lib/Queue.php`, `lib/Berta.php`)

1. `validate()`: a new optional field `filters`, a map from sensor to filter file name. Every key must be a chosen
   sensor and every value one of its `filtros` with `error: null`. Leave it out of `job.json` when empty, so the
   fingerprint of a job without filters does not depend on it.
2. `fingerprint()`: add the name and the `sha1_file()` of each chosen filter. Sort the map by sensor, so the order
   does not matter. Without this, a job is answered with another one made with a different filter.
3. `snapshot()`: copy each chosen filter into the job's `radar_data.rbk/`, also for a SASSC sensor, whose `.rdb` is a
   link there. A copy and not a link. Mind the `continue` for a `.rdb` already done: `x` and `x-psr` share it and can
   each have a filter.
4. `Berta::calculationArgs()`: `-F` with the names separated by spaces in **one** argument, only if there are any.
5. `bin/enqueue.php`: an option to give filters.

## 4. API

- `api/sensors.php`: add `filters` to each sensor: `[{name, label, error, sectors}]`, with `label` the part after
  `.filter-`.
- A new `api/filters.php?p=&s=`: `POST` adds, `PUT` or `PATCH` replaces and `DELETE` deletes, each answering with the new
  sensor list, as `api/sensors.php` does. `SASSC` is rejected with 409, like every change to it.
- `api/jobs.php`: accept `filters` and give it back in the job's data.

## 5. Interface (texts in Spanish)

- Sensor table: a "Filtro" selector per sensor, with "Sin filtro" first and by default. A malformed filter shows its
  error and cannot be chosen.
- A dialog to manage a sensor's filters: list, add, edit and delete. Editing is a table of sectors with six columns
  (rho inicial, rho final, theta inicial, theta final, FL inicial, FL final) and buttons to add and remove rows. Say
  next to the fields: distancia sobre el suelo en NM; grados desde el norte geográfico, en sentido horario; el sector se quita.
- Saving from a table loses the comments of a file written by hand. Warn first, or also offer the text of the file.
- On the first change to a SASSC sensor, say that it will be copied into the project, as when changing its range.
- Job list: show the filter of each sensor.
- Optional: draw the sectors of the chosen filter on the sensor map. `rho` is ground range (WGS84
  geodesic), so the drawing is exact at every level.
- `public/manual.html`: what filters are and how to use them.

## 6. Saved selections (`lib/Selections.php`, `api/selections.php`)

A selection stores its sensors **and the filter chosen for each one**. A sensor and its filter are one choice.

1. File: a new optional key `filters`, a map from sensor to filter file name, only for sensors of `sensors` that have
   one. Files without it, written by earlier versions, are selections without filters and stay valid. Write `{}` as an
   object, not as `[]`.
2. `create()` and `update()`: accept `filters`. Each value must be a valid filter name of its sensor
   (`<sensor>.filter` or `<sensor>.filter-<name>`, filters.md §1). Do not check that the file exists: selections are
   global, and the filter belongs to a project.
3. Applying a selection in a project ticks each sensor **with its filter**. A sensor whose filter the project does not
   have, or has malformed, counts as a sensor the project lacks: it is not ticked, and the panel says so ("falta el
   filtro paracuellos1.filter-sur"). It is never calculated with no filter or with another one.
4. Changing a ticked sensor's filter is an unsaved change of the selection, like ticking a sensor: **Guardar cambios**
   writes it and **Cancelar** goes back to the saved filter.
5. `forSensors()`, which names the job's ZIP: a selection matches a job only if each sensor also has the same filter
   (or none in both). A selection whose sensors the project lacks keeps matching as now; a sensor lacking its filter
   counts as lacking.
6. Renaming or deleting a filter does not change the selections that name it. They then lack it, by rule 3. Copying
   a SASSC sensor into a project keeps the names of its filters, so selections keep working.

## 7. Acceptance criteria

- Adding a filter to a SASSC sensor in a project creates the project's copy with the SASSC filters and the new one.
  The SASSC directory does not change.
- Changing the range of a SASSC sensor that has filters keeps them available.
- A malformed filter is rejected with BERTA's message, writes nothing and does not copy the sensor.
- Two jobs that differ only in the filter, or in the content of a filter with the same name, are two jobs. The same
  job with the same filter is reused.
- Changing or deleting a filter while a job that uses it is queued does not affect that job.
- Filters for `x` and `x-psr` can be used in the same job.
- A job without filters runs without `-F`, and its KMZ files are the same as before.
- Renaming or deleting a project sensor leaves no filters behind.
- Saving a selection keeps the filter of each sensor, and choosing it again restores them. A selection saved before
  this change opens with no filters.
- In a project without one of the selection's filters, that sensor is not ticked and the panel names the missing
  filter.
- The ZIP of a job takes the name of a selection only if the filters match too.
