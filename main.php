<?php
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', 'stderr'); // stdout es para las marcas de --progress, -l y la ayuda
if ('' === (string) ini_get('error_log')) {
    ini_set('log_errors', '0'); // sin fichero propio, log_errors también va a stderr: el mismo error saldría dos veces
}
ini_set('memory_limit', getenv('BERTA_MEMORY_LIMIT') ?: '5G'); // BERTA_MEMORY_LIMIT: otro límite (los procesos de -j lo heredan)

// DEFINICIÓN DE CONSTANTES
const BERTA_VERSION = '2.2'; // versión del programa (etiqueta git del mismo nombre)
const BERTA_RADIO_TERRESTRE = 6371000.0; // radio medio; sólo para estimaciones: el cálculo usa k·R_dir por acimut (P2)
const BERTA_MILLA_NAUTICA_EN_METROS = 1852.0; // metros equivalentes a 1 milla nautica
const BERTA_GUARDAR_POR_NIVEL = 0; // puntero para el array de resultados
const BERTA_GUARDAR_POR_RADAR = 1; // puntero para el array de resultados
const BERTA_MAX_WALL_HEIGHT = 32714.4; // máxima altitud de la pared que marca final de cobertura
const BERTA_FEET_TO_METERS = 0.3048; // pie internacional (antes 0.30480370641307 = 1/3.2808)
const BERTA_RAMER_DOUGLAS_PEUCKER_PRECISION = 0.000001;
const BERTA_SUBDIVISION_RADIAL_NM = 10.0; // longitud máxima de un lado radial antes de subdividirlo (NM)
// Huecos más cortos que esto entre dos intervalos cubiertos de un mismo acimut se cierran. A FL000 los nodos del mar
// quedan sobre el nivel con r² − W² = ±1 ulp y dejan huecos de milímetros, uno por nodo: cientos de miles de anillos
// de ~1 mm de ancho (sierraespuna: 266.649 anillos y memoria agotada; cerrándolos, 134 anillos y +0,0035 % de área).
const BERTA_HUECO_MINIMO_M = 1.0;
const BERTA_PROGRESO_SEGUNDOS = 5.0; // como mucho una línea de progreso cada tantos segundos en los pasos largos
// Depuración de calculaAnguloMaximaCobertura(): 7 líneas D> por llamada (una llamada por acimut y nivel)
const BERTA_DEBUG_ANGULO_MAXIMO = false;
// Versión del formato y del cálculo de la caché monoradar: incrementarla cuando cambie el cálculo de
// coberturas invalida todas las cachés existentes (forma parte de la firma, ver firmaCacheMono()).
const BERTA_VERSION_CACHE = 3; // 3: huecos de menos de BERTA_HUECO_MINIMO_M cerrados

// INCLUSIÓN DE FICHEROS
require_once('inc.cargarScreening.php');
require_once('inc.cargarCoordenadas.php');
require_once('inc.auxiliares.php');
require_once('inc.calculos.php');
require_once('inc.guardar.php');
require_once('inc.leyenda.php');
require_once('inc.multiCalculos.php');
require_once('inc.paralelo.php');
require_once('inc.altitudMinima.php');
require_once('inc.agl.php');
require_once('inc.filtros.php');
require_once('vendor/autoload.php');

use Ifsnop\MartinezRueda as MR;

// vendor/ no está en git: con una martinez-rueda-php anterior a la 3.1 (normalizeInputs() era privada) la
// multiradar fallaría a mitad del cálculo. composer.json pide ^3.1; aquí se avisa antes de empezar.
if (!is_callable(array(MR\Algorithm::class, 'normalizeInputs'))) {
    logger(NivelLog::Error, "La librería ifsnop/martinez-rueda-php instalada es anterior a la 3.1: ejecute composer install");
    exit(-1);
}

$config = array(
    'sensores' => array(),
    /*
        "alcolea",
        "barajas",
        "canchoblanco",
        "erillas",
	"monflorite",
        "paracuellos1",
        "paracuellos2",
        "sesolles",
        "valdespina",
        "valladolid"
    */
    'radar-data' => "spain.tsk/",
    'fl' => array('min' => 1, 'max' => 400, 'step' => 1),
    'cone' => false,
    'filtros-pedidos' => array(), // -F: nombres de los filtros, tal como se piden
    'filtros' => array(), // sensor => filtro ya leído (seleccionarFiltros()), ver inc.filtros.php
    'geopotencial' => false, // --geopotential (experimental): FL como altitud geopotencial ISA, ver alturaNivelMetros()
    'agl' => false, // --agl: niveles de -s en pies sobre el terreno, ver inc.agl.php
    'dted' => getenv('BERTA_DTED') ?: null, // --dted: raíz del DTED de PREDICT (level{0,1,2}/srtm.dt{N}/dted o un árbol DTED)
    'max-range' => -1,
    'force' => false,
    'path' => array(
        'resultados' => "." . DIRECTORY_SEPARATOR . "RESULTADOS" . DIRECTORY_SEPARATOR, // -O cambia este y los dos siguientes
        'resultados_mono' => "." . DIRECTORY_SEPARATOR . "RESULTADOS" . DIRECTORY_SEPARATOR . "MONO" . DIRECTORY_SEPARATOR,
        'resultados_multi' => "." . DIRECTORY_SEPARATOR . "RESULTADOS" . DIRECTORY_SEPARATOR . "MULTI" . DIRECTORY_SEPARATOR,
        'cache' => "." . DIRECTORY_SEPARATOR . "cache" . DIRECTORY_SEPARATOR, // la caché no es salida: no cambia con -O (--cache-dir sí)
    ),
    'mode' => array('monoradar' => true, 'multiradar' => false, 'multiradar_unica' => false, 'list' => false), // monoradar, multiradar
    'disable-kmz' => false,
    'nivel-primero' => false, // --level-first: el nivel al principio del nombre de los documentos KML
    'leyenda' => true, // --no-legend la quita de los KMZ; no cambia las coberturas (no va en la firma de las cachés)
    'mono-layout' => 'both', // --mono-layout: MONO/<nivel>/ (level), MONO/<sensor>/ (sensor) o las dos (both)
    'jobs' => 1, // procesos en paralelo (-j); 'auto' = según núcleos y memoria
    'trabajador' => null, // "k/N" cuando este proceso es uno de los de -j (opción interna --trabajador)
    'altitud-minima' => 0, // K >= 1: mapa de altitud mínima de cobertura con al menos K radares (0 = no se genera)
    'paleta' => BERTA_ALTMIN_PALETA_DEFECTO, // colores del mapa de altitud mínima (--palette)
    'progreso' => false, // --progress: marcas de progreso por stdout para otros programas (ver BERTA_MARCA_NIVELES)
    'json' => false, // --json: -l y -k escriben JSON por stdout
    'screening-file' => null, // -k: screening v2 del que generar un .rdb (se hace tras leer todas las opciones)
    'rdb-dir' => null, // --rdb-dir: con -k, directorio donde dejar el .rdb y una copia del screening
);

relanzarConJit();
programaPrincipal($config);

logger(NivelLog::Depuracion, "memory_usage(" . convertBytes(memory_get_usage(false)) . ") " .
    "Memory_peak_usage(" . convertBytes(memory_get_peak_usage(false)) . ")");

exit(0);

/**
 * Rutas de salida dentro de $directorio (-O): $directorio/MONO/ y $directorio/MULTI/, terminadas en separador.
 * Una ruta relativa lo es al directorio actual, que heredan los procesos de -j.
 */
