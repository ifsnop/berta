<?php
/**
 * Imágenes de ejemplo del README: ejecuta BERTA y dibuja sus KMZ sobre un mapa base, sin GD ni Google Earth.
 *
 *   php tests/measurements/readme_maps.php                 genera docs/multiradar-coverage.png y docs/min-altitude-map.png
 *   php tests/measurements/readme_maps.php --basemap LAND.geojson BORDERS.geojson
 *                                                          rehace tests/measurements/data/iberia-basemap.json
 *
 * Cada imagen sale de una ejecución real de main.php (en un directorio temporal, sin tocar RESULTADOS) con radares
 * del repositorio. Los polígonos se pintan con los colores y la transparencia de los estilos del propio KML, en el
 * orden del documento, y la leyenda es la imagen que va dentro del KMZ, en la esquina en que la pone Google Earth.
 * Proyección Mercator. El mapa base es un recorte de Natural Earth 1:10m (dominio público): costa y fronteras.
 * Los textos añadidos van en inglés porque las imágenes se enlazan desde el README; las leyendas, las de BERTA.
 */
require __DIR__ . '/bootstrap.php';

const RM_BASEMAP = __DIR__ . '/data/iberia-basemap.json';
const RM_ANCHO = 1000;          // píxeles de ancho de cada imagen
const RM_SUB = 4;               // subfilas por fila de píxeles para suavizar los bordes de los polígonos
const RM_MAR = array(205, 223, 236);
const RM_TIERRA = array(242, 239, 233);
const RM_COSTA = array(150, 170, 186);
const RM_FRONTERA = array(170, 160, 150);

if (($argv[1] ?? '') === '--basemap') {
    if (!isset($argv[2], $argv[3])) { fwrite(STDERR, "Uso: --basemap LAND.geojson BORDERS.geojson\n"); exit(2); }
    rm_construir_mapa_base($argv[2], $argv[3], RM_BASEMAP);
    exit(0);
}

$tmp = sys_get_temp_dir() . '/berta-readme-' . getmypid();
$mapas = array(
    array(
        'png' => 'docs/multiradar-coverage.png',
        'args' => '-2 -r "alcolea barajas canchoblanco erillas monflorite sesolles valdespina valladolid" -s 100',
        'kmz' => 'MULTI/alcoa_baras_canco_erils_monfe_sesos_valda_valld/100.kmz',
        'carpeta' => 'multiradar-union',     // grado de cobertura (mono, doble...) de toda la unión
        'titulo' => '8 radars, FL100: number of radars covering each point',
    ),
    array(
        'png' => 'docs/min-altitude-map.png',
        'args' => '-2 -r "barajas paracuellos1 valladolid" -s 10,400,10 --min-altitude --palette=turbo -j auto',
        'kmz' => 'MULTI/baras_para1_valld/altitud-minima-k1-FL010-400.kmz',
        'carpeta' => null,                   // lo visible del documento
        'titulo' => 'barajas + paracuellos1 + valladolid: lowest flight level with coverage',
    ),
);
$base = json_decode((string) file_get_contents(RM_BASEMAP), true);
foreach ($mapas as $m) {
    $orden = PHP_BINARY . ' main.php -q ' . $m['args'] . ' -O ' . escapeshellarg($tmp);
    passthru($orden, $rc);
    if (0 !== $rc || !is_file("$tmp/{$m['kmz']}")) { fwrite(STDERR, "Falló: $orden\n"); exit(1); }
    preg_match('/-r "([^"]+)"/', $m['args'], $r);
    rm_dibujar("$tmp/{$m['kmz']}", $m['carpeta'], explode(' ', $r[1]), $m['titulo'], $base, $m['png']);
}
exec('rm -rf ' . escapeshellarg($tmp));

/**
 * Dibuja un KMZ de BERTA en un PNG.
 *
 * @param ?string $carpeta Folder cuyos Placemark se pintan (aunque estén ocultos); null: los visibles del documento
 * @param string[] $radares se marcan en el mapa con su nombre
 */
