<?php
declare(strict_types=1);

use Ifsnop\MartinezRueda as MR;


/**
 * Calcula el ángulo de máxima cobertura del radar para un nivel de vuelo, limitado sólo por el alcance.
 *
 * Se modela un triángulo cuyos tres vértices son:
 *   - El centro de la esfera del acimut (radio $Rk = k · R_dir, ver radioDireccionalWGS84())
 *   - El radar, situado a una distancia del centro igual a $Rk + altura del terreno + altura de la
 *     torre ($earthToRadar)
 *   - El objetivo, situado a una distancia del centro igual a $Rk + el flight level en metros ($earthToFl)
 *
 * El tercer lado del triángulo es el alcance máximo (oblicuo) del radar convertido a metros.
 *
 * Aplicando la ley de cosenos:
 *
 *   cos(α) = (earthToRadar² + earthToFl² - range²) / (2 · earthToRadar · earthToFl)
 *
 * Se despeja α, que es el ángulo geocéntrico (en el vértice del centro de la esfera)
 * entre el radar y el punto más lejano del nivel de vuelo que queda dentro del alcance.
 * El alcance es oblicuo (la distancia que mide el radar), igual que en PREDICT (SRS-ALG-LOS 3.2.2, 3.6.5).
 * Multiplicado por $Rk da la distancia sobre el suelo (geodésica WGS84) en ese acimut.
 * El terreno no interviene aquí: lo limita después el screening (calcula_cruces).
 *
 * Valores que puede devolver (radianes):
 *   - 0: el alcance no llega al nivel de vuelo. Ocurre cuando el alcance es menor o igual que la
 *        diferencia de altura entre el radar y el nivel, |earthToFl - earthToRadar| (por ejemplo,
 *        1 NM de alcance a FL300). El coseno sale >= 1 y se limita a 1 para no devolver NaN.
 *        Con α = 0 ningún obstáculo queda dentro del alcance y el nivel no tiene cobertura.
 *        Con igualdad exacta sólo se alcanza el punto en la vertical del radar, que tampoco tiene área.
 *   - entre 0 y π: caso normal. Con los alcances y niveles habituales α es pequeño: 250 NM con
 *        k = 4/3 son unos 0,055 rad (3,1º).
 *   - π: el alcance es mayor o igual que earthToRadar + earthToFl (más de 17.000 km). No es posible
 *        con radares reales; el coseno sale <= -1 y se limita a -1 por la misma razón.
 * Nunca devuelve NaN.
 *
 * @param array $radar   Datos del radar, incluyendo geometría de emplazamiento y alcance (range, en NM)
 * @param float $flm     Flight level objetivo en metros (altitud sobre el nivel medio del mar)
 * @param float $Rk      Radio de la esfera del acimut en metros: k · R_dir(latitud, acimut)
 * @return float         Ángulo de máxima cobertura en radianes, en [0, π]
 */
function calculaAnguloMaximaCobertura(array $radar, float $flm, float $Rk): float
{

    $debug = false;
    // Distancias desde el centro de la esfera del acimut hasta el radar y hasta el objetivo
    // (radio aumentado por k: corrección por refracción)
    $earthToRadar = $radar['screening']['towerHeight'] + $radar['screening']['terrainHeight'] + $Rk;
    $earthToFl = $Rk + $flm;
    // Ley de cosenos aplicada al triángulo geocéntrico:
    // vértices en el centro de la Tierra, el radar y el objetivo al flight level dado.
    // El ángulo resultante es la separación angular geocéntrica máxima alcanzable.
    $cosAngulo = (pow($earthToRadar,2) + pow($earthToFl,2) - pow($radar['range'] * BERTA_MILLA_NAUTICA_EN_METROS,2))
        / (2 * $earthToRadar * $earthToFl);
    // > 1: el alcance no llega al nivel de vuelo (ángulo 0, sin cobertura); < -1 no es posible geométricamente
    $anguloMaxCob = acos(max(-1.0, min(1.0, $cosAngulo)));
    if ( $debug ) {
        print "Rk: " . $Rk . PHP_EOL;
        print "flm: " . $flm . PHP_EOL;
        print "earthToRadar: " . $earthToRadar . PHP_EOL;
        print "earthToFl: " . $earthToFl . PHP_EOL;
        print "radar['range']: " . $radar['range'] . PHP_EOL;
        print "radar['screening']['range']: " . $radar['screening']['range'] . PHP_EOL;
        print "anguloMaxCob: " . $anguloMaxCob . PHP_EOL;
    }
    return $anguloMaxCob;
}

// Elipsoide WGS84: semieje mayor (m) y aplanamiento. PREDICT trabaja sobre él (SRS-ALG-LOS 3.2.1-3.2.2).
const BERTA_WGS84_A = 6378137.0;
const BERTA_WGS84_F = 1 / 298.257223563;