function rutasSalida(array $rutas, string $directorio): array
{
    $base = rtrim($directorio, "/\\");
    $base = ("" === $base ? DIRECTORY_SEPARATOR : $base . DIRECTORY_SEPARATOR); // -O / es la raíz
    $rutas['resultados'] = $base;
    $rutas['resultados_mono'] = $base . "MONO" . DIRECTORY_SEPARATOR;
    $rutas['resultados_multi'] = $base . "MULTI" . DIRECTORY_SEPARATOR;
    return $rutas;
}

/**
 * Opciones del cálculo que cambian el resultado, para el nombre y la descripción del documento KML:
 * etiqueta corta (en el nombre) => texto largo (en la descripción). Vacío si no hay ninguna.
 *
 * @param string[] $sensores sensores del documento: sólo se citan los filtros (-F) que son suyos
 */
function etiquetasOpciones(array $config, bool $multi, array $sensores): array
{
    $etiquetas = array();
    if ($config['cone']) {
        $etiquetas['cono'] = "cono de silencio";
    }
    if ($config['geopotencial']) {
        $etiquetas['geopotencial'] = "FL como altitud geopotencial ISA, convertida a geométrica (experimental)";
    }
    if (-1 != $config['max-range']) {
        $alcance = rtrim(rtrim(number_format((float) $config['max-range'], 3, ',', ''), '0'), ',') . " NM";
        $etiquetas[$alcance] = "alcance forzado a {$alcance}";
    }
    if ($multi && !empty($config['mode']['multiradar_unica'])) {
        $etiquetas['única'] = "sólo la cobertura única (unión de todos los radares)";
    }
    $filtros = array_column(array_intersect_key($config['filtros'], array_flip($sensores)), 'nombre');
    if ($filtros) {
        sort($filtros);
        $etiquetas[1 == count($filtros) ? "filtro {$filtros[0]}" : count($filtros) . " filtros"] =
            (1 == count($filtros) ? "filtro " : "filtros ") . implode(" y ", $filtros);
    }
    return $etiquetas;
}

/**
 * Verbosidad del log pedida en la línea de comandos: -q (o --quiet) sólo errores; cada -v (o --verbose) sube un
 * nivel sobre el normal (-v detalle, -vv depuración). getopt() devuelve un array cuando una opción se repite.
 * Devuelve null si se combinan -q y -v.
 */
function verbosidadOpciones(array $options): ?int
{
    $cuenta = fn(string $k): int => isset($options[$k]) ? (is_array($options[$k]) ? count($options[$k]) : 1) : 0;
    $q = $cuenta('q') + $cuenta('quiet');
    $v = $cuenta('v') + $cuenta('verbose');
    if ($q > 0 && $v > 0) {
        return null;
    }
    return $q > 0 ? BERTA_LOG_SILENCIOSO : min(BERTA_LOG_DEPURACION, BERTA_LOG_NORMAL + $v);
}

/**
 * Revisa la línea de comandos con las mismas reglas que getopt(): opciones cortas agrupables ("-zc"), con valor
 * pegado o en el argumento siguiente ("-s100", "-s 100"); largas con valor obligatorio ("--palette x" o
 * "--palette=x") u opcional (sólo "--min-altitude=2"). Devuelve los problemas encontrados, uno por línea: opciones
 * que no existen (con una sugerencia si se parecen a una que sí), opciones sin el valor que necesitan,
 * argumentos sueltos, que BERTA no usa y que harían que getopt() dejase de leer las opciones siguientes, y
 * opciones con valor dadas más de una vez, con su forma corta o larga ("-s 100 --steps 120"): getopt() las
 * devuelve como lista, o con las dos claves, y se usaba una sin avisar o se acababa en un TypeError. Las
 * opciones sin valor sí se pueden repetir (-vv sube el detalle del log).
 *
 * @param string[] $args argumentos sin el nombre del programa
 * @param array<string, string> $equivalentes opción corta => su forma larga ('s' => 'steps')
 * @return string[]
 */
function problemasArgumentos(array $args, string $shortopts, array $longopts, array $equivalentes = array()): array
{
    $largas = array(); // nombre => '' (sin valor), ':' (obligatorio) u '::' (opcional)
    foreach ($longopts as $opcion) {
        $nombre = rtrim($opcion, ':');
        $largas[$nombre] = substr($opcion, strlen($nombre));
    }
    $cortas = array();
    for ($i = 0, $n = strlen($shortopts); $i < $n; $i++) {
        $c = $shortopts[$i];
        $tipo = '';
        while ($i + 1 < $n && ':' === $shortopts[$i + 1]) {
            $tipo .= ':';
            $i++;
        }
        $cortas[$c] = $tipo;
    }
    $parecida = function (string $nombre) use ($largas): string {
        $mejor = null;
        $distancia = PHP_INT_MAX;
        foreach (array_keys($largas) as $candidata) {
            if ('trabajador' === $candidata) continue; // interna
            $d = levenshtein($nombre, $candidata);
            if ($d < $distancia) {
                $distancia = $d;
                $mejor = $candidata;
            }
        }
        return (null !== $mejor && $distancia <= max(2, intdiv(strlen($nombre), 3))) ? " (¿quería decir --{$mejor}?)" : "";
    };

    $problemas = array();
    $vistas = array(); // opción con valor, por su forma larga si la tiene => veces que aparece
    $contar = function (string $opcion) use (&$vistas, $equivalentes): void {
        $clave = $equivalentes[$opcion] ?? $opcion;
        $vistas[$clave] = ($vistas[$clave] ?? 0) + 1;
    };
    $anterior = null; // opción larga anterior con valor opcional y sin "=", para explicar un valor suelto
    $conValor = null; // última opción que tomó un valor ("r", "radar-list"...), para explicar los radares sin comillas
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = (string) $args[$i];
        if ('--' === $arg) {
            foreach (array_slice($args, $i + 1) as $resto) {
                $problemas[] = "Argumento no esperado: {$resto}";
            }
            break;
        }
        if (str_starts_with($arg, '--')) {
            $partes = explode('=', substr($arg, 2), 2);
            $nombre = $partes[0];
            $anterior = null;
            $conValor = (array_key_exists($nombre, $largas) && '' !== $largas[$nombre]) ? $nombre : null;
            if (array_key_exists($nombre, $largas) && '' !== $largas[$nombre]) {
                $contar($nombre);
            }
            if (!array_key_exists($nombre, $largas)) {
                $problemas[] = "La opción --{$nombre} no existe" . $parecida($nombre);
            } elseif (':' === $largas[$nombre] && !isset($partes[1])) {
                if ($i + 1 < $n) {
                    $i++; // el valor va en el argumento siguiente
                } else {
                    $problemas[] = "La opción --{$nombre} necesita un valor";
                }
            } elseif ('' === $largas[$nombre] && isset($partes[1])) {
                $problemas[] = "La opción --{$nombre} no admite valor ({$arg})";
            } elseif ('::' === $largas[$nombre] && !isset($partes[1])) {
                $anterior = $nombre;
            }
            continue;
        }
        if (strlen($arg) > 1 && '-' === $arg[0]) {
            $anterior = null;
            $conValor = null;
            for ($j = 1, $m = strlen($arg); $j < $m; $j++) {
                $c = $arg[$j];
                if (!array_key_exists($c, $cortas)) {
                    $problemas[] = "La opción -{$c} no existe" . (2 == $m ? "" : " (en {$arg})");
                    continue;
                }
                if ('' !== $cortas[$c]) { // el resto del argumento, o el siguiente, es su valor
                    $conValor = $c;
                    $contar($c);
                    if ($j + 1 >= $m && ':' === $cortas[$c]) {
                        if ($i + 1 < $n) {
                            $i++;
                        } else {
                            $problemas[] = "La opción -{$c} necesita un valor";
                        }
                    }
                    break;
                }
            }
            continue;
        }
        if (null !== $anterior) {
            $pista = " (--{$anterior} lleva el valor pegado con '=': --{$anterior}={$arg})";
        } elseif (in_array($conValor, array('r', 'radar-list'), true)) {
            $pista = " (si es otro radar de -r, ponga la lista entre comillas: -r \"radar1 radar2\")"; // y siguen sueltos
        } else {
            $pista = "";
        }
        $problemas[] = "Argumento no esperado: {$arg}{$pista}";
        $anterior = null;
    }
    $cortaDe = array_flip($equivalentes);
    foreach ($vistas as $opcion => $veces) {
        if ($veces > 1) {
            $forma = isset($largas[$opcion]) ? (isset($cortaDe[$opcion]) ? "-{$cortaDe[$opcion]}/--{$opcion}" : "--{$opcion}") : "-{$opcion}";
            $problemas[] = "La opción {$forma} aparece {$veces} veces: indíquela una sola vez" .
                (('radar-list' === $opcion) ? " (varios radares van en una lista entre comillas: -r \"radar1 radar2\")" : "");
        }
    }
    return $problemas;
}

