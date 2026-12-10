# Propuesta: mejoras de BERTA y nuevas opciones para la salida multiradar

## Contexto
Propuestas de mejora, sobre todo opciones adicionales para la salida multiradar. Situación actual (`main.php`, `inc.guardar.php`, `inc.multiCalculos.php`, `inc.leyenda.php`, `inc.paralelo.php`):
- **Salida de `-2`:** un KML/KMZ por nivel en `<salida>/MULTI/<conjunto>/<FL>.km?` (`<salida>` es `./RESULTADOS` o lo que diga `-O`), siempre con todas las capas: `monoradar`, `unica`, `multiradar-directa`, `multiradar-inversa` y `multiradar-union`.
- **Documento:** se llama por sus radares, nivel y opciones (`barajas · FL100 · cono`, `Multi 3 radares: baras_para1_valld · FL100`), y su descripción da la lista completa de radares y las opciones.
- **Cada polígono** lleva una descripción con radares, grado, nivel y área en km². La `unica` y las uniones por grado incluyen además la tabla de áreas del nivel. Todos aparecen ocultos (`visibility 0`).
- **Leyenda** de colores (mono a cuádruple o más), solo dentro del KMZ y nunca con `-u`.
- **Altitud:** es `clampToGround` con `extrude`, así que la altitud del nivel que se escribe se ignora y todo se ve pegado al suelo.
- **Estilos:** hay 5 (única, mono, doble, triple, cuádruple); del quíntuple en adelante se reutiliza el último.
- **Opciones:** la ayuda no menciona `-k`, y `logger()` no filtra niveles.
- **Cálculo:** las zonas exactas por conjunto de radares ya existen tras el refinamiento (`multi_refinamiento()`). Varias salidas nuevas salen casi gratis a partir de ellas. Los niveles se pueden calcular en paralelo con `-j`.

## Hecho
- **1 (en parte). Áreas en las descripciones** (`c71e5f9`): km² medidos sobre el elipsoide WGS84 (`areaElipsoideKm2()`) en cada polígono (monoradar, zonas, unión por grado y única), y la tabla del nivel (km² y % de la unión por grado) en la única y en las uniones por grado.
- **5 (en parte). Leyenda de colores** (`c71e5f9`, `313267a`): `ScreenOverlay` con `leyenda.png`, que se dibuja en `inc.leyenda.php` sin GD. Solo va dentro del KMZ: con `-z` o sin ZipArchive no se genera, porque el PNG junto a un KML suelto puede no viajar con él.
- **11. Niveles en paralelo** (`0783c03`): `-j N|auto`, con los niveles intercalados entre N procesos (`inc.paralelo.php`). La salida es idéntica a la de `-j 1` (checker S4). Con 10 radares y 8 niveles: 124 s → 64 s con `-j 2` y 48 s con `-j 4`, en el Xeon E-2224 de 4 núcleos. Con los 4 cargados, cada nivel tarda ~45 % más (turbo y L3 compartida).
- **12 (en parte). Progreso y resumen final** (`0783c03`): tiempo restante (como mucho una línea cada 5 s) y resumen con niveles y tiempo total, con y sin `-j`.
- **13 (en parte). Directorio de salida** (`2df505d`): `-O DIR` / `--output-dir DIR`, con `MONO/` y `MULTI/` dentro. La caché sigue en `./cache` (checker O8).
- **14 (en parte). Limpieza de opciones:** `-p`/`--parcial` ya no existen, y `-u` está en la ayuda (los restos de `rascal` se quitaron en `ce23130`). Una opción que no existe, una opción sin el valor que necesita o un argumento suelto (por ejemplo `-r barajas paracuellos1` sin comillas) paran la ejecución con un error que la nombra, con sugerencia si se parece a una válida, y la ayuda (checker O10). Antes `getopt()` las ignoraba en silencio y dejaba de leer las opciones siguientes.
- **6. Altitud mínima de cobertura** (`57e8fcc`): `--min-altitude[=K]` con un barrido `-s`. Genera un mapa por radar (`MONO/<radar>/<radar>-altitud-minima-FL010-400.km?`) y, con `-2`, uno por conjunto con al menos K radares (`MULTI/<conjunto>/altitud-minima-k1-FL010-400.km?`), en `inc.altitudMinima.php`. Hay una banda por nivel del barrido (banda = cobertura del nivel − acumulado de los niveles inferiores), con leyenda en el KMZ y 11 paletas de referencia a elegir con `--palette` (viridis, plasma, inferno, magma y cividis de matplotlib; turbo de Google; thermal de cmocean; rdylbu y spectral de ColorBrewer; coolwarm de Moreland y cubehelix; viridis por defecto). Funciona con `-j`: cada proceso guarda las coberturas de sus niveles y la acumulación se hace al final. Checker O9: 4.000 puntos aleatorios en la banda de su nivel mínimo según los KML monoradar. La pasada final tarda ~25 s para 40 niveles con 10 radares.
- **Fuera de la lista. Nombre de los documentos KML** (`e8e490b`): antes todos se llamaban `BERTA-<FL>` y ahora llevan radares, nivel y opciones.

## Pendiente

