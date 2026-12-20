<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';
use Ifsnop\MartinezRueda as MR;

/**
 * Filtros de cobertura (-F): sectores de rho, theta y nivel de vuelo que se quitan de la cobertura de un radar.
 *
 * Un filtro es un fichero <sensor>.filter o <sensor>.filter-<nombre> en el directorio del .rdb del sensor. Un sensor
 * puede tener varios y en cada ejecución se usa uno como mucho. El formato y lo que necesita otro programa
 * (berta-web) para crearlos, validarlos y usarlos está en docs/filters.md.
 *
 * El recorte se hace sobre los polígonos de la cobertura monoradar ya calculada, después de leer o escribir su
 * caché: la caché guarda siempre la cobertura sin filtrar y vale para cualquier filtro. Lo que se calcula a partir
 * de esa cobertura (KMZ monoradar, multiradar y altitud mínima) sale ya recortado.
 */

/** Campos de una línea de un filtro, en orden. */
const BERTA_FILTRO_CAMPOS = array('rho_ini', 'rho_fin', 'theta_ini', 'theta_fin', 'fl_ini', 'fl_fin');
/**
 * Paso de los arcos de un sector (grados), como el de una cobertura de 720 acimuts: a 250 NM, la cuerda se separa 4 m
 * del arco. El coste del recorte es proporcional a los vértices (unos 55 ms por radar y nivel con 3 sectores; 95 ms
 * con 0,25°) y casi todo es de la librería de polígonos.
 */
const BERTA_FILTRO_PASO_ARCO = 0.5;
/** Paso de los lados radiales de un sector (NM sobre el suelo): la cuerda se separa 1,5 m de la geodésica. */
const BERTA_FILTRO_PASO_RADIAL_NM = 5.0;

/** Sensor al que pertenece un filtro según el nombre de su fichero, o null si no es un nombre de filtro válido. */
function sensorDeFiltro(string $nombre): ?string
{
    return preg_match('#^([^/\\\\\s]+)\.filter(-[A-Za-z0-9_-]+)?$#D', $nombre, $m) ? $m[1] : null;
}

/**
 * Filtros que hay para cada sensor, en el directorio de su .rdb y ordenados por nombre. Los de un primario llevan su
 * propio nombre (<nombre>-psr.filter): los del secundario no le afectan.
 *
 * @param array $radares sensores de getRadars()
 * @return array<string, array<string, string>> sensor => [nombre del filtro => ruta]
 */
function filtrosDisponibles(array $radares): array
{
    $porDirectorio = array(); // directorio => sensor => [nombre => ruta]; muchos .rdb comparten directorio
    $filtros = array();
    foreach ($radares as $sensor => $radar) {
        $directorio = dirname((string) $radar['fichero_rdb']);
        if (!isset($porDirectorio[$directorio])) {
            $porDirectorio[$directorio] = array();
            foreach (@scandir($directorio) ?: array() as $nombre) {
                $de = sensorDeFiltro($nombre);
                $ruta = $directorio . DIRECTORY_SEPARATOR . $nombre;
                if (null !== $de && is_file($ruta)) {
                    $porDirectorio[$directorio][$de][$nombre] = $ruta;
                }
            }
        }
        $filtros[$sensor] = $porDirectorio[$directorio][$sensor] ?? array();
    }
    return $filtros;
}

/**
 * Lee y comprueba un filtro: un sector por línea con los seis valores de BERTA_FILTRO_CAMPOS separados por comas;
 * "#" empieza un comentario y las líneas vacías se ignoran. El mensaje de error no repite el texto de la línea:
 * puede no ser UTF-8 y acabar en el JSON de -l.
 *
 * @return list<array{rho_ini: float, rho_fin: float, theta_ini: float, theta_fin: float, fl_ini: int, fl_fin: int}>
 * @throws \InvalidArgumentException con el motivo y, si procede, la línea (empezando en 1)
 */
