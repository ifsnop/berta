<?php
declare(strict_types=1);

const BERTA_PERMISOS = 0775;

/**
 *
 * Flujo de trabajo de las llamadas para generar KML, desde las distintas partes
 * del código que necesitan generar salida.
 *
 * La mono queda integrada junto con el resto de llamadas, antes se usaba CreaKML3/4
 *
 * mono: normalizePolygonsForKML ->                                      KML_normalized2KML ->                      KML_generate_full_kml -> creaCarpetaResultados -> KMZ_write
 * multi: multicobertura ->               KML_normalizePolygonsForKML -> KML_normalized2KML -> KML_create_folder -> KML_generate_full_kml -> creaCarpetaResultados -> KMZ_write
 * unica: multicobertura -> crea_unica -> KML_normalizePolygonsForKML -> KML_normalized2KML -> KML_create_folder -> KML_generate_full_kml -> creaCarpetaResultados -> KMZ_write
 *
 */

/**
 * Utiliza uno o varios placemark dentro de una o varias folders y completa el formato kml
 * 
 * @param string $kml contenido a insertar en un kml completo
 * @param string $nivelVuelo nivel de vuelo en 100ft para añadir al nombre del kml
 */
function KML_generate_full_kml(string $kml, string $nivelVuelo = "") {

    if ( !empty($nivelVuelo) )
        $nivelVuelo = "-" . $nivelVuelo;

    $kmlHeader =                    "<?xml version=\"1.0\" encoding=\"UTF-8\"?>" .
                          PHP_EOL . "<kml xmlns=\"http://www.opengis.net/kml/2.2\" xmlns:gx=\"http://www.google.com/kml/ext/2.2\" xmlns:kml=\"http://www.opengis.net/kml/2.2\" xmlns:atom=\"http://www.w3.org/2005/Atom\">" .
                          PHP_EOL . "<Document>" .
                          PHP_EOL . "  <name>BERTA{$nivelVuelo}</name>" .
                          PHP_EOL . KML_generate_styles();
  
    $kmlFooter =          "</Document>" .
                          PHP_EOL . "</kml>" .
                          PHP_EOL;


    return $kmlHeader . $kml . $kmlFooter;
}

function KML_generate_styles()
{
    $kml_styles = "";
    for($level = 0; $level < 5; $level++) {
        $rgb = KML_get_rgb_from_coverageLevel($level);
        $kml_styles .=              "  <Style id=\"transparentPoly-{$level}\">" .
            PHP_EOL . "    <LineStyle><color>{$rgb['line']}</color><width>{$rgb['width']}</width></LineStyle>" .
            PHP_EOL . "    <PolyStyle><color>{$rgb['poly']}</color></PolyStyle>" .
            PHP_EOL . "  </Style>" . PHP_EOL;
    }
    return $kml_styles;
}

function KML_check_coverage_levels(int &$coverageLevel) {
    $coverage_levels = array(0 => "unica", "mono", "doble", "triple", "cuadruple");
    if ( $coverageLevel >= count($coverage_levels) ) {
        $coverageLevel = count($coverage_levels)-1;
        return $coverage_levels[count($coverage_levels)-1];
    } else if ( $coverageLevel < 0 ) {
        debug_print_backtrace(); die("deprecated " . __FUNCTION__ . " in " . __FILE__ . " at line " . __LINE__ . PHP_EOL);
    } else {
        $coverageLevel = (int)$coverageLevel;
        return $coverage_levels[$coverageLevel];
    }
}

/**
 * Mete varios placemarks en una carpeta
 * 
 * @param string $folder_name Nombre de la carpeta que se genera para el kml
 * @param string $kml uno o más placemarks para meter en carpeta
 */
function KML_create_folder(string $folder_name, string $kml) {

    $kmlFolder = "<Folder>" .
        PHP_EOL . "  <name>{$folder_name}</name>" .
        PHP_EOL . "  <open>0</open>" .
        PHP_EOL . $kml .
        PHP_EOL . "</Folder>" .
        PHP_EOL;

    return $kmlFolder;
}

/**
 * Solo genera el KML necesario para un polígono
 * @param string $altMode "clampToGround|clampToSeaFloor|RelativeToGround|absolute" (ENTRADA)
 */
