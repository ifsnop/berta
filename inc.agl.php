<?php
declare(strict_types=1);

use Ifsnop\Dted\GridRegistration;
use Ifsnop\Dted\TileSet;

/*
 * Cobertura AGL (altura sobre el terreno) a partir del screening y del DTED de PREDICT.
 *
 * El screening da, en cada acimut, la altura mínima visible V(c) en función del ángulo central c: el perfil de
 * PREDICT con la sombra del terreno ya aplicada (SRS-ALG-LOS 3.4.7). Un blanco a h metros sobre el terreno T(c)
 * se ve si T(c) + h >= V(c), es decir, si la holgura g(c) = V(c) − T(c) no pasa de h. En los tramos visibles V es
 * el propio terreno (g = 0, cubiertos para cualquier h >= 0); en los de sombra V es la línea de visión desde la
 * cresta que la produce y hace falta el terreno de debajo, que se lee del DTED.
 *
 * El terreno es el de PREDICT, comprobado frente a sus screenings (tests/measurements/dted_vs_screening.php):
 * DTED2 > DTED1 > DTED0 > geoide (0 m), leído con GridRegistration::Area (cada poste medio poste al sur y al este
 * de su posición nominal), en los cruces del radial con las líneas nominales de la malla y lineal entre ellos
 * (3.4.3.1). V se toma sobre la cuerda de cada segmento del perfil en el plano de la esfera del acimut, igual que
 * calcula_cruces(): en una sombra de 20 km la cuerda y la interpolación lineal en altura difieren unos 6 m.
 *
 * El perfil de terreno no depende del nivel: se calcula una vez por radar (perfil_agl()) y cada nivel sólo
 * compara (intervalos_agl()). El alcance oblicuo y el cono de silencio se comprueban en cada punto con la
 * altitud del blanco, T + h, que cambia a lo largo del radial.
 */

// Versión del cálculo AGL: forma parte de la firma de la caché monoradar con --agl (firmaCacheMono()).
// Incrementarla cuando cambie el resultado de intervalos_agl() invalida las cachés AGL, y sólo ésas.
const BERTA_VERSION_AGL = 1;

// Paso de los puntos calculados con destino() a lo largo de cada radial; entre ellos lat/lon se interpolan
// linealmente (en 1 km la geodésica se separa de esa recta menos de 2 cm).
const BERTA_AGL_TRAMO_GEODESICA_M = 1000.0;

// Puntos por bloque del perfil AGL. De cada bloque se guarda la holgura mínima: un nivel sólo recorre los bloques
// que pueden tener cobertura (en las sombras lejanas, casi ninguno).
const BERTA_AGL_BLOQUE = 256;

/**
 * Directorios DTED con la organización de PREDICT bajo una raíz: level{N}/srtm.dt{N}/dted para N = 2, 1, 0 (los
 * que existan). Si no hay ninguno, la propia raíz.
 *
 * @return list<string>
 */
function dted_directorios(string $raiz): array
{
    $dirs = array();
    foreach ([2, 1, 0] as $nivel) {
        $d = rtrim($raiz, '/') . "/level{$nivel}/srtm.dt{$nivel}/dted";
        if (is_dir($d)) {
            $dirs[] = $d;
        }
    }
    return $dirs ?: array($raiz);
}

/**
 * Terreno con la lectura de PREDICT: DTED2 > DTED1 > DTED0, cada poste medio poste al sur y al este.
 * Hasta 24 hojas abiertas (unos 620 MB con DTED2): ver perfil_agl().
 */
function dted_predict(string $raiz): TileSet
{
    return new TileSet(dted_directorios($raiz), [2, 1, 0], maxOpenTiles: 24, registration: GridRegistration::Area);
}

/**
 * Separación en longitud de las líneas de postes DTED2 a una latitud (grados): MIL-PRF-89020B, tabla 3.
 */
function dted2_paso_longitud(float $lat): float
{
    $a = abs($lat);
    $seg = $a < 50 ? 1 : ($a < 70 ? 2 : ($a < 75 ? 3 : ($a < 80 ? 4 : 6)));
    return $seg / 3600.0;
}