function rm_dibujar(string $kmz, ?string $carpeta, array $radares, string $titulo, array $base, string $salida): void
{
    $zip = new ZipArchive();
    if (true !== $zip->open($kmz)) throw new RuntimeException("No se puede abrir $kmz");
    $kml = $leyenda = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $nombre = $zip->getNameIndex($i);
        if (str_ends_with($nombre, '.kml')) $kml = $zip->getFromIndex($i);
        if (str_ends_with($nombre, '.png')) $leyenda = $zip->getFromIndex($i);
    }
    $zip->close();
    $capas = rm_leer_kml((string) $kml, $carpeta);

    // encuadre: lo dibujado y los radares, con un margen
    $lon = $lat = array();
    foreach ($capas as $c) foreach ($c['anillos'] as $a) foreach ($a as $p) { $lon[] = $p[0]; $lat[] = $p[1]; }
    $sitios = array();
    foreach ($radares as $radar) {
        $sitios[$radar] = rm_posicion_radar($radar);
        $lon[] = $sitios[$radar][0]; $lat[] = $sitios[$radar][1];
    }
    $merc = fn(float $la): float => log(tan(M_PI / 4 + deg2rad($la) / 2));
    $x0 = deg2rad(min($lon)); $x1 = deg2rad(max($lon));
    $y0 = $merc(min($lat)); $y1 = $merc(max($lat));
    $margen = 0.06 * max($x1 - $x0, $y1 - $y0);
    $x0 -= $margen; $x1 += $margen; $y0 -= $margen; $y1 += $margen + 0.05 * ($y1 - $y0); // hueco para el título
    $k = RM_ANCHO / ($x1 - $x0);
    $ancho = RM_ANCHO;
    $alto = (int) ceil(($y1 - $y0) * $k);
    $proy = fn(array $p): array => array((deg2rad($p[0]) - $x0) * $k, ($y1 - $merc($p[1])) * $k);

    $lienzo = new RmLienzo($ancho, $alto, RM_MAR);
    $proyectar = fn(array $anillos): array => array_map(fn($a) => array_map($proy, $a), $anillos);
    $tierra = $proyectar($base['land']);
    $lienzo->rellenar($tierra, RM_TIERRA, 1.0);
    foreach ($capas as $c) {
        $anillos = $proyectar($c['anillos']);
        $lienzo->rellenar($anillos, $c['relleno'][0], $c['relleno'][1]);
        if (null !== $c['borde']) $lienzo->trazar($anillos, $c['borde'][0], $c['borde'][1], $c['borde'][2]);
    }
    // costa y fronteras por encima de la cobertura, para situarse (en Google Earth se ve la imagen debajo)
    $lienzo->trazar($tierra, RM_COSTA, 0.7, 0.9);
    $lienzo->trazar($proyectar($base['borders']), RM_FRONTERA, 0.7, 0.9);
    foreach ($sitios as $p) {
        [$px, $py] = $proy($p);
        $lienzo->punto($px, $py, 5.5, array(255, 255, 255), 1.0);
        $lienzo->punto($px, $py, 3.5, array(20, 20, 20), 1.0);
    }

    $img = $lienzo->imagen();
    $negro = array(20, 20, 20, 255);
    // un rótulo por grupo de radares a menos de 20 px (barajas y paracuellos1 están a 4 km)
    $rotulos = array();
    foreach ($sitios as $radar => $p) {
        [$px, $py] = $proy($p);
        foreach ($rotulos as &$r) {
            if (hypot($r[0] - $px, $r[1] - $py) < 20) { $r[2] .= " / $radar"; continue 2; }
        }
        unset($r);
        $rotulos[] = array($px, $py, $radar);
    }
    foreach ($rotulos as [$px, $py, $texto]) {
        rm_texto_con_halo($img, $ancho, (int) round($px) + 7, (int) round($py) - 6, $texto, $negro);
    }
    rm_texto_con_halo($img, $ancho, 12, 10, $titulo, $negro);
    rm_escala($img, $ancho, $alto, $k, ($merc(min($lat)) + $merc(max($lat))) / 2);
    $credito = 'Basemap: Natural Earth';
    rm_texto_con_halo($img, $ancho, $ancho - leyenda_ancho_texto($credito) - 8, $alto - 20, $credito, array(90, 90, 90, 255));
    if (null !== $leyenda) {
        $l = rm_leer_png($leyenda);
        // como el ScreenOverlay de BERTA: abajo a la izquierda, a 10 px del borde y 40 px del pie
        rm_componer($img, $ancho, $l, 10, $alto - 40 - $l['alto']);
    }
    if (false === file_put_contents($salida, leyenda_codificar_png($ancho, $alto, $img))) {
        throw new RuntimeException("No se puede escribir $salida");
    }
    echo "$salida: {$ancho}x{$alto}, " . count($capas) . " capas\n";
}

