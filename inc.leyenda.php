<?php
declare(strict_types=1);

/**
 * Leyenda de colores de la salida multiradar: qué color corresponde a cada grado de cobertura (mono, doble,
 * triple, cuádruple). Es un PNG que va dentro del KMZ y un ScreenOverlay que lo deja fijo en una esquina de la
 * pantalla de Google Earth. Sólo se genera con KMZ: con -z (o sin ZipArchive) la imagen tendría que ir al lado
 * del KML, puede no viajar con él y el KML apuntaría a un fichero que no existe.
 *
 * La imagen se dibuja aquí, píxel a píxel, con una fuente de mapa de bits propia y el codificador PNG mínimo
 * de abajo (zlib y crc32), para no depender de GD. Los colores salen de KML_get_rgb_from_coverageLevel(),
 * igual que los estilos de los polígonos, así que la leyenda no se desfasa si cambian. Cada muestra de color
 * conserva la transparencia del polígono: Google Earth la mezcla con el mapa igual que a los polígonos.
 */

const BERTA_LEYENDA_FICHERO = 'leyenda.png';
const BERTA_LEYENDA_ESCALA = 2;   // cada píxel de la fuente ocupa ESCALA x ESCALA píxeles de la imagen
const BERTA_LEYENDA_GRADOS = 4;   // de mono a cuádruple; los grados superiores usan el estilo del cuádruple

/** ScreenOverlay que muestra la leyenda abajo a la izquierda, por encima de la barra de estado de Google Earth. */
function KML_leyenda_overlay(): string
{
    return "  <ScreenOverlay>" .
        PHP_EOL . "    <name>Leyenda</name>" .
        PHP_EOL . "    <Icon><href>" . BERTA_LEYENDA_FICHERO . "</href></Icon>" .
        PHP_EOL . "    <overlayXY x=\"0\" y=\"0\" xunits=\"fraction\" yunits=\"fraction\"/>" .
        PHP_EOL . "    <screenXY x=\"10\" y=\"40\" xunits=\"pixels\" yunits=\"pixels\"/>" .
        PHP_EOL . "    <size x=\"-1\" y=\"-1\" xunits=\"pixels\" yunits=\"pixels\"/>" .
        PHP_EOL . "  </ScreenOverlay>" . PHP_EOL;
}

/** Contenido de leyenda.png. Se dibuja una vez por ejecución. */
function KML_leyenda_png(): string
{
    static $png = null;
    if (null !== $png) {
        return $png;
    }

    $titulo = "Cobertura multiradar";
    $filas = array();
    for ($grado = 1; $grado <= BERTA_LEYENDA_GRADOS; $grado++) {
        $radares = ($grado == BERTA_LEYENDA_GRADOS) ? "{$grado} o más" : "{$grado} radar" . (1 == $grado ? "" : "es");
        $filas[$grado] = ucfirst(nombreGradoCobertura($grado)) . " ({$radares})";
    }

    $s = BERTA_LEYENDA_ESCALA;
    $margen = 5 * $s;
    $altoTexto = 9 * $s;                       // 7 filas de letra y 2 de descendente
    $anchoMuestra = 16 * $s;
    $altoMuestra = 9 * $s;
    $separacion = 4 * $s;
    $altoFila = max($altoTexto, $altoMuestra) + 3 * $s;

    $anchoEtiquetas = 0;
    foreach ($filas as $texto) {
        $anchoEtiquetas = max($anchoEtiquetas, leyenda_ancho_texto($texto));
    }
    $ancho = 2 * $margen + max(leyenda_ancho_texto($titulo), $anchoMuestra + $separacion + $anchoEtiquetas);
    $alto = 2 * $margen + $altoTexto + 2 * $s + count($filas) * $altoFila - 3 * $s;

    // fondo blanco casi opaco con borde gris
    $img = array_fill(0, $ancho * $alto, array(255, 255, 255, 230));
    leyenda_rectangulo($img, $ancho, 0, 0, $ancho, $alto, array(96, 96, 96, 255), false);

    $negro = array(0, 0, 0, 255);
    leyenda_texto($img, $ancho, $margen, $margen, $titulo, $negro);
    $y = $margen + $altoTexto + 2 * $s;
    foreach ($filas as $grado => $texto) {
        $rgb = KML_get_rgb_from_coverageLevel($grado);
        $yMuestra = $y + intdiv($altoFila - 3 * $s - $altoMuestra, 2);
        // la muestra sustituye al fondo: queda con la transparencia del polígono sobre el mapa
        leyenda_rectangulo($img, $ancho, $margen, $yMuestra, $anchoMuestra, $altoMuestra, leyenda_color_kml($rgb['poly']), true);
        if ("" !== $rgb['line'] && $rgb['width'] > 0) {
            leyenda_rectangulo($img, $ancho, $margen, $yMuestra, $anchoMuestra, $altoMuestra, leyenda_color_kml($rgb['line']), false);
        }
        leyenda_texto($img, $ancho, $margen + $anchoMuestra + $separacion, $y, $texto, $negro);
        $y += $altoFila;
    }

    return $png = leyenda_codificar_png($ancho, $alto, $img);
}