/**
 * Radio de curvatura del elipsoide WGS84 en la dirección $az_rad, en el punto de latitud $lat_rad (radio
 * direccional de Euler):  1/R = cos²(az)/M + sin²(az)/N, con M el radio meridiano y N el del primer vertical.
 *
 * PREDICT calcula cada acimut del screening sobre una esfera de radio k · R_dir(latitud del radar, acimut)
 * (SRS-ALG-LOS 3.2.2, «conformal sphere»), y los ángulos centrales del .scr están en esa esfera. Para pasar
 * un ángulo a distancia sobre el suelo hay que usar ese mismo radio: con 6.371 km fijos el error llega al
 * 0,25 % (unos 1,2 km a 250 NM hacia el este). Ver docs/predict-screening-geometry.md.
 *
 * @param float $lat_rad latitud geodésica en radianes
 * @param float $az_rad acimut desde el norte, en radianes
 * @return float radio en metros (sin multiplicar por k)
 */
function radioDireccionalWGS84(float $lat_rad, float $az_rad): float
{
    $e2 = BERTA_WGS84_F * (2 - BERTA_WGS84_F);
    $w = 1 - $e2 * sin($lat_rad) ** 2;
    $M = BERTA_WGS84_A * (1 - $e2) / ($w * sqrt($w)); // radio de curvatura del meridiano (norte-sur)
    $N = BERTA_WGS84_A / sqrt($w);                    // radio de curvatura del primer vertical (este-oeste)
    return 1.0 / (cos($az_rad) ** 2 / $M + sin($az_rad) ** 2 / $N);
}

/**
 * Calcula las coordenadas del polígono que representa el cono de silencio de un radar.
 *
 * El cono de silencio es la zona circular sobre la vertical del radar donde
 * no llega el haz de emisión. Se aproxima como un polígono de tantos vértices
 * como azimuths totales tiene configurado el radar, situados sobre el elipsoide WGS84 con destino().
 *
 * @param array $radar    Datos del radar. Se esperan las claves 'lat_rad', 'lon_rad' y
 *                        'screening' => ['totalAzimuths' => int].
 * @param float $radioCono Radio del cono en millas náuticas.
 *
 * @return array Polígono envuelto en un array externo: [ [ [lat, lon], ... ] ]
 */
function calculaCoordenadasCono(array $radar, float $radioCono): array
{
    $polygon = [];
    $total = $radar['screening']['totalAzimuths'];
    for ($j = 0; $j < $total; $j++) {
        $polygon[] = destino($radar['lat_rad'], $radar['lon_rad'], $radioCono * BERTA_MILLA_NAUTICA_EN_METROS,
            deg2rad($j * 360.0 / $total));
    }

    return [$polygon];
}

/**
 * CASO A
 * Cobertura cuando el nivel de vuelo está por encima del radar.
 * Si todos los acimuts tienen un único cruce, se devuelve un polígono en estrella que une el alcance de cada
 * acimut (interpolación lineal entre acimuts). Si algún acimut tiene varios cruces (el haz vuelve a quedar por
 * encima del nivel tras una sierra), se construye la cobertura por intervalos, igual que en el CASO B.
 *
 * @param array $radar (ENTRADA)
 * @param float $flm nivel de vuelo en metros (ENTRADA)
 * @return array lista de anillos [[lat, lon], ...] (SALIDA)
 */
function calculosFLencimaRadar2(array $radar, float $flm): array
{
    $cruces = calcula_cruces($radar, $flm);

    foreach ($cruces as $lista) {
        if (1 != count($lista)) {
            logger(" D> Acimuts con varios cruces por encima del radar, se usa la construcción por intervalos");
            return poligonos_desde_intervalos($radar, intervalos_desde_cruces($cruces, true));
        }
    }

    $azimuth_step = 360.0 / count($cruces);
    $anillo = array();
    foreach (array_values($cruces) as $j => $lista) {
        $anillo[] = destino($radar['lat_rad'], $radar['lon_rad'], $lista[0] * BERTA_MILLA_NAUTICA_EN_METROS, deg2rad($j * $azimuth_step));
    }
    return [$anillo];
}

/**
 * Muro final de cobertura: intersección de la recta radar -> último obstáculo con la recta de alcance máximo
 * (y = m·x), más el punto de la recta de alcance a BERTA_MAX_WALL_HEIGHT si la intersección queda por debajo.
 * Más allá del último nodo del screening, el suelo de visibilidad es la línea de visión que pasa por él
 * (SRS-ALG-LOS 3.4.7); los screenings que ya traen el muro de PREDICT (3.6) acaban por encima de 30 km y no
 * llegan aquí (ver calcula_cruces()).
 *
 * @param float $Rk radio de la esfera del acimut, k · R_dir (m)
 * @return array lista de puntos [x, y] a añadir tras el último obstáculo (vacía si no hay muro)
 */