/**
 * Perfil de terreno de cada acimut para AGL, independiente del nivel. Se guarda en una caché estática por radar.
 *
 * Los puntos son los nodos del screening (sin el muro final) y los cruces del radial con las líneas nominales
 * de postes DTED2, en orden de distancia, hasta el último nodo (la extensión hasta el alcance). En cada punto:
 *   d: distancia sobre el suelo (m), ángulo central · Rk
 *   t: terreno (m, EGM96), DTED; 0 m donde no hay DTED (el geoide de PREDICT)
 *   g: holgura V − t (m), con V la altura mínima visible sobre la cuerda del segmento del perfil
 * Cada lista va empaquetada en float32 (pack('g*')) para que un radar de 720 acimuts y 250 NM, con unos
 * 17 millones de puntos, quepa en unos 200 MB. 'gmin' es la holgura mínima de cada bloque de BERTA_AGL_BLOQUE
 * puntos.
 *
 * @return array [acimut => ['Rk' => float, 'n' => int, 'd' => string, 't' => string, 'g' => string, 'gmin' => string]]
 */
function perfil_agl(array &$radar, TileSet $dted): array
{
    static $cache = array();
    $clave = $radar['radar'] . '|' . ($radar['screening_file'] ?? '') . '|' . spl_object_id($dted);
    if (isset($cache[$clave])) {
        return $cache[$clave];
    }

    $perfil = perfil_cartesiano($radar);
    $total = count($perfil);
    $resultado = array();
    $timer = microtime(true);
    $avisos = defined('BERTA_PROGRESO_SEGUNDOS') ? BERTA_PROGRESO_SEGUNDOS : 5.0;
    $ultimoAviso = $timer;
    $puntosTotal = 0;
    logger(NivelLog::Info, "Leyendo el terreno DTED bajo los {$total} radiales de {$radar['radar']} (una vez por radar y proceso)");
    // radial a radial y en orden de acimut: radiales vecinos pasan por las mismas hojas, y un radial pasa por unas
    // 8 a 15 entre los tres niveles, así que con 24 hojas abiertas casi ninguna se vuelve a abrir. Pedir el DTED
    // de sectores de 90 radiales de una vez no es más rápido; con 12 hojas, cualquier orden tarda el doble.
    foreach ($perfil as $azimut => $p) {
        $puntos = agl_puntos_radial($radar, $p, deg2rad($azimut * 360.0 / $total));
        $resultado[$azimut] = agl_holguras($p, $puntos, array_values($dted->elevations($puntos['lat'], $puntos['lon'])));
        $puntosTotal += $resultado[$azimut]['n'];
        if (microtime(true) - $ultimoAviso >= $avisos) {
            $ultimoAviso = microtime(true);
            logger(NivelLog::Info, "Terreno DTED de {$radar['radar']}: " . ($azimut + 1) . "/{$total} radiales, " . round($ultimoAviso - $timer) . "s");
        }
    }
    logger(NivelLog::Info, "Terreno DTED de {$radar['radar']}: " . round($puntosTotal / 1e6, 1) . " millones de puntos (" .
        round(microtime(true) - $timer, 1) . "s)");
    return $cache[$clave] = $resultado;
}

/**
 * Puntos de un radial para perfil_agl(): los cruces con las líneas nominales de postes DTED2 y los nodos del
 * screening (sin el muro final), en orden de distancia.
 *
 * @param array $p     perfil de un acimut, de perfil_cartesiano()
 * @param float $az    acimut (rad)
 * @return array ['d' => [m], 'lat' => [°], 'lon' => [°], 'nodos' => [índices en $p de los nodos utilizables]]
 */
