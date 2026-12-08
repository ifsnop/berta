<?php
/**
 * DTED frente a los nodos del screening: ¿da el DTED de PREDICT la altura de cada nodo del perfil?
 *
 * Según SRS-ALG-LOS 3.4.7, todos los nodos del perfil de altura mínima visible están sobre el terreno: los nodos
 * visibles son nodos del perfil de terreno y cada sombra es la recta entre un nodo de terreno y el punto donde el
 * terreno vuelve a verse (también sobre el terreno). Sólo quedan fuera el radar, el nodo final que extiende la
 * línea de visión hasta el alcance y los muros (3.6). Si BERTA coloca los nodos como PREDICT (esfera k·R_dir por
 * acimut y problema directo WGS84) y lee el mismo terreno igual que él, la diferencia es sólo el redondeo del
 * fichero (alturas con 1 decimal).
 *
 * Cada nodo (ángulo central c, altura h) se sitúa a c · k · R_dir(latitud del radar, acimut) metros sobre la
 * geodésica (destino()), desde la posición del screening v2 (su cabecera) o la del .rdb en los v1, y se compara
 * con el DTED:
 *   - «2», «1», «0»: cada nivel por separado, leído como dice la especificación (GridRegistration::Point);
 *   - «2>1>0 point»: la cascada que usará BERTA, igual;
 *   - «2>1>0 area»: la cascada con GridRegistration::Area, cada poste medio poste al este y al sur de su posición
 *     nominal, que es como lee PREDICT el DTED;
 *   - «2>1>0 area+grid»: además, el nodo se lleva antes, a lo largo de su radial, a la línea nominal de postes
 *     DTED2 más cercana si está a menos de 6 m. Los nodos visibles son cruces con esas líneas (3.4.3.1), pero los
 *     ángulos de los v2 tienen 6 decimales y quedan hasta ±4 m fuera; en pendiente eso son metros de altura.
 * El desglose por pendiente usa el DTED a ±15 m a lo largo del radial.
 *
 * Resultado (2026-12-08), con los tres screenings generados con la versión actual de PREDICT y con este terreno:
 * aspontes_EGM96_k, sesolles_EGM96_k y paracuellos1_EGM96_k. Los demás no sirven de referencia, aunque encajen.
 *
 *                    Point (norma)          area+grid
 *                    sesgo  med    p90      sesgo  med    p90    <=1 m
 *   aspontes         +0,20  1,97   5,60     0,00   0,03   0,14   98,1 %
 *   sesolles         -0,85  1,56   7,03     0,00   0,03   0,11   97,8 %
 *   paracuellos1     -0,51  0,71   3,91     0,00   0,02   0,10   99,0 %
 *
 *   - La búsqueda del desplazamiento en pasos de 0,05″ da en los tres radares, con nodos a menos de 20 km y con
 *     todos, exactamente +0,50″ lat y −0,50″ lon. En metros son 15,4 m al norte y 11,2, 11,5 y 11,7 m al oeste:
 *     medio poste por el coseno de cada latitud. Un error en la posición del radar daría un desplazamiento
 *     distinto en cada uno; es la malla.
 *   - Colocación de los nodos (nodos a más de 50 km): un factor de escala en la distancia (±20 a ±200 ppm) o un
 *     giro de acimut (±1 a ±5 milésimas de grado) empeoran la mediana en los tres; el mínimo está en 0. k·R_dir
 *     y destino() no necesitan corrección.
 *   - Ninguna regla de interpolación sobre los postes nominales baja de 2 m (aspontes), y el terreno por celdas
 *     (3.2.5.3) no baja de 1,1 m. DTED1 y DTED0 tienen sesgos de +3 a +6 m y de +8 a +12 m: PREDICT usó DTED2.
 *   - Lo que queda (p99 1-1,6 m, casi todo en pendientes de más del 20 %) es el redondeo de los ángulos a
 *     6 decimales (±4 m a lo largo del radial) y de las alturas a 1 decimal.
 *
 * Uso: php tests/measurements/dted_vs_screening.php [radar1,radar2,...] 2>/dev/null   (por defecto aspontes,sesolles,paracuellos1)
 *      BERTA_DTED=/ruta (por defecto /mnt/geo/10_COPERNICUS, con level{0,1,2}/srtm.dt{N}/dted/W004/N40.dt{N})
 */
