<?php
declare(strict_types=1);

use Ifsnop\MartinezRueda as MR;

/**
 * Mapa de altitud mínima de cobertura (--min-altitude[=K]): un solo KML/KMZ donde cada punto se colorea por el
 * nivel más bajo del barrido (-s) en el que tiene cobertura. Es el equivalente vectorial de la tabla de "minimum
 * visible heights" de PREDICT. Se genera uno por radar (en MONO/<radar>/, o en MONO/ con --mono-layout level) y, con -2, uno por conjunto (en
 * MULTI/<conjunto>/) con la zona cubierta por al menos K radares (K = 1 por defecto).
 *
 * Cómo se calcula. Con C_i la cobertura del nivel i y los niveles de abajo arriba:
 *     banda_i   = C_i − acumulado     (puntos que se cubren por primera vez en el nivel i)
 *     acumulado = acumulado ∪ C_i
 * Las bandas no se solapan y su unión es la de todos los niveles. Son dos operaciones de polígonos por nivel, sin
 * rasterizar. Por encima del radar la cobertura puede perderse al subir (cono de silencio): el mapa muestra el
 * nivel mínimo, no dónde se pierde.
 *
 * Cada nivel guarda su C_i (MR\Polygon serializado) en un directorio de trabajo de la salida y la acumulación,
 * que es secuencial, se hace una vez al final: así funciona igual con y sin -j (cada proceso guarda sus niveles
 * y el coordinador hace la pasada final). Donde dos bordes casi coinciden la resta deja astillas de menos de
 * 0,01 km²; se conservan, porque filtrarlas dejaría huecos y sólo se ven al acercarse mucho.
 */

const BERTA_ALTMIN_TRABAJO = '.altitud-minima';
const BERTA_ALTMIN_LEYENDA = 'leyenda-altitud.png';
const BERTA_ALTMIN_FILAS_LEYENDA = 8;

/** Directorio de trabajo de un mapa: dentro de la carpeta del radar (mono) o del conjunto (multi). */
function altitudMinimaTrabajo(string $directorio): string
{
    return $directorio . BERTA_ALTMIN_TRABAJO . DIRECTORY_SEPARATOR;
}

/**
 * Directorio del mapa de altitud mínima de un radar y su directorio de trabajo. Con --mono-layout sensor o both,
 * en MONO/<radar>/, como sus ficheros por nivel. Con level no hay carpeta por radar: el mapa va en MONO/ (su nombre
 * ya lleva el del radar) y el trabajo en MONO/.altitud-minima-<radar>/, que se borra al terminar.
 *
 * @return array{destino: string, trabajo: string}
 */
function altitudMinimaDirectoriosMono(array $config, string $sensor): array
{
    $mono = $config['path']['resultados_mono'];
    if ('level' === ($config['mono-layout'] ?? 'both')) {
        return array('destino' => $mono, 'trabajo' => $mono . BERTA_ALTMIN_TRABAJO . "-{$sensor}" . DIRECTORY_SEPARATOR);
    }
    $dir = $mono . $sensor . DIRECTORY_SEPARATOR;
    return array('destino' => $dir, 'trabajo' => altitudMinimaTrabajo($dir));
}

/** Prefijo de los ficheros de nivel de un mapa multi ("k2-"); los mapas mono no llevan. */
function altitudMinimaPrefijo(?int $k): string
{
    return (null === $k) ? "" : "k{$k}-";
}

/**
 * Mapas que pide esta ejecución: uno por radar si se genera la monoradar y, con -2, uno por conjunto.
 *
 * @return array<int, array{trabajo: string, prefijo: string, radares: string, lista: string[], destino: string, k: ?int}>
 */