function leerFiltro(string $ruta): array
{
    $contenido = @file_get_contents($ruta);
    if (false === $contenido) {
        throw new \InvalidArgumentException("no se puede leer");
    }
    if (str_starts_with($contenido, "\xEF\xBB\xBF")) { // marca UTF-8 de algunos editores
        $contenido = substr($contenido, 3);
    }
    $sectores = array();
    foreach (preg_split('/\r\n|\n|\r/', $contenido) as $i => $linea) {
        $linea = trim(explode('#', $linea, 2)[0]);
        if ("" === $linea) {
            continue;
        }
        $error = fn(string $motivo) => new \InvalidArgumentException("línea " . ($i + 1) . ": {$motivo}");
        $valores = array_map('trim', explode(',', $linea));
        if (count(BERTA_FILTRO_CAMPOS) !== count($valores)) {
            throw $error("se esperaban 6 valores separados por comas (" . implode(", ", BERTA_FILTRO_CAMPOS) . ") y hay " . count($valores));
        }
        $s = array();
        foreach (BERTA_FILTRO_CAMPOS as $c => $campo) {
            $nivel = str_starts_with($campo, 'fl_');
            if (1 !== preg_match($nivel ? '/^\d{1,6}$/D' : '/^\d{1,6}(\.\d{1,9})?$/D', $valores[$c])) {
                throw $error("{$campo} debe ser un número " . ($nivel ? "entero" : "con punto decimal") . ", 0 o mayor");
            }
            $s[$campo] = $nivel ? (int) $valores[$c] : (float) $valores[$c];
        }
        if ($s['rho_ini'] >= $s['rho_fin']) {
            throw $error("rho_ini ({$s['rho_ini']}) debe ser menor que rho_fin ({$s['rho_fin']})");
        }
        if ($s['theta_ini'] > 360.0 || $s['theta_fin'] > 360.0) {
            throw $error("theta_ini y theta_fin van de 0 a 360 grados");
        }
        $vuelta = (0.0 === $s['theta_ini'] && 360.0 === $s['theta_fin']);
        if (!$vuelta && fmod($s['theta_ini'], 360.0) === fmod($s['theta_fin'], 360.0)) {
            throw $error("theta_ini y theta_fin son el mismo acimut; la vuelta completa es 0, 360");
        }
        if ($s['fl_ini'] > $s['fl_fin']) {
            throw $error("fl_ini ({$s['fl_ini']}) no puede ser mayor que fl_fin ({$s['fl_fin']})");
        }
        $sectores[] = $s;
    }
    if (!$sectores) {
        throw new \InvalidArgumentException("no tiene ningún sector");
    }
    return $sectores;
}

/**
 * Filtros de un sensor para -l --json. Uno que no se puede usar sale con su motivo en 'error' y sin sectores.
 *
 * @param array<string, string> $filtros nombre => ruta, de filtrosDisponibles()
 * @return list<array{nombre: string, error: ?string, sectores: list<array<string, float|int>>}>
 */