function KML_normalized2KML(array $multi_polygons, int $coverageLevel, array $sensors, int $fl, string $altMode = "clampToGround")
{
    KML_check_coverage_levels($coverageLevel);
    $flm = round($fl * 100.0 * BERTA_FEET_TO_METERS, 2);
    $flWithPad = str_pad((string) $fl, 3, "0", STR_PAD_LEFT);
    $radarWithFl = implode(',', $sensors) . "-" . $flWithPad;
    $kml = "";

    $kmlPlacemark =    "  <Placemark>" .
        PHP_EOL . "    <name>{$radarWithFl}</name>" .
        PHP_EOL . "    <visibility>0</visibility>" .
        PHP_EOL . "    <styleUrl>#transparentPoly-{$coverageLevel}</styleUrl>" .
        PHP_EOL . "    <MultiGeometry>";

    $kmlPolygonHeader =   PHP_EOL . "      <Polygon>" .
        PHP_EOL . "        <extrude>1</extrude>" .
        PHP_EOL . "        <altitudeMode>{$altMode}</altitudeMode>" .
        PHP_EOL . "        <outerBoundaryIs><LinearRing><coordinates>" . PHP_EOL;

    $kmlPolygonFooter_1 = PHP_EOL . "        </coordinates></LinearRing></outerBoundaryIs>";
    $kmlInnerHeader =     PHP_EOL . "        <innerBoundaryIs><LinearRing><coordinates>" . PHP_EOL;
    $kmlInnerFooter =     PHP_EOL . "        </coordinates></LinearRing></innerBoundaryIs>";
    $kmlPolygonFooter_2 = PHP_EOL . "      </Polygon>";

    $kmlPlacemarkFooter = PHP_EOL . "    </MultiGeometry>" .
        PHP_EOL . "  </Placemark>";

    $kml .= $kmlPlacemark;
    foreach ($multi_polygons as $polygons) {
        $outer = true;
        $kmlOuter = "";
        foreach ($polygons as $polygon) {
            if ($outer) {
                $polygon = ramer_douglas_peucker($polygon, BERTA_RAMER_DOUGLAS_PEUCKER_PRECISION);
                $outer = false;
                foreach ($polygon as $p) {
                    $kmlOuter .= $p[1] . "," . $p[0] . "," . $flm . " ";
                }
                $kml .= $kmlPolygonHeader . $kmlOuter . $kmlPolygonFooter_1;
            } else {
                // aquí se ejecutan el resto de polígonos que seran agujeros del primero
                $kmlInner = "";
                foreach ($polygon as &$p_inside) {
                    $kmlInner .=  $p_inside[1] . "," . $p_inside[0] . "," . $flm . " ";
                }
                if ("" != $kmlInner) {
                    $kml .= $kmlInnerHeader . $kmlInner . $kmlInnerFooter;
                } else {
                    die("NO PUEDE SER");
                }
            }
        }
        $kml .= $kmlPolygonFooter_2;
    }
    $kml .= $kmlPlacemarkFooter;
    return $kml;
}

/**
 * Entrada:
 * $polygons = [
 *   [ [ lat, lon ], ... cerrado ],
 *   ...
 * ]
 *
 * Salida:
 * [
 *   [
 *     [... CCW ...], // 'outer' 
 *     [ // 'inners'
 *          [... CW ...],
 *          ...
 *     ]
 *   ],
 *   ...
 * ]
 *
 * Regla:
 * - Nivel 0 = exterior
 * - Nivel 1 = agujero
 * - Nivel 2 = nuevo exterior
 */