/** Color KML "aabbggrr" a [r, g, b, a]. */
function leyenda_color_kml(string $aabbggrr): array
{
    $v = array_map('hexdec', str_split($aabbggrr, 2));
    return array($v[3], $v[2], $v[1], $v[0]);
}

/** Rectángulo relleno o sólo el borde de 1 píxel. */
function leyenda_rectangulo(array &$img, int $ancho, int $x0, int $y0, int $w, int $h, array $color, bool $relleno): void
{
    for ($y = $y0; $y < $y0 + $h; $y++) {
        for ($x = $x0; $x < $x0 + $w; $x++) {
            if ($relleno || $x == $x0 || $y == $y0 || $x == $x0 + $w - 1 || $y == $y0 + $h - 1) {
                $img[$y * $ancho + $x] = $color;
            }
        }
    }
}

function leyenda_ancho_texto(string $texto): int
{
    return (count(preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY)) * 6 - 1) * BERTA_LEYENDA_ESCALA;
}

/** Escribe $texto con la fuente de leyenda_fuente(); $y es la parte de arriba de las mayúsculas. */
function leyenda_texto(array &$img, int $ancho, int $x, int $y, string $texto, array $color): void
{
    $s = BERTA_LEYENDA_ESCALA;
    $fuente = leyenda_fuente();
    foreach (preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY) as $c) {
        $glifo = explode(' ', $fuente[$c] ?? $fuente['?']);
        foreach ($glifo as $fila => $bits) {
            for ($col = 0; $col < 5; $col++) {
                if ('#' === $bits[$col]) {
                    for ($dy = 0; $dy < $s; $dy++) {
                        for ($dx = 0; $dx < $s; $dx++) {
                            $img[($y + $fila * $s + $dy) * $ancho + $x + $col * $s + $dx] = $color;
                        }
                    }
                }
            }
        }
        $x += 6 * $s;
    }
}

/** PNG RGBA de 8 bits por canal, sin entrelazado y sin filtros. */
function leyenda_codificar_png(int $ancho, int $alto, array $img): string
{
    $datos = "";
    for ($y = 0; $y < $alto; $y++) {
        $datos .= "\0"; // filtro "None" de la fila
        for ($x = 0; $x < $ancho; $x++) {
            $datos .= pack('C4', ...$img[$y * $ancho + $x]);
        }
    }
    $bloque = fn(string $tipo, string $contenido): string =>
        pack('N', strlen($contenido)) . $tipo . $contenido . pack('N', crc32($tipo . $contenido));
    return "\x89PNG\r\n\x1a\n" .
        $bloque('IHDR', pack('NNCCCCC', $ancho, $alto, 8, 6, 0, 0, 0)) .
        $bloque('IDAT', (string) gzcompress($datos, 9)) .
        $bloque('IEND', '');
}

/**
 * Fuente de mapa de bits de 5x9: filas separadas por espacios, '#' encendido. Las mayúsculas ocupan las filas
 * 1 a 7; la línea base es la fila 7 y las filas 8 y 9 son para los descendentes (g, j, p, q, y). Un carácter
 * que no está se dibuja como '?'.
 */