/**
 * Polígonos del KML con su estilo, en el orden del documento.
 *
 * @return array<int, array{anillos: array, relleno: array, borde: ?array}> anillos [lon, lat]; relleno [rgb, alfa];
 *         borde [rgb, alfa, ancho]
 */
function rm_leer_kml(string $kml, ?string $carpeta): array
{
    $doc = new DOMDocument();
    $doc->loadXML($kml, LIBXML_PARSEHUGE);
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('k', 'http://www.opengis.net/kml/2.2');
    $estilos = array();
    foreach ($xp->query('//k:Style') as $s) {
        $poly = trim((string) $xp->evaluate('string(k:PolyStyle/k:color)', $s));
        $linea = trim((string) $xp->evaluate('string(k:LineStyle/k:color)', $s));
        $ancho = (float) $xp->evaluate('string(k:LineStyle/k:width)', $s);
        $estilos['#' . $s->getAttribute('id')] = array(
            'relleno' => rm_color_kml($poly),
            'borde' => ('' !== $linea && $ancho > 0) ? array(...rm_color_kml($linea), $ancho) : null,
        );
    }
    $consulta = null === $carpeta
        ? '//k:Placemark[not(k:visibility="0")]'
        : '//k:Folder[k:name="' . $carpeta . '"]/k:Placemark';
    $capas = array();
    foreach ($xp->query($consulta) as $pm) {
        $estilo = $estilos[trim((string) $xp->evaluate('string(k:styleUrl)', $pm))] ?? null;
        if (null === $estilo) continue;
        $anillos = array();
        foreach ($xp->query('.//k:LinearRing/k:coordinates', $pm) as $c) {
            $anillo = array();
            foreach (preg_split('/\s+/', trim($c->textContent)) as $t) {
                $v = explode(',', $t);
                $anillo[] = array((float) $v[0], (float) $v[1]);
            }
            $anillos[] = $anillo;
        }
        $capas[] = array('anillos' => $anillos) + $estilo;
    }
    if (!$capas) throw new RuntimeException('El KML no tiene polígonos que dibujar' . (null === $carpeta ? '' : " en $carpeta"));
    return $capas;
}

/** "aabbggrr" a [[r, g, b], alfa 0..1]. */
function rm_color_kml(string $c): array
{
    $v = leyenda_color_kml($c);
    return array(array($v[0], $v[1], $v[2]), $v[3] / 255);
}

/** [lon, lat] del radar según su .rdb. */
function rm_posicion_radar(string $radar): array
{
    $rdb = (string) file_get_contents("spain.tsk/radar_data.rbk/$radar.rdb");
    $leer = function (string $campo) use ($rdb, $radar): float {
        if (!preg_match('/' . $campo . ':\s*"(\d+):(\d+):([\d.]+)([NSEW])"/', $rdb, $m)) {
            throw new RuntimeException("$radar.rdb no tiene $campo");
        }
        $g = $m[1] + $m[2] / 60 + $m[3] / 3600;
        return in_array($m[4], array('S', 'W'), true) ? -$g : $g;
    };
    return array($leer('radarLongitude'), $leer('radarLatitude'));
}