function create_muro(float $xa, float $ya, float $xb, float $yb, float $m, float $Rk): array
{
    /* Intersección segmento - línea
     *   x = xa + t*(xb-xa), y = ya + t*(yb-ya)
     *   y = m*x
     *   t = (m*xa - ya) / ((yb-ya) - m*(xb-xa))
     */
    $dx = $xb - $xa;
    $dy = $yb - $ya;
    $den = $dy - $m * $dx;
    if (0.0 == $den) {
        return array();
    }
    $t = ($m * $xa - $ya) / $den;
    if ($t < 1) { // la recta de alcance queda antes del último obstáculo
        return array();
    }
    $xi = $xa + $t * $dx;
    $yi = $ya + $t * $dy;
    $radioTope = BERTA_MAX_WALL_HEIGHT + $Rk;
    if (hypot($xi, $yi) >= $radioTope) {
        // la intersección ya está por encima del tope del muro: basta con ella (antes se movía fuera de la recta)
        return array([$xi, $yi]);
    }
    $alpha_m = atan($m);
    return array([$xi, $yi], [$radioTope * cos($alpha_m), $radioTope * sin($alpha_m)]);
}

/*
 * CASO B
 * Cobertura cuando el nivel de vuelo está por debajo del radar.
 *
 * @param array $radar (ENTRADA)
 * @param float $flm nivel de vuelo en metros (ENTRADA)
 * @return array lista de anillos [[lat, lon], ...]; vacía si no hay cobertura
 */
function calculosFLdebajoRadar2(array &$radar, float $flm): array
{
    $cruces = calcula_cruces($radar, $flm);
    return poligonos_desde_intervalos($radar, intervalos_desde_cruces($cruces, false));
}

/**
 * Perfil de cada acimut en coordenadas cartesianas respecto al centro de su esfera, independiente del nivel
 * de vuelo. Se calcula una vez por radar y se guarda en una caché estática.
 *
 * Cada acimut j (j·360/total grados desde el norte, en sentido horario) tiene su propia esfera de radio
 * Rk = k · R_dir(latitud del radar, acimut), la misma que usó PREDICT para escribir sus ángulos centrales
 * (P2, ver radioDireccionalWGS84()). Un nodo (ángulo c, altura h) está en (x, y) = ((Rk+h)·sin c, (Rk+h)·cos c)
 * y el radar en (0, Rk + torre + terreno). Las alturas del screening (EGM96) y los niveles de vuelo son
 * altitudes sobre el nivel medio del mar, así que se comparan sin conversión.
 *
 * Los nodos son el perfil de altura mínima visible ya calculado por PREDICT, con la sombra del terreno
 * aplicada (SRS-ALG-LOS 3.4.7, 4.1.1.3.1): se usan tal cual, unidos por rectas en x/y (3.2.4.1).
 *
 * Para cada acimut: Rk, x, y, ang (ángulo central), r2 (x²+y²) por punto y min2 (mínimo de x²+y² sobre el
 * segmento k -> k+1), que permite descartar segmentos que no pueden cortar la circunferencia del nivel.
 */
function perfil_cartesiano(array &$radar): array
{
    static $cache = array();
    $clave = $radar['radar'] . '|' . ($radar['screening_file'] ?? '');
    if (isset($cache[$clave])) {
        return $cache[$clave];
    }

    $kFactor = $radar['screening']['k-factor'];
    $altRadar = $radar['screening']['towerHeight'] + $radar['screening']['terrainHeight'];
    $totalAzimuths = count($radar['screening']['listaAzimuths']);
    $perfil = array();
    foreach ($radar['screening']['listaAzimuths'] as $azimut => $listaObstaculos) {
        $Rk = $kFactor * radioDireccionalWGS84($radar['lat_rad'], deg2rad($azimut * 360.0 / $totalAzimuths));
        $x = [0.0]; $y = [$Rk + $altRadar]; $ang = [0.0]; // el radar es el primer punto
        foreach ($listaObstaculos as $i => $obstaculo) {
            if (0 == $i) {
                continue; // obstáculo 0 = el propio radar, insertado al cargar el screening
            }
            $r = $Rk + $obstaculo['altura'];
            $a = $obstaculo['angulo'];
            $x[] = $r * sin($a); $y[] = $r * cos($a); $ang[] = $a;
        }
        $n = count($x);
        $r2 = array(); $min2 = array();
        for ($k = 0; $k < $n; $k++) {
            $r2[$k] = $x[$k] * $x[$k] + $y[$k] * $y[$k];
        }
        for ($k = 0; $k < $n - 1; $k++) {
            $dx = $x[$k + 1] - $x[$k]; $dy = $y[$k + 1] - $y[$k];
            $A = $dx * $dx + $dy * $dy;
            $t = ($A > 0) ? -($x[$k] * $dx + $y[$k] * $dy) / $A : 0.0;
            $min2[$k] = ($t > 0 && $t < 1)
                ? (($x[$k] + $t * $dx) ** 2 + ($y[$k] + $t * $dy) ** 2)
                : min($r2[$k], $r2[$k + 1]);
        }
        $perfil[$azimut] = array('Rk' => $Rk, 'x' => $x, 'y' => $y, 'ang' => $ang, 'r2' => $r2, 'min2' => $min2);
    }
    return $cache[$clave] = $perfil;
}