function agl_puntos_radial(array $radar, array $p, float $az): array
{
    $Rk = $p['Rk'];
    $n = count($p['ang']);
    // nodos utilizables: ángulo estrictamente creciente (el muro final repite el último ángulo)
    $nodos = array(0);
    for ($k = 1; $k < $n; $k++) {
        if ($p['ang'][$k] > $p['ang'][$nodos[count($nodos) - 1]]) {
            $nodos[] = $k;
        }
    }
    $dFin = $p['ang'][$nodos[count($nodos) - 1]] * $Rk;

    // geodésica del radial cada BERTA_AGL_TRAMO_GEODESICA_M metros
    $piezas = max(1, (int) ceil($dFin / BERTA_AGL_TRAMO_GEODESICA_M));
    $gd = array(); $glat = array(); $glon = array();
    for ($i = 0; $i <= $piezas; $i++) {
        $d = min($dFin, $i * BERTA_AGL_TRAMO_GEODESICA_M);
        [$la, $lo] = ($d > 0.0) ? destino($radar['lat_rad'], $radar['lon_rad'], $d, $az)
            : [rad2deg($radar['lat_rad']), rad2deg($radar['lon_rad'])];
        $gd[] = $d; $glat[] = $la; $glon[] = $lo;
    }

    // cruces con las líneas de postes, pieza a pieza, y los nodos, todos en orden de distancia
    $pd = array(); $plat = array(); $plon = array();
    $nodoSig = 0; $numNodos = count($nodos);
    for ($i = 0; $i < $piezas; $i++) {
        $d0 = $gd[$i]; $d1 = $gd[$i + 1];
        if ($d1 <= $d0) continue;
        $la0 = $glat[$i]; $la1 = $glat[$i + 1]; $lo0 = $glon[$i]; $lo1 = $glon[$i + 1];
        $ts = array();
        foreach ([[$la0, $la1, 1 / 3600.0], [$lo0, $lo1, dted2_paso_longitud(0.5 * ($la0 + $la1))]] as [$v0, $v1, $paso]) {
            if ($v1 == $v0) continue;
            $kIni = (int) ceil(min($v0, $v1) / $paso);
            $kFin = (int) floor(max($v0, $v1) / $paso);
            for ($kk = $kIni; $kk <= $kFin; $kk++) {
                $t = ($kk * $paso - $v0) / ($v1 - $v0);
                if ($t > 0.0 && $t <= 1.0) $ts[] = $t;
            }
        }
        // nodos de esta pieza (d0, d1]; el primero (el radar, d = 0) entra con la primera pieza
        while ($nodoSig < $numNodos) {
            $dn = $p['ang'][$nodos[$nodoSig]] * $Rk;
            if ($dn > $d1 && $i < $piezas - 1) break;
            $ts[] = ($dn - $d0) / ($d1 - $d0);
            $nodoSig++;
        }
        sort($ts);
        foreach ($ts as $t) {
            $pd[] = $d0 + $t * ($d1 - $d0);
            $plat[] = $la0 + $t * ($la1 - $la0);
            $plon[] = $lo0 + $t * ($lo1 - $lo0);
        }
    }
    return array('d' => $pd, 'lat' => $plat, 'lon' => $plon, 'nodos' => $nodos);
}

/**
 * Terreno y holgura V − t de los puntos de un radial, empaquetados para perfil_agl().
 *
 * @param array $p       perfil de un acimut, de perfil_cartesiano()
 * @param array $puntos  de agl_puntos_radial()
 * @param array $alturas DTED en cada punto, en el mismo orden (null donde no hay)
 */
function agl_holguras(array $p, array $puntos, array $alturas): array
{
    $Rk = $p['Rk'];
    $nodos = $puntos['nodos'];
    $numNodos = count($nodos);
    $pd = $puntos['d'];
    $numPuntos = count($pd);
    // V sobre la cuerda del segmento de perfil que contiene cada punto
    $t = array(); $g = array();
    $seg = 0; // segmento nodos[seg] -> nodos[seg + 1]
    for ($i = 0; $i < $numPuntos; $i++) {
        $c = $pd[$i] / $Rk;
        while ($seg < $numNodos - 2 && $p['ang'][$nodos[$seg + 1]] < $c) $seg++;
        $k1 = $nodos[$seg]; $k2 = $nodos[min($seg + 1, $numNodos - 1)];
        $x1 = $p['x'][$k1]; $y1 = $p['y'][$k1];
        $ex = $p['x'][$k2] - $x1; $ey = $p['y'][$k2] - $y1;
        $den = sin($c) * $ey - cos($c) * $ex;
        $r = (0.0 != $den) ? ($x1 * $ey - $y1 * $ex) / $den : sqrt($p['r2'][$k1]);
        $ti = $alturas[$i] ?? 0.0;
        $t[] = $ti;
        $g[] = $r - $Rk - $ti;
    }
    $gmin = array();
    foreach (array_chunk($g, BERTA_AGL_BLOQUE) as $bloque) {
        $gmin[] = min($bloque);
    }
    return array('Rk' => $Rk, 'n' => $numPuntos, 'd' => pack('g*', ...$pd), 't' => pack('g*', ...$t),
        'g' => pack('g*', ...$g), 'gmin' => pack('g*', ...$gmin));
}

