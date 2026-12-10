---
title: "User-facing Spanish texts say altitud for heights above sea level, and the geopotential label must not suggest the KML metres are geopotential"
author: Diego
date: 2026-12-07
branch: review-checker
cost: { minutes: 2, tokens: 92784 }
id: l-52982b41
scope: repo
status: active
src: agent
touches:
  - main.php
  - docs/flight-levels-geopotential-height.md
---

## Decided
- User-facing Spanish texts (KML labels, log messages, help) say "altitud" for values above mean sea level and keep "altura" for values above the ground, following Spanish aeronautical usage. The owner asked for this. Internal function names such as alturaNivelMetros() stay as they are.
- The --geopotential label reads "FL como altitud geopotencial ISA, convertida a geométrica (experimental)". An earlier wording, "alturas de nivel geopotenciales", could be read as saying the KML altitudes are geopotential. They are always geometric EGM96 metres, which is what Google Earth expects.
- The option keeps the name --geopotential because PREDICT and the ICAO Standard Atmosphere use that term.

## Watch out
- Every height BERTA computes or writes is EGM96. Only latitude and longitude are WGS84. Do not add the geoid undulation (about 50 m in Spain) anywhere.

In the code: etiquetasOpciones(), printHelp() and the 'geopotential' option case in main.php; docs/flight-levels-geopotential-height.md, section 3 (EGM96 vs WGS84).