/**
 * Líneas de un grupo de la ayuda: cada fila [opción, descripción] con la opción en una columna de $col
 * caracteres y la descripción partida por palabras hasta $ancho, con sangría colgante. Si la opción no cabe en
 * su columna, la descripción empieza en la línea siguiente. Cuenta caracteres, no bytes (las tildes).
 *
 * @param array $filas lista de [opción, descripción]
 * @return array líneas sin salto final, de $ancho caracteres como mucho
 */
function lineasAyuda(array $filas, int $col = 28, int $ancho = 79): array
{
    $lineas = array();
    $sangria = str_repeat(' ', $col);
    foreach ($filas as [$opcion, $texto]) {
        $cabeza = '  ' . $opcion;
        if (mb_strlen($cabeza) > $col - 2) { // no queda ni un espacio de separación: la opción va sola
            $lineas[] = $cabeza;
            $cabeza = '';
        }
        $linea = $cabeza . str_repeat(' ', $col - mb_strlen($cabeza));
        $vacia = true;
        foreach (explode(' ', $texto) as $palabra) {
            if (!$vacia && mb_strlen($linea) + 1 + mb_strlen($palabra) > $ancho) {
                $lineas[] = $linea;
                $linea = $sangria;
                $vacia = true;
            }
            $linea .= ($vacia ? '' : ' ') . $palabra;
            $vacia = false;
        }
        $lineas[] = $linea;
    }
    return $lineas;
}

/**
 * Ayuda de la línea de comandos, para un terminal de 80 columnas. La opción interna --trabajador (procesos de
 * -j) no se muestra.
 */
function printHelp()
{
    $grupos = array(
        'Radares' => array(
            ['-r, --radar-list "r1 r2"', 'Radares a calcular, entre comillas. Vacío: todos.'],
            ['-l, --list', 'Lista los radares disponibles.'],
            ['-d, --radar-data DIR', 'Directorio de la base de radares, con radar_data.rbk dentro (por defecto ./spain.tsk).'],
            ['-m, --max-range NM', 'Alcance máximo en NM, en vez del del .rdb.'],
            ['-k, --screening-file F', 'Comprueba un screening versión 2, genera su .rdb y termina.'],
            ['    --rdb-dir DIR', 'Con -k: deja en DIR el .rdb y una copia del screening (<nombre>.rdb y <nombre>.scr).'],
            ['    --json', 'Con -l o -k: escribe por stdout los datos de los sensores en JSON.'],
        ),
        'Niveles y cálculo' => array(
            ['-s, --steps FL|min,max,paso', 'Un nivel de vuelo o un barrido (por defecto 1,400,1). Con --agl, pies sobre el terreno (obligatorio).'],
            ['-1, --monoradar', 'Cobertura de cada radar (por defecto, si no se da -2).'],
            ['-2, --multiradar', 'Cobertura conjunta de los radares de -r. Sin -1, no escribe la de cada radar.'],
            ['-u, --unica', 'Con -2, añade una capa única con todas juntas.'],
            ['-c, --cone', 'Resta el cono de silencio definido en el .rdb.'],
            ['-F, --filter "f1 f2"', 'Quita de la cobertura los sectores de estos filtros, uno por radar como mucho: ficheros <radar>.filter o <radar>.filter-<nombre> junto al .rdb. No con --agl.'],
            ['    --agl', 'Alturas sobre el terreno: -s en pies AGL y KML relativeToGround. Solo screenings versión 2; no con --geopotential ni --min-altitude.'],
            ['    --dted DIR', 'DTED de PREDICT para --agl: level{0,1,2}/ srtm.dt{N}/dted o un árbol DTED (por defecto $BERTA_DTED).'],
            ['    --geopotential', 'Experimental: cada FL es una altitud geopotencial ISA, calculada a su altitud geométrica como PREDICT. Usa los mismos directorios de salida: sepáralo con -O.'],
        ),
        'Mapa de altitud mínima' => array(
            ['    --min-altitude[=K]', 'Con un barrido -s: el nivel más bajo con cobertura en cada punto, por radar y, con -2, por conjunto de al menos K radares (K = 1 por defecto).'],
            ['    --palette=NOMBRE', 'Colores del nivel más bajo al más alto (por defecto ' . BERTA_ALTMIN_PALETA_DEFECTO . '): '
                . implode(', ', BERTA_ALTMIN_PALETAS) . '.'],
        ),
        'Salida y ejecución' => array(
            ['-O, --output-dir DIR', 'Directorio de salida, con MONO/ y MULTI/ dentro (por defecto ./RESULTADOS).'],
            ['    --mono-layout ORDEN', 'Ficheros de cada radar en MONO/<nivel>/ (level), en MONO/<radar>/ (sensor) o en los dos (both, por defecto).'],
            ['-z, --disable-kmz', 'Escribe KML en vez de KMZ.'],
            ['    --no-legend', 'No incluye la leyenda de colores en los KMZ.'],
            ['    --level-first', 'Nombre de cada documento KML con el nivel delante: "FL100 · conjunto · opciones", para que no lo corte Google Earth o KITE.'],
            ['-f, --force', 'Ignora la caché y recalcula.'],
            ['    --cache-dir DIR', 'Directorio de la caché (por defecto ./cache).'],
            ['    --progress', 'Marcas de progreso por stdout (BERTA-NIVELES, BERTA-TRABAJANDO, BERTA-NIVEL-TERMINADO), para otros programas.'],
            ['-j, --jobs N|auto', 'Calcula N niveles a la vez, en N procesos; auto según núcleos y memoria (por defecto 1).'],
            ['-q, --quiet', 'Sólo muestra los errores.'],
            ['-v, --verbose', 'Muestra el detalle de cada radar, nivel y fichero; -vv, también la depuración.'],
            ['-h, --help', 'Muestra esta ayuda.'],
        ),
    );
    $salida = array(
        'BERTA ' . BERTA_VERSION . ' - coberturas radar a partir de screenings de PREDICT',
        '',
        'Uso: php main.php -r "radar1 radar2 ..." [-s FL | -s min,max,paso] [opciones]',
    );
    foreach ($grupos as $titulo => $filas) {
        array_push($salida, '', $titulo, ...lineasAyuda($filas));
    }
    array_push($salida, '', 'Ejemplos',
        '  php main.php -r sesolles -s 100',
        '  php main.php -2 -r "barajas paracuellos1" -s 50,300,10 -j auto',
        '  php main.php -r sesolles -s 500 --agl --dted /ruta/al/dted');
    print implode(PHP_EOL, $salida) . PHP_EOL;
}

