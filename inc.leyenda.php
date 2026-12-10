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
// El texto se dibuja a ESCALA (cada píxel de la fuente, ESCALA x ESCALA) y se reduce a 1/REDUCCION promediando:
// queda a ESCALA/REDUCCION = 5/3 (mayúsculas de ~12 px) con los bordes suavizados. Con una escala entera sólo
// cabían 7 px (escala 1, demasiado pequeña) o 14 px (escala 2, demasiado grande).
const BERTA_LEYENDA_ESCALA = 5;
const BERTA_LEYENDA_REDUCCION = 3;
const BERTA_LEYENDA_GRADOS = 4;   // de mono a cuádruple; los grados superiores usan el estilo del cuádruple

/**
 * ScreenOverlay que muestra una leyenda abajo a la izquierda, por encima de la barra de estado de Google Earth.
 *
 * @param string $fichero imagen dentro del KMZ
 */
function KML_leyenda_overlay(string $fichero = BERTA_LEYENDA_FICHERO): string
{
    return "  <ScreenOverlay>" .
        PHP_EOL . "    <name>Leyenda</name>" .
        PHP_EOL . "    <Icon><href>" . $fichero . "</href></Icon>" .
        PHP_EOL . "    <overlayXY x=\"0\" y=\"0\" xunits=\"fraction\" yunits=\"fraction\"/>" .
        PHP_EOL . "    <screenXY x=\"10\" y=\"40\" xunits=\"pixels\" yunits=\"pixels\"/>" .
        PHP_EOL . "    <size x=\"-1\" y=\"-1\" xunits=\"pixels\" yunits=\"pixels\"/>" .
        PHP_EOL . "  </ScreenOverlay>" . PHP_EOL;
}

/** Contenido de leyenda.png (grados de cobertura, de mono a cuádruple o más). Se dibuja una vez por ejecución. */
function KML_leyenda_png(): string
{
    static $png = null;
    if (null !== $png) {
        return $png;
    }
    $filas = array();
    for ($grado = 1; $grado <= BERTA_LEYENDA_GRADOS; $grado++) {
        $radares = ($grado == BERTA_LEYENDA_GRADOS) ? "{$grado} o más" : "{$grado} radar" . (1 == $grado ? "" : "es");
        $rgb = KML_get_rgb_from_coverageLevel($grado);
        $filas[] = array(
            'relleno' => $rgb['poly'],
            'borde' => ("" !== $rgb['line'] && $rgb['width'] > 0) ? $rgb['line'] : null,
            'texto' => ucfirst(nombreGradoCobertura($grado)) . " ({$radares})",
        );
    }
    return $png = leyenda_dibujar("Cobertura multiradar", $filas);
}

/**
 * PNG de una leyenda: un título y una fila por color, con su muestra y su texto.
 *
 * @param array<int, array{relleno: string, borde: ?string, texto: string}> $filas colores KML "aabbggrr"; la
 *        muestra sustituye al fondo, así que queda con la transparencia del polígono sobre el mapa
 */
function leyenda_dibujar(string $titulo, array $filas): string
{
    // medidas en píxeles de la imagen, proporcionales al tamaño final del texto
    $u = fn(float $v): int => (int) round($v * BERTA_LEYENDA_ESCALA / BERTA_LEYENDA_REDUCCION);
    $margen = $u(5);
    $altoTexto = (int) ceil(9 * BERTA_LEYENDA_ESCALA / BERTA_LEYENDA_REDUCCION); // 7 filas de letra y 2 de descendente
    $anchoMuestra = $u(16);
    $altoMuestra = $u(9);
    $separacion = $u(4);
    $hueco = $u(3);
    $altoFila = max($altoTexto, $altoMuestra) + $hueco;

    $anchoEtiquetas = 0;
    foreach ($filas as $fila) {
        $anchoEtiquetas = max($anchoEtiquetas, leyenda_ancho_texto($fila['texto']));
    }
    $ancho = 2 * $margen + max(leyenda_ancho_texto($titulo), $anchoMuestra + $separacion + $anchoEtiquetas);
    $alto = 2 * $margen + $altoTexto + $u(2) + count($filas) * $altoFila - $hueco;

    // fondo blanco casi opaco con borde gris
    $img = array_fill(0, $ancho * $alto, array(255, 255, 255, 230));
    leyenda_rectangulo($img, $ancho, 0, 0, $ancho, $alto, array(96, 96, 96, 255), false);

    $negro = array(0, 0, 0, 255);
    leyenda_texto($img, $ancho, $margen, $margen, $titulo, $negro);
    $y = $margen + $altoTexto + $u(2);
    foreach ($filas as $fila) {
        $yMuestra = $y + intdiv($altoFila - $hueco - $altoMuestra, 2);
        leyenda_rectangulo($img, $ancho, $margen, $yMuestra, $anchoMuestra, $altoMuestra, leyenda_color_kml($fila['relleno']), true);
        if (null !== $fila['borde']) {
            leyenda_rectangulo($img, $ancho, $margen, $yMuestra, $anchoMuestra, $altoMuestra, leyenda_color_kml($fila['borde']), false);
        }
        leyenda_texto($img, $ancho, $margen + $anchoMuestra + $separacion, $y, $fila['texto'], $negro);
        $y += $altoFila;
    }

    return leyenda_codificar_png($ancho, $alto, $img);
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
    return (int) ceil((count(preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY)) * 6 - 1) * BERTA_LEYENDA_ESCALA / BERTA_LEYENDA_REDUCCION);
}