function KML_normalizePolygonsForKML(array $polygons): array
{
    $items = [];

    foreach ($polygons as $poly) {
        if (!is_array($poly)) continue;
        if (count($poly) < 3) continue;

        if (!isClosed($poly)) {
            $poly[] = $poly[0];
        }

        $items[] = [
            'poly' => $poly,
            'area' => abs(signedArea($poly)),
            'parent' => null,
            'depth' => 0
        ];
    }

    // ordenar grandes primero
    // usort($items, fn($a, $b) => $b['area'] <=> $a['area']);

    usort($items, function ($a, $b) {
        return $b['area'] <=> $a['area'];
    });

    $n = count($items);

    // detectar contención directa: el contenedor de cada anillo es el más pequeño de los mayores que lo contiene
    for ($i = 0; $i < $n; $i++) {

        for ($j = $i - 1; $j >= 0; $j--) {

            if (anilloDentroDe($items[$i]['poly'], $items[$j]['poly'])) {
                $items[$i]['parent'] = $j;
                break;
            }
        }
    }

    // calcular profundidad
    for ($i = 0; $i < $n; $i++) {
        $depth = 0;
        $p = $items[$i]['parent'];

        while ($p !== null) {
            $depth++;
            $p = $items[$p]['parent'];
        }

        $items[$i]['depth'] = $depth;
    }

    $result = [];

    // crear exteriores válidos: depth par (0,2,4...)
    foreach ($items as $idx => $item) {

        if ($item['depth'] % 2 === 0) {

            $outer = ensureCCW($item['poly']);
            /*
            $result[$idx] = [
                'outer' => $outer,
                'inners' => []
            ];
            */
            $result[$idx] = [$outer];
        }
    }

    // asignar agujeros: depth impar (1,3,5...)
    foreach ($items as $idx => $item) {

        if ($item['depth'] % 2 === 1) {

            // buscar ancestro exterior inmediato
            $p = $item['parent'];

            while ($p !== null && ($items[$p]['depth'] % 2 === 1)) {
                $p = $items[$p]['parent'];
            }

            if ($p !== null && isset($result[$p])) {
                // $result[$p]['inners'][] = ensureCW($item['poly']);
                $result[$p][] = ensureCW($item['poly']);
            }
        }
    }

    return array_values($result);
}

/* =======================================================
   GEOMETRÍA
======================================================= */

/*
 * Calcula el área de la figura
 * Helper de normalizePolygonsForKML
 */
function signedArea(array $poly): float
{
    $sum = 0.0;
    $n = count($poly);

    for ($i = 0; $i < $n - 1; $i++) {
        $x1 = $poly[$i][1]; // longitude
        $y1 = $poly[$i][0]; // latitude

        $x2 = $poly[$i + 1][1]; // longitude
        $y2 = $poly[$i + 1][0]; // latitude

        $sum += ($x1 * $y2) - ($x2 * $y1);
    }

    return $sum / 2.0;
}
/*
 * Helper de normalizePolygonsForKML
 */
function isClosed(array $poly): bool
{
    $a = $poly[0];
    $b = $poly[count($poly) - 1];

    return $a[0] == $b[0] && $a[1] == $b[1];
}
/*
 * Helper de normalizePolygonsForKML
 */
function ensureCCW(array $poly): array
{
    return signedArea($poly) > 0 ? $poly : array_reverse($poly);
}
/*
 * Helper de normalizePolygonsForKML
 */
function ensureCW(array $poly): array
{
    return signedArea($poly) < 0 ? $poly : array_reverse($poly);
}
/**
 * Helper de KML_normalizePolygonsForKML: ¿el anillo $a está dentro del anillo $b?
 *
 * Los anillos de un polígono válido no se cruzan, así que todos los vértices de $a quedan del mismo lado de
 * $b, salvo los que tocan su borde: un hueco puede tocar a su anillo exterior en uno o varios vértices (por
 * ejemplo, la zona triple rodeada por dos celdas dobles que se tocan en dos puntos). Antes se usaba siempre
 * el primer vértice; si era uno de esos puntos de contacto, pointInPolygon() respondía «fuera», el hueco se
 * convertía en otro polígono exterior y quedaba relleno (X7). Ahora se decide con el primer vértice de $a
 * que no está sobre el borde de $b.
 *
 * @param array $a anillo [[lat, lon], ...]
 * @param array $b anillo candidato a contenerlo
 * @return bool true si $a está dentro de $b
 */
function anilloDentroDe(array $a, array $b): bool
{
    $n = count($b);
    foreach ($a as $p) {
        if (!puntoSobreBorde($p, $b, $n)) {
            return pointInPolygon($p[0], $p[1], $b, $n);
        }
    }
    // degenerado: todos los vértices de $a sobre el borde de $b (anillos coincidentes); se decide con el primero
    return pointInPolygon($a[0][0], $a[0][1], $b, $n);
}

