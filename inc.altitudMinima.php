<?php
declare(strict_types=1);

use Ifsnop\MartinezRueda as MR;

/**
 * Mapa de altitud mínima de cobertura (--altitud-minima[=K]): un solo KML/KMZ donde cada punto se colorea por el
 * nivel más bajo del barrido (-s) en el que tiene cobertura. Es el equivalente vectorial de la tabla de "minimum
 * visible heights" de PREDICT. Se genera uno por radar (en MONO/<radar>/) y, con -2, uno por conjunto (en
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
            $dir = $config['path']['resultados_mono'] . $sensor . DIRECTORY_SEPARATOR;
            $mapas[] = array('trabajo' => altitudMinimaTrabajo($dir), 'prefijo' => altitudMinimaPrefijo(null),
                'radares' => $sensor, 'lista' => array($sensor), 'destino' => $dir . "{$sensor}-altitud-minima-{$rango}", 'k' => null);
        }
    }
    if (null !== $directorioMulti) {
        $k = $config['altitud-minima'];
        $lista = array_values(array_unique($config['sensores']));
        sort($lista);
        $mapas[] = array('trabajo' => altitudMinimaTrabajo($directorioMulti), 'prefijo' => altitudMinimaPrefijo($k),
            'radares' => "Multi " . count($lista) . " radares: " . basename(rtrim($directorioMulti, "/\\")), 'lista' => $lista,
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
        logger(" E> No se pudo guardar >{$fichero}< para el mapa de altitud mínima");
        exit(-1);
    }
}

/** Color KML "aabbggrr" de la rampa, de verde (t = 0, nivel más bajo) a amarillo y rojo (t = 1, el más alto). */
function altitudMinimaColor(float $t): string
{
    $t = max(0.0, min(1.0, $t));
    $r = (int) round(255 * min(1.0, 2 * $t));
    $g = (int) round(255 * min(1.0, 2 * (1 - $t)));
    return sprintf("a0%02x%02x%02x", 0, $g, $r);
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
    $color = fn(int $f): string => altitudMinimaColor(($fl['max'] == $fl['min']) ? 0.0 : ($f - $fl['min']) / ($fl['max'] - $fl['min']));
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
        logger(" N> Altitud mínima {$mapa['radares']}: ningún nivel del barrido tiene cobertura, no se genera mapa");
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

    $opciones = etiquetasOpciones($config, false);
    $nombre = implode(" · ", array_merge(array(
        $mapa['radares'],
        "altitud mínima" . ((null !== $mapa['k']) ? " ≥{$mapa['k']}" : ""),
        "FL{$pad($fl['min'])}–{$pad($fl['max'])}",
    ), array_keys($opciones)));
    $descripcion = KML_descripcion(array(
        (1 == count($mapa['lista']) ? "Radar" : "Radares") => implode(", ", $mapa['lista']),
        "Mapa" => "nivel más bajo del barrido con cobertura" . ((null !== $alMenos) ? " de {$alMenos}" : ""),
        "Barrido" => "FL{$pad($fl['min'])} a FL{$pad($fl['max'])} cada {$fl['step']} (" .
            number_format($fl['min'] * 100.0 * BERTA_FEET_TO_METERS, 0, ',', '.') . " m a " .
            number_format($fl['max'] * 100.0 * BERTA_FEET_TO_METERS, 0, ',', '.') . " m)",
        "Bandas" => count($bandas) . " (FL{$pad(array_key_first($bandas))} a FL{$pad(array_key_last($bandas))})",
        "Área cubierta" => KML_formato_km2($total),
        "Opciones" => $opciones ? implode(", ", $opciones) : "ninguna",
    ));

    // leyenda (sólo dentro del KMZ): hasta BERTA_ALTMIN_FILAS_LEYENDA niveles del barrido repartidos por igual
    $leyenda = "";
    $adjuntos = array();
    if (!$config['disable-kmz']) {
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
    logger(" I> Altitud mínima {$mapa['radares']}: " . count($bandas) . " bandas, " . sprintf('%.1f', $total) . " km², " .
        sprintf('%.2f', microtime(true) - $timer) . " s");
}