require __DIR__ . '/bootstrap.php';
requires('radioDireccionalWGS84', 'per-azimuth sphere radius, as PREDICT');
requires('destino', 'WGS84 direct geodesic problem');

use Ifsnop\Dted\GridRegistration;
use Ifsnop\Dted\TileSet;

$root = getenv('BERTA_DTED') ?: '/mnt/geo/10_COPERNICUS';
$dir = fn(int $l): string => "$root/level$l/srtm.dt$l/dted";
foreach ([0, 1, 2] as $l) {
    if (!is_dir($dir($l))) { fwrite(STDERR, "No encuentro el DTED nivel $l en {$dir($l)} (BERTA_DTED)\n"); exit(2); }
}
$all = [$dir(2), $dir(1), $dir(0)];
$sets = [
    '2' => new TileSet([$dir(2)], [2], maxOpenTiles: 8),
    '1' => new TileSet([$dir(1)], [1], maxOpenTiles: 8),
    '0' => new TileSet([$dir(0)], [0], maxOpenTiles: 8),
    '2>1>0 point' => new TileSet($all, [2, 1, 0], maxOpenTiles: 8),
    '2>1>0 area' => new TileSet($all, [2, 1, 0], maxOpenTiles: 8, registration: GridRegistration::Area),
];

/** Estadísticas de las diferencias DTED − screening (m), sin contar los null (sin dato DTED). */
function stats(array $diffs): array
{
    $d = array_values(array_filter($diffs, fn($v) => $v !== null));
    $n = count($d);
    if ($n === 0) return ['n' => 0];
    $abs = array_map('abs', $d);
    sort($abs);
    $q = fn(float $p) => $abs[min($n - 1, (int) floor($p * $n))];
    return ['n' => $n, 'bias' => array_sum($d) / $n, 'med' => $q(0.5), 'p90' => $q(0.9), 'p99' => $q(0.99),
        'le1' => count(array_filter($abs, fn($v) => $v <= 1.0)) / $n, 'le5' => count(array_filter($abs, fn($v) => $v <= 5.0)) / $n];
}

function row(string $label, array $s, int $nulls): string
{
    if ($s['n'] === 0) return sprintf("    %-26s %8d  %6d  (no DTED data)\n", $label, 0, $nulls);
    return sprintf("    %-26s %8d  %6d  %+6.2f  %6.2f  %6.2f  %7.2f  %5.1f%%  %5.1f%%\n", $label, $s['n'], $nulls,
        $s['bias'], $s['med'], $s['p90'], $s['p99'], 100 * $s['le1'], 100 * $s['le5']);
}

/** Diferencias DTED − nodo y número de nodos sin dato DTED. */
function compare(TileSet $set, array $lat, array $lon, array $h): array
{
    $diffs = [];
    $nulls = 0;
    foreach ($set->elevations($lat, $lon) as $i => $v) {
        if ($v === null) { $nulls++; $diffs[$i] = null; continue; }
        $diffs[$i] = $v - $h[$i];
    }
    return [$diffs, $nulls];
}