/**
 * Cruces entre la circunferencia del nivel de vuelo y el perfil (más el muro final) de cada acimut.
 * Sustituye a create_matriz_obstaculos() + create_matriz_intersecciones().
 * Cada punto se clasifica una sola vez como dentro (r² < W²) o fuera, así que la paridad de los cruces
 * es siempre correcta sin sumar 10 cm a W ni usar épsilon.
 * Todo se calcula en la esfera de cada acimut (radio $p['Rk']), así que las distancias devueltas son
 * distancias sobre el suelo (geodésicas WGS84), listas para destino().
 *
 * @return array [acimut => lista de distancias en NM, en orden desde el radar]
 */
function calcula_cruces(array &$radar, float $flm): array
{
    $perfil = perfil_cartesiano($radar);

    $cruces = array();
    foreach ($perfil as $azimut => $p) {
        $Rk = $p['Rk'];
        $W = $Rk + $flm; // radio de la circunferencia del nivel de vuelo
        $W2 = $W * $W;
        $alpha_max = calculaAnguloMaximaCobertura($radar, $flm, $Rk);
        $m = tan(M_PI_2 - $alpha_max); // recta de alcance máximo
        // número de puntos con ángulo central <= alpha_max (los ángulos son crecientes)
        $lo = 0; $hi = count($p['ang']);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($p['ang'][$mid] <= $alpha_max) $lo = $mid + 1; else $hi = $mid;
        }
        $n = $lo;
        $lista = array();
        for ($k = 0; $k < $n - 1; $k++) {
            $dentro1 = $p['r2'][$k] < $W2;
            $dentro2 = $p['r2'][$k + 1] < $W2;
            if ($dentro1 === $dentro2 && ($dentro1 || $p['min2'][$k] >= $W2)) {
                continue; // el segmento no puede cortar la circunferencia
            }
            cruces_segmento($p['x'][$k], $p['y'][$k], $p['x'][$k + 1], $p['y'][$k + 1],
                $p['r2'][$k] - $W2, $p['r2'][$k + 1] - $W2, $Rk, $lista);
        }
        // muro final, si el último punto conservado no es ya un muro
        if ($n >= 2) {
            $xb = $p['x'][$n - 1]; $yb = $p['y'][$n - 1];
            if (sqrt($p['r2'][$n - 1]) - $Rk <= 30000) {
                $fprev = $p['r2'][$n - 1] - $W2;
                foreach (create_muro(0.0, $p['y'][0], $xb, $yb, $m, $Rk) as [$xm, $ym]) {
                    $fm = $xm * $xm + $ym * $ym - $W2;
                    cruces_segmento($xb, $yb, $xm, $ym, $fprev, $fm, $Rk, $lista);
                    $xb = $xm; $yb = $ym; $fprev = $fm;
                }
            }
        }
        $cruces[$azimut] = $lista;
    }
    return $cruces;
}

/**
 * Cruces de un segmento con la circunferencia de radio W. $f1 y $f2 son x²+y²-W² en los extremos,
 * calculados una sola vez por punto para que dos segmentos contiguos clasifiquen igual el punto común.
 * Añade a $lista la distancia (NM, sobre el suelo: ángulo central · Rk) de cada cruce.
 */
function cruces_segmento(float $x1, float $y1, float $x2, float $y2, float $f1, float $f2, float $Rk, array &$lista): void
{
    $dx = $x2 - $x1;
    $dy = $y2 - $y1;
    $A = $dx * $dx + $dy * $dy;
    if (0.0 == $A) {
        return;
    }
    $B = 2 * ($x1 * $dx + $y1 * $dy);
    $C = $f1;
    $ts = array();
    if (($f1 < 0) !== ($f2 < 0)) {
        // un extremo dentro y otro fuera: exactamente un cruce en [0,1]
        $s = sqrt(max(0.0, $B * $B - 4 * $A * $C));
        $q = -0.5 * ($B + ($B >= 0 ? $s : -$s)); // fórmula estable
        $t1 = $q / $A;
        $t2 = (0.0 != $q) ? $C / $q : $t1;
        $e1 = ($t1 < 0) ? -$t1 : (($t1 > 1) ? $t1 - 1 : 0.0);
        $e2 = ($t2 < 0) ? -$t2 : (($t2 > 1) ? $t2 - 1 : 0.0);
        $ts[] = max(0.0, min(1.0, ($e1 <= $e2) ? $t1 : $t2));
    } elseif ($f1 >= 0) {
        // los dos extremos fuera: dos cruces si el segmento entra en el círculo
        $tv = -$B / (2 * $A);
        if ($tv > 0 && $tv < 1 && ($C - $B * $B / (4 * $A)) < 0) {
            $s = sqrt($B * $B - 4 * $A * $C);
            $ts[] = (-$B - $s) / (2 * $A);
            $ts[] = (-$B + $s) / (2 * $A);
        }
    } // los dos dentro: un segmento dentro de un círculo no puede salir de él
    foreach ($ts as $t) {
        $xi = $x1 + $t * $dx;
        $yi = $y1 + $t * $dy;
        $lista[] = $Rk * atan2($xi, $yi) / BERTA_MILLA_NAUTICA_EN_METROS; // ángulo central desde el eje y
    }
}

