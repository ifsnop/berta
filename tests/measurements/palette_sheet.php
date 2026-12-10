<?php
/**
 * Hoja de muestras de las paletas de --palette (mapa de altitud mínima, --min-altitude): una fila por paleta con
 * las 40 bandas de un barrido FL010–400 cada 10, del nivel más bajo (izquierda) al más alto (derecha), con los
 * mismos colores que escribe BERTA (altitudMinimaColor()), opacos. Los textos van en inglés porque la imagen se
 * enlaza desde el README.
 *   php tests/measurements/palette_sheet.php [salida.png]     (por defecto docs/min-altitude-palettes.png)
 */
require __DIR__ . '/bootstrap.php';

$salida = $argv[1] ?? 'docs/min-altitude-palettes.png';
$x0 = 120; $anchoBanda = 10; $bandas = 40; $altoFila = 30;
$ancho = $x0 + $bandas * $anchoBanda + 20;
$alto = 40 + count(BERTA_ALTMIN_PALETAS) * $altoFila + 30;
$img = array_fill(0, $ancho * $alto, array(250, 250, 248, 255));
$negro = array(0, 0, 0, 255);

leyenda_texto($img, $ancho, 10, 10, "Palette", $negro);
leyenda_texto($img, $ancho, $x0, 10, "FL010", $negro);
leyenda_texto($img, $ancho, $x0 + $bandas * $anchoBanda - leyenda_ancho_texto("FL400"), 10, "FL400", $negro);
foreach (BERTA_ALTMIN_PALETAS as $i => $paleta) {
    $y = 36 + $i * $altoFila;
    leyenda_texto($img, $ancho, 10, $y + 3, $paleta . (BERTA_ALTMIN_PALETA_DEFECTO === $paleta ? "*" : ""), $negro);
    for ($k = 0; $k < $bandas; $k++) {
        $color = leyenda_color_kml(altitudMinimaColor($k / ($bandas - 1), $paleta));
        $color[3] = 255;
        for ($yy = $y; $yy < $y + 22; $yy++) {
            for ($xx = $x0 + $k * $anchoBanda; $xx < $x0 + ($k + 1) * $anchoBanda; $xx++) {
                $img[$yy * $ancho + $xx] = $color;
            }
        }
    }
}
leyenda_texto($img, $ancho, 10, $alto - 24, "* default. Shown opaque, drawn at 63 % opacity", array(90, 90, 90, 255));

if (false === file_put_contents($salida, leyenda_codificar_png($ancho, $alto, $img))) {
    fwrite(STDERR, "No se puede escribir $salida\n");
    exit(1);
}
echo "$salida: {$ancho}x{$alto}, " . count(BERTA_ALTMIN_PALETAS) . " paletas\n";