function leyenda_fuente(): array
{
    return array(
        ' ' => '..... ..... ..... ..... ..... ..... .....',
        '0' => '.###. #...# #..## #.#.# ##..# #...# .###.',
        '1' => '..#.. .##.. ..#.. ..#.. ..#.. ..#.. .###.',
        '2' => '.###. #...# ....# ...#. ..#.. .#... #####',
        '3' => '##### ...#. ..#.. ...#. ....# #...# .###.',
        '4' => '...#. ..##. .#.#. #..#. ##### ...#. ...#.',
        '5' => '##### #.... ####. ....# ....# #...# .###.',
        '6' => '..##. .#... #.... ####. #...# #...# .###.',
        '7' => '##### ....# ...#. ..#.. .#... .#... .#...',
        '8' => '.###. #...# #...# .###. #...# #...# .###.',
        '9' => '.###. #...# #...# .#### ....# ...#. .##..',
        'A' => '.###. #...# #...# ##### #...# #...# #...#',
        'B' => '####. #...# #...# ####. #...# #...# ####.',
        'C' => '.###. #...# #.... #.... #.... #...# .###.',
        'D' => '####. #...# #...# #...# #...# #...# ####.',
        'E' => '##### #.... #.... ####. #.... #.... #####',
        'F' => '##### #.... #.... ####. #.... #.... #....',
        'G' => '.###. #...# #.... #.### #...# #...# .####',
        'H' => '#...# #...# #...# ##### #...# #...# #...#',
        'I' => '.###. ..#.. ..#.. ..#.. ..#.. ..#.. .###.',
        'J' => '..### ...#. ...#. ...#. ...#. #..#. .##..',
        'K' => '#...# #..#. #.#.. ##... #.#.. #..#. #...#',
        'L' => '#.... #.... #.... #.... #.... #.... #####',
        'M' => '#...# ##.## #.#.# #.#.# #...# #...# #...#',
        'N' => '#...# #...# ##..# #.#.# #..## #...# #...#',
        'O' => '.###. #...# #...# #...# #...# #...# .###.',
        'P' => '####. #...# #...# ####. #.... #.... #....',
        'Q' => '.###. #...# #...# #...# #.#.# #..#. .##.#',
        'R' => '####. #...# #...# ####. #.#.. #..#. #...#',
        'S' => '.#### #.... #.... .###. ....# ....# ####.',
        'T' => '##### ..#.. ..#.. ..#.. ..#.. ..#.. ..#..',
        'U' => '#...# #...# #...# #...# #...# #...# .###.',
        'V' => '#...# #...# #...# #...# #...# .#.#. ..#..',
        'W' => '#...# #...# #...# #.#.# #.#.# #.#.# .#.#.',
        'X' => '#...# #...# .#.#. ..#.. .#.#. #...# #...#',
        'Y' => '#...# #...# .#.#. ..#.. ..#.. ..#.. ..#..',
        'Z' => '##### ....# ...#. ..#.. .#... #.... #####',
        'a' => '..... ..... .###. ....# .#### #...# .####',
        'b' => '#.... #.... #.##. ##..# #...# #...# ####.',
        'c' => '..... ..... .###. #.... #.... #...# .###.',
        'd' => '....# ....# .##.# #..## #...# #...# .####',
        'e' => '..... ..... .###. #...# ##### #.... .###.',
        'f' => '..##. .#..# .#... ###.. .#... .#... .#...',
        'g' => '..... ..... .#### #...# #...# #...# .#### ....# .###.',
        'h' => '#.... #.... #.##. ##..# #...# #...# #...#',
        'i' => '..#.. ..... .##.. ..#.. ..#.. ..#.. .###.',
        'j' => '...#. ..... ..##. ...#. ...#. ...#. ...#. #..#. .##..',
        'k' => '#.... #.... #..#. #.#.. ##... #.#.. #..#.',
        'l' => '.##.. ..#.. ..#.. ..#.. ..#.. ..#.. .###.',
        'm' => '..... ..... ##.#. #.#.# #.#.# #...# #...#',
        'n' => '..... ..... #.##. ##..# #...# #...# #...#',
        'o' => '..... ..... .###. #...# #...# #...# .###.',
        'p' => '..... ..... ####. #...# #...# #...# ####. #.... #....',
        'q' => '..... ..... .#### #...# #...# #...# .#### ....# ....#',
        'r' => '..... ..... #.##. ##..# #.... #.... #....',
        's' => '..... ..... .###. #.... .###. ....# ####.',
        't' => '.#... .#... ###.. .#... .#... .#..# ..##.',
        'u' => '..... ..... #...# #...# #...# #..## .##.#',
        'v' => '..... ..... #...# #...# #...# .#.#. ..#..',
        'w' => '..... ..... #...# #...# #.#.# #.#.# .#.#.',
        'x' => '..... ..... #...# .#.#. ..#.. .#.#. #...#',
        'y' => '..... ..... #...# #...# #...# #...# .#### ....# .###.',
        'z' => '..... ..... ##### ...#. ..#.. .#... #####',
        'á' => '...#. ..#.. .###. ....# .#### #...# .####',
        'é' => '...#. ..#.. .###. #...# ##### #.... .###.',
        'í' => '...#. ..#.. .##.. ..#.. ..#.. ..#.. .###.',
        'ó' => '...#. ..#.. .###. #...# #...# #...# .###.',
        'ú' => '...#. ..#.. #...# #...# #...# #..## .##.#',
        'ñ' => '.##.# #..#. #.##. ##..# #...# #...# #...#',
        '(' => '...#. ..#.. .#... .#... .#... ..#.. ...#.',
        ')' => '.#... ..#.. ...#. ...#. ...#. ..#.. .#...',
        '-' => '..... ..... ..... .###. ..... ..... .....',
        '+' => '..... ..#.. ..#.. ##### ..#.. ..#.. .....',
        '.' => '..... ..... ..... ..... ..... .##.. .##..',
        ',' => '..... ..... ..... ..... .##.. .##.. ..#.. .#...',
        ':' => '..... .##.. .##.. ..... .##.. .##.. .....',
        '/' => '....# ....# ...#. ..#.. .#... #.... #....',
        '%' => '##..# ##.#. ...#. ..#.. .#... .#.## #..##',
        '?' => '.###. #...# ....# ...#. ..#.. ..... ..#..',
    );
}