/**
 * Convierte los cruces de cada acimut en intervalos cubiertos [inicio, fin] en NM.
 * Por debajo del radar el perfil empieza por encima del nivel: (c0,c1), (c2,c3)...
 * Por encima del radar empieza por debajo: [0,c0], (c1,c2)...
 */
function intervalos_desde_cruces(array $cruces, bool $encima): array
{
    $intervalos = array();
    foreach (array_values($cruces) as $j => $lista) {
        if ($encima) {
            array_unshift($lista, 0.0);
        }
        $iv = array();
        for ($i = 0; $i + 1 < count($lista); $i += 2) {
            if ($lista[$i + 1] > $lista[$i]) {
                $iv[] = [$lista[$i], $lista[$i + 1]];
            }
        }
        $intervalos[$j] = $iv;
    }
    return $intervalos;
}

/**
 * Contorno de la cobertura a partir de los intervalos de cada acimut, sin unión de polígonos.
 * El acimut j cubre [j·paso - paso/2, j·paso + paso/2]. Se generan las aristas del borde (arcos en cada
 * intervalo y tramos radiales donde sólo un acimut vecino tiene cobertura) y se encadenan en anillos.
 * Sustituye a create_poligonos_cobertura(): sin solape de 20 m, sin redondeo de ángulos y sin Martinez-Rueda.
 *
 * @param array $intervalos [j => [[inicio_nm, fin_nm], ...]]
 * @return array lista de anillos [[lat, lon], ...] (sin repetir el primer punto), mismo formato que getArray()
 */
