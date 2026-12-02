# Propuesta: mejoras de BERTA y nuevas opciones para la salida multiradar

## Contexto
El usuario pide propuestas de mejora, sobre todo opciones adicionales para la salida multiradar. Situación actual (`main.php`, `inc.guardar.php`, `inc.multiCalculos.php`):
- **Salida de `-2`:** un KML/KMZ por nivel en `RESULTADOS/MULTI/<conjunto>/<FL>.kml`, siempre con todas las capas: `monoradar`, `unica`, `multiradar-directa`, `multiradar-inversa` y `multiradar-union`.
- **Cada polígono** (`KML_normalized2KML`) solo lleva un nombre (`radares-FL`), sin descripción, áreas ni datos asociados, y aparece oculto (`visibility 0`).
- **Altitud:** es `clampToGround` con `extrude`, así que la altitud del nivel que se escribe se ignora y todo se ve pegado al suelo.
- **Estilos:** hay 5 (única, mono, doble, triple, cuádruple); del quíntuple en adelante se reutiliza el último.
- **Opciones:** la ayuda no menciona `-u` ni `-k`, `-p`/`--parcial` siguen declaradas sin efecto (los restos de `rascal` ya están quitados, `ce23130`), y `logger()` no filtra niveles.
- **Cálculo:** las zonas exactas por conjunto de radares ya existen tras el refinamiento (`multi_refinamiento()`). Varias salidas nuevas salen casi gratis a partir de ellas.

## Fase 1 — Salida multiradar (bajo coste, alto valor). Propuesta para implementar primero
1. **Resumen de áreas** — *hecho en parte (2026-12-01): las áreas en km² por grado y nivel ya van en la `<description>` de cada polígono (monoradar, celdas, unión por grado y única con la tabla del nivel), medidas sobre el elipsoide WGS84 (`areaElipsoideKm2()`). Falta `resumen.csv` y la zona exclusiva de cada radar.* Propuesta original: (`--resumen`, activado por defecto con `-2`): `resumen.csv` en el directorio del conjunto, con una fila por nivel de vuelo y columnas de km² por grado de cobertura (mono, doble, triple…), unión total y zona exclusiva de cada radar. Las mismas cifras van en la `<description>` de cada polígono (radares, grado, nivel y área en km²). El área se calcula sobre el elipsoide a partir de los anillos ya normalizados.
2. **Cobertura «al menos k»** (`--al-menos=2[,3…]`): nueva carpeta `multiradar-al-menos` con la unión de los grados ≥ k. Responde directamente a «¿dónde tengo redundancia?». Sale de unir las capas por grado que ya existen.
3. **Dependencia de un radar (N−1)** (`--dependencia`): carpeta con, para cada radar, la zona que **solo** cubre él (se pierde si falla) y la zona doble en la que participa (pasa a simple si falla). Sale directamente de las zonas del refinamiento.
4. **Selección de capas** (`--capas=unica,directa,inversa,union,mono,al-menos,dependencia`; por defecto, las de ahora): con muchos radares el fichero pesa mucho (3 MB con 9 radares), y casi siempre se mira solo la unión por grado.
5. **Presentación en Google Earth:**
   - ~~una leyenda de colores por grado (`ScreenOverlay`)~~ — *hecho (2026-12-01): `leyenda.png` (mono a cuádruple o más) dentro del KMZ o junto al KML, dibujada en `inc.leyenda.php` sin GD; no se pone con `-u`*;
   - estilos para el quíntuple y grados superiores;
   - las capas principales visibles al abrir (`--visible=union`).

## Fase 2 — Salidas nuevas que piden más trabajo
6. **Altitud mínima de cobertura** (`--altitud-minima[=k]`, con un barrido `-s min,max,paso`): un solo KML con bandas coloreadas por el nivel más bajo en el que cada punto tiene cobertura de grado ≥ k (por defecto 1). Es el mapa de cobertura que se usa en operación (el «EMS map» de PREDICT), y reutiliza las uniones por nivel del barrido.
7. **Vista 3D** (`--3d`): altitud absoluta en lugar de `clampToGround`, para ver los niveles apilados. Opcionalmente un único fichero con todos los niveles del barrido en carpetas (`--un-fichero`).
8. **GeoJSON** (`--formato=geojson`), además de KML/KMZ: las mismas capas, con propiedades (radares, grado, nivel, área), para KITE o QGIS.
9. **Comparación de conjuntos** (`--comparar "A" "B"`): ganancia y pérdida por grado entre dos conjuntos de radares, por ejemplo qué aporta añadir un radar o qué se pierde al retirarlo.