function rm_texto_con_halo(array &$img, int $ancho, int $x, int $y, string $texto, array $color): void
{
    $blanco = array(255, 255, 255, 255);
    foreach (array(array(-1, 0), array(1, 0), array(0, -1), array(0, 1), array(-1, -1), array(1, 1), array(-1, 1), array(1, -1)) as [$dx, $dy]) {
        leyenda_texto($img, $ancho, $x + $dx, $y + $dy, $texto, $blanco);
    }
    leyenda_texto($img, $ancho, $x, $y, $texto, $color);
}

/** Barra de escala abajo a la derecha, medida a la latitud media del mapa ($yMerc, ordenada Mercator). */
function rm_escala(array &$img, int $ancho, int $alto, float $k, float $yMerc): void
{
    $lat = 2 * atan(exp($yMerc)) - M_PI / 2;
    $kmPorPixel = 6371.0088 * cos($lat) / $k;
    $km = 100;
    foreach (array(50, 100, 200, 250) as $opcion) if ($opcion / $kmPorPixel <= 0.2 * $ancho) $km = $opcion;
    $w = (int) round($km / $kmPorPixel);
    $x = $ancho - $w - 14; $y = $alto - 40;
    $negro = array(40, 40, 40, 255);
    leyenda_rectangulo($img, $ancho, $x - 1, $y - 1, $w + 2, 6, array(255, 255, 255, 255), true);
    leyenda_rectangulo($img, $ancho, $x, $y, $w, 4, $negro, true);
    $texto = "$km km";
    rm_texto_con_halo($img, $ancho, $x + intdiv($w - leyenda_ancho_texto($texto), 2), $y - 18, $texto, $negro);
}

/** PNG RGBA de 8 bits sin entrelazar (los que escribe BERTA), a ['ancho', 'alto', 'pix' => [[r,g,b,a]...]]. */
function rm_leer_png(string $png): array
{
    $pos = 8; $idat = ''; $ihdr = null;
    while ($pos < strlen($png)) {
        $n = unpack('N', substr($png, $pos, 4))[1];
        $tipo = substr($png, $pos + 4, 4);
        if ('IHDR' === $tipo) $ihdr = unpack('Nancho/Nalto/Cbits/Ccolor/Ccomp/Cfiltro/Centrelazado', substr($png, $pos + 8, $n));
        if ('IDAT' === $tipo) $idat .= substr($png, $pos + 8, $n);
        $pos += 12 + $n;
    }
    if (!$ihdr || 8 !== $ihdr['bits'] || 6 !== $ihdr['color'] || 0 !== $ihdr['entrelazado']) {
        throw new RuntimeException('Sólo se leen PNG RGBA de 8 bits sin entrelazar');
    }
    $datos = (string) gzuncompress($idat);
    $fila = 1 + 4 * $ihdr['ancho'];
    $pix = array();
    for ($y = 0; $y < $ihdr['alto']; $y++) {
        if ("\0" !== $datos[$y * $fila]) throw new RuntimeException('PNG con filtros: no soportado');
        foreach (array_chunk(array_values(unpack('C*', substr($datos, $y * $fila + 1, $fila - 1))), 4) as $p) $pix[] = $p;
    }
    return array('ancho' => $ihdr['ancho'], 'alto' => $ihdr['alto'], 'pix' => $pix);
}

/** Superpone una imagen con su transparencia; el resultado queda opaco. */
function rm_componer(array &$img, int $ancho, array $capa, int $x0, int $y0): void
{
    foreach ($capa['pix'] as $i => $p) {
        $j = ($y0 + intdiv($i, $capa['ancho'])) * $ancho + $x0 + $i % $capa['ancho'];
        $a = $p[3] / 255;
        for ($c = 0; $c < 3; $c++) $img[$j][$c] = (int) round($p[$c] * $a + $img[$j][$c] * (1 - $a));
    }
}

/** Raster RGB en coma flotante con relleno par-impar y trazos suavizados. */
final class RmLienzo
{
    /** @var float[] */
    private array $r, $g, $b;