function listaFiltrosJson(array $filtros): array
{
    $lista = array();
    foreach ($filtros as $nombre => $ruta) {
        $error = null;
        $sectores = array();
        try {
            foreach (leerFiltro($ruta) as $s) {
                $sectores[] = array('rho_ini_nm' => $s['rho_ini'], 'rho_fin_nm' => $s['rho_fin'], 'theta_ini' => $s['theta_ini'],
                    'theta_fin' => $s['theta_fin'], 'fl_ini' => $s['fl_ini'], 'fl_fin' => $s['fl_fin']);
            }
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
        $lista[] = array('nombre' => (string) $nombre, 'error' => $error, 'sectores' => $sectores);
    }
    return $lista;
}

/**
 * Filtros pedidos con -F, leídos y comprobados: como mucho uno por sensor, y sólo de sensores de -r.
 *
 * @param string[] $nombres nombres de fichero, sin ruta
 * @param array $radares sensores de getRadars()
 * @param string[] $sensores sensores del cálculo
 * @return array<string, array{nombre: string, sectores: array}> sensor => filtro
 * @throws \InvalidArgumentException con el motivo
 */
function seleccionarFiltros(array $nombres, array $radares, array $sensores): array
{
    $disponibles = filtrosDisponibles(array_intersect_key($radares, array_flip($sensores)));
    $filtros = array();
    foreach ($nombres as $nombre) {
        $sensor = sensorDeFiltro($nombre);
        if (null === $sensor) {
            throw new \InvalidArgumentException("Filtro >{$nombre}<: se espera el nombre del fichero, sin ruta (<sensor>.filter o <sensor>.filter-<nombre>)");
        }
        if (!isset($disponibles[$sensor])) {
            throw new \InvalidArgumentException("El filtro {$nombre} es del sensor {$sensor}, que no está entre los del cálculo (-r)");
        }
        if (!isset($disponibles[$sensor][$nombre])) {
            throw new \InvalidArgumentException("No existe el filtro {$nombre} junto al .rdb de {$sensor}; filtros disponibles: " .
                (implode(", ", array_keys($disponibles[$sensor])) ?: "ninguno"));
        }
        if (isset($filtros[$sensor])) {
            throw new \InvalidArgumentException("Sólo se puede usar un filtro por sensor, y hay dos de {$sensor}: {$filtros[$sensor]['nombre']} y {$nombre}");
        }
        try {
            $filtros[$sensor] = array('nombre' => $nombre, 'sectores' => leerFiltro($disponibles[$sensor][$nombre]));
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("Filtro {$disponibles[$sensor][$nombre]}: " . $e->getMessage());
        }
    }
    return $filtros;
}

/** Sectores de un filtro que afectan a un nivel de vuelo (los dos extremos incluidos). */
function sectoresEnNivel(array $sectores, int $fl): array
{
    return array_values(array_filter($sectores, fn(array $s): bool => $fl >= $s['fl_ini'] && $fl <= $s['fl_fin']));
}

/**
 * Quita de una cobertura monoradar los sectores dados. Las distancias rho son oblicuas, como el alcance: a cada nivel
 * y acimut se pasan a distancia sobre el suelo con la misma geometría que el alcance (calculaAnguloMaximaCobertura()).
 *
 * Cada sector es un polígono sobre el elipsoide. Los cortes de todos los sectores (rho y theta) son vértices de todos
 * ellos: así dos sectores contiguos comparten exactamente el borde. Sin eso quedan entre los dos anillos de unos 10 cm
 * de ancho, porque cada uno aproxima el mismo borde con cuerdas distintas. Por lo mismo, un sector que llega al alcance
 * se alarga un 10 %, para que su borde no caiga justo sobre el de la cobertura.
 *
 * @param array $polygons anillos [[lat, lon], ...] de calculosFL()
 * @param array $radar datos del sensor de getRadars()
 * @param array $sectores sectores que afectan al nivel (sectoresEnNivel())
 * @param float $flm altitud del nivel (m)
 * @param float $alcance alcance oblicuo del cálculo (NM)
 * @return array|false anillos que quedan, o false si no queda cobertura
 */
function recortarConFiltro(array $polygons, array $radar, array $sectores, float $flm, float $alcance): array|false
{
    $cabecera = cabeceraScreening($radar['screening']);
    // acimut en [0, 360) con los decimales del fichero: 30.1 + 360 vuelve a ser exactamente 30.1
    $acimut = fn(float $theta): float => round(fmod($theta, 360.0), 9);
    $suelo = function (float $rho, float $theta) use ($cabecera, $radar, $flm): float { // NM oblicuas => NM sobre el suelo
        $Rk = $cabecera['k-factor'] * radioDireccionalWGS84($radar['lat_rad'], deg2rad($theta));
        return calculaAnguloMaximaCobertura(array('screening' => $cabecera + array('range' => $rho), 'range' => $rho), $flm, $Rk) * $Rk / BERTA_MILLA_NAUTICA_EN_METROS;
    };
    $punto = fn(float $nm, float $theta): array => ($nm <= 0.0) ? array(rad2deg($radar['lat_rad']), rad2deg($radar['lon_rad']))
        : destino($radar['lat_rad'], $radar['lon_rad'], $nm * BERTA_MILLA_NAUTICA_EN_METROS, deg2rad($theta));

    $activos = array();
    $cortesRho = array();
    $cortesTheta = array();
    foreach ($sectores as $s) {
        $rhoFin = ($s['rho_fin'] >= $alcance) ? 1.1 * $alcance : $s['rho_fin'];
        if ($s['rho_ini'] >= $alcance || $suelo($rhoFin, 0.0) <= 0.0) {
            continue; // más allá del alcance, o el sector entero queda por debajo del nivel (rho menor que la diferencia de altitud)
        }
        $t0 = fmod($s['theta_ini'], 360.0);
        $t1 = ($s['theta_fin'] > $t0) ? $s['theta_fin'] : $s['theta_fin'] + 360.0; // cruza el norte
        $activos[] = array($s['rho_ini'], $rhoFin, $t0, $t1);
        array_push($cortesRho, $s['rho_ini'], $rhoFin);
        array_push($cortesTheta, $t0, $acimut($t1));
    }
    if (!$activos) {
        return $polygons;
    }

    $zonas = array();
    foreach ($activos as [$rho0, $rho1, $t0, $t1]) {
        $angulos = array($t0, $t1);
        foreach ($cortesTheta as $c) {
            array_push($angulos, $c, $c + 360.0);
        }
        for ($i = (int) ceil($t0 / BERTA_FILTRO_PASO_ARCO); $i * BERTA_FILTRO_PASO_ARCO < $t1; $i++) {
            $angulos[] = $i * BERTA_FILTRO_PASO_ARCO;
        }
        $angulos = array_values(array_unique(array_filter($angulos, fn(float $t): bool => $t >= $t0 && $t <= $t1), SORT_REGULAR));
        sort($angulos);
        $arco = fn(float $rho): array => array_map(fn(float $t): array => $punto($suelo($rho, $acimut($t)), $acimut($t)), $angulos);
        // puntos interiores de un lado radial, de dentro a fuera
        $lado = function (float $t) use ($suelo, $punto, $acimut, $cortesRho, $rho0, $rho1): array {
            $t = $acimut($t);
            [$d0, $d1] = array($suelo($rho0, $t), $suelo($rho1, $t));
            $distancias = array_map(fn(float $rho): float => $suelo($rho, $t), $cortesRho);
            for ($i = 1; $i * BERTA_FILTRO_PASO_RADIAL_NM < $d1; $i++) {
                $distancias[] = $i * BERTA_FILTRO_PASO_RADIAL_NM;
            }
            $distancias = array_values(array_unique(array_filter($distancias, fn(float $d): bool => $d > $d0 && $d < $d1), SORT_REGULAR));
            sort($distancias);
            return array_map(fn(float $d): array => $punto($d, $t), $distancias);
        };
        $desdeRadar = ($suelo($rho0, $t0) <= 0.0);
        if ($t1 - $t0 >= 360.0) { // vuelta completa: un círculo o una corona, sin lados radiales
            $anillos = array(array_slice($arco($rho1), 0, -1));
            if (!$desdeRadar) {
                $anillos[] = array_slice($arco($rho0), 0, -1);
            }
        } else {
            $anillos = array(array_merge(
                $arco($rho1),
                array_reverse($lado($t1)),
                $desdeRadar ? array($punto(0.0, 0.0)) : array_reverse($arco($rho0)),
                $lado($t0)
            ));
        }
        $zonas[] = MR\Polygon::create()->fillFromArray($anillos);
    }
    $resto = MR\Algorithm::difference(MR\Polygon::create()->fillFromArray($polygons), MR\Algorithm::unionMany($zonas))->getArray();
    return tieneCobertura($resto) ? $resto : false;
}