function altitudMinimaMapas(array $config, ?string $directorioMulti): array
{
    if ($config['altitud-minima'] < 1) {
        return array();
    }
    $fl = $config['fl'];
    $rango = "FL" . str_pad((string) $fl['min'], 3, "0", STR_PAD_LEFT) . "-" . str_pad((string) $fl['max'], 3, "0", STR_PAD_LEFT);
    $mapas = array();
    if (!empty($config['mode']['monoradar'])) {
        foreach (array_unique($config['sensores']) as $sensor) {
            $dirs = altitudMinimaDirectoriosMono($config, $sensor);
            $mapas[] = array('trabajo' => $dirs['trabajo'], 'prefijo' => altitudMinimaPrefijo(null),
                'radares' => $sensor, 'conjunto' => $sensor, 'lista' => array($sensor), 'destino' => $dirs['destino'] . "{$sensor}-altitud-minima-{$rango}", 'k' => null);
        }
    }
    if (null !== $directorioMulti) {
        $k = $config['altitud-minima'];
        $lista = array_values(array_unique($config['sensores']));
        sort($lista);
        $mapas[] = array('trabajo' => altitudMinimaTrabajo($directorioMulti), 'prefijo' => altitudMinimaPrefijo($k),
            'radares' => "Multi " . count($lista) . " radares: " . basename(rtrim($directorioMulti, "/\\")),
            'conjunto' => basename(rtrim($directorioMulti, "/\\")), 'lista' => $lista,
            'destino' => $directorioMulti . "altitud-minima-k{$k}-{$rango}", 'k' => $k);
    }
    return $mapas;
}

/** Borra los directorios de trabajo (sólo los ficheros de nivel que escribe BERTA). */
function altitudMinimaLimpiar(array $mapas): void
{
    foreach ($mapas as $mapa) {
        foreach (array_merge(glob($mapa['trabajo'] . "*.ser") ?: array(), glob($mapa['trabajo'] . "*.tmp*") ?: array()) as $f) {
            @unlink($f);
        }
        @rmdir($mapa['trabajo']);
    }
}

/** Polígono a partir de los anillos de una cobertura monoradar, como en init_polygons(); null si no queda ninguno. */
function poligonoDeAnillos($anillos): ?MR\Polygon
{
    if (!is_array($anillos)) {
        return null;
    }
    $validos = array();
    foreach ($anillos as $anillo) {
        if (is_array($anillo) && count($anillo) >= 3) {
            $validos[] = ramer_douglas_peucker($anillo, BERTA_RAMER_DOUGLAS_PEUCKER_PRECISION);
        }
    }
    return $validos ? MR\Polygon::create()->fillFromArray($validos) : null;
}

/** Guarda la cobertura de un nivel para la pasada final. Un nivel sin cobertura no guarda nada. */
function altitudMinimaGuardarNivel(string $trabajo, string $prefijo, int $fl, ?MR\Polygon $cobertura): void
{
    if (null === $cobertura || 0 == $cobertura->numPoints) {
        return;
    }
    crearCarpetaResultados($trabajo);
    $fichero = $trabajo . $prefijo . "FL" . str_pad((string) $fl, 3, "0", STR_PAD_LEFT) . ".ser";
    if (!escribirAtomico($fichero, serialize($cobertura))) {
        logger(NivelLog::Error, "No se pudo guardar >{$fichero}< para el mapa de altitud mínima");
        exit(-1);
    }
}

/**
 * Paletas de --palette para el mapa de altitud mínima, todas publicadas y de uso extendido. El primer color es el
 * del nivel más bajo del barrido y el último el del más alto:
 * - matplotlib (uniformes a la vista, legibles con daltonismo): viridis (por defecto), plasma, inferno, magma y
 *   cividis, de claro a oscuro.
 * - turbo (Google, 2019): arcoíris corregido, la que más tonos distingue; de azul oscuro a rojo oscuro.
 * - thermal (cmocean, Thyng et al. 2016): escala de temperatura de oceanografía; de azul muy oscuro a amarillo.
 * - rdylbu y spectral (ColorBrewer, Brewer): escalas de temperatura de los mapas meteorológicos; de azul (frío)
 *   a rojo (cálido).
 * - coolwarm (Moreland, 2009): de azul a rojo pasando por un gris claro.
 * - cubehelix (Green, 2011): gira por todo el círculo de tonos; de claro a oscuro.
 * Se interpolan entre sus puntos de control publicados (en viridis, inferno y magma sin el extremo negro);
 * cubehelix usa su fórmula (sin negro ni blanco).
 *
 * Cada entrada: puntos de control "#rrggbb" del 0 al 1 y el tramo [desde, hasta] que se recorre del nivel más
 * bajo al más alto (desde > hasta recorre la lista al revés).
 */
