<?php
/**
 * Cobertura monoradar de BERTA a una altura en pies que no es un nivel de vuelo entero (p. ej. 3 ft), para los
 * casos de tests/predict/cases.json con "height_ft": main.php -s sólo admite niveles enteros (múltiplos de
 * 100 ft). Usa calculosFL() del código de BERTA_WORK (como los scripts de medición) y escribe los anillos en un
 * KML mínimo, que es lo único que lee gt_kml_raster().
 *
 * Uso: BERTA_WORK=/ruta php tests/predict/berta_altura.php <radar> <altura_ft> <salida.kml>
 * Sale con 1 si no hay cobertura.
 */
declare(strict_types=1);
[, $radarNombre, $pies, $salida] = $argv + [null, null, null, null];
if (null === $salida) { fwrite(STDERR, "uso: berta_altura.php <radar> <altura_ft> <salida.kml>\n"); exit(2); }
require dirname(__DIR__) . '/measurements/bootstrap.php';
$radar = loadRadar($radarNombre);
$poligonos = calculosFL($radar, (float) $pies / 100, str_pad((string) $pies, 3, '0', STR_PAD_LEFT));
if (!tieneCobertura($poligonos)) { fwrite(STDERR, "sin cobertura para {$radarNombre} a {$pies} ft\n"); exit(1); }
$kml = '';
foreach ($poligonos as $anillo) {
    $kml .= '<coordinates>';
    foreach ($anillo as [$lat, $lon]) $kml .= "{$lon},{$lat} ";
    $kml .= "</coordinates>\n";
}
file_put_contents($salida, "<kml>\n{$kml}</kml>\n");