/**
 * Intervalos con cobertura de cada acimut a $hm metros sobre el terreno.
 *
 * Un punto del perfil tiene cobertura si se cumplen las tres condiciones (todas en metros, cubierto si >= 0):
 *   - visibilidad: h − g (el blanco, a t + h, está por encima de la altura mínima visible)
 *   - alcance: alcance máximo − distancia oblicua del radar al blanco (SRS-ALG-LOS 3.2.2, 3.6.5)
 *   - cono (si $cono y el blanco está por encima de la antena): distancia sobre el suelo − radio del cono a la
 *     altitud del blanco, (t + h − altura de la antena) · tan(cono), como calculosFL() para los niveles de vuelo
 * Entre dos puntos se interpola linealmente el mínimo de las tres: el borde queda a menos de un paso de malla
 * (unos 30 m) de su posición exacta. En un bloque cuya holgura mínima pasa de h ningún punto tiene cobertura y
 * sólo se evalúan el primero y el último, que bastan para situar los bordes con los bloques vecinos.
 *
 * @return array [j => [[inicio_nm, fin_nm], ...]], el formato de intervalos_desde_cruces()
 */
function intervalos_agl(array &$radar, float $hm, TileSet $dted, bool $cono = false): array
{
    $perfil = perfil_agl($radar, $dted);
    $hA = $radar['screening']['towerHeight'] + $radar['screening']['terrainHeight'];
    $alcance = $radar['range'] * BERTA_MILLA_NAUTICA_EN_METROS;
    $tanCono = $cono ? tan(deg2rad($radar['coneOfSilence'])) : 0.0;

    $intervalos = array();
    foreach (array_values($perfil) as $j => $p) {
        $Rk = $p['Rk'];
        $a = $Rk + $hA;
        $n = $p['n'];
        $gmin = unpack('g*', $p['gmin']);
        $iv = array();
        $inicio = null; $dPrev = 0.0; $fPrev = 0.0; $primero = true;
        foreach ($gmin as $b1 => $gm) {
            $o = ($b1 - 1) * BERTA_AGL_BLOQUE;
            $m = min(BERTA_AGL_BLOQUE, $n - $o);
            if ($gm > $hm) {
                // ningún punto del bloque tiene cobertura: basta con el primero y el último
                $sel = ($m > 1) ? [0, $m - 1] : [0];
                $d = $t = $g = array();
                foreach ($sel as $q => $k) {
                    $d[$q + 1] = unpack('g', $p['d'], 4 * ($o + $k))[1];
                    $t[$q + 1] = unpack('g', $p['t'], 4 * ($o + $k))[1];
                    $g[$q + 1] = unpack('g', $p['g'], 4 * ($o + $k))[1];
                }
            } else {
                $d = unpack("g{$m}", $p['d'], 4 * $o); $t = unpack("g{$m}", $p['t'], 4 * $o); $g = unpack("g{$m}", $p['g'], 4 * $o);
            }
            foreach ($d as $i => $di) {
                $alt = $t[$i] + $hm;
                $b = $Rk + $alt;
                $f = $hm - $g[$i];
                $oblicua = sqrt(max(0.0, $a * $a + $b * $b - 2 * $a * $b * cos($di / $Rk)));
                $f = min($f, $alcance - $oblicua);
                if ($cono && $alt > $hA) {
                    $f = min($f, $di - ($alt - $hA) * $tanCono);
                }
                if ($primero) {
                    if ($f >= 0) $inicio = $di;
                    $primero = false;
                } elseif (($f >= 0) !== ($fPrev >= 0)) {
                    $corte = $dPrev + ($di - $dPrev) * $fPrev / ($fPrev - $f);
                    if ($f >= 0) {
                        $inicio = $corte;
                    } else {
                        if ($corte > $inicio) $iv[] = [$inicio / BERTA_MILLA_NAUTICA_EN_METROS, $corte / BERTA_MILLA_NAUTICA_EN_METROS];
                        $inicio = null;
                    }
                }
                $dPrev = $di; $fPrev = $f;
            }
        }
        if (null !== $inicio && $dPrev > $inicio) {
            $iv[] = [$inicio / BERTA_MILLA_NAUTICA_EN_METROS, $dPrev / BERTA_MILLA_NAUTICA_EN_METROS];
        }
        $intervalos[$j] = $iv;
    }
    return $intervalos;
}

