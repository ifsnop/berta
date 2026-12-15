<?php
/**
 * Refinamiento multiradar: el bucle anterior (intersect + difference de la librería sobre cada celda, unión
 * acumulada aparte) frente a multi_refinar() del código probado. Tiempo, barridos y área de cada zona.
 * Sin caché de disco.
 *
 * Uso: php tests/measurements/multi_refinement_speed.php [FL] [radar1 radar2 ...] 2>/dev/null
 *   Las coberturas monoradar se leen de la caché (cache/<radar>/<radar>-FL<nnn>.json) si existe; si no, se
 *   calculan con calculosFL() a partir de spain.tsk/. Con --solo-nuevo no se ejecuta el bucle anterior
 *   (se ahorra su tiempo, pero no se comparan áreas).
 *
 * Resultado al introducirlo (30 radares peninsulares a FL200, Xeon E-2224, sin JIT): 239 s antes, ~14 s
 * después; mismas 854 zonas, diferencias de área de redondeo (~1e-14 grados²).
 */
require __DIR__ . '/bootstrap.php';
use Ifsnop\MartinezRueda as MR;

$args = array_slice($argv, 1);
$soloNuevo = in_array('--solo-nuevo', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--solo-nuevo'));
$fl = sprintf('%03d', (int) ($args[0] ?? 150));
$sensors = array_slice($args, 1) ?: explode(',', 'paracuellos1,alcolea,barajas,canchoblanco,erillas,monflorite,valdespina,valladolid,paracuellos2');
sort($sensors);

$cob = [];
foreach ($sensors as $s) {
    // cache/<s>/<s>-FL<nnn>-<firma8>.json (ver ficheroCacheMono()); también el nombre de antes, sin firma
    $cache = (glob("cache/$s/$s-FL$fl-[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f].json") ?: ["cache/$s/$s-FL$fl.json"])[0];
    $c = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if (is_array($c) && array_key_exists('poligonos', $c)) {
        $p = $c['poligonos'];
    } else {
        ob_start(); $p = calculosFL(loadRadar($s), (float) $fl, $fl, false); ob_end_clean();
    }
    if ($p !== false) $cob[$s] = ['polygons' => $p];
}
ob_start(); $ip = init_polygons($cob, (int) $fl); ob_end_clean();
if (false === $ip) { fwrite(STDERR, "Menos de 2 radares con cobertura a FL$fl\n"); exit(2); }
$mr = $ip['mr_polygons'];
ksort($mr);

/** El bucle de multi_refinamiento() antes de los atajos (cajas, barrido compartido, recorte). */
function refinar_anterior(array $mr, ?int &$ops): array
{
    $ops = 0; $celdas = []; $union = null;
    foreach ($mr as $sensor => $S) {
        $nuevas = [];
        foreach ($celdas as $nombre => $P) {
            $I = MR\Algorithm::intersect($P, $S); $ops++;
            if ($I->numPoints > 0) {
                $nuevas[$nombre . ',' . $sensor] = $I;
                $D = MR\Algorithm::difference($P, $S); $ops++;
                if ($D->numPoints > 0) $nuevas[$nombre] = $D;
            } else {
                $nuevas[$nombre] = $P;
            }
        }
        if (null === $union) { $solo = $S; $union = $S; }
        else { $solo = MR\Algorithm::difference($S, $union); $union = MR\Algorithm::union($union, $S); $ops += 2; }
        if ($solo->numPoints > 0) $nuevas[$sensor] = $solo;
        $celdas = $nuevas;
    }
    return ['celdas' => $celdas, 'union' => $union];
}

$t = microtime(true); $nuevo = multi_refinar($mr, $fl); $tNuevo = microtime(true) - $t;
printf("multi_refinar: %d radares, %d zonas, %.2fs\n", count($mr), count($nuevo['celdas']), $tNuevo);
if ($soloNuevo) exit(0);

$t = microtime(true); $anterior = refinar_anterior($mr, $ops); $tAnterior = microtime(true) - $t;
printf("bucle anterior: %d zonas, %d operaciones, %.2fs (x%.1f)\n", count($anterior['celdas']), $ops, $tAnterior, $tAnterior / $tNuevo);

$claves = array_unique(array_merge(array_keys($anterior['celdas']), array_keys($nuevo['celdas'])));
$faltan = []; $maxDif = 0.0; $total = 0.0;
foreach ($claves as $k) {
    if (!isset($anterior['celdas'][$k], $nuevo['celdas'][$k])) { $faltan[] = $k; continue; }
    $a = areaKm2($anterior['celdas'][$k]->getArray()); $b = areaKm2($nuevo['celdas'][$k]->getArray());
    $maxDif = max($maxDif, abs($a - $b)); $total += $a;
}
$uA = areaKm2($anterior['union']->getArray()); $uN = areaKm2($nuevo['union']->getArray());
printf("zonas distintas: %d%s | máxima diferencia de área por zona %.6f km² (de %.0f km²) | unión %.1f frente a %.1f km²\n",
    count($faltan), $faltan ? ' (' . implode(' ', array_slice($faltan, 0, 5)) . ')' : '', $maxDif, $total, $uA, $uN);
exit(($faltan || $maxDif > 1e-3 || abs($uA - $uN) > 1e-3) ? 1 : 0);