const BERTA_ALTMIN_PALETAS_DATOS = array(
    'viridis' => array(array('#440154', '#482878', '#3e4989', '#31688e', '#26828e', '#1f9e89', '#35b779', '#6ece58', '#b5de2b', '#fde725'), 1.0, 0.15),
    'plasma' => array(array('#0d0887', '#41049d', '#6a00a8', '#8f0da4', '#b12a90', '#cc4778', '#e16462', '#f2844b', '#fca636', '#fcce25', '#f0f921'), 1.0, 0.0),
    'inferno' => array(array('#000004', '#1b0c41', '#4a0c6b', '#781c6d', '#a52c60', '#cf4446', '#ed6925', '#fb9b06', '#f7d13d', '#fcffa4'), 0.95, 0.2),
    'magma' => array(array('#000004', '#140e36', '#3b0f70', '#641a80', '#8c2981', '#b73779', '#de4968', '#f7705c', '#fe9f6d', '#fecf92', '#fcfdbf'), 0.95, 0.15),
    'cividis' => array(array('#00224e', '#123570', '#3b496c', '#575d6d', '#707173', '#8a8779', '#a69d75', '#c4b56c', '#e4cf5b', '#fee838'), 1.0, 0.0),
    'turbo' => array(array('#30123b', '#4145ab', '#4675ed', '#39a2fc', '#1bcfd4', '#24eca6', '#61fc6c', '#a4fc3b', '#d1e834', '#f3c63a', '#fe9b2d', '#f36315', '#d93806', '#b11901', '#7a0402'), 0.0, 1.0),
    'thermal' => array(array('#042333', '#2c3395', '#744992', '#b15f82', '#eb7655', '#fbb43d', '#e8fa5b'), 0.0, 1.0),
    'rdylbu' => array(array('#a50026', '#d73027', '#f46d43', '#fdae61', '#fee090', '#ffffbf', '#e0f3f8', '#abd9e9', '#74add1', '#4575b4', '#313695'), 1.0, 0.0),
    'spectral' => array(array('#9e0142', '#d53e4f', '#f46d43', '#fdae61', '#fee08b', '#ffffbf', '#e6f598', '#abdda4', '#66c2a5', '#3288bd', '#5e4fa2'), 1.0, 0.0),
    'coolwarm' => array(array('#3b4cc0', '#6788ee', '#9abbff', '#c9d7f0', '#edd1c2', '#f7a889', '#e26952', '#b40426'), 0.0, 1.0),
    'cubehelix' => null, // fórmula, ver cubehelix()
);
const BERTA_ALTMIN_PALETAS = array('viridis', 'plasma', 'inferno', 'magma', 'cividis', 'turbo', 'thermal', 'rdylbu', 'spectral', 'coolwarm', 'cubehelix');
const BERTA_ALTMIN_PALETA_DEFECTO = 'viridis';

/** [r, g, b] interpolado linealmente en una lista de colores "#rrggbb" repartidos de 0 a 1. */
function interpolarColores(array $hex, float $x): array
{
    $n = count($hex) - 1;
    $p = max(0.0, min(1.0, $x)) * $n;
    $i = min($n - 1, (int) floor($p));
    $f = $p - $i;
    $a = sscanf($hex[$i], "#%02x%02x%02x");
    $b = sscanf($hex[$i + 1], "#%02x%02x%02x");
    return array_map(fn($k) => (int) round($a[$k] + ($b[$k] - $a[$k]) * $f), array(0, 1, 2));
}

