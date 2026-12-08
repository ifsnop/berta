<?php
/**
 * Altura AGL mínima de BERTA frente a un mapa «2.5D» de altura mínima sobre el terreno exportado por PREDICT, para
 * los casos de tests/predict/cases.json con "type": "agl_bands".
 *
 * El mapa de PREDICT colorea cada píxel según la altura mínima sobre el terreno a la que el radar ve un blanco, en
 * 20 bandas de 500 ft (152,4 m) de 0 a 10.000 ft: 00ff00 (0-500 ft), 00ff28 ... d700ff (9000-9500 ft) y ff0000
 * (9500-10.000 ft). El negro (sin visibilidad, por encima de 10.000 ft o altura ligeramente negativa) y el resto
 * de colores (marco, textos) no cuentan. En BERTA esa altura es la holgura g = V − T del perfil AGL
 * (perfil_agl(), inc.agl.php): la altura mínima visible del screening menos el terreno.
 *
 * Se muestrea cada radial cada <paso_m> metros hasta <max_km>, se interpola g y se proyecta cada punto al píxel de
 * PREDICT; la banda de BERTA es floor(g / 152,4 m). Para el mar (terreno < 1 m) y la tierra se cuenta en cuántos
 * puntos coincide la banda y en cuántos difiere como mucho en una.
 *
 * Uso: BERTA_WORK=/ruta [BERTA_DTED=/ruta] php tests/predict/berta_agl_bandas.php <radar> <tif>:<paso_m>:<max_km> ...
 * Escribe en stdout un JSON {tif: {"mar": {"n", "misma", "una"}, "tierra": {...}}}. Varios GeoTIFF del mismo radar
 * en una llamada comparten el perfil de terreno (unos 20 s). Sale con 3 si no hay DTED (BERTA_DTED, por defecto
 * /mnt/geo/10_COPERNICUS) en la posición del radar.
 */
declare(strict_types=1);
[, $radarNombre] = $argv + [null, null];
$pedidos = array_slice($argv, 2);
if (null === $radarNombre || !$pedidos) { fwrite(STDERR, "uso: berta_agl_bandas.php <radar> <tif>:<paso_m>:<max_km> ...\n"); exit(2); }
require dirname(__DIR__) . '/predict_geotiff_compare.php';
require dirname(__DIR__) . '/measurements/bootstrap.php';

const AGL_BANDAS_PALETA = ['00ff00', '00ff28', '00ff51', '00ff79', '00ffa1', '00ffc9', '00fff2', '00e4ff', '00bcff', '0094ff',
    '006bff', '0043ff', '001bff', '0d00ff', '3600ff', '5e00ff', '8600ff', 'ae00ff', 'd700ff', 'ff0000'];
const AGL_BANDAS_ANCHO_M = 500 * 0.3048;

$raiz = getenv('BERTA_DTED') ?: '/mnt/geo/10_COPERNICUS';
if (!is_dir($raiz)) { fwrite(STDERR, "sin DTED en {$raiz} (BERTA_DTED)\n"); exit(3); }
$dted = dted_predict($raiz);
$radar = loadRadar($radarNombre);
if (null === $dted->elevation(rad2deg($radar['lat_rad']), rad2deg($radar['lon_rad']))) {
    fwrite(STDERR, "sin DTED en la posición de {$radarNombre} ({$raiz})\n"); exit(3);
}
$perfil = array_values(perfil_agl($radar, $dted));
$N = count($perfil);
$clase = array_flip(AGL_BANDAS_PALETA);

$resultado = array();
foreach ($pedidos as $pedido) {
    [$tif, $paso, $maxKm] = explode(':', $pedido) + [null, '500', '470'];
    $g = gt_read($tif);
    $paso = (float) $paso; $max = 1000 * (float) $maxKm;
    $cuenta = array('mar' => array('n' => 0, 'misma' => 0, 'una' => 0), 'tierra' => array('n' => 0, 'misma' => 0, 'una' => 0));
    foreach ($perfil as $j => $p) {
        $d = array_values(unpack('g*', $p['d'])); $t = array_values(unpack('g*', $p['t'])); $gg = array_values(unpack('g*', $p['g']));
        $n = count($d); $az = deg2rad($j * 360.0 / $N); $k = 0;
        for ($x = $paso; $x <= min($max, $d[$n - 1]); $x += $paso) {
            [$la, $lo] = destino($radar['lat_rad'], $radar['lon_rad'], $x, $az);
            [$px, $py] = gt_project($g, $la, $lo); $c = (int) floor($px); $r = (int) floor($py);
            if ($c < 0 || $r < 0 || $c >= $g['w'] || $r >= $g['h']) continue;
            $color = bin2hex(substr($g['rows'][$r], 3 * $c, 3));
            if (!isset($clase[$color])) continue;
            while ($k < $n - 2 && $d[$k + 1] < $x) $k++;
            $f = ($x - $d[$k]) / max(1e-9, $d[$k + 1] - $d[$k]);
            $hueco = $gg[$k] + $f * ($gg[$k + 1] - $gg[$k]);
            $terreno = $t[$k] + $f * ($t[$k + 1] - $t[$k]);
            $banda = max(0, min(19, (int) floor($hueco / AGL_BANDAS_ANCHO_M)));
            $z = $terreno < 1.0 ? 'mar' : 'tierra';
            $cuenta[$z]['n']++;
            if ($banda === $clase[$color]) $cuenta[$z]['misma']++;
            if (abs($banda - $clase[$color]) <= 1) $cuenta[$z]['una']++;
        }
    }
    $resultado[basename($tif)] = $cuenta;
}
echo json_encode($resultado), "\n";