/**
 * Escribe $texto con la fuente de leyenda_fuente(); ($x, $y) es la esquina de arriba a la izquierda de las
 * mayúsculas, en píxeles de la imagen. Las letras se dibujan a BERTA_LEYENDA_ESCALA en una máscara, que se reduce
 * a 1/BERTA_LEYENDA_REDUCCION: cada píxel de la imagen recibe el color en la proporción de su bloque que cubre la
 * letra, mezclado con lo que ya hubiera debajo.
 */
function leyenda_texto(array &$img, int $ancho, int $x, int $y, string $texto, array $color): void
{
    $s = BERTA_LEYENDA_ESCALA;
    $r = BERTA_LEYENDA_REDUCCION;
    $fuente = leyenda_fuente();
    $letras = preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY);
    $anchoGrande = (count($letras) * 6 - 1) * $s;
    $altoGrande = 9 * $s;
    $mascara = array(); // píxeles encendidos de la máscara grande: [y][x] => true
    foreach ($letras as $i => $c) {
        foreach (explode(' ', $fuente[$c] ?? $fuente['?']) as $fila => $bits) {
            for ($col = 0; $col < 5; $col++) {
                if ('#' !== $bits[$col]) continue;
                for ($dy = 0; $dy < $s; $dy++) {
                    for ($dx = 0; $dx < $s; $dx++) {
                        $mascara[$fila * $s + $dy][$i * 6 * $s + $col * $s + $dx] = true;
                    }
                }
            }
        }
    }
    $total = $r * $r;
    for ($py = 0; $py * $r < $altoGrande; $py++) {
        for ($px = 0; $px * $r < $anchoGrande; $px++) {
            $n = 0;
            for ($dy = 0; $dy < $r; $dy++) {
                for ($dx = 0; $dx < $r; $dx++) {
                    if (isset($mascara[$py * $r + $dy][$px * $r + $dx])) $n++;
                }
            }
            if (0 == $n) continue;
            $k = $n / $total;
            $i = ($y + $py) * $ancho + $x + $px;
            $fondo = $img[$i];
            $img[$i] = array(
                (int) round($color[0] * $k + $fondo[0] * (1 - $k)),
                (int) round($color[1] * $k + $fondo[1] * (1 - $k)),
                (int) round($color[2] * $k + $fondo[2] * (1 - $k)),
                (int) round($color[3] * $k + $fondo[3] * (1 - $k)),
            );
        }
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
        '*' => '..... #.#.# .###. ##### .###. #.#.# .....',
        '.' => '..... ..... ..... ..... ..... .##.. .##..',
        ',' => '..... ..... ..... ..... .##.. .##.. ..#.. .#...',
        ':' => '..... .##.. .##.. ..... .##.. .##.. .....',
        '/' => '....# ....# ...#. ..#.. .#... #.... #....',
        '%' => '##..# ##.#. ...#. ..#.. .#... .#.## #..##',
        '?' => '.###. #...# ....# ...#. ..#.. ..... ..#..',
    );
}