function poligonos_desde_intervalos(array $radar, array $intervalos): array
{
    $N = count($intervalos);
    if (0 == $N) {
        return array();
    }
    $paso = 360.0 / $N;

    // ordenar y fusionar intervalos que se tocan dentro de cada acimut
    $bins = array();
    for ($j = 0; $j < $N; $j++) {
        $iv = $intervalos[$j] ?? array();
        usort($iv, fn($a, $b) => $a[0] <=> $b[0]);
        $fusion = array();
        foreach ($iv as [$s, $e]) {
            if ($e <= $s) continue;
            $u = count($fusion) - 1;
            if ($u >= 0 && $s <= $fusion[$u][1]) $fusion[$u][1] = max($fusion[$u][1], $e);
            else $fusion[] = [$s, $e];
        }
        $bins[$j] = $fusion;
    }

    // aristas dirigidas en el plano (u = índice de frontera de acimut, v = distancia), región a la izquierda
    // dirección: 0 = +u, 1 = +v, 2 = -u, 3 = -v
    $salidas = array();
    $puntos = array();
    $arista = function (int $k1, float $r1, int $k2, float $r2, int $dir) use (&$salidas, &$puntos, $N): void {
        $k1 %= $N; $k2 %= $N;
        $a = $k1 . '|' . $r1; $b = $k2 . '|' . $r2;
        $puntos[$a] = [$k1, $r1]; $puntos[$b] = [$k2, $r2];
        $salidas[$a][] = [$b, $dir];
    };
    for ($j = 0; $j < $N; $j++) {
        foreach ($bins[$j] as [$s, $e]) {
            $arista($j, $s, $j + 1, $s, 0);   // arco inferior
            $arista($j + 1, $e, $j, $e, 2);   // arco superior
        }
    }
    $cubre = function (array $set, float $x): bool {
        foreach ($set as [$s, $e]) if ($x > $s && $x < $e) return true;
        return false;
    };
    for ($k = 0; $k < $N; $k++) { // frontera k, entre el acimut k-1 y el k
        $L = $bins[($k - 1 + $N) % $N];
        $R = $bins[$k];
        $cortes = array();
        foreach ([$L, $R] as $set) foreach ($set as [$s, $e]) { $cortes[(string) $s] = $s; $cortes[(string) $e] = $e; }
        $cortes = array_values($cortes);
        sort($cortes);
        for ($i = 0; $i < count($cortes) - 1; $i++) {
            $a = $cortes[$i]; $b = $cortes[$i + 1]; $medio = 0.5 * ($a + $b);
            $l = $cubre($L, $medio); $r = $cubre($R, $medio);
            if ($l && !$r) $arista($k, $a, $k, $b, 1);      // región a la izquierda de la frontera
            elseif ($r && !$l) $arista($k, $b, $k, $a, 3);  // región a la derecha de la frontera
        }
    }

    // encadenar aristas en anillos; en un vértice con varias salidas se prefiere girar a la izquierda
    $preferencia = array(0 => [1, 0, 3], 1 => [2, 1, 0], 2 => [3, 2, 1], 3 => [0, 3, 2]);
    $anillos = array();
    foreach (array_keys($salidas) as $inicio) {
        while (!empty($salidas[$inicio])) {
            $anillo = array($inicio);
            [$actual, $dir] = array_pop($salidas[$inicio]);
            while ($actual !== $inicio) {
                $anillo[] = $actual;
                $opciones = $salidas[$actual] ?? array();
                if (empty($opciones)) {
                    logger(" E> Contorno abierto en poligonos_desde_intervalos (vértice {$actual})");
                    break;
                }
                $elegida = array_key_first($opciones);
                foreach ($preferencia[$dir] as $quiero) {
                    foreach ($opciones as $i => $o) {
                        if ($o[1] === $quiero) { $elegida = $i; break 2; }
                    }
                }
                [$siguiente, $dir] = $opciones[$elegida];
                unset($salidas[$actual][$elegida]);
                $actual = $siguiente;
            }
            $anillos[] = $anillo;
        }
    }

    // a lat/lon, subdividiendo los lados radiales largos
    $latlon = array();
    $aLatLon = function (int $k, float $r) use ($radar, $paso, &$latlon): array {
        $clave = $k . '|' . $r;
        if (!isset($latlon[$clave])) {
            $latlon[$clave] = ($r <= 0.0)
                ? [rad2deg($radar['lat_rad']), rad2deg($radar['lon_rad'])]
                : destino($radar['lat_rad'], $radar['lon_rad'], $r * BERTA_MILLA_NAUTICA_EN_METROS, deg2rad($k * $paso - $paso / 2));
        }
        return $latlon[$clave];
    };
    $resultado = array();
    foreach ($anillos as $anillo) {
        $poly = array();
        $n = count($anillo);
        for ($i = 0; $i < $n; $i++) {
            [$k1, $r1] = $puntos[$anillo[$i]];
            [$k2, $r2] = $puntos[$anillo[($i + 1) % $n]];
            $p = $aLatLon($k1, $r1);
            if (empty($poly) || $poly[count($poly) - 1] != $p) $poly[] = $p;
            if ($k1 === $k2 && abs($r2 - $r1) > BERTA_SUBDIVISION_RADIAL_NM) {
                $ns = (int) ceil(abs($r2 - $r1) / BERTA_SUBDIVISION_RADIAL_NM);
                for ($s = 1; $s < $ns; $s++) {
                    $poly[] = $aLatLon($k1, $r1 + ($r2 - $r1) * $s / $ns);
                }
            }
        }
        if (count($poly) > 1 && $poly[0] == $poly[count($poly) - 1]) array_pop($poly);
        if (count($poly) >= 3) $resultado[] = $poly;
    }
    return $resultado;
}

/**
 * Problema directo sobre el elipsoide WGS84 (Vincenty): punto a $dist_m metros del radar, medidos sobre la
 * geodésica que sale con rumbo $az_rad. Es como PREDICT sitúa los puntos de un radial (SRS-ALG-LOS 3.2.2.1,
 * 3.2.2.3): la distancia sobre el suelo de un nodo es su ángulo central · k · R_dir, y el punto está a esa
 * distancia sobre la geodésica. Sustituye a calcula_vertices_interseccion(), cuya fórmula de longitud era
 * aproximada y trabajaba sobre una esfera.
 * Comprobado con valores conocidos: 111.319,49 m al este por el ecuador dan 1,0000000°, y 110.574,39 m al
 * norte desde el ecuador dan 1,0000000°.
 *
 * @param float $lat_rad latitud del origen (rad)
 * @param float $lon_rad longitud del origen (rad)
 * @param float $dist_m distancia sobre el elipsoide (m)
 * @param float $az_rad acimut inicial desde el norte (rad)
 * @return array [lat, lon] en grados
 */