## Mejoras generales del programa
10. **Niveles de log** (`-v` y `-q`): filtrar `D>`/`V>` por defecto. Pospuesto antes; necesario si se añade más depuración.
11. **Niveles en paralelo** (`-j N`) — *hecho (2026-12-01): `-j N|auto` en `inc.paralelo.php`, niveles intercalados entre N procesos; salida idéntica a `-j 1` (checker S4). Con 10 radares, 8 niveles: 124 s → 64 s con `-j 2` y 48 s con `-j 4` en el Xeon E-2224 de 4 núcleos (con los 4 cargados cada nivel tarda ~45 % más: turbo y L3 compartida). Queda pendiente paralelizar un solo nivel (repartir las zonas de cada paso del refinamiento); antes hay que medir cuánto pesan las uniones.* Propuesta original:: los niveles de un barrido son independientes, así que procesarlos en varios procesos haría el barrido FL1–400 casi N veces más rápido.
12. **Tiempo restante entre niveles** y un **resumen final** — *hecho en parte (2026-12-01): progreso con tiempo restante (como mucho una línea cada 5 s) y resumen con niveles y tiempo total, con y sin `-j`; faltan los niveles con y sin cobertura y los ficheros escritos.* Propuesta original: de la ejecución: niveles con y sin cobertura, tiempo total y ficheros escritos.
13. **Directorio de salida** — *hecho (2026-12-01) como `-O DIR` / `--output-dir DIR` (MONO/ y MULTI/ dentro; la caché sigue en ./cache; checker O8). Falta el fichero de configuración.* Propuesta original: (`-o DIR`) y **fichero de configuración** opcional, con conjuntos de radares con nombre, colores y valores por defecto.
14. **Limpieza de opciones:**
    - la ayuda incluye `-u` y `-k`;
    - fuera los últimos restos de `parcial`: `-p` y `--parcial` siguen en `getopt` (`main.php:94`, `:103`) sin `case`, y acaban en «Parámetro no esperado»; y la variable `$calculosMode` (`:223`) no se usa. Los de `rascal` ya los quitó el usuario en `ce23130`;
    - aviso con sugerencia si un nombre de `-r` no existe (por ejemplo «paracuellos» → «paracuellos1»).

## Si se aprueba: alcance de la implementación
Se implementaría la **Fase 1 (puntos 1–5)** más los puntos **12 (resumen final) y 14 (limpieza de opciones)**. Las fases siguientes quedan como propuestas en `ISSUES.md`, con un identificador nuevo (`F…`).

**Ficheros:**
- `inc.multiCalculos.php`: capas nuevas a partir de `$refinado['celdas']` y de las uniones por grado;
- `inc.guardar.php`: área sobre el elipsoide, descripción de cada polígono, leyenda, estilos ≥ 5, `resumen.csv`;
- `main.php`: opciones y ayuda;
- `tests/verify_fixes.php`: comprobaciones nuevas;
- `README.md`: salidas y opciones.

**Comprobaciones nuevas en el checker:**
- las áreas del resumen frente a la suma de las zonas: la diferencia relativa debe ser menor de 1e−6;
- «al menos 2» igual a la unión de los grados ≥ 2, por muestreo;
- la dependencia de cada radar igual a su zona exclusiva;
- `--capas` deja solo las carpetas pedidas.

## Verificación
- **Sin opciones nuevas, la salida de `-2` no cambia** salvo las descripciones añadidas. Se compara la geometría byte a byte una vez quitadas las `<description>`, con 9 radares y con 3.
- **Con 9 radares a FL150:**
  - las áreas por grado de `resumen.csv` suman la unión total;
  - el muestreo (`multi_levels_sampling.php`) da 0 puntos en capa equivocada, también en las capas nuevas;
  - el KMZ abre en Google Earth con la leyenda.
- `php tests/verify_fixes.php` completo, sin retrocesos y con las comprobaciones nuevas en FIXED.
- Sin commit hasta que se pida.
