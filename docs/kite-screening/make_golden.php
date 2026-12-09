<?php
/**
 * Reference values for the KITE port of the screening coverage (see PLAN.md next to this file), computed with
 * BERTA's own code on sesolles_EGM96_k.scr. The radar position and range come from the screening header only
 * (KITE has no .rdb), so the numbers are reproducible from the .scr alone.
 *
 * Usage: php docs/kite-screening/make_golden.php > docs/kite-screening/sesolles-golden.json
 */
declare(strict_types=1);
$_ENV['BERTA_WORK'] = $_ENV['BERTA_WORK'] ?? dirname(__DIR__, 2);
putenv('BERTA_WORK=' . $_ENV['BERTA_WORK']);
require dirname(__DIR__, 2) . '/tests/measurements/bootstrap.php';

$r = loadRadar('sesolles');
$s = $r['screening'];
// header position and range, as KITE will read them
$r['lat_rad'] = deg2rad($s['latitude']); $r['lon_rad'] = deg2rad($s['longitude']);
$r['radar'] = 'sesolles-golden'; $r['range'] = $s['range'] = 250.0; $r['screening']['range'] = 250.0;
$N = $s['totalAzimuths'];
$hA = $s['towerHeight'] + $s['terrainHeight'];
$out = [
    'source' => 'BERTA (github.com/ifsnop/berta) on spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr',
    'header' => ['site' => $s['site'], 'latitude' => $s['latitude'], 'longitude' => $s['longitude'], 'k' => $s['k-factor'],
        'towerHeight' => $s['towerHeight'], 'terrainHeight' => $s['terrainHeight'], 'rangeNM' => 250.0, 'azimuths' => $N,
        'nodes' => array_sum(array_map(fn($l) => count($l) - 1, $s['listaAzimuths']))],
    'radarAltitudeM' => $hA,
];
// R_dir and k·R_dir
foreach ([0, 45, 90] as $az) $out['radius'][] = ['azimuthDeg' => $az, 'Rdir' => radioDireccionalWGS84($r['lat_rad'], deg2rad($az)),
    'kRdir' => $s['k-factor'] * radioDireccionalWGS84($r['lat_rad'], deg2rad($az))];
// direct geodesic problem (Vincenty)
foreach ([[0, 84850.3625], [45, 170018.1862], [90, 255505.2562], [270, 462737.0527], [90, 111319.4908]] as [$az, $d]) {
    [$la, $lo] = destino($r['lat_rad'], $r['lon_rad'], $d, deg2rad($az));
    $out['vincenty'][] = ['azimuthDeg' => $az, 'distanceM' => $d, 'lat' => $la, 'lon' => $lo];
}
[$la, $lo] = destino(0.0, 0.0, 111319.4908, M_PI_2); $out['vincenty'][] = ['fromLat' => 0, 'fromLon' => 0, 'azimuthDeg' => 90, 'distanceM' => 111319.4908, 'lat' => $la, 'lon' => $lo];
[$la, $lo] = destino(0.0, 0.0, 110574.3886, 0.0); $out['vincenty'][] = ['fromLat' => 0, 'fromLon' => 0, 'azimuthDeg' => 0, 'distanceM' => 110574.3886, 'lat' => $la, 'lon' => $lo];

// covered intervals per azimuth and flight level, in metres of ground distance
foreach ([0, 10, 50, 100, 150, 250, 400] as $fl) {
    $flm = $fl * 100 * 0.3048;
    $iv = intervalos_desde_cruces(calcula_cruces($r, $flm), $flm >= $hA);
    $alpha = [];
    $rows = [];
    $perfil = perfil_cartesiano($r);
    foreach ($iv as $j => $lista) {
        // intervals shorter than 1 cm (a crossing pair at the same point, e.g. sea nodes at FL000) are dropped
        $rows[$j] = array_values(array_map(fn($p) => [round($p[0] * 1852, 3), round($p[1] * 1852, 3)], array_filter($lista, fn($p) => ($p[1] - $p[0]) * 1852 >= 0.01)));
    }
    $out['intervals'][] = ['fl' => $fl, 'altitudeM' => $flm, 'aboveRadar' => $flm >= $hA,
        'alphaMaxRad' => array_map(fn($j) => calculaAnguloMaximaCobertura($r, $flm, $perfil[$j]['Rk']), [0, 180, 360, 540]),
        'byAzimuth' => $rows];
}

// minimum visible altitude V(d) on the profile (straight Cartesian chords), null beyond the last node
$perfil = perfil_cartesiano($r);
foreach ([0, 90, 180, 270, 360, 450, 540, 630] as $j) {
    $p = $perfil[$j]; $Rk = $p['Rk']; $row = [];
    foreach ([1000, 5000, 10000, 30000, 60000, 100000, 200000, 300000, 450000] as $d) {
        $c = $d / $Rk; $n = count($p['ang']); $v = null;
        for ($k = 0; $k < $n - 1; $k++) {
            if ($p['ang'][$k] <= $c && $c <= $p['ang'][$k + 1] && $p['ang'][$k + 1] > $p['ang'][$k]) {
                $ex = $p['x'][$k + 1] - $p['x'][$k]; $ey = $p['y'][$k + 1] - $p['y'][$k];
                $rr = ($p['x'][$k] * $ey - $p['y'][$k] * $ex) / (sin($c) * $ey - cos($c) * $ex);
                $v = round($rr - $Rk, 4); break;
            }
        }
        $row[] = ['distanceM' => $d, 'minAltitudeM' => $v];
    }
    $out['minAltitude'][] = ['azimuthIndex' => $j, 'azimuthDeg' => $j * 360 / $N, 'kRdir' => $Rk, 'lastNodeDistanceM' => end($p['ang']) * $Rk, 'samples' => $row];
}
// cone of silence radius for FL100 with a 45° half-angle
$out['cone'] = ['fl' => 100, 'halfAngleDeg' => 45, 'radiusM' => (100 * 100 * 0.3048 - $hA) * tan(deg2rad(45))];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