### Fase 1 — Salida multiradar (bajo coste, alto valor)
1. **Resumen de áreas, lo que falta** (`--resumen`, activado por defecto con `-2`): `resumen.csv` en el directorio del conjunto, con una fila por nivel de vuelo y columnas de km² por grado de cobertura, unión total y zona exclusiva de cada radar. Las áreas ya se calculan en `multicobertura()`, así que solo falta escribirlas y añadir la zona exclusiva. Con `-j` hay que juntar las filas de los procesos, o escribir un fichero por nivel y unirlos al final.
2. **Cobertura «al menos k»** (`--al-menos=2[,3…]`): nueva carpeta `multiradar-al-menos` con la unión de los grados ≥ k. Responde directamente a «¿dónde tengo redundancia?». Sale de unir las capas por grado que ya existen.
3. **Dependencia de un radar (N−1)** (`--dependencia`): carpeta con, para cada radar, la zona que **solo** cubre él (se pierde si falla) y la zona doble en la que participa (pasa a simple si falla). Sale directamente de las zonas del refinamiento.
4. **Selección de capas** (`--capas=unica,directa,inversa,union,mono,al-menos,dependencia`; por defecto, las de ahora): con muchos radares el fichero pesa mucho (3,5 MB con 10 radares), y casi siempre se mira solo la unión por grado.
5. **Presentación en Google Earth, lo que falta:**
   - estilos propios para el quíntuple y grados superiores (y su fila en la leyenda, que ahora dice «4 o más»);
   - las capas principales visibles al abrir (`--visible=union`).

### Fase 2 — Salidas nuevas que piden más trabajo
6. **Altitud mínima, lo que falta:**
   - rampa de color no lineal o con límites elegidos (por ejemplo más resolución por debajo de FL200, donde se cubre la mayor parte de la superficie). Ya hay 11 paletas (`--palette`), pero todas reparten el color en proporción al nivel;
   - un mapa de altitud máxima (dónde se pierde la cobertura al subir, por el cono de silencio).
7. **Vista 3D** (`--3d`): altitud absoluta en lugar de `clampToGround`, para ver los niveles apilados. Opcionalmente un único fichero con todos los niveles del barrido en carpetas (`--un-fichero`).
8. **GeoJSON** (`--formato=geojson`), además de KML/KMZ: las mismas capas, con propiedades (radares, grado, nivel, área), para KITE o QGIS.
9. **Comparación de conjuntos** (`--comparar "A" "B"`): ganancia y pérdida por grado entre dos conjuntos de radares, por ejemplo qué aporta añadir un radar o qué se pierde al retirarlo.

### Mejoras generales del programa
10. **Niveles de log** (`-v` y `-q`): filtrar `D>`/`V>` por defecto. Con `-j` el log ya es largo (cada proceso reenvía todas sus líneas), así que esto gana importancia.
11. **Acelerar un solo nivel:** repartir entre procesos las zonas de cada paso del refinamiento, porque en cada paso las intersecciones y diferencias de cada zona con el radar nuevo no dependen de las otras zonas. Hay que medir antes cuánto pesan las uniones, que siguen siendo secuenciales, y el coste de serializar los polígonos. Con la caché multiradar, repetir un nivel ya es casi gratis.
12. **Resumen final, lo que falta:** niveles con y sin cobertura y ficheros escritos. Con `-j`, cada proceso tendría que informar de ellos al coordinador, igual que ya hace con los niveles terminados.
13. **Fichero de configuración** opcional, con conjuntos de radares con nombre, colores y valores por defecto (por ejemplo `-O` y `-j`).
14. **Limpieza de opciones, lo que falta:**
    - añadir `-k` / `--screening-file` a la ayuda;
    - avisar con sugerencia si un nombre de `-r` no existe (por ejemplo «paracuellos» → «paracuellos1»);
    - borrar el bloque comentado de `main.php` con `$modo`, `$calculosMode` y `$rutaResultados`, que ya no se usa.

## Alcance propuesto para lo siguiente
Lo pendiente de la **Fase 1 (puntos 1–5)** y los **puntos 12 y 14**, que son cortos. Las fases siguientes pueden pasar a `ISSUES.md` como propuestas, con un identificador nuevo (`F…`).

**Ficheros:**
- `inc.multiCalculos.php`: capas nuevas a partir de `$refinado['celdas']` y de las uniones por grado;
- `inc.guardar.php` e `inc.leyenda.php`: `resumen.csv`, estilos ≥ 5 y su fila en la leyenda;
- `main.php` e `inc.paralelo.php`: opciones, ayuda y lo que cada proceso de `-j` comunica al coordinador;
- `tests/verify_fixes.php`: comprobaciones nuevas;
- `README.md`: salidas y opciones.

**Comprobaciones nuevas en el checker:**
- las áreas de `resumen.csv` frente a la suma de las zonas: la diferencia relativa debe ser menor de 1e−6, también con `-j`;
- «al menos 2» igual a la unión de los grados ≥ 2, por muestreo;
- la dependencia de cada radar igual a su zona exclusiva;
- `--capas` deja solo las carpetas pedidas.

## Verificación
- **Sin opciones nuevas, la salida de `-2` no cambia.** Se compara byte a byte con la anterior, con 10 radares y con 3, en KML y KMZ.
- **Con 10 radares a FL150:**
  - las áreas por grado de `resumen.csv` suman la unión total;
  - el muestreo (`multi_levels_sampling.php`) da 0 puntos en capa equivocada, también en las capas nuevas;
  - el KMZ abre en Google Earth con la leyenda.
- `php tests/verify_fixes.php` completo, sin retrocesos y con las comprobaciones nuevas en FIXED.
- Sin commit hasta que se pida.