function programaPrincipal(array $config)
{
    vigilarMemoria(); // E> con la memoria de PHP y del sistema si el proceso se queda sin memoria

    $shortopts  = "r:"; // radar name
    $shortopts .= "m:"; // max range in NM
    $shortopts .= "1"; // modo monoradar
    $shortopts .= "2"; // modo multiradar
    $shortopts .= "u"; // multi unica
    $shortopts .= "f"; // forzado (ignorar cache)
    $shortopts .= "l"; // list available radars
    $shortopts .= "d:"; // radar database path
    $shortopts .= "h"; // help
    $shortopts .= "s:"; // steps
    $shortopts .= "c"; // cálculo del cono
    $shortopts .= "F:"; // filtros de cobertura
    $shortopts .= "z"; // desactiva kmz y genera kml
    $shortopts .= "k:"; // lee directamente un fichero de screening sin usar radar database
    $shortopts .= "j:"; // procesos en paralelo
    $shortopts .= "O:"; // directorio de salida
    $shortopts .= "q"; // sólo errores en el log
    $shortopts .= "v"; // más detalle en el log (-vv: depuración)
    $longopts = array("radar-list:", "max-range:", "monoradar", "multiradar", "unica", "force", "list", "radar-data:", "help", "steps:", "cone", "disable-kmz", "screening-file:", "jobs:", "trabajador:", "output-dir:", "min-altitude::", "palette:", "geopotential", "agl", "dted:", "quiet", "verbose",
        "progress", "json", "cache-dir:", "rdb-dir:", "mono-layout:", "no-legend", "filter:", "level-first");
    // getopt() ignora en silencio las opciones que no conoce y deja de leer en el primer argumento suelto (por
    // ejemplo "-r barajas paracuellos1" sin comillas también descartaba todo lo que venía detrás): se revisa antes
    $equivalentes = array('r' => 'radar-list', 'm' => 'max-range', 'd' => 'radar-data', 's' => 'steps', 'F' => 'filter',
        'k' => 'screening-file', 'j' => 'jobs', 'O' => 'output-dir'); // opciones con valor que tienen las dos formas
    $problemas = problemasArgumentos(array_slice($_SERVER['argv'] ?? array(), 1), $shortopts, $longopts, $equivalentes);
    if ($problemas) {
        foreach ($problemas as $problema) {
            logger(NivelLog::Error, "{$problema}");
        }
        printHelp();
        exit(-1);
    }
    $options = getopt($shortopts, $longopts);
    if (0 == count($options)) {
        printHelp();
        exit(0);
    }
    // verbosidad del log antes que el resto de opciones, que ya escriben mensajes
    $nivel = verbosidadOpciones($options);
    if (null === $nivel) {
        logger(NivelLog::Error, "-q (sólo errores) no se puede combinar con -v");
        printHelp();
        exit(-1);
    }
    nivelLog($nivel);
    $monoPedida = false;
    foreach ($options as $key => $value) {
        switch ($key) {
            case 'q':
            case 'quiet':
            case 'v':
            case 'verbose':
                break; // ya aplicadas por verbosidadOpciones()
            case 'help':
            case 'h':
                printHelp();
                exit(0);
	    case 'screening-file':
	    case 'k':
		if (is_string($value) && is_file($value)) {
		    $config['screening-file'] = $value; // tras leer el resto de opciones (--rdb-dir, --json)
		} else {
		    logger(NivelLog::Error, "Se necesita un fichero para procesar su screening y generar un rdb asociado.");
		    exit(-1);
		}
		break;

            case 'list':
            case 'l':
                $config['mode']['list'] = true;
                // print_r( $config['sensores'] );
                // exit(0);
                break;
            case 'radar-data':
            case 'd':
                $config['radar-data'] = $value; // una sola vez: problemasArgumentos()
                break;
            case 'radar-list':
            case 'r':
                // var_dump($value);
                if ("" != $value) {
                    $sensores = array_map('strtolower', preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY));
                    // un radar repetido se calcularía dos veces por nivel y contaría doble en la multiradar
                    $repetidos = array_unique(array_diff_assoc($sensores, array_unique($sensores)));
                    if ($repetidos) {
                        logger(NivelLog::Aviso, "Radares repetidos en -r, se usan una vez: " . implode(", ", $repetidos));
                    }
                    $config['sensores'] = array_values(array_unique($sensores));
                } // else coje la lista completa por defecto
                if (!isset($options['trabajador'])) { // los procesos de -j no la repiten
                    logger(NivelLog::Info, "BERTA " . BERTA_VERSION);
                }
                logger(isset($options['trabajador']) ? NivelLog::Detalle : NivelLog::Info, "Ejecutando con la siguiente selección de sensor(es) (" . implode(",", $config['sensores']) . ")");
                break;
            case 'cone':
            case 'c':
                $config['cone'] =  true;
                logger(NivelLog::Detalle, "Implementando cálculo del cono de silencio en cobertura");
                break;
            case 'F':
            case 'filter':
                $config['filtros-pedidos'] = is_string($value) ? preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) : array();
                if (!$config['filtros-pedidos'] || (isset($options['F']) && isset($options['filter']))) {
                    logger(NivelLog::Error, "-F necesita los nombres de los filtros, entre comillas y una sola vez: -F \"radar1.filter radar2.filter-sur\"");
                    exit(-1);
                }
                break;
            case 'agl':
                $config['agl'] = true;
                logger(NivelLog::Detalle, "Niveles AGL: -s en pies sobre el terreno (DTED de PREDICT)");
                break;
            case 'dted':
                if (!is_string($value) || !is_dir($value)) {
                    logger(NivelLog::Error, "--dted necesita un directorio con el DTED (una sola vez)");
                    exit(-1);
                }
                $config['dted'] = $value;
                break;
            case 'geopotential':
                $config['geopotencial'] = true;
                logger(NivelLog::Detalle, "FL como altitud geopotencial ISA, convertida a geométrica (experimental): FL300 = 9.157 m en vez de 9.144 m");
                break;
            case 'max-range':
            case 'm':
                $config['max-range'] = doubleval($value);
                logger(NivelLog::Detalle, "Alcance forzado a {$config['max-range']}NM");
                $config['force'] = true; // forzar alcance implica ignorar caché y forzar recálculo
                logger(NivelLog::Detalle, "Modo *forzado* activado");
                break;
            case 'steps':
            case 's':
                $steps = explode(",", $value);
                if (1 == count($steps)) {
                    if (!is_numeric($steps[0])) {
                        printHelp();
                        exit(0);
                    } else {
                        $config['fl'] = array('min' => (int) $steps[0], 'max' => (int) $steps[0], 'step' => 1);
                    }
                } elseif (3 == count($steps)) {
                    if (!is_numeric($steps[1]) || !is_numeric($steps[2])) {
                        printHelp();
                        exit(0);
                    } else {
                        $config['fl'] = array('min' => (int) $steps[0], 'max' => (int) $steps[1], 'step' => (int) $steps[2]);
                    }
                } else {
                    printHelp();
                    exit(0);
                }
                break;
            case '1':
            case 'monoradar':
                $config['mode']['monoradar'] = true;
                $monoPedida = true; // con -2, la monoradar sólo se escribe si se pide (ver tras el bucle)
                logger(NivelLog::Detalle, "Modo *monoradar* activado");
                break;
            case '2':
            case 'multiradar':
                $config['mode']['multiradar'] = true;
                logger(NivelLog::Detalle, "Modo *multiradar* activado");
                break;
            case 'u':
            case 'unica':
                $config['mode']['multiradar_unica'] = true;
                logger(NivelLog::Detalle, "Modo *multiradar con cobertura única* activado");
                break;
            case 'f':
            case 'force':
                $config['force'] = true;
                logger(NivelLog::Detalle, "Modo *forzado* activado");
                break;
            case 'z':
            case 'disable-kmz':
                $config['disable-kmz'] = true;
                logger(NivelLog::Detalle, "Generación KMZ desactivada");
                break;
            case 'level-first':
                $config['nivel-primero'] = true;
                break;
            case 'no-legend':
                $config['leyenda'] = false;
                logger(NivelLog::Detalle, "Leyenda de colores desactivada");
                break;
            case 'j':
            case 'jobs':
                if ('auto' === $value) {
                    $config['jobs'] = 'auto';
                } elseif (is_string($value) && ctype_digit($value) && (int) $value >= 1) {
                    $config['jobs'] = (int) $value;
                } else {
                    logger(NivelLog::Error, "-j necesita un número de procesos (1 o más) o auto");
                    exit(-1);
                }
                break;
            case 'O':
            case 'output-dir':
                if (!is_string($value) || "" === trim($value)) {
                    logger(NivelLog::Error, "-O necesita un único directorio de salida");
                    exit(-1);
                }
                if (file_exists($value) && !is_dir($value)) {
                    logger(NivelLog::Error, "La salida >{$value}< existe y no es un directorio");
                    exit(-1);
                }
                $config['path'] = rutasSalida($config['path'], $value);
                logger(NivelLog::Detalle, "Directorio de salida >{$config['path']['resultados']}<");
                break;
            case 'min-altitude':
                if (false === $value) { // --min-altitude sin valor
                    $config['altitud-minima'] = 1;
                } elseif (is_string($value) && ctype_digit($value) && (int) $value >= 1) {
                    $config['altitud-minima'] = (int) $value;
                } else {
                    logger(NivelLog::Error, "--min-altitude admite un número de radares (1 o más): --min-altitude=2");
                    exit(-1);
                }
                break;
            case 'palette':
                if (!is_string($value) || !in_array(strtolower($value), BERTA_ALTMIN_PALETAS, true)) {
                    logger(NivelLog::Error, "--palette admite: " . implode(", ", BERTA_ALTMIN_PALETAS));
                    exit(-1);
                }
                $config['paleta'] = strtolower($value);
                break;
            case 'progress':
                $config['progreso'] = true;
                break;
            case 'json':
                $config['json'] = true;
                break;
            case 'cache-dir':
                if (!is_string($value) || "" === trim($value)) {
                    logger(NivelLog::Error, "--cache-dir necesita un único directorio");
                    exit(-1);
                }
                if (file_exists($value) && !is_dir($value)) {
                    logger(NivelLog::Error, "La caché >{$value}< existe y no es un directorio");
                    exit(-1);
                }
                $config['path']['cache'] = directorioCache($value);
                logger(NivelLog::Detalle, "Directorio de caché >{$config['path']['cache']}<");
                break;
            case 'mono-layout':
                if (!is_string($value) || !in_array($value, BERTA_MONO_ORGANIZACIONES, true)) {
                    logger(NivelLog::Error, "--mono-layout admite: " . implode(", ", BERTA_MONO_ORGANIZACIONES) . " (una sola vez)");
                    exit(-1);
                }
                $config['mono-layout'] = $value;
                break;
            case 'rdb-dir':
                if (!is_string($value) || !is_dir($value)) {
                    logger(NivelLog::Error, "--rdb-dir necesita un directorio que exista (una sola vez)");
                    exit(-1);
                }
                $config['rdb-dir'] = $value;
                break;
            case 'trabajador': // interna: este proceso es el k de N lanzados por -j
                if (!is_string($value) || !preg_match('#^\d+/\d+$#', $value)) {
                    logger(NivelLog::Error, "--trabajador necesita k/N");
                    exit(-1);
                }
                $config['trabajador'] = $value;
                break;
            default:
                logger(NivelLog::Error, "Parámetro no esperado: $key");
                exit(-1);
        }
    }

    // la monoradar es el modo por defecto, pero con -2 (o -u) sólo se escribe si se pide también -1: sus coberturas
    // se calculan igual, porque son la entrada de la multiradar, pero no hay KMZ en MONO/ ni carpeta monoradar
    if (!$monoPedida && (!empty($config['mode']['multiradar']) || !empty($config['mode']['multiradar_unica']))) {
        $config['mode']['monoradar'] = false;
        logger(NivelLog::Detalle, "Con -2 y sin -1 no se escribe la monoradar");
    }
    if (null !== $config['rdb-dir'] && null === $config['screening-file']) {
        logger(NivelLog::Error, "--rdb-dir sólo se usa con -k (--screening-file)");
        exit(-1);
    }
    if ($config['json'] && null === $config['screening-file'] && !$config['mode']['list']) {
        logger(NivelLog::Error, "--json sólo se usa con -l (--list) o con -k (--screening-file)");
        exit(-1);
    }
    if (null !== $config['screening-file']) {
        crearRdbFromScreeningV2($config['screening-file'], $config['rdb-dir'], $config['json']); // termina
    }

    usarAlturaGeopotencial($config['geopotencial']); // antes de cualquier cálculo o KML
    if ($config['agl']) {
        // -s en pies AGL: sin él se calcularían 400 niveles de 1 a 400 pies (el valor por defecto de los FL)
        if (!isset($options['s']) && !isset($options['steps'])) {
            logger(NivelLog::Error, "--agl necesita -s con alturas en pies sobre el terreno: -s 500 o -s 100,3000,100");
            exit(-1);
        }
        if ($config['fl']['min'] < 0) {
            logger(NivelLog::Error, "Con --agl, -s son pies sobre el terreno y no pueden ser negativos");
            exit(-1);
        }
        if ($config['geopotencial']) {
            logger(NivelLog::Error, "--agl y --geopotential no se pueden usar juntos: --geopotential cambia la altitud de los FL y con --agl los niveles son alturas sobre el terreno");
            exit(-1);
        }
        if ($config['altitud-minima'] >= 1) {
            logger(NivelLog::Error, "--min-altitude no está disponible todavía con --agl");
            exit(-1);
        }
        if ($config['filtros-pedidos']) {
            logger(NivelLog::Error, "Los filtros (-F) no están disponibles con --agl: sus sectores se definen por nivel de vuelo");
            exit(-1);
        }
        if (null === $config['dted']) {
            logger(NivelLog::Error, "--agl necesita el DTED de PREDICT: --dted /ruta o la variable de entorno BERTA_DTED");
            exit(-1);
        }
        try {
            dtedAGL($config['dted']);
        } catch (\InvalidArgumentException $e) {
            logger(NivelLog::Error, "No se puede usar el DTED de >{$config['dted']}<: " . $e->getMessage());
            exit(-1);
        }
        logger(NivelLog::Detalle, "DTED de >{$config['dted']}<: " . implode(", ", dted_directorios($config['dted'])));
    }
    usarNivelesAGL($config['agl']); // ídem: nombres de nivel, altura de los vértices y altitudeMode del KML
    nivelPrimero($config['nivel-primero']); // --level-first: nombres de los documentos KML

    if (!class_exists('ZipArchive')) {
        logger(NivelLog::Aviso, "La clase ZipArchive no está instalada, generación de KMZ desactivada");
        $config['disable-kmz'] = true;
    }
    // la leyenda de colores es una imagen que el KML cita: sólo se genera dentro del KMZ, porque junto a un KML
    // suelto puede no viajar con él y el KML apuntaría a un fichero que no existe
    if ($config['disable-kmz'] && $config['mode']['multiradar'] && !$config['mode']['multiradar_unica']) {
        logger(NivelLog::Detalle, "Sin KMZ (-z o sin ZipArchive) no se genera la leyenda de colores");
    }
    $timer = microtime(true);
    logger(NivelLog::Depuracion, "Leyendo información de radares de >" . $config['radar-data'] . "<");
    $infoCoral = getRadars($config['radar-data'], $parse_all = true);
    logger(NivelLog::Detalle, "Información de radares procesada (" . round(microtime(true) - $timer, 3) . "s)");
    if ($config['mode']['list']) {
        logger(NivelLog::Detalle, "Listado de radares configurados:");
        if ($config['json']) {
            print json_encode(listaSensoresJson($infoCoral), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        } elseif (!$infoCoral) {
            print "No hay radares en {$config['radar-data']}" . PHP_EOL; // un directorio vacío no es un error
        } else {
            print implode(" ", array_keys($infoCoral)) . PHP_EOL;
        }
        exit(0);
    }

    // en un proceso de -j son sus niveles, no los pedidos: sólo con -v
    logger(null === $config['trabajador'] ? NivelLog::Info : NivelLog::Detalle, "Pasos configurados (min,max,paso): ({$config['fl']['min']},{$config['fl']['max']},{$config['fl']['step']})" .
        ($config['agl'] ? " pies AGL" : " FL"));
    // comprobamos que todos los sensores solicitados existen
    if (0 == count($config['sensores'])) {
        logger(NivelLog::Error, "No se han solicitado sensores para el estudio");
        exit(-1);
    }
    foreach ($config['sensores'] as $sensor) {
        if (!isset($infoCoral[$sensor])) {
            logger(NivelLog::Error, "El sensor $sensor no está configurado en la bbdd del SASS-C");
            exit(-1);
        }
    }
    try {
        $config['filtros'] = seleccionarFiltros($config['filtros-pedidos'], $infoCoral, $config['sensores']);
    } catch (\InvalidArgumentException $e) {
        logger(NivelLog::Error, $e->getMessage());
        exit(-1);
    }
    foreach ($config['filtros'] as $sensor => $filtro) {
        logger(null === $config['trabajador'] ? NivelLog::Info : NivelLog::Detalle,
            "Filtro de {$sensor}: {$filtro['nombre']} (" . count($filtro['sectores']) . (1 == count($filtro['sectores']) ? " sector)" : " sectores)"));
    }

    if (!file_exists(directorioCache()) && !is_dir(directorioCache())) {
        logger(NivelLog::Detalle, "Creando carpeta de caché >" . directorioCache() . "<");
        @mkdir(directorioCache(), 0755, true);
    }

    $coberturas = array(); // array con las coberturas
    // salida multiradar: un directorio por conjunto de radares, RESULTADOS/MULTI/<nombres cortos>/<FL>.kml (O2)
    $directorioMulti = null;
    if ((isset($config['mode']['multiradar']) && $config['mode']['multiradar'] === true) ||
        (isset($config['mode']['multiradar_unica']) && $config['mode']['multiradar_unica'] === true)) {
        $directorioMulti = directorioMultiradar($config['sensores'], $config['path']['resultados_multi']);
    }

    $niveles = numeroNiveles($config['fl']);
    // altitud mínima: necesita un barrido y empieza sin restos de una ejecución anterior. Sólo lo decide el proceso
    // principal: con -j cada proceso puede tener un único nivel y sólo guarda las coberturas de los suyos.
    if (null === $config['trabajador'] && isset($options['palette']) && $config['altitud-minima'] < 1) {
        logger(NivelLog::Aviso, "--palette sólo afecta al mapa de altitud mínima (--min-altitude), se ignora");
    }
    if (null === $config['trabajador'] && $config['altitud-minima'] >= 1) {
        if ($niveles < 2) {
            logger(NivelLog::Aviso, "--min-altitude necesita un barrido de 2 niveles o más (-s min,max,paso), no se genera");
            $config['altitud-minima'] = 0;
        } else {
            altitudMinimaLimpiar(altitudMinimaMapas($config, $directorioMulti));
        }
    }

    // -j: el coordinador reparte los niveles entre varios procesos de este mismo programa y espera
    $procesos = ('auto' === $config['jobs']) ? trabajadoresAuto(count($config['sensores']), $niveles, $config['agl']) : min($config['jobs'], max(1, $niveles));
    if (null === $config['trabajador'] && $procesos > 1) {
        // la ruta con la que se lanzó main.php (__FILE__ resuelve los enlaces simbólicos); los procesos heredan el directorio actual
        $codigo = ejecutarEnParalelo($config, $_SERVER['SCRIPT_FILENAME'] ?? __FILE__, $procesos);
        if (0 === $codigo) {
            altitudMinimaGenerar($config, $directorioMulti); // la acumulación por niveles es secuencial: aquí, al final
            resumenSalida($config, $directorioMulti);
        }
        exit(0 === $codigo ? 0 : -1);
    }

    $progreso = new ProgresoNiveles($niveles, 1, $config['trabajador'], $config['progreso']);
    // todos los niveles o, en un proceso de -j, los que le da el coordinador; cada uno se da por terminado al pedir
    // el siguiente (el cuerpo tiene varios continue)
    foreach (nivelesAProcesar($config, $progreso) as $fl) {
        $nivelVuelo = codigoNivel($fl); // "005" o, con --agl, "AGL00500ft": directorios y fichero multiradar
        logger(NivelLog::Detalle, "Generando nivel " . KML_formato_nivel($fl));
        $progreso->trabajando($fl);
        foreach ($config['sensores'] as $sensor) {
            logger(NivelLog::Detalle, "Generando sensor {$sensor}");
            $progreso->trabajando($fl, $sensor);
            $coberturas[$sensor]['polygons'] = false;
            // la caché guarda la firma de los datos con los que se calculó (.rdb, .scr, cono, versión);
            // si no coincide con la actual, se recalcula y se sobrescribe (M3)
            $firma = firmaCacheMono($infoCoral[$sensor], $config['cone'], $config['geopotencial'], $config['agl'] ? $config['dted'] : null);
            // un fichero por sensor, nivel, cálculo del cono, convención de altura y firma: con y sin -c o
            // --geopotential (M2), o con dos definiciones del mismo sensor, conviven sin pisarse
            $cache_file = ficheroCacheMono($sensor, $fl, $config['cone'], $config['geopotencial'], $firma);
            logger(NivelLog::Depuracion, "Evaluando si leer de la caché {$cache_file}");
            if (false === $config['force']) {
                if (file_exists($cache_file)) {
                    $cache = json_decode((string) leerCache($cache_file), $assoc = true); // null si no se puede leer: se recalcula
                    if (is_array($cache) && ($cache['firma'] ?? null) === $firma && array_key_exists('poligonos', $cache)) {
                        $coberturas[$sensor]['polygons'] = $cache['poligonos'];
                        logger(NivelLog::Detalle, "Leyendo caché del fichero >{$cache_file}<");
                        if (false === $coberturas[$sensor]['polygons']) {
                            logger(NivelLog::Depuracion, "La caché no contenía datos, no hay cobertura en " . textoNivel($fl) . " para {$sensor}");
                            continue;
                        }
                    } else {
                        logger(NivelLog::Detalle, "La caché >{$cache_file}< no corresponde a los datos actuales (.rdb, .scr, cono o versión), se recalcula");
                    }
                } else {
                    logger(NivelLog::Detalle, "No había datos en la caché {$cache_file}");
                }
            } else {
                logger(NivelLog::Detalle, "Modo forzado, ignorando caché");
            }

            // como no había nada en la caché, hay que calcularlo todo
            if (false === $coberturas[$sensor]['polygons']) {
                $timer = microtime(true);
                logger(NivelLog::Depuracion, "Leyendo información del terreno de {$sensor}");
                // ¿tenemos datos del terreno cargados? vamos a cargarlos una sola vez
                if (!isset($coberturas[$sensor]['terreno'])) {
                    $coberturas[$sensor]['terreno'] = cargarDatosTerreno($infoCoral[$sensor], $config['max-range']); /*  !== -1 ? $config['max-range'] : $infoCoral[$sensor]['secondaryMaximumRange']); */
                    if ((false !== strpos($sensor, "-psr")) && (-1 == $config['max-range'])) {
                        logger(NivelLog::Detalle, "Detectado PSR, ajustando alcance");
                        // el alcance se guarda en NM, igual que en cargarDatosTerreno()
                        $coberturas[$sensor]['terreno']['range'] = (float) $infoCoral[$sensor]['primaryMaximumRange'];
                        $coberturas[$sensor]['terreno']['screening']['range'] = $coberturas[$sensor]['terreno']['range'];
                        logger(NivelLog::Detalle, "El alcance definido para el PSR es de " . $coberturas[$sensor]['terreno']['range'] .
                            "NM / " . ($coberturas[$sensor]['terreno']['range'] * BERTA_MILLA_NAUTICA_EN_METROS) . "m");
                    }
                    logger(NivelLog::Detalle, "Información del terreno procesada (" . round(microtime(true) - $timer, 3) . "s)");
                }

                $coberturas[$sensor]['polygons'] = $config['agl']
                    ? calculosNivelAGL($coberturas[$sensor]['terreno'], $fl, $config['cone'])
                    : calculosFL($coberturas[$sensor]['terreno'], $fl, $nivelVuelo, $config['cone']);

                if (-1 == $config['max-range']) {
                    logger(NivelLog::Detalle, "Guardando caché para el sensor >{$sensor}< en >{$cache_file}<");
                    crearCarpetaResultados(directorioCache() . $sensor);
                    if (!escribirCache($cache_file, (string) json_encode(array('firma' => $firma, 'poligonos' => $coberturas[$sensor]['polygons'])))) {
                        logger(NivelLog::Aviso, "No se pudo guardar la caché >{$cache_file}<, se recalculará la próxima vez");
                    }
                }
                // contornos es false cuando no existe contorno. Eso sucede cuando hemos pedido un
                // nivel de vuelo que está muy bajo.
                if (false === $coberturas[$sensor]['polygons']) {
                    logger(NivelLog::Aviso, "No se han generado contornos para el sensor >{$sensor}<");
                    continue;
                }
                // guardar el cálculo en la cache, siempre que no hayamos forzado el alcance
                // si se ha forzado el alcance, la caché está invalidada automáticamente.
            }

            // filtro de -F: después de la caché, que guarda siempre la cobertura sin filtrar. Todo lo que sigue
            // (KML monoradar, multiradar y altitud mínima) usa la cobertura recortada
            $sectores = isset($config['filtros'][$sensor]) ? sectoresEnNivel($config['filtros'][$sensor]['sectores'], $fl) : array();
            if ($sectores && tieneCobertura($coberturas[$sensor]['polygons'])) {
                $alcance = (-1 != $config['max-range']) ? $config['max-range']
                    : (float) $infoCoral[$sensor][str_ends_with($sensor, "-psr") ? 'primaryMaximumRange' : 'secondaryMaximumRange'];
                $coberturas[$sensor]['polygons'] = recortarConFiltro($coberturas[$sensor]['polygons'], $infoCoral[$sensor], $sectores,
                    alturaNivelMetros($fl), $alcance);
                logger(NivelLog::Detalle, "Aplicado el filtro {$config['filtros'][$sensor]['nombre']} a " . textoNivel($fl) . ": " . count($sectores) . " sector(es)");
            }

            // Un nivel sin cobertura no genera KML, esté por encima o por debajo del radar. Cubre también
            // cachés antiguas con [] o [[]] y una caché ilegible (json_decode devuelve null).
            if (!tieneCobertura($coberturas[$sensor]['polygons'])) {
                logger(NivelLog::Aviso, "Sin cobertura para el sensor >{$sensor}< en " . textoNivel($fl) . ", no se genera KML");
                $coberturas[$sensor]['polygons'] = false;
                continue;
            }

            // si estamos en mono cobertura, generamos ya el kml
            if (isset($config['mode']['monoradar']) && $config['mode']['monoradar']) {
                $rutas = rutasMono($config, $nivelVuelo, $sensor);
                $coberturas[$sensor]['normalized'] = KML_normalizePolygonsForKML($coberturas[$sensor]['polygons']);
                $descripcion = KML_descripcion(array(
                    "Radar" => $sensor,
                    "Nivel" => KML_formato_nivel($fl),
                    "Área" => KML_formato_km2(areaElipsoideKm2($coberturas[$sensor]['normalized'])),
                ));
                $coberturas[$sensor]['kml'] = KML_normalized2KML($coberturas[$sensor]['normalized'], 1, [$sensor], $fl,
                    modoAltitudKML(), $descripcion);

                $opciones = etiquetasOpciones($config, false, array($sensor));
                $kml = KML_generate_full_kml(
                    $coberturas[$sensor]['kml'],
                    KML_nombre_documento($sensor, textoNivel($fl), array_keys($opciones)),
                    KML_descripcion(array(
                        "Radar" => $sensor,
                        "Nivel" => KML_formato_nivel($fl),
                        "Cálculo" => "monoradar",
                        "Opciones" => $opciones ? implode(", ", $opciones) : "ninguna",
                    ))
                );
                foreach ($rutas as $val) { // por nivel, por sensor o los dos (--mono-layout)
                    crearCarpetaResultados($val);
                    KML_write($val . $sensor . "-", nombreNivel($fl), $kml, $config['disable-kmz']); // <sensor>-FL005, <sensor>-AGL00500ft
                }
                if ($config['altitud-minima'] >= 1) {
                    altitudMinimaGuardarNivel(altitudMinimaDirectoriosMono($config, $sensor)['trabajo'], altitudMinimaPrefijo(null), $fl,
                        poligonoDeAnillos($coberturas[$sensor]['polygons']));
                }
            }
            logger(NivelLog::Depuracion, "Info memory_usage(" . convertBytes(memory_get_usage(false)) . ") " .
                "Memory_peak_usage(" . convertBytes(memory_get_peak_usage(false)) . ")");
        }
        if ((isset($config['mode']['multiradar']) && $config['mode']['multiradar'] === true) ||
            (isset($config['mode']['multiradar_unica']) && $config['mode']['multiradar_unica'] === true)
        ) {
            // @param array $rutas donde se genera el archivo(ENTRADA)
            // @param string $altMode si lo queres absolute o relative(ENTRADA)
            // array($config['path']['resultados_multi'] . $nivelVuelo . DIRECTORY_SEPARATOR)
            // $altMode = "clampToGround"
            $coberturaAlMenos = null;
            $kml_multi = multicobertura(
                $coberturas,
                $fl,
                $config['mode'],
                $config['altitud-minima'],
                $coberturaAlMenos
            );
            if ($config['altitud-minima'] >= 1) {
                // con menos de 2 radares con cobertura no hay cálculo multi, pero para K = 1 la cobertura del nivel es
                // la del único radar que llega (si no, el mapa pondría esos puntos en un nivel más alto)
                if (false === $kml_multi && 1 == $config['altitud-minima']) {
                    $conCobertura = array_filter($coberturas, fn($c) => false !== $c['polygons']);
                    if (1 == count($conCobertura)) {
                        $coberturaAlMenos = poligonoDeAnillos(reset($conCobertura)['polygons']);
                    }
                }
                altitudMinimaGuardarNivel(altitudMinimaTrabajo($directorioMulti), altitudMinimaPrefijo($config['altitud-minima']),
                    $fl, $coberturaAlMenos);
            }
            if ( false === $kml_multi) {
                // multicobertura() ya ha avisado del motivo
                logger(NivelLog::Detalle, "No se han generado contornos para el nivel >" . textoNivel($fl) . "<");
                continue;
            }

            // si se ha pedido la monoradar, incluirla en el kml final
            $kml_mono = "";
            if ( isset($config['mode']['monoradar']) && $config['mode']['monoradar'] ) {
                logger(NivelLog::Detalle, "Se pidió cobertura monoradar, añadiéndola al KML global");
                // $coberturas[$sensor]['kml'] = KML_normalized2KML($coberturas[$sensor]['normalized'], 'mono', [$sensor], $fl);
                ksort($coberturas);
                foreach ($coberturas as $sensor => $datos) {
                    if (false !== $datos['polygons']) {
                        // $coberturas[$sensor]['normalized'] = KML_normalizePolygonsForKML($coberturas[$sensor]['polygons']);
                        // $coberturas[$sensor]['kml'] = KML_normalized2KML($coberturas[$sensor]['normalized'], 'mono', [$sensor], $fl);
                        $kml_mono .= $datos['kml'];
                        // $kml_mono = KML_normalized2KML($datos['normalized'], 'mono', [$sensor], $fl);
                        // $kml = KML_generate_full_kml($kml_mono, $nivelVuelo, $kml);
                    }
                }

            }
            $kml_mono = ("" === $kml_mono) ? "" : KML_create_folder('monoradar', $kml_mono);
            // leyenda de colores por grado de cobertura, sólo dentro del KMZ y sin --no-legend; con -u sólo hay la
            // unión y no hace falta
            $kml_leyenda = "";
            $adjuntos = array();
            if ($config['leyenda'] && !$config['disable-kmz'] && empty($config['mode']['multiradar_unica'])) {
                $kml_leyenda = KML_leyenda_overlay();
                $adjuntos[BERTA_LEYENDA_FICHERO] = KML_leyenda_png();
            }
            // el nombre del conjunto es el de su directorio (nombres cortos, con hash si dos conjuntos coinciden),
            // para poder asociar cada KML cargado en Google Earth con su carpeta
            $opciones = etiquetasOpciones($config, true, $config['sensores']);
            $radaresUnicos = array_values(array_unique($config['sensores']));
            sort($radaresUnicos);
            $kml_global = KML_generate_full_kml(
                $kml_leyenda . $kml_mono . $kml_multi,
                KML_nombre_documento(basename(rtrim($directorioMulti, "/\\")), textoNivel($fl), array_keys($opciones), count($radaresUnicos)),
                KML_descripcion(array(
                    "Radares" => implode(", ", $radaresUnicos),
                    "Nivel" => KML_formato_nivel($fl),
                    "Cálculo" => empty($config['mode']['multiradar_unica']) ? "multiradar" : "multiradar, sólo cobertura única",
                    "Opciones" => $opciones ? implode(", ", $opciones) : "ninguna",
                ))
            );
            KML_write($directorioMulti, $nivelVuelo, $kml_global, $config['disable-kmz'], $adjuntos);
        }
    }
    if (null === $config['trabajador']) {
        altitudMinimaGenerar($config, $directorioMulti);
    }
    $progreso->resumen();
    if (null === $config['trabajador']) {
        resumenSalida($config, $directorioMulti);
    }
    exit(0);
}

