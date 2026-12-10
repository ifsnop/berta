# Pruebas y mediciones de BERTA

Todo lo que respalda `ISSUES.md`: la lista de problemas con su verificación
automática, la implementación de referencia con la que se midió y los scripts que dieron cada número.
Se ejecuta desde la raíz del repositorio y necesita `composer install` y los datos de `spain.tsk/`.

## 1. Lista de problemas: `verify_fixes.php`

Una comprobación por problema de la revisión (M, X, O, E, P, S y las preguntas Q). Ejecuta BERTA en
`tests/.tmp/` y compara el resultado con un modelo de referencia propio, así que da por bueno un arreglo
aunque se haga de otra forma que la propuesta.

```
php tests/verify_fixes.php            # todo (unos 2 minutos)
php tests/verify_fixes.php --quick    # sin las pruebas lentas de rendimiento
php tests/verify_fixes.php --only=X1,X2
php tests/verify_fixes.php --list     # sólo la lista
```

- `fix-status.md`: estado actual, pendientes y resueltos por separado. Lo regenera cada ejecución completa.
- `fix-decisions.json`: respuestas a las preguntas abiertas (Q1–Q3); una pregunta con respuesta cuenta como resuelta.
- **Tiempos (S2, S4, X6)**: si antes de medir la carga media de un minuto pasa del 75 % de los núcleos
  (`BERTA_CHECK_MAX_LOAD` cambia el umbral), un tiempo fuera de objetivo no deja la comprobación abierta. Se
  informa con «timing not judged (load X on N cores)».
- **Muestreo de la cobertura (E3, E6)**: los puntos a menos de 10 m de la frontera entre dos sectores de acimut o
  del extremo de un intervalo no se juzgan, porque ahí manda el dibujo del polígono. Los lados radiales son
  rectas en lat/lon cada 10 NM como mucho y se separan de la geodésica hasta 7,2 m a 250 NM. Un fallo de 20 m
  como el original de E3 se sigue detectando.

## 2. Regresión contra PREDICT: `predict_geotiff_compare.php` y `predict/`

Compara la cobertura monoradar de BERTA con el GeoTIFF que exporta PREDICT para el mismo sensor y nivel,
píxel a píxel en la malla del GeoTIFF. Detecta regresiones en el cálculo de coberturas con una referencia
externa. El checker lo ejecuta como ítem R1.

```
php tests/predict_geotiff_compare.php                         # todos los casos (sale con 1 si alguno falla)
php tests/predict_geotiff_compare.php --tif X.tif --kml Y.kml [--lat L --lon L]   # un par concreto
```

- `predict/cases.json`: un caso por imagen, con el radar, el nivel (`fl`), el GeoTIFF y los umbrales
  (`min_iou`, `min_agreement`, `max_shift_px`). `note` recoge de dónde sale la imagen y el resultado al añadirla.