    public function __construct(private int $ancho, private int $alto, array $fondo)
    {
        $n = $ancho * $alto;
        $this->r = array_fill(0, $n, (float) $fondo[0]);
        $this->g = array_fill(0, $n, (float) $fondo[1]);
        $this->b = array_fill(0, $n, (float) $fondo[2]);
    }

    private function mezclar(int $i, array $c, float $a): void
    {
        $this->r[$i] += ($c[0] - $this->r[$i]) * $a;
        $this->g[$i] += ($c[1] - $this->g[$i]) * $a;
        $this->b[$i] += ($c[2] - $this->b[$i]) * $a;
    }

    /**
     * Rellena todos los anillos juntos con la regla par-impar (los agujeros de BERTA son anillos interiores). Cada
     * fila se muestrea en RM_SUB subfilas y cada tramo cubre sus píxeles extremos en la fracción que les toca.
     *
     * @param array<int, array<int, array{float, float}>> $anillos en píxeles
     */
    public function rellenar(array $anillos, array $color, float $alfa): void
    {
        $S = RM_SUB;
        $porFila = array(); // subfila donde empieza cada lado => lados [xa, ya, pendiente dx/dy, yb]
        foreach ($anillos as $a) {
            $n = count($a);
            for ($i = 0; $i < $n; $i++) {
                [$xa, $ya] = $a[$i];
                [$xb, $yb] = $a[($i + 1) % $n];
                if ($ya == $yb) continue;
                if ($ya > $yb) { [$xa, $ya, $xb, $yb] = array($xb, $yb, $xa, $ya); }
                $s0 = max(0, (int) ceil($ya * $S - 0.5));
                if ($s0 > ($this->alto * $S) - 1 || $yb * $S - 0.5 < $s0) continue;
                $porFila[$s0][] = array($xa, $ya, ($xb - $xa) / ($yb - $ya), $yb);
            }
        }
        if (!$porFila) return;
        ksort($porFila);
        $activos = array();
        $sub = array_key_first($porFila);
        $fin = $this->alto * $S;
        $cobertura = array();
        $filaActual = intdiv($sub, $S);
        for (; $sub < $fin; $sub++) {
            $fila = intdiv($sub, $S);
            if ($fila !== $filaActual) { $this->volcar($filaActual, $cobertura, $color, $alfa); $cobertura = array(); $filaActual = $fila; }
            $sy = ($sub + 0.5) / $S;
            if (isset($porFila[$sub])) { foreach ($porFila[$sub] as $l) $activos[] = $l; unset($porFila[$sub]); }
            $xs = array();
            foreach ($activos as $j => $l) {
                if ($l[3] <= $sy) { unset($activos[$j]); continue; }
                $xs[] = $l[0] + ($sy - $l[1]) * $l[2];
            }
            if (!$activos && !$porFila) break;
            sort($xs);
            for ($j = 0; $j + 1 < count($xs); $j += 2) {
                $xa = max(0.0, $xs[$j]); $xb = min((float) $this->ancho, $xs[$j + 1]);
                if ($xb <= $xa) continue;
                $ia = (int) floor($xa); $ib = (int) floor($xb);
                if ($ia === $ib) { $cobertura[$ia] = ($cobertura[$ia] ?? 0) + ($xb - $xa) / $S; continue; }
                $cobertura[$ia] = ($cobertura[$ia] ?? 0) + ($ia + 1 - $xa) / $S;
                for ($x = $ia + 1; $x < $ib; $x++) $cobertura[$x] = ($cobertura[$x] ?? 0) + 1 / $S;
                if ($ib < $this->ancho) $cobertura[$ib] = ($cobertura[$ib] ?? 0) + ($xb - $ib) / $S;
            }
        }
        $this->volcar($filaActual, $cobertura, $color, $alfa);
    }

    private function volcar(int $fila, array $cobertura, array $color, float $alfa): void
    {
        if ($fila < 0 || $fila >= $this->alto) return;
        foreach ($cobertura as $x => $c) $this->mezclar($fila * $this->ancho + $x, $color, $alfa * min(1.0, $c));
    }