/**
 * Helper de anilloDentroDe: ¿el punto [lat, lon] está sobre algún lado del anillo, con tolerancia $tol en
 * grados (1e-10° ≈ 0,01 mm)?
 */
function puntoSobreBorde(array $p, array $poly, int $n, float $tol = 1e-10): bool
{
    [$y, $x] = $p;
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$y1, $x1] = $poly[$j];
        [$y2, $x2] = $poly[$i];
        if ($x < min($x1, $x2) - $tol || $x > max($x1, $x2) + $tol || $y < min($y1, $y2) - $tol || $y > max($y1, $y2) + $tol) {
            continue;
        }
        $len = hypot($x2 - $x1, $y2 - $y1);
        if (0.0 == $len) {
            if (hypot($x - $x1, $y - $y1) <= $tol) return true;
            continue;
        }
        // distancia del punto a la recta del lado
        if (abs(($x2 - $x1) * ($y - $y1) - ($y2 - $y1) * ($x - $x1)) / $len <= $tol) return true;
    }
    return false;
}
/*
    * Test if point is inside polygon
    * @param float $x latitude
    * @param float $y longitude
    * @param array $poly list of points [[lat, lon], ...] doesn't need to be closed
    * @param int $n number of points in poly
    * @return bool true if inside
    */
function pointInPolygon(float $y, float $x, array &$poly, int $n): bool
{
    // Devuelve:
    //  true  -> dentro
    //  false  -> fuera
    //  exception -> sobre el borde 
    
    $inside = false;
    // $x = $p[1]; // lon
    // $y = $p[0]; // lat
    // $n = count($poly);
                
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $xi = $poly[$i][1];
        $yi = $poly[$i][0];

        $xj = $poly[$j][1];
        $yj = $poly[$j][0];
       
        $intersect =
            (($yi > $y) != ($yj > $y)) &&
            ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi)) + $xi);

        if ($intersect) {
            $inside = !$inside;
        }
        
    }
    return $inside;
}