- `predict/*.tif*`: las referencias.
  - sesolles a 1.000 ft (FL010), con coincidencia 99,95 %, IoU 99,86 % y desplazamiento (0, 0). El modelo de
    la Tierra anterior a P2 (esfera de 6.371 km) da IoU 99,2–99,3 %, por debajo del umbral.
  - aspontes a 0 ft (FL000), con coincidencia 99,01 %, IoU 95,07 % y desplazamiento (0, 0). Tiene umbrales
    propios (IoU 0,948, coincidencia 0,989) porque PREDICT llega más lejos en el borde del mar (ver abajo).
    Detecta el fallo de los cruces a nivel del mar: con él, las líneas radiales sin cobertura daban IoU 93,04 %
    y coincidencia 98,60 %.
  - aspontes a 3 ft y a 5 ft, con IoU 97,42 % y 96,99 % y desplazamiento (0, 0). Umbrales: IoU 0,972 y 0,967,
    coincidencia 0,994 y 0,993. No son niveles enteros, y `main.php -s` sólo admite múltiplos de 100 ft. Por eso
    el caso lleva `height_ft` y BERTA se calcula con `predict/berta_altura.php`, que llama a `calculosFL()` del
    código que se prueba (también con `--root`).
  - aspontes a 500 ft (FL005), con coincidencia 99,93 %, IoU 99,56 % y desplazamiento (0, 0). Usa los umbrales
    por defecto, como sesolles: el 93 % de las diferencias está a un píxel (525 m) o menos del borde. El margen
    de ~0,9 m de los casos de 0, 3 y 5 ft solo alargaría aquí el borde del mar unos 150 m, menos de un píxel.
  - sesolles AGL (`"type": "agl_bands"`): dos mapas «2.5D» de PREDICT con la altura mínima sobre el terreno a
    la que se ve un blanco, en 20 colores de bandas de 500 ft (152,4 m) de 0 a 10.000 ft. El negro (sin
    visibilidad, por encima de 10.000 ft o altura ligeramente negativa) no cuenta. `predict/berta_agl_bandas.php`
    muestrea cada radial, interpola la holgura V − T de `perfil_agl()` y compara su banda con el color del
    píxel, por separado en mar y tierra (`min_same` y `min_within_one`, con claves `sea` y `land`). Necesita el
    DTED de PREDICT (`BERTA_DTED`, por defecto `/mnt/geo/10_COPERNICUS`): sin él, estos casos se saltan.
    - `sesolles-AGL.tiff`: CRSA de resolución level 0 (celdas de 900 m) y píxeles de 1.153 m. En el mar, la
      misma banda en el 91,7 % de los puntos y ±1 banda en el 99,4 %. En tierra, 59,8 % y 93,1 %: cada celda
      guarda el máximo de la altura mínima visible en 900 m, y en montaña PREDICT tiene una mediana de 2 bandas
      distintas en cada 3×3 píxeles. Este mapa solo comprueba bien la geometría sobre el mar.
    - `sesolles-AGL-zoom.tiff`: unos 25 km alrededor del radar (Montseny) con píxeles de 64 m, muestreado cada
      30 m. En tierra, la misma banda en el 96,4 % de los puntos y siempre dentro de ±1 banda. Las fronteras
      entre bandas caen a 2–4 m de las nominales, y el 80 % de los fallos está a menos de 10 m de una frontera.
      Con el umbral de tierra en 0,962 detecta el DTED leído sin el desplazamiento de medio poste (0,9602).
- Las referencias se exportan siempre con QNH estándar (1013,25 hPa). BERTA no modela el QNH: a niveles bajos
  tiene sentido aeronáutico, pero no para comparar coberturas.
- Formatos admitidos: RGB de 8 bits, en teselas o franjas, sin compresión o con deflate; proyección estereográfica
  (la de PREDICT) o geográficas, sobre WGS84.
- Cada píxel se clasifica por su matiz: cobertura si R − G > 5 (el morado de PREDICT), sin cobertura si
  G − R > 5 (el azul grisáceo). Se excluyen los grises neutros (texto) y los trazos finos que cruzan media
  imagen (líneas del mapa). Con otra paleta, el caso puede indicar `covered_rgb` y `uncovered_rgb`.
- Las diferencias que quedan están a un píxel o menos del borde: vienen de la resolución y el remuestreo
  de la exportación.

**Añadir un caso:**
1. Exporta desde PREDICT la cobertura del sensor a un nivel como GeoTIFF y cópiala en `tests/predict/`.
2. Añade su entrada en `cases.json`; los umbrales por defecto son IoU 0,995, coincidencia 0,998 y
   desplazamiento 0. Para una altura que no sea un nivel entero, añade `height_ft` (en pies).
3. Ejecuta `php tests/predict_geotiff_compare.php`. Si pasa, anota el resultado en `note`. Si no, revisa antes
   la clasificación de colores y la alineación con `--tif/--kml`.

**aspontes a 0, 3 y 5 ft: PREDICT llega más lejos en el borde del mar, como si el blanco estuviera unos 0,9 m
más alto (sin explicar).**
Casi toda la diferencia que queda está en el borde exterior, sobre el mar, entre 100 y 140 km del radar. BERTA
casi no cubre nada fuera de lo que cubre PREDICT (34–78 píxeles).