    /** Contorno de cada anillo, de $grosor píxeles; cada píxel recibe la mayor cobertura de los lados cercanos. */
    public function trazar(array $anillos, array $color, float $alfa, float $grosor): void
    {
        $r = $grosor / 2;
        $cobertura = array();
        foreach ($anillos as $a) {
            $n = count($a);
            for ($i = 0; $i + 1 < $n; $i++) {
                [$xa, $ya] = $a[$i];
                [$xb, $yb] = $a[$i + 1];
                $dx = $xb - $xa; $dy = $yb - $ya; $l2 = $dx * $dx + $dy * $dy;
                $xmin = max(0, (int) floor(min($xa, $xb) - $r - 1)); $xmax = min($this->ancho - 1, (int) ceil(max($xa, $xb) + $r + 1));
                $ymin = max(0, (int) floor(min($ya, $yb) - $r - 1)); $ymax = min($this->alto - 1, (int) ceil(max($ya, $yb) + $r + 1));
                for ($y = $ymin; $y <= $ymax; $y++) {
                    for ($x = $xmin; $x <= $xmax; $x++) {
                        $px = $x + 0.5 - $xa; $py = $y + 0.5 - $ya;
                        $t = $l2 > 0 ? max(0.0, min(1.0, ($px * $dx + $py * $dy) / $l2)) : 0.0;
                        $d = hypot($px - $t * $dx, $py - $t * $dy);
                        $c = min(1.0, $r + 0.5 - $d);
                        if ($c <= 0) continue;
                        $j = $y * $this->ancho + $x;
                        if ($c > ($cobertura[$j] ?? 0)) $cobertura[$j] = $c;
                    }
                }
            }
        }
        foreach ($cobertura as $j => $c) $this->mezclar($j, $color, $alfa * $c);
    }

    public function punto(float $cx, float $cy, float $radio, array $color, float $alfa): void
    {
        for ($y = (int) floor($cy - $radio - 1); $y <= (int) ceil($cy + $radio + 1); $y++) {
            for ($x = (int) floor($cx - $radio - 1); $x <= (int) ceil($cx + $radio + 1); $x++) {
                if ($x < 0 || $y < 0 || $x >= $this->ancho || $y >= $this->alto) continue;
                $c = min(1.0, $radio + 0.5 - hypot($x + 0.5 - $cx, $y + 0.5 - $cy));
                if ($c > 0) $this->mezclar($y * $this->ancho + $x, $color, $alfa * $c);
            }
        }
    }

    /** @return array<int, array{int, int, int, int}> en el formato de inc.leyenda.php */
    public function imagen(): array
    {
        $img = array();
        foreach ($this->r as $i => $v) $img[] = array((int) round($v), (int) round($this->g[$i]), (int) round($this->b[$i]), 255);
        return $img;
    }
}

/**
 * Recorta tierra y fronteras de Natural Earth a la península y alrededores, las simplifica (Douglas-Peucker a
 * 0,004°, unos 400 m, menos de medio píxel en las imágenes del README) y las guarda en $salida.
 */
