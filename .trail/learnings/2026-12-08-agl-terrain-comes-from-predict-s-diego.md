---
title: "AGL terrain comes from PREDICT's own DTED through a separate PHP library, and the DTED levels use different geoids"
author: Diego
date: 2026-12-08
branch: review-checker
cost: { minutes: 1, tokens: 2191 }
id: l-e7b18b13
scope: repo
status: active
src: agent
touches:
  - composer.json
  - inc.calculos.php
---

## Decided
- AGL work reads terrain with ifsnop/dted-php, a separate Composer library (GPL-3.0-or-later, v1.0.0) written for this purpose. No PHP library could read DTED. The packages that claim SRTM support (hgtreader and others) read only .hgt files, which have a different layout.
- BERTA uses the same DTED files PREDICT uses, with their heights exactly as stored, so that results match PREDICT. No geoid conversion is applied.

## Tried and ruled out
- Converting the DTED with GDAL to a format an existing PHP library can read. GDAL is not on this machine, conversion resamples the data, and it loses the order of preference between levels 2, 1 and 0.

## Watch out
- The level 2 files sit in a folder named "srtm.dt2" but are Copernicus TanDEM-X: vertical datum E08 (EGM2008), and a surface model that includes buildings and trees. Levels 0 and 1 are SRTM with datum MSL (EGM96), and about 18% of their posts in Iberia are void (sea). Level 2 has no voids and covers every Iberian land tile.
- A level 2 tile takes 26 MB in memory, and a 250 NM radar touches about 60 of them. Request heights in batches with elevations() and limit how many tiles stay open, or the first run will be slow and use a lot of memory.
- The library's comparison with the Python dted package runs on real tiles only when DTED_PYTHON and DTED_ORACLE_FILES are set. GitHub CI checks synthetic tiles only.

In the code:
- composer.json: add "ifsnop/dted-php": "^1.0" once it is on Packagist.
- inc.calculos.php, perfil_cartesiano(): the per-azimuth profile where terrain samples for shadow segments will be attached.
- DTED tree at /mnt/geo/10_COPERNICUS/level{0,1,2}/srtm.dt{N}/dted/W004/N40.dt{N}; library at github.com/ifsnop/dted-php (local clone /home/dtorres/dted-php).