/**
 * Directorios de un fichero monoradar según --mono-layout: MONO/<nivel>/ ('por_nivel'), MONO/<sensor>/
 * ('por_sensor') o los dos. Con los dos, el mismo fichero se escribe dos veces.
 *
 * @return array<string, string>
 */
function rutasMono(array $config, string $nivelVuelo, string $sensor): array
{
    $rutas = array();
    if ('sensor' !== $config['mono-layout']) {
        $rutas['por_nivel'] = $config['path']['resultados_mono'] . $nivelVuelo . DIRECTORY_SEPARATOR;
    }
    if ('level' !== $config['mono-layout']) {
        $rutas['por_sensor'] = $config['path']['resultados_mono'] . $sensor . DIRECTORY_SEPARATOR;
    }
    return $rutas;
}

/**
 * Dónde quedan los resultados de la ejecución, como última línea (NivelLog::Detalle, con -v). Sólo en el proceso
 * principal: con -j, los procesos no la escriben.
 */
function resumenSalida(array $config, ?string $directorioMulti): void
{
    $partes = array();
    if (!empty($config['mode']['monoradar'])) {
        $partes[] = "monoradar en {$config['path']['resultados_mono']}";
    }
    if (null !== $directorioMulti) {
        $partes[] = "multiradar en {$directorioMulti}";
    }
    if ($partes) {
        logger(NivelLog::Detalle, "Resultados: " . implode("; ", $partes));
    }
}