function rm_construir_mapa_base(string $tierra, string $fronteras, string $salida): void
{
    $caja = array(-14.0, 32.0, 10.0, 48.0); // oeste, sur, este, norte
    $tol = 0.004;
    $land = $borders = array();
    foreach (json_decode((string) file_get_contents($tierra), true)['features'] as $f) {
        $g = $f['geometry'];
        $polys = 'Polygon' === $g['type'] ? array($g['coordinates']) : $g['coordinates'];
        foreach ($polys as $poly) foreach ($poly as $anillo) {
            $a = rm_recortar_anillo($anillo, $caja);
            if (count($a) < 3) continue;
            $a = rm_simplificar($a, $tol);
            if (count($a) >= 3) $land[] = rm_redondear($a);
        }
    }
    foreach (json_decode((string) file_get_contents($fronteras), true)['features'] as $f) {
        $g = $f['geometry'];
        $lineas = 'LineString' === $g['type'] ? array($g['coordinates']) : $g['coordinates'];
        foreach ($lineas as $linea) {
            $tramo = array();
            foreach ($linea as $p) {
                $dentro = $p[0] >= $caja[0] && $p[0] <= $caja[2] && $p[1] >= $caja[1] && $p[1] <= $caja[3];
                if ($dentro) { $tramo[] = $p; continue; }
                if (count($tramo) > 1) $borders[] = rm_redondear(rm_simplificar($tramo, $tol));
                $tramo = array();
            }
            if (count($tramo) > 1) $borders[] = rm_redondear(rm_simplificar($tramo, $tol));
        }
    }
    $json = json_encode(array(
        'source' => 'Natural Earth 1:10m ne_10m_land and ne_10m_admin_0_boundary_lines_land (public domain), clipped to '
            . implode(',', $caja) . ' and simplified to ' . $tol . ' deg by tests/measurements/readme_maps.php --basemap',
        'land' => $land,
        'borders' => $borders,
    ));
    if (!is_dir(dirname($salida))) mkdir(dirname($salida), 0777, true);
    file_put_contents($salida, $json);
    echo "$salida: " . count($land) . " anillos de tierra, " . count($borders) . " fronteras, " . strlen($json) . " bytes\n";
}

/** Sutherland-Hodgman contra la caja [oeste, sur, este, norte]; el anillo de entrada puede venir cerrado. */
function rm_recortar_anillo(array $anillo, array $caja): array
{
    if ($anillo && $anillo[0] == end($anillo)) array_pop($anillo);
    $bordes = array(
        array(0, $caja[0], true), array(0, $caja[2], false), array(1, $caja[1], true), array(1, $caja[3], false),
    );
    foreach ($bordes as [$eje, $limite, $minimo]) {
        $entrada = $anillo;
        $anillo = array();
        $n = count($entrada);
        if (0 === $n) break;
        $dentro = fn(array $p): bool => $minimo ? $p[$eje] >= $limite : $p[$eje] <= $limite;
        for ($i = 0; $i < $n; $i++) {
            $p = $entrada[$i];
            $q = $entrada[($i + $n - 1) % $n];
            $corte = function () use ($p, $q, $eje, $limite): array {
                $t = ($limite - $q[$eje]) / ($p[$eje] - $q[$eje]);
                return array($q[0] + $t * ($p[0] - $q[0]), $q[1] + $t * ($p[1] - $q[1]));
            };
            if ($dentro($p)) {
                if (!$dentro($q)) $anillo[] = $corte();
                $anillo[] = $p;
            } elseif ($dentro($q)) {
                $anillo[] = $corte();
            }
        }
    }
    return $anillo;
}

/** Douglas-Peucker sin recursión (los anillos de costa tienen decenas de miles de puntos). */
function rm_simplificar(array $p, float $tol): array
{
    $n = count($p);
    if ($n < 3) return $p;
    $guardar = array_fill(0, $n, false);
    $guardar[0] = $guardar[$n - 1] = true;
    $pila = array(array(0, $n - 1));
    while ($pila) {
        [$a, $b] = array_pop($pila);
        $dx = $p[$b][0] - $p[$a][0]; $dy = $p[$b][1] - $p[$a][1]; $l = hypot($dx, $dy);
        $max = -1.0; $k = -1;
        for ($i = $a + 1; $i < $b; $i++) {
            $d = $l > 0 ? abs($dy * ($p[$i][0] - $p[$a][0]) - $dx * ($p[$i][1] - $p[$a][1])) / $l
                : hypot($p[$i][0] - $p[$a][0], $p[$i][1] - $p[$a][1]);
            if ($d > $max) { $max = $d; $k = $i; }
        }
        if ($max > $tol) { $guardar[$k] = true; $pila[] = array($a, $k); $pila[] = array($k, $b); }
    }
    $r = array();
    foreach ($p as $i => $q) if ($guardar[$i]) $r[] = $q;
    return $r;
}

function rm_redondear(array $p): array
{
    return array_map(fn($q) => array(round($q[0], 3), round($q[1], 3)), $p);
}