// los únicos screenings generados con la versión actual de PREDICT y con este terreno
$names = explode(',', $argv[1] ?? 'aspontes,sesolles,paracuellos1');
foreach ($names as $name) {
    $t0 = microtime(true);
    $r = loadRadar($name);
    $s = $r['screening'];
    $k = $s['k-factor'];
    $v2 = !empty($s['latitude']) && !empty($s['longitude']);
    $latRad = $v2 ? deg2rad($s['latitude']) : $r['lat_rad'];
    $lonRad = $v2 ? deg2rad($s['longitude']) : $r['lon_rad'];
    $offset = $v2 ? ellDist([rad2deg($latRad), rad2deg($lonRad)], [rad2deg($r['lat_rad']), rad2deg($r['lon_rad'])]) : 0.0;
    $total = count($s['listaAzimuths']);

    // nodos sobre el terreno, los mismos llevados a la línea de postes, y puntos a ±15 m para la pendiente
    $lat = $lon = $h = $latG = $lonG = $latP = $lonP = $latM = $lonM = [];
    $excluded = 0;
    $snapped = 0;
    foreach ($s['listaAzimuths'] as $j => $nodes) {
        $az = deg2rad($j * 360.0 / $total);
        $Rk = $k * radioDireccionalWGS84($latRad, $az);
        $cmax = $nodes[count($nodes) - 1]['angulo'];
        foreach ($nodes as $i => $o) {
            if ($i === 0) continue;                                    // el radar, insertado al cargar
            $wall = $i > 1 && $o['angulo'] == $nodes[$i - 1]['angulo'] && $o['altura'] > $nodes[$i - 1]['altura'] + 50;
            // la extensión de la línea de visión hasta el alcance y el muro final comparten el último ángulo
            if ($o['angulo'] == $cmax || $wall || $o['altura'] > 9000) { $excluded++; continue; }
            $d = $o['angulo'] * $Rk;
            [$la, $lo] = destino($latRad, $lonRad, $d, $az);
            $lat[] = $la; $lon[] = $lo; $h[] = $o['altura'];
            [$latP[], $lonP[]] = destino($latRad, $lonRad, $d + 15, $az);
            [$latM[], $lonM[]] = destino($latRad, $lonRad, max(0.0, $d - 15), $az);
            // línea nominal de postes DTED2 más cercana a lo largo del radial (1" en lat; en lon, 1" por debajo de 50°)
            $step = [1 / 3600, abs($la) < 50 ? 1 / 3600 : 2 / 3600];
            [$la1, $lo1] = destino($latRad, $lonRad, $d + 1, $az);
            $best = INF;
            foreach ([[$la, $la1 - $la, $step[0]], [$lo, $lo1 - $lo, $step[1]]] as [$v, $dv, $st]) {
                if ($dv == 0.0) continue;
                $t = (round($v / $st) * $st - $v) / $dv;              // metros hasta la línea, a lo largo del radial
                if (abs($t) < abs($best)) $best = $t;
            }
            if (abs($best) <= 6.0) { [$latG[], $lonG[]] = destino($latRad, $lonRad, $d + $best, $az); $snapped++; }
            else { $latG[] = $la; $lonG[] = $lo; }
        }
    }
    $n = count($h);
    printf("%s (%s, %d azimuths, k=%.4f, position from %s%s): %d nodes compared, %d excluded (final extension, walls), %.1f%% within 6 m of a DTED2 grid line\n",
        $name, $v2 ? 'v2' : 'v1', $total, $k, $v2 ? 'screening header' : '.rdb',
        $v2 ? sprintf(', %.1f m from the .rdb', $offset) : '', $n, $excluded, 100 * $snapped / max(1, $n));
    printf("    %-26s %8s  %6s  %6s  %6s  %6s  %7s  %6s  %6s\n", 'DTED', 'nodes', 'null', 'bias', 'med|d|', 'p90', 'p99', '<=1m', '<=5m');

    $diffs = [];
    foreach ($sets as $label => $set) {
        [$diffs[$label], $nulls] = compare($set, $lat, $lon, $h);
        echo row($label, stats($diffs[$label]), $nulls);
    }
    [$diffs['2>1>0 area+grid'], $nulls] = compare($sets['2>1>0 area'], $latG, $lonG, $h);
    echo row('2>1>0 area+grid', stats($diffs['2>1>0 area+grid']), $nulls);

    // por pendiente
    $eP = $sets['2>1>0 point']->elevations($latP, $lonP);
    $eM = $sets['2>1>0 point']->elevations($latM, $lonM);
    foreach (['2>1>0 point', '2>1>0 area+grid'] as $src) {
        $bySlope = ['<5%' => [], '5-20%' => [], '>20%' => []];
        foreach ($diffs[$src] as $i => $dv) {
            if ($dv === null || $eP[$i] === null || $eM[$i] === null) continue;
            $slope = abs($eP[$i] - $eM[$i]) / 30.0;
            $bySlope[$slope < 0.05 ? '<5%' : ($slope <= 0.20 ? '5-20%' : '>20%')][] = $dv;
        }
        foreach ($bySlope as $label => $d) echo row(substr($src, 6) . ", slope $label", stats($d), 0);
    }
    printf("    (%.1f s)\n\n", microtime(true) - $t0);
}