function calculosFL(array $radar, float $fl, string $nivelVuelo, bool $calculoCono = false)
{

    $hA = $radar['screening']['towerHeight'] + $radar['screening']['terrainHeight'];
    $flm = alturaNivelMetros($fl); // fl en metros (geopotencial con --geopotential)
    logger(NivelLog::Depuracion, "Altitud del radar: " . round($hA) . "m Altitud de vuelo: " . round($flm) . "m / FL" . $nivelVuelo);
    // DISTINCIÓN DE CASOS 
    if ($flm >= $hA) { // CASO A (nivel de vuelo por encima de la posición del radar)
        // inicio para calculo por encima con método vectorial
        // se devuelve para cada azimut, la distancia más lejana
        logger(NivelLog::Depuracion, "calculosFLencimaRadar2");
        $polygons = calculosFLencimaRadar2($radar, $flm);
        // sin ningún anillo de al menos 3 puntos no hay cobertura (p. ej. alcance que no llega al nivel):
        // se devuelve false antes de restar el cono
        if (!tieneCobertura($polygons)) {
            logger(NivelLog::Detalle, "No existe cobertura para el sensor {$radar['radar']} a FL{$nivelVuelo}");
            return false;
        }

        if ($calculoCono) {
            $radioConom = ($flm - $hA) * tan(deg2rad($radar['coneOfSilence']));
            $radioCono = $radioConom / BERTA_MILLA_NAUTICA_EN_METROS; // convertimos metros en millas
            logger(NivelLog::Detalle, "Radio del cono: " . round($radioCono, 2) . "NM / " . round($radioConom, 2) . "m");

            $polygonCono = calculaCoordenadasCono($radar, $radioCono);
            $mr_polygon_exterior = MR\Polygon::create()->fillFromArray($polygons);
            $mr_polygon_cono = MR\Polygon::create()->fillFromArray($polygonCono);
            $mr_polygon_result = MR\Algorithm::difference($mr_polygon_exterior, $mr_polygon_cono); 
            $polygons = $mr_polygon_result->getArray();
        }

    } else { // CASO B (nivel de vuelo por debajo de la posición del radar)

        if ($calculoCono) {
            logger(NivelLog::Detalle, "No se calcula cono para niveles de vuelo por debajo de la ubicación del radar");
        }

        logger(NivelLog::Depuracion, "calculosFLdebajoRadar2");
        $polygons = calculosFLdebajoRadar2($radar, $flm);
    }

    // Igual por encima que por debajo del radar: sin anillos con área no hay cobertura y se devuelve
    // false (también si el cono lo ha eliminado todo). Un nivel sin cobertura no genera KML.
    if (!tieneCobertura($polygons)) {
        logger(NivelLog::Detalle, "No existe cobertura para el sensor {$radar['radar']} a FL{$nivelVuelo}");
        return false;
    }

    return $polygons;
}