/** [r, g, b] de cubehelix (Green 2011: inicio 0,5, rotación −1,5, tono 1, gamma 1) para la luminosidad $l. */
function cubehelix(float $l): array
{
    $angulo = 2 * M_PI * (0.5 / 3 + 1 - 1.5 * $l);
    $amplitud = $l * (1 - $l) / 2;
    $c = cos($angulo);
    $s = sin($angulo);
    return array_map(fn($v) => (int) round(255 * max(0.0, min(1.0, $v))), array(
        $l + $amplitud * (-0.14861 * $c + 1.78277 * $s),
        $l + $amplitud * (-0.29227 * $c - 0.90649 * $s),
        $l + $amplitud * (1.97294 * $c),
    ));
}

/** Color KML "aabbggrr" de la paleta para t = 0 (nivel más bajo del barrido) a t = 1 (el más alto). */
function altitudMinimaColor(float $t, string $paleta = BERTA_ALTMIN_PALETA_DEFECTO): string
{
    $t = max(0.0, min(1.0, $t));
    if ('cubehelix' === $paleta) {
        $rgb = cubehelix(0.85 - 0.65 * $t);
    } else {
        [$puntos, $desde, $hasta] = BERTA_ALTMIN_PALETAS_DATOS[$paleta] ?? BERTA_ALTMIN_PALETAS_DATOS[BERTA_ALTMIN_PALETA_DEFECTO];
        $rgb = interpolarColores($puntos, $desde + ($hasta - $desde) * $t);
    }
    return sprintf("a0%02x%02x%02x", $rgb[2], $rgb[1], $rgb[0]);
}

/** Genera todos los mapas pedidos y borra los directorios de trabajo. */
function altitudMinimaGenerar(array $config, ?string $directorioMulti): void
{
    $mapas = altitudMinimaMapas($config, $directorioMulti);
    foreach ($mapas as $mapa) {
        altitudMinimaMapa($config, $mapa);
    }
    altitudMinimaLimpiar($mapas);
}