function KML_write(string $filename, string $FL, string $content, bool $disableKmz = false)
{

    if (true === $disableKmz || !class_exists('ZipArchive')) {
        // generar kml y volver
        logger(" V> Guardando fichero {$filename}{$FL}.kml");
        if (false === ($ret = @file_put_contents("{$filename}{$FL}.kml", $content))) {
            logger(" E> Problema al guardar {$filename}{$FL}.kml");
            exit(-1);
            //return false;
        }

        return true;
    }
    $base = "{$filename}{$FL}"; // mismo nombre que la rama KML, con el nivel de vuelo (O1)
    logger(" V> Guardando fichero {$base}.kmz");

    $zip = new ZipArchive();
    // open() devuelve true o un código de error entero (que también es "verdadero")
    $res = $zip->open("{$base}.kmz", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($res !== true) {
        logger(" E> No se puede crear el fichero {$base}.kmz (código ZipArchive {$res})");
        exit(-1);
    }
    // dentro del zip solo el nombre del fichero, sin la ruta
    if (!$zip->addFromString(basename($base) . ".kml", $content) || !$zip->close()) {
        logger(" E> Problema al guardar {$base}.kmz");
        exit(-1);
    }

    return true;
}



/**
 * Nombre corto de un sensor para el directorio de un conjunto multiradar: los 4 primeros caracteres y el
 * último, porque varios radares sólo se distinguen al final (paracuellos1 -> para1, paracuellos2 -> para2),
 * más "-psr" para el radar primario. Los nombres de 5 caracteres o menos se usan enteros.
 * Sólo se usa para el nombre del directorio: dentro del KML cada radar conserva su nombre completo (O2).
 */
function nombreCortoSensor(string $sensor): string
{
    $psr = str_ends_with($sensor, '-psr');
    $base = $psr ? substr($sensor, 0, -4) : $sensor;
    $corto = strlen($base) <= 5 ? $base : substr($base, 0, 4) . substr($base, -1);
    return $corto . ($psr ? '-psr' : '');
}

/**
 * Directorio de salida multiradar de un conjunto de sensores, dentro de $base (RESULTADOS/MULTI/): los nombres
 * cortos de los sensores, ordenados por nombre completo y unidos con "_" (por ejemplo alcoa_monfe_para1/).
 * Dentro se escribe sensores.txt con los nombres completos, uno por línea. Antes, todos los conjuntos
 * escribían RESULTADOS/MULTI/<FL>.kml y cada ejecución pisaba la anterior (O2).
 *
 * Se añade "-" y 8 caracteres del sha1 de la lista completa cuando dos sensores del conjunto tienen el mismo
 * nombre corto, cuando el nombre pasa de 120 caracteres (se recorta antes) o cuando el directorio ya existe con
 * otro sensores.txt (otro conjunto con los mismos nombres cortos), para que un conjunto nunca pise a otro.
 *
 * @param array $sensores nombres de los sensores pedidos (-r)
 * @param string $base directorio padre, terminado en separador
 * @return string ruta del directorio, terminada en separador, ya creada
 */
function directorioMultiradar(array $sensores, string $base): string
{
    $sensores = array_values(array_unique($sensores));
    sort($sensores);
    $lista = implode(PHP_EOL, $sensores) . PHP_EOL;
    $cortos = array_map('nombreCortoSensor', $sensores);
    $nombre = implode('_', $cortos);
    $hash = substr(sha1(implode(',', $sensores)), 0, 8);
    if (count(array_unique($cortos)) !== count($cortos) || strlen($nombre) > 120) {
        $nombre = rtrim(substr($nombre, 0, 110), '_') . '-' . $hash;
    }
    $ruta = $base . $nombre . DIRECTORY_SEPARATOR;
    $fichero = $ruta . 'sensores.txt';
    if (is_file($fichero) && file_get_contents($fichero) !== $lista && !str_ends_with($nombre, '-' . $hash)) {
        $nombre .= '-' . $hash; // otro conjunto con los mismos nombres cortos ya usa este directorio
        $ruta = $base . $nombre . DIRECTORY_SEPARATOR;
        $fichero = $ruta . 'sensores.txt';
    }
    crearCarpetaResultados($ruta);
    if (!is_file($fichero) && false === @file_put_contents($fichero, $lista)) {
        logger(" E> No se puede escribir {$fichero}");
        exit(-1);
    }
    logger(" I> Salida multiradar en >{$ruta}< (" . implode(', ', $sensores) . ")");
    return $ruta;
}

/**
 * Funcion para crear una carpeta con los resultados para cada radar
 * 
 * @param string $ruta  (ENTRADA)
 * @return boolean para comprobar si la funcion a tenido exito o no (SALIDA)
 */
function crearCarpetaResultados(string $ruta)
{

    if (!is_dir($ruta)) {
        logger(" D> Creando carpeta >{$ruta}<");
        //clearstatcache();
        //$ruta = $ruta ."/". $radar['site'] . "/"; // /home/eval/berta/RESULTADOS/LE_VALLADOLID 
        if (mkdir($ruta, BERTA_PERMISOS, true)) {
            logger(" D> Carpeta >{$ruta}< creada correctamente");
            return true;
        } else {
            logger(" E> Error creando carpeta >{$ruta}<");
            exit(-1);
            // return false;
        }
    }

    return true;
}

/*
 * Helper de creaKML
 */
function KML_get_rgb_from_coverageLevel(int $coverageLevel, string &$coverageLevelAppend = ""): array
{
    switch ($coverageLevel) {
        case 0: // unica
        case 1: // mono
            // $rgb = "e6ff9724"; // Rascal
            $rgb = ['poly' => "7d00ff00", 'line' => "80ffffff", 'width' => 1.5];
            break;
        case 2: // doble
            // $rgb = "e63559a5"; // Rascal
            $rgb = ['poly' => "99004C98", 'line' => "80ffffff", 'width' => 1.5];
            break;
        case 3: // triple
            // $rgb = "e69977de"; // Rascal
            $rgb = ['poly' => "997F00FF", 'line' => "80ffffff", 'width' => 1.5];
            break;
        case 4: // cuadruple
            // $rgb = "e67bf600"; // Rascal
            $rgb = ['poly' => "B30055FF", 'line' => "", 'width' => 0];
            break;
        default:  // más de cuadruple
            // $rgb = "e67bf600"; // Rascal
            $rgb = ['poly' => "B30055FF", 'line' => "", 'width' => 0];
    }
    return $rgb;
}