- A 0 ft, BERTA termina donde termina el screening de PREDICT (`spain.tsk/radar_data.rbk/aspontes_EGM96_k.scr`):
  en el último nodo del mar con altura 0. Después, el perfil salta al muro (unos 7.100 m a 462 km). Por el oeste
  ese nodo está a 114,1–115,4 km, el horizonte radioeléctrico de un radar a 770 m (744,28 de terreno y 25,96 de
  torre) con k = 4/3: √(2·k·R_dir·h) ≈ 114,5 km a 270°.
- Borde de cada cobertura en algunos acimuts (PREDICT / BERTA a la altura nominal, exceso):

  | Acimut | 0 ft | 3 ft (0,91 m) | 5 ft (1,52 m) |
  |---|---|---|---|
  | 260° | 118,5 / 114,1 (+4,4 km) | 120,1 / 118,2 (+1,9 km) | 121,3 / 119,4 (+1,9 km) |
  | 270° | 118,3 / 114,6 (+3,7 km) | 119,9 / 118,3 (+1,6 km) | 121,1 / 119,6 (+1,5 km) |
  | 290° | 118,2 / 115,2 (+3,0 km) | 119,9 / 118,5 (+1,4 km) | 121,2 / 119,9 (+1,3 km) |
  | 0° | 122,2 / 120,9 (+1,3 km) | 123,1 / 122,2 (+0,9 km) | 124,3 / 123,1 (+1,2 km) |
  | 45° | 118,6 / 115,3 (+3,3 km) | 120,3 / 119,2 (+1,1 km) | 121,9 / 120,3 (+1,6 km) |

- Medido en kilómetros, el exceso no es constante: a 0 ft es mayor, porque más allá del horizonte la altura
  visible crece como Δd²/(2·k·R). Medido como altura de blanco, sí lo es: a 270°, +3,7 km a 0 ft equivalen a
  0,8 m, +1,6 km a 3 ft a 0,9 m y +1,5 km a 5 ft a 1,0 m. El ajuste global da lo mismo: BERTA coincide con cada
  captura con IoU ≈ 0,994 si se calcula a unos 0,8 m (0 ft), 1,7 m (3 ft) y 2,65 m (5 ft). Esto se midió en
  pasos de 0,2 m sobre el nivel del mar.
- Hipótesis descartadas:
  - Un radar más alto: alargaría el borde unos 74 m por cada metro, igual a cualquier altura, y no explica que
    a 0 ft sean 3,7 km y a 3 ft 1,6 km.
  - Otro factor k: escalaría todas las distancias por igual (el cociente PREDICT/BERTA es 1,032 a 0 ft y 1,013
    a 3 ft).
  - Celdas de tamaño fijo en la exportación: darían un exceso constante en kilómetros, no en metros.
  - Una mezcla de alturas elipsoidales y EGM96: supondría unos 50 m.
- No hay ningún error de BERTA que lo explique: el perfil se usa tal como lo da PREDICT. La especificación no
  menciona un margen así (`docs/SASSC-PREDICT-SRS-ALG-LOS.md`, `docs/SASSC-PREDICT-SSDD.md`), y las resoluciones
  verticales de PREDICT son de 10 ft o más. Una causa posible, sin confirmar, está en
  `docs/SASSC-PREDICT-SRS-ALG-MISC.md` 4.3: PREDICT calcula en alturas WGS84 y pasa de EGM96 a WGS84 interpolando
  el geoide en una rejilla de 15'×15'. Según el documento, el error llega a 1,25 m en el peor caso y es menor de
  0,45 m en el 99 % de los casos. Si la superficie del mar y la altura del blanco se convierten con valores de
  geoide algo distintos, sale una diferencia de ese orden.