function destino(float $lat_rad, float $lon_rad, float $dist_m, float $az_rad): array
{
    $a = BERTA_WGS84_A; $f = BERTA_WGS84_F; $b = $a * (1 - $f);
    $U1 = atan((1 - $f) * tan($lat_rad));
    $sigma1 = atan2(tan($U1), cos($az_rad));
    $sinAlpha = cos($U1) * sin($az_rad);
    $cos2Alpha = 1 - $sinAlpha * $sinAlpha;
    $u2 = $cos2Alpha * ($a * $a - $b * $b) / ($b * $b);
    $A = 1 + $u2 / 16384 * (4096 + $u2 * (-768 + $u2 * (320 - 175 * $u2)));
    $B = $u2 / 1024 * (256 + $u2 * (-128 + $u2 * (74 - 47 * $u2)));
    $sigma = $dist_m / ($b * $A);
    for ($i = 0; $i < 100; $i++) {
        $cos2SigmaM = cos(2 * $sigma1 + $sigma);
        $sinSigma = sin($sigma);
        $deltaSigma = $B * $sinSigma * ($cos2SigmaM + $B / 4 * (cos($sigma) * (-1 + 2 * $cos2SigmaM ** 2)
            - $B / 6 * $cos2SigmaM * (-3 + 4 * $sinSigma ** 2) * (-3 + 4 * $cos2SigmaM ** 2)));
        $anterior = $sigma;
        $sigma = $dist_m / ($b * $A) + $deltaSigma;
        if (abs($sigma - $anterior) < 1e-12) break;
    }
    $sinSigma = sin($sigma); $cosSigma = cos($sigma);
    $cos2SigmaM = cos(2 * $sigma1 + $sigma);
    $tmp = sin($U1) * $sinSigma - cos($U1) * $cosSigma * cos($az_rad);
    $lat2 = atan2(sin($U1) * $cosSigma + cos($U1) * $sinSigma * cos($az_rad), (1 - $f) * sqrt($sinAlpha * $sinAlpha + $tmp * $tmp));
    $lambda = atan2($sinSigma * sin($az_rad), cos($U1) * $cosSigma - sin($U1) * $sinSigma * cos($az_rad));
    $C = $f / 16 * $cos2Alpha * (4 + $f * (4 - 3 * $cos2Alpha));
    $L = $lambda - (1 - $C) * $f * $sinAlpha * ($sigma + $C * $sinSigma * ($cos2SigmaM + $C * $cosSigma * (-1 + 2 * $cos2SigmaM ** 2)));
    return [rad2deg($lat2), rad2deg($lon_rad + $L)];
}

/*
 * The Ramer–Douglas–Peucker algorithm is a line simplification algorithm
 * for reducing the number of points used to define its shape.
 * https://rosettacode.org/wiki/Ramer-Douglas-Peucker_line_simplification#PHP
 *
 * @param array $points lista de parejas de puntos con un polígono a simplificar.
 * @param float $epsilon límite para descartar puntos demasiado juntos.
 * @return array lista de puntos simplificada
 */
function ramer_douglas_peucker(array $points, float $epsilon) {
    if (count($points) < 2) {
        throw new InvalidArgumentException('Not enough points to simplify');
    }
    // Find the point with the maximum distance from the line between start/end.
    $dmax = 0;
    $index = 0;
    $end = count($points) - 1;
    $start_end_line = array( $points[0], $points[$end] );
    for ($i = 1; $i < $end; $i++) {
        $dist = perpendicular_distance($points[$i], $start_end_line);
        if ($dist > $dmax) {
            $index = $i;
            $dmax = $dist;
        }
    }

    // If max distance is larger than epsilon, recursively simplify.
    if ($dmax > $epsilon) {
        $new_start = ramer_douglas_peucker(array_slice($points, 0, $index + 1), $epsilon);
        $new_end = ramer_douglas_peucker(array_slice($points, $index), $epsilon);
        array_pop($new_start);
        return array_merge($new_start, $new_end);
    }

    // Max distance is below epsilon, so return a line from with just the
    // start and end points.
    return array( $points[0], $points[$end] );
}

/*
 * Helper function para Ramer–Douglas–Peucker
 * https://rosettacode.org/wiki/Ramer-Douglas-Peucker_line_simplification#PHP
 *
 * @param array punto
 * @param array línea
 * @return float distancia perpendicular del punto a la línea
 */
function perpendicular_distance(array $pt, array $line) {
    // Calculate the normalized delta x and y of the line.
    $dx = $line[1][0] - $line[0][0];
    $dy = $line[1][1] - $line[0][1];
    $mag = sqrt($dx * $dx + $dy * $dy);
    if ($mag > 0) {
        $dx /= $mag;
        $dy /= $mag;
    }

    // Calculate dot product, projecting onto normalized direction.
    $pvx = $pt[0] - $line[0][0];
    $pvy = $pt[1] - $line[0][1];
    $pvdot = $dx * $pvx + $dy * $pvy;

    // Scale line direction vector and subtract from pv.
    $dsx = $pvdot * $dx;
    $dsy = $pvdot * $dy;
    $ax = $pvx - $dsx;
    $ay = $pvy - $dsy;

    return sqrt($ax * $ax + $ay * $ay);
}

/*
 * Implementación del algoritmo de Marching Squares para extraer segmentos de contorno
 * de una matriz binaria.
 *
 * @param array $grid matriz 2D de la forma [[lat, lon, value], ...]
 * @return array lista de segmentos, cada segmento es un par de puntos [[lat, lon], [lat, lon]]
 */ 