/** Pasada final de un mapa: bandas por nivel, KML con un Placemark por banda y leyenda (sólo en KMZ). */
function altitudMinimaMapa(array $config, array $mapa): void
{
    $timer = microtime(true);
    $fl = $config['fl'];
    $niveles = array();
    for ($f = $fl['min']; $f <= $fl['max']; $f += $fl['step']) {
        $niveles[] = $f;
    }
    $color = fn(int $f): string => altitudMinimaColor(($fl['max'] == $fl['min']) ? 0.0 : ($f - $fl['min']) / ($fl['max'] - $fl['min']), $config['paleta']);
    $pad = fn(int $f): string => str_pad((string) $f, 3, "0", STR_PAD_LEFT);

    $acumulado = null;
    $bandas = array(); // nivel => [anillos normalizados, km²]
    foreach ($niveles as $f) {
        $fichero = $mapa['trabajo'] . $mapa['prefijo'] . "FL" . $pad($f) . ".ser";
        if (!is_file($fichero)) {
            continue;
        }
        $cobertura = unserialize((string) file_get_contents($fichero), array('allowed_classes' => array(MR\Polygon::class, MR\Point::class)));
        if (!($cobertura instanceof MR\Polygon) || 0 == $cobertura->numPoints) {
            continue;
        }
        $banda = (null === $acumulado) ? $cobertura : MR\Algorithm::difference($cobertura, $acumulado);
        $acumulado = (null === $acumulado) ? $cobertura : MR\Algorithm::union($acumulado, $cobertura);
        if ($banda->numPoints > 0) {
            $normalizada = KML_normalizePolygonsForKML($banda->getArray());
            if ($normalizada) {
                $bandas[$f] = array($normalizada, areaElipsoideKm2($normalizada));
            }
        }
    }
    if (!$bandas) {
        logger(NivelLog::Aviso, "Altitud mínima {$mapa['radares']}: ningún nivel del barrido tiene cobertura, no se genera mapa");
        return;
    }

    $total = array_sum(array_column($bandas, 1));
    $alMenos = (null !== $mapa['k'] && $mapa['k'] > 1) ? "al menos {$mapa['k']} radares" : null;
    $estilos = "";
    $placemarks = "";
    $acumuladaKm2 = 0.0;
    foreach ($bandas as $f => [$normalizada, $area]) {
        $acumuladaKm2 += $area;
        $estilos .= "  <Style id=\"altmin-FL{$pad($f)}\">" .
            PHP_EOL . "    <LineStyle><width>0</width></LineStyle>" .
            PHP_EOL . "    <PolyStyle><color>{$color($f)}</color></PolyStyle>" .
            PHP_EOL . "  </Style>" . PHP_EOL;
        $campos = array("Cobertura desde" => KML_formato_nivel($f));
        if (null !== $alMenos) {
            $campos["Radares"] = $alMenos;
        }
        $campos["Área de la banda"] = KML_formato_km2($area) . " (" . KML_formato_porcentaje($area, $total) . " del mapa)";
        $campos["Área cubierta hasta este nivel"] = KML_formato_km2($acumuladaKm2);
        $placemarks .= KML_normalized2KML($normalizada, 1, array(), $f, "clampToGround", KML_descripcion($campos),
            "altmin-FL{$pad($f)}", true, "FL{$pad($f)}");
    }

    $opciones = etiquetasOpciones($config, false, $mapa['lista']);
    $barrido = "FL{$pad($fl['min'])}–{$pad($fl['max'])}";
    $queEs = "altitud mínima" . ((null !== $mapa['k']) ? " ≥{$mapa['k']}" : "");
    // --level-first: "FL010–400 · altitud mínima ≥1 · <conjunto>", sin "Multi N radares: " (ver KML_nombre_documento())
    $nombre = implode(" · ", array_merge(nivelPrimero()
        ? array($barrido, $queEs, $mapa['conjunto'])
        : array($mapa['radares'], $queEs, $barrido), array_keys($opciones)));
    $descripcion = KML_descripcion(array(
        (1 == count($mapa['lista']) ? "Radar" : "Radares") => implode(", ", $mapa['lista']),
        "Mapa" => "nivel más bajo del barrido con cobertura" . ((null !== $alMenos) ? " de {$alMenos}" : ""),
        "Barrido" => "FL{$pad($fl['min'])} a FL{$pad($fl['max'])} cada {$fl['step']} (" .
            number_format(alturaNivelMetros((float) $fl['min']), 0, ',', '.') . " m a " .
            number_format(alturaNivelMetros((float) $fl['max']), 0, ',', '.') . " m)",
        "Bandas" => count($bandas) . " (FL{$pad(array_key_first($bandas))} a FL{$pad(array_key_last($bandas))})",
        "Área cubierta" => KML_formato_km2($total),
        "Paleta" => $config['paleta'],
        "Opciones" => $opciones ? implode(", ", $opciones) : "ninguna",
    ));

    // leyenda (sólo dentro del KMZ y sin --no-legend): hasta BERTA_ALTMIN_FILAS_LEYENDA niveles del barrido repartidos por igual
    $leyenda = "";
    $adjuntos = array();
    if ($config['leyenda'] && !$config['disable-kmz']) {
        $filas = array();
        $n = min(BERTA_ALTMIN_FILAS_LEYENDA, count($niveles));
        for ($i = 0; $i < $n; $i++) {
            $f = $niveles[(1 == $n) ? 0 : (int) round($i * (count($niveles) - 1) / ($n - 1))];
            $filas[] = array('relleno' => $color($f), 'borde' => null, 'texto' => "FL{$pad($f)}");
        }
        $leyenda = KML_leyenda_overlay(BERTA_ALTMIN_LEYENDA);
        $adjuntos[BERTA_ALTMIN_LEYENDA] = leyenda_dibujar("Altitud mínima de cobertura", $filas);
    }

    // los estilos van antes que los elementos (el ScreenOverlay y la carpeta), como pide el esquema KML
    $kml = KML_generate_full_kml($estilos . $leyenda . KML_create_folder("Altitud mínima de cobertura", $placemarks), $nombre, $descripcion);
    KML_write($mapa['destino'], "", $kml, $config['disable-kmz'], $adjuntos);
    logger(NivelLog::Info, "Altitud mínima {$mapa['radares']}: " . count($bandas) . " bandas, " . sprintf('%.1f', $total) . " km², " .
        sprintf('%.2f', microtime(true) - $timer) . " s");
}