/**
 * Cobertura a $hm metros sobre el terreno: anillos [[lat, lon], ...], vacía si no hay cobertura.
 */
function calculosAGL(array &$radar, float $hm, TileSet $dted, bool $cono = false): array
{
    return poligonos_desde_intervalos($radar, intervalos_agl($radar, $hm, $dted, $cono));
}

/**
 * Terreno de PREDICT para todo el proceso (--agl): con $raiz lo abre (una vez, al leer las opciones); sin
 * argumento devuelve el abierto. Se comparte entre radares y niveles para que las hojas DTED se lean una vez.
 *
 * @throws \InvalidArgumentException si $raiz no tiene DTED
 * @throws \LogicException si se pide sin haberlo abierto
 */
function dtedAGL(?string $raiz = null): TileSet
{
    static $dted = null;
    if (null !== $raiz) {
        $dted = dted_predict($raiz);
    }
    if (null === $dted) {
        throw new \LogicException('DTED sin abrir: llame antes a dtedAGL($raiz)');
    }
    return $dted;
}

/**
 * Cobertura de un radar a $pies pies sobre el terreno, para el bucle de niveles de main.php (como calculosFL()).
 * El cono de silencio se aplica en cada punto (ver intervalos_agl()).
 *
 * Exige un screening v2: los v1 no se hicieron con el terreno de PREDICT y no casan con su DTED
 * (tests/measurements/dted_vs_screening.php). El cargador ya exige HeightReference EGM96 en los v2.
 *
 * @return array|false anillos [[lat, lon], ...], o false si no hay cobertura
 */
function calculosNivelAGL(array $radar, int $pies, bool $calculoCono = false): array|false
{
    if (($radar['screening']['version'] ?? 1) < 2) {
        logger(NivelLog::Error, "--agl necesita un screening v2 (con el terreno de PREDICT) y el de {$radar['radar']} es v1");
        exit(-1);
    }
    // sin DTED el terreno sería 0 m en todas partes y la cobertura saldría mal sin ningún aviso; los radares
    // están en tierra, así que basta con mirar su posición
    $latRadar = rad2deg($radar['lat_rad']); $lonRadar = rad2deg($radar['lon_rad']);
    if (null === dtedAGL()->elevation($latRadar, $lonRadar)) {
        logger(NivelLog::Error, "No hay DTED en la posición de {$radar['radar']} (" . round($latRadar, 4) . ", " . round($lonRadar, 4) .
            "): revise --dted o BERTA_DTED");
        exit(-1);
    }
    $hm = $pies * BERTA_FEET_TO_METERS;
    logger(NivelLog::Depuracion, "Altitud del radar: " . round($radar['screening']['towerHeight'] + $radar['screening']['terrainHeight']) .
        "m, nivel: " . round($hm) . "m sobre el terreno / " . textoNivel($pies));
    $timer = microtime(true);
    $polygons = calculosAGL($radar, $hm, dtedAGL(), $calculoCono);
    logger(NivelLog::Depuracion, "Cobertura AGL de {$radar['radar']} a " . textoNivel($pies) . " (" . round(microtime(true) - $timer, 2) . "s)");
    if (!tieneCobertura($polygons)) {
        logger(NivelLog::Detalle, "No existe cobertura para el sensor {$radar['radar']} a " . textoNivel($pies));
        return false;
    }
    return $polygons;
}