function marchingSquares(array $grid): array
{
    debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    $rows = count($grid);
    if ($rows < 2) return [];

    $cols = count($grid[0]);
    if ($cols < 2) return [];

    $segments = [];

    for ($y = 0; $y < $rows - 1; $y++) {
        for ($x = 0; $x < $cols - 1; $x++) {

            // Esquinas celda 2x2
            $tl = $grid[$y][$x];
            $tr = $grid[$y][$x + 1];
            $br = $grid[$y + 1][$x + 1];
            $bl = $grid[$y + 1][$x];

            $v0 = $tl[2] ? 1 : 0; // top-left
            $v1 = $tr[2] ? 1 : 0; // top-right
            $v2 = $br[2] ? 1 : 0; // bottom-right
            $v3 = $bl[2] ? 1 : 0; // bottom-left

            $state = ($v0 << 3) | ($v1 << 2) | ($v2 << 1) | $v3;

            if ($state === 0 || $state === 15) {
                continue;
            }

            // Midpoints edges
            $top    = midpoint($tl, $tr);
            $right  = midpoint($tr, $br);
            $bottom = midpoint($bl, $br);
            $left   = midpoint($tl, $bl);

            switch ($state) {

                case 1:   // 0001
                case 14:  // 1110
                    $segments[] = [$left, $bottom];
                    break;

                case 2:
                case 13:
                    $segments[] = [$bottom, $right];
                    break;

                case 3:
                case 12:
                    $segments[] = [$left, $right];
                    break;

                case 4:
                case 11:
                    $segments[] = [$top, $right];
                    break;

                case 5:
                    $segments[] = [$top, $left];
                    $segments[] = [$bottom, $right];
                    break;

                case 6:
                case 9:
                    $segments[] = [$top, $bottom];
                    break;

                case 7:
                case 8:
                    $segments[] = [$top, $left];
                    break;

                case 10:
                    $segments[] = [$top, $right];
                    $segments[] = [$left, $bottom];
                    break;
            }
        }
    }

    return $segments;
}

/*
    * Helper function para marchingSquares, calcula el punto medio entre dos puntos.
    * @param array $a punto [lat, lon, value]
    * @param array $b punto [lat, lon, value]
    * @return array punto medio [lat, lon]
    */  
function midpoint(array $a, array $b): array
{
    debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    return [
        ($a[0] + $b[0]) / 2, // lat
        ($a[1] + $b[1]) / 2  // lon
    ];
}


/**
 * Entrada:
 * $segments = [
 *   [
 *     ['lat'=>..., 'lon'=>...],
 *     ['lat'=>..., 'lon'=>...]
 *   ],
 *   ...
 * ];
 *
 * Salida:
 * [
 *   [ [p1], [p2], [p3], ..., [p1] ],   // polígono cerrado
 *   ...
 * ]
 */

function buildPolygonsFromSegments(array $segments, int $precision = 8): array
{
    debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    $adj = [];

    foreach ($segments as $seg) {
        $a = $seg[0];
        $b = $seg[1];

        $ka = pointKey($a, $precision);
        $kb = pointKey($b, $precision);

        $adj[$ka]['point'] = $a;
        $adj[$kb]['point'] = $b;

        $adj[$ka]['neighbors'][] = $kb;
        $adj[$kb]['neighbors'][] = $ka;
    }

    $visitedEdges = [];
    $polygons = [];

    foreach ($adj as $startKey => $node) {
        foreach ($node['neighbors'] as $nextKey) {

            $edgeId = edgeKey($startKey, $nextKey);

            if (isset($visitedEdges[$edgeId])) {
                continue;
            }

            $polygon = tracePolygon($adj, $startKey, $nextKey, $visitedEdges);

            if (count($polygon) >= 4) {
                $polygons[] = $polygon;
            }
        }
    }

    return $polygons;
}

function tracePolygon(array $adj, string $startKey, string $nextKey, array &$visitedEdges): array
{
    debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    $polygon = [];
    $prev = $startKey;
    $curr = $nextKey;

    $polygon[] = $adj[$startKey]['point'];
    $polygon[] = $adj[$nextKey]['point'];

    $visitedEdges[edgeKey($startKey, $nextKey)] = true;

    while (true) {

        $neighbors = $adj[$curr]['neighbors'];

        $candidate = null;

        foreach ($neighbors as $n) {
            if ($n !== $prev) {
                $candidate = $n;
                break;
            }
        }

        if ($candidate === null) {
            return [];
        }

        $eid = edgeKey($curr, $candidate);
        $visitedEdges[$eid] = true;

        if ($candidate === $startKey) {
            $polygon[] = $adj[$startKey]['point'];
            return $polygon;
        }

        $polygon[] = $adj[$candidate]['point'];

        $prev = $curr;
        $curr = $candidate;

        if (count($polygon) > 100000) {
            return [];
        }
    }
}

function pointKey(array $p, int $precision = 8): string
{
    debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    return round($p[0], $precision) . ',' . round($p[1], $precision);
}

function edgeKey(string $a, string $b): string
{
    debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    return strcmp($a, $b) < 0 ? "$a|$b" : "$b|$a";
}