- El caso de 500 ft encaja con un margen fijo en altura: a esa altura, ~0,9 m más solo alargan el borde del mar
  unos 150 m. Allí el borde coincide dentro de un píxel (diferencias de −0,7 a +0,6 km con píxeles de 525 m).
- Hasta entonces se acepta esta diferencia: los umbrales de los casos la dejan pasar, pero no las líneas
  radiales de 0 ft. Para ver cada discrepancia: `php tests/predict_geotiff_compare.php --tif
  tests/predict/aspontes_0ft.tiff --kml <aspontes-FL000.kml> --lat 43.512061 --lon -7.822283`.

## 3. Implementación de referencia: `prototype/`

- `reference.php`: las funciones `fx_*` con las que se midió todo (cruces robustos, contorno por intervalos,
  problema directo, multiradar por refinamiento…). Son independientes del código de BERTA, para poder
  compararlo con ellas, y usan la misma geometría que PREDICT: cada acimut sobre una esfera de radio
  k · R_dir y posiciones sobre WGS84 (`docs/predict-screening-geometry.md`).

Todos los cambios propuestos en la revisión están ya aplicados; cada uno está en su commit (ver «Resolved»
en `ISSUES.md`).

## 4. Mediciones: `measurements/`

Cada script lleva en la cabecera qué mide, cómo se usa y qué resultado dio en la revisión. Todos aceptan
argumentos opcionales; sin argumentos usan los mismos radares y niveles que la revisión. El registro de
BERTA sale por STDERR, así que conviene añadir `2>/dev/null`. Con `BERTA_WORK=/otra/copia` miden otra copia del código.

| Script | Qué mide | Problemas |
| --- | --- | --- |
| `vertex_accuracy.php` | Error de la fórmula de vértices actual frente a la esfera exacta | P1, M4 |
| `precision_wgs84.php` | Posiciones frente a WGS84 (Vincenty), radio de Euler, coste por vértice | P1, P2 |
| `vertex_cost.php` | Coste por vértice de cada fórmula | P1, P2 |
| `range_psr_nan.php` | Alcance del PSR, `-m`, ángulo cuando el alcance no llega al nivel | M1, M5 |
| `above_radar_area.php` | Área por encima del radar frente a una referencia con sombras | L1 |
| `screening_profile.php` | Si el screening es un perfil de horizonte y si el último punto es el más alto | Q1, muro |
| `wall_cap.php` | Veces que el tope del muro saca el punto de la recta | E7 |
| `crossing_parity.php` | Paridad de cruces en FL1–400, código actual frente a cruces robustos | E5, E6 |
| `stage_timings.php` | Tiempo de cada etapa del cálculo monoradar | S1 |
| `outline_tracing.php` | Contorno por intervalos frente a la unión actual: tiempo y precisión | E3, S1 |
| `sweep_speed.php` | Barrido FL1–400: código actual frente al prototipo | S2 |
| `sweep_calculosfl.php` | Tiempo de `calculosFL()` en FL1–400 con el código que haya | S1, S2 |
| `multi_refinement.php` | Multiradar: todos los grupos frente al refinamiento incremental | X6, S3 |
| `multi_refinement_speed.php` | Refinamiento multiradar con cajas, barrido compartido y recorte frente al bucle anterior: tiempo y área de cada zona (sale con 1 si difieren) | X6, S3 |
| `multi_levels_sampling.php` | Por muestreo, que cada punto caiga en la capa multiradar correcta del KML | X1, X2 |
| `patched_vs_prototype.php` | Código de los Cambios 6–8 frente a la referencia | Cambio 6 |

Algunos scripts comparan con funciones del código anterior al Cambio 6 (`calcula_vertices_interseccion`,
`create_matriz_obstaculos`, `create_poligonos_cobertura`…). Como ese código ya no existe, lo indican con
`SKIPPED` en lugar de fallar; siguen sirviendo para medir una copia antigua con `BERTA_WORK=/otra/copia`.
`patched_vs_prototype.php`, `sweep_speed.php`, `outline_tracing.php` y `sweep_calculosfl.php` miden el código actual.
