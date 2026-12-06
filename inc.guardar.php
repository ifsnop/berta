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
 * @param string $nombre nombre del documento, el que muestra Google Earth en la lista (ver KML_nombre_documento)
 * @param string $descripcion HTML con los datos completos del cálculo (ver KML_descripcion); sin fecha, para
 *        que la misma entrada dé siempre el mismo fichero
 */
function KML_generate_full_kml(string $kml, string $nombre, string $descripcion = "") {

    // Snippet vacío: sin él, Google Earth copia las primeras líneas de la descripción bajo el nombre en la lista
    $kmlDescripcion = ("" === $descripcion) ? "" :
                          PHP_EOL . "  <Snippet maxLines=\"0\"></Snippet>" .
                          PHP_EOL . "  <description><![CDATA[" . str_replace("]]>", "]]&gt;", $descripcion) . "]]></description>";

    $kmlHeader =                    "<?xml version=\"1.0\" encoding=\"UTF-8\"?>" .
                          PHP_EOL . "<kml xmlns=\"http://www.opengis.net/kml/2.2\" xmlns:gx=\"http://www.google.com/kml/ext/2.2\" xmlns:kml=\"http://www.opengis.net/kml/2.2\" xmlns:atom=\"http://www.w3.org/2005/Atom\">" .
                          PHP_EOL . "<Document>" .
                          PHP_EOL . "  <name>" . htmlspecialchars($nombre, ENT_XML1) . "</name>" .
                          $kmlDescripcion .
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
 * Área en km² de unos polígonos ya normalizados (salida de KML_normalizePolygonsForKML: cada polígono es su
 * anillo exterior seguido de sus agujeros, con puntos [lat, lon] en grados), medida sobre el elipsoide WGS84.
 *
 * Cada latitud se pasa a latitud auténtica (authalic) y el área se calcula en la esfera del mismo área total
 * que el elipsoide (radio Rq), donde la transformación conserva las áreas. Los lados se toman como arcos de
 * círculo máximo de esa esfera: con vértices a pocos km, la diferencia con la geodésica del elipsoide es
 * despreciable. Se usan los anillos completos, antes de la simplificación Ramer-Douglas-Peucker que
 * KML_normalized2KML aplica al dibujar el anillo exterior.
 */
function areaElipsoideKm2(array $normalized): float
{
    static $q = null, $qp, $rq2;
    if (null === $q) {
        $e2 = BERTA_WGS84_F * (2 - BERTA_WGS84_F);
        $e = sqrt($e2);
        $q = fn(float $s): float => (1 - $e2) * ($s / (1 - $e2 * $s * $s) - log((1 - $e * $s) / (1 + $e * $s)) / (2 * $e));
        $qp = $q(1.0);
        $rq2 = BERTA_WGS84_A * BERTA_WGS84_A * $qp / 2;
    }

    $total = 0.0;
    foreach ($normalized as $anillos) {
        $exterior = true;
        foreach ($anillos as $anillo) {
            $n = count($anillo);
            // tan(β/2) y longitud (rad) de cada vértice, con β la latitud auténtica
            $t = array();
            $l = array();
            foreach ($anillo as $p) {
                $beta = asin(max(-1.0, min(1.0, $q(sin(deg2rad((float) $p[0]))) / $qp)));
                $t[] = tan($beta / 2);
                $l[] = deg2rad((float) $p[1]);
            }
            // exceso esférico con signo del anillo: suma, lado a lado, del triángulo que forma cada lado con el polo
            $exceso = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $j = ($i + 1) % $n;
                $dl = $l[$j] - $l[$i];
                if ($dl > M_PI) $dl -= 2 * M_PI;
                elseif ($dl < -M_PI) $dl += 2 * M_PI;
                $exceso += 2 * atan2(tan($dl / 2) * ($t[$i] + $t[$j]), 1 + $t[$i] * $t[$j]);
            }
            $total += ($exterior ? 1 : -1) * abs($exceso);
            $exterior = false;
        }
    }
    return $total * $rq2 / 1e6;
}

/** Nombre del grado de cobertura (número de radares que cubren una zona) para mostrarlo en el KML. */
function nombreGradoCobertura(int $grado): string
{
    $nombres = array(1 => "mono", "doble", "triple", "cuádruple", "quíntuple", "séxtuple", "séptuple", "óctuple", "nónuple", "décuple");
    return $nombres[$grado] ?? "{$grado} radares";
}

/** "1.234,5 km²" */
function KML_formato_km2(float $km2): string
{
    return number_format($km2, 1, ',', '.') . " km²";
}

/** "12,3 %" */
function KML_formato_porcentaje(float $parte, float $total): string
{
    return ($total > 0 ? number_format(100.0 * $parte / $total, 1, ',', '.') : "0,0") . " %";
}

/** "FL100 (3.048 m)" */
function KML_formato_nivel(int $fl): string
{
    return "FL" . str_pad((string) $fl, 3, "0", STR_PAD_LEFT) . " (" . number_format($fl * 100.0 * BERTA_FEET_TO_METERS, 0, ',', '.') . " m)";
}

/**
 * Nombre de un documento KML: lo que distingue el estudio primero y después el nivel y las opciones, unidos
 * con " · " (por ejemplo "barajas · FL100 · cono"). Antes todos se llamaban "BERTA-<FL>" y, con muchos ficheros
 * cargados en Google Earth, no se distinguían.
 *
 * @param string $radares radar (mono) o "Multi N radares: <conjunto>" (multi)
 * @param string[] $etiquetas opciones del cálculo ("cono", "60 NM", "única")
 */
function KML_nombre_documento(string $radares, int $fl, array $etiquetas = array()): string
{
    return implode(" · ", array_merge(array($radares, "FL" . str_pad((string) $fl, 3, "0", STR_PAD_LEFT)), $etiquetas));
}

/**
 * HTML de la descripción de un polígono: una línea por campo ("Área" => "1.234,5 km²") y, detrás, un HTML
 * adicional (la tabla del resumen de áreas). KML_normalized2KML lo mete en <description>.
 *
 * @param array<string, string> $campos etiqueta => valor, en texto plano
 */
function KML_descripcion(array $campos, string $extra = ""): string
{
    $lineas = array();
    foreach ($campos as $etiqueta => $valor) {
        $lineas[] = "<b>" . htmlspecialchars((string) $etiqueta) . ":</b> " . htmlspecialchars($valor);
    }
    return implode("<br>", $lineas) . $extra;
}

/**
 * Tabla HTML con el resumen de áreas de un nivel de vuelo: km² y porcentaje de la unión por grado de cobertura
 * (mono, doble, triple...), y la unión de todos los radares.
 *
 * @param array<int, float> $areasPorGrado grado => km² de la zona cubierta por exactamente ese número de radares
 */
function KML_tabla_resumen_areas(array $areasPorGrado, float $areaUnion, int $fl): string
{
    ksort($areasPorGrado);
    $html = "<p><b>Resumen de áreas " . htmlspecialchars(KML_formato_nivel($fl)) . "</b></p>" .
        "<table border=\"1\" cellpadding=\"3\" cellspacing=\"0\">" .
        "<tr><th>Cobertura</th><th>Radares</th><th>Área</th><th>% de la unión</th></tr>";
    foreach ($areasPorGrado as $grado => $area) {
        $html .= "<tr><td>" . htmlspecialchars(nombreGradoCobertura($grado)) . "</td><td align=\"right\">{$grado}</td>" .
            "<td align=\"right\">" . KML_formato_km2($area) . "</td>" .
            "<td align=\"right\">" . KML_formato_porcentaje($area, $areaUnion) . "</td></tr>";
    }
    $html .= "<tr><td><b>unión</b></td><td align=\"right\">≥1</td><td align=\"right\"><b>" . KML_formato_km2($areaUnion) . "</b></td>" .
        "<td align=\"right\">100,0 %</td></tr></table>";
    return $html;
}

/**
 * Solo genera el KML necesario para un polígono
 * @param string $altMode "clampToGround|clampToSeaFloor|RelativeToGround|absolute" (ENTRADA)
 * @param string $descripcion HTML del globo del polígono (ver KML_descripcion), vacío para no poner descripción
 * @param string $estilo id de un estilo propio (sin '#'); vacío para el del grado de cobertura
 * @param bool $visible si el polígono se ve al abrir el fichero
 * @param ?string $nombre nombre del Placemark; null para "<radares>-<FL>"
 */
function KML_normalized2KML(array $multi_polygons, int $coverageLevel, array $sensors, int $fl, string $altMode = "clampToGround",
    string $descripcion = "", string $estilo = "", bool $visible = false, ?string $nombre = null)
{
    KML_check_coverage_levels($coverageLevel);
    $flm = round($fl * 100.0 * BERTA_FEET_TO_METERS, 2);
    $flWithPad = str_pad((string) $fl, 3, "0", STR_PAD_LEFT);
    $radarWithFl = $nombre ?? (implode(',', $sensors) . "-" . $flWithPad);
    $estilo = ("" === $estilo) ? "transparentPoly-{$coverageLevel}" : $estilo;
    $visibilidad = $visible ? 1 : 0;
    $kml = "";

    // Snippet vacío: sin él, Google Earth copia las primeras líneas de la descripción bajo el nombre en la lista
    $kmlDescripcion = ("" === $descripcion) ? "" :
        PHP_EOL . "    <Snippet maxLines=\"0\"></Snippet>" .
        PHP_EOL . "    <description><![CDATA[" . str_replace("]]>", "]]&gt;", $descripcion) . "]]></description>";

    $kmlPlacemark =    "  <Placemark>" .
        PHP_EOL . "    <name>{$radarWithFl}</name>" .
        PHP_EOL . "    <visibility>{$visibilidad}</visibility>" .
        $kmlDescripcion .
        PHP_EOL . "    <styleUrl>#{$estilo}</styleUrl>" .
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

    // detectar contención directa: el contenedor de cada anillo es el más pequeño de los mayores que lo contiene.
    // Probar cada anillo contra todos los mayores es cuadrático: con los 91.760 anillos de solorzano a FL000 no
    // terminaba (y con -j dejaba al coordinador esperando). Un contenedor de i tiene una caja envolvente que
    // contiene la de i, y por eso está apuntado en la celda de la rejilla del primer vértice de i: sólo se
    // prueban esos candidatos, del más pequeño al más grande, igual que antes.
    $cajas = array();
    foreach ($items as $i => $item) {
        $lats = array_column($item['poly'], 0);
        $lons = array_column($item['poly'], 1);
        $cajas[$i] = array(min($lats), max($lats), min($lons), max($lons));
    }
    $lado = max(1, min(512, (int) floor(sqrt($n)))); // celdas por lado: como mucho n celdas en total
    $latMin = $n ? min(array_column($cajas, 0)) : 0.0;
    $lonMin = $n ? min(array_column($cajas, 2)) : 0.0;
    $altoCelda = $n ? (max(array_column($cajas, 1)) - $latMin) / $lado : 0.0;
    $anchoCelda = $n ? (max(array_column($cajas, 3)) - $lonMin) / $lado : 0.0;
    $celda = function (float $v, float $min, float $tam) use ($lado): int {
        return ($tam > 0.0) ? max(0, min($lado - 1, (int) (($v - $min) / $tam))) : 0;
    };
    $rejilla = array(); // "fila|columna" => índices de los anillos cuya caja la cubre, en orden creciente
    foreach ($cajas as $i => [$aMin, $aMax, $oMin, $oMax]) {
        $f1 = $celda($aMin, $latMin, $altoCelda); $f2 = $celda($aMax, $latMin, $altoCelda);
        $c1 = $celda($oMin, $lonMin, $anchoCelda); $c2 = $celda($oMax, $lonMin, $anchoCelda);
        for ($f = $f1; $f <= $f2; $f++) {
            for ($c = $c1; $c <= $c2; $c++) {
                $rejilla["{$f}|{$c}"][] = $i;
            }
        }
    }
    for ($i = 0; $i < $n; $i++) {
        $p0 = $items[$i]['poly'][0];
        $candidatos = $rejilla[$celda($p0[0], $latMin, $altoCelda) . '|' . $celda($p0[1], $lonMin, $anchoCelda)];
        // primer candidato con índice >= i (búsqueda binaria): los anteriores son los mayores que i
        $lo = 0; $hi = count($candidatos);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($candidatos[$mid] < $i) $lo = $mid + 1; else $hi = $mid;
        }
        [$aMin, $aMax, $oMin, $oMax] = $cajas[$i];
        for ($t = $lo - 1; $t >= 0; $t--) {
            $j = $candidatos[$t];
            $cj = $cajas[$j];
            if ($aMin < $cj[0] || $aMax > $cj[1] || $oMin < $cj[2] || $oMax > $cj[3]) {
                continue; // la caja de j no contiene la de i: j no puede contener a i
            }
            // en anillos grandes, un índice por bandas de latitud evita recorrer todos sus lados en cada prueba
            if (count($items[$j]['poly']) > BERTA_ANILLO_INDEXADO_PUNTOS) {
                $bandas[$j] ??= indiceBandasAnillo($items[$j]['poly']);
                $dentro = anilloDentroDeIndexado($items[$i]['poly'], $items[$j]['poly'], $bandas[$j]);
            } else {
                $dentro = anilloDentroDe($items[$i]['poly'], $items[$j]['poly']);
            }
            if ($dentro) {
                $items[$i]['parent'] = $j;
                break;
            }
        }
    }
    unset($bandas, $rejilla);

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

/** Anillos con más puntos que esto usan índice por bandas en KML_normalizePolygonsForKML(). */
const BERTA_ANILLO_INDEXADO_PUNTOS = 64;
/** Tolerancia en grados de puntoSobreBorde() (1e-10° ≈ 0,01 mm). */
const BERTA_TOLERANCIA_BORDE = 1e-10;

/**
 * Índice de los lados de un anillo por bandas de latitud: cada lado se apunta en las bandas que cubre su
 * intervalo de latitud (ampliado con la tolerancia de puntoSobreBorde()). Para un punto basta mirar los lados
 * de su banda, porque sólo esos pueden cruzar su latitud o estar a menos de la tolerancia.
 *
 * @return array ['min' => latitud mínima, 'alto' => alto de banda, 'n' => número de bandas, 'bandas' => [b => [i...]]]
 *               (i es el índice del vértice final del lado j -> i, con j = i - 1 y j = n - 1 para i = 0)
 */
function indiceBandasAnillo(array $poly): array
{
    $n = count($poly);
    $lats = array_column($poly, 0);
    $min = min($lats) - BERTA_TOLERANCIA_BORDE;
    $max = max($lats) + BERTA_TOLERANCIA_BORDE;
    $nb = max(1, $n);
    $alto = ($max - $min) / $nb;
    $bandas = array();
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $y1 = min($poly[$i][0], $poly[$j][0]) - BERTA_TOLERANCIA_BORDE;
        $y2 = max($poly[$i][0], $poly[$j][0]) + BERTA_TOLERANCIA_BORDE;
        $b1 = max(0, min($nb - 1, (int) (($y1 - $min) / $alto)));
        $b2 = max(0, min($nb - 1, (int) (($y2 - $min) / $alto)));
        for ($b = $b1; $b <= $b2; $b++) {
            $bandas[$b][] = $i;
        }
    }
    return array('min' => $min, 'alto' => $alto, 'n' => $nb, 'bandas' => $bandas);
}

/**
 * anilloDentroDe() con el índice de indiceBandasAnillo() de $b: mismo resultado (las mismas pruebas sobre los
 * lados que pueden influir; la paridad de cruces y «sobre algún lado» no dependen del orden), sin recorrer todo $b.
 */
function anilloDentroDeIndexado(array $a, array $b, array $indice): bool
{
    $n = count($b);
    foreach ($a as $p) {
        $lados = puntoBandaAnillo($p[0], $indice);
        if (!puntoSobreBordeLados($p, $b, $n, $lados)) {
            return puntoEnPoligonoLados($p[0], $p[1], $b, $n, $lados);
        }
    }
    $lados = puntoBandaAnillo($a[0][0], $indice);
    return puntoEnPoligonoLados($a[0][0], $a[0][1], $b, $n, $lados);
}

/** Lados (índice del vértice final) de la banda de la latitud $y; vacío si queda fuera del anillo. */
function puntoBandaAnillo(float $y, array $indice): array
{
    if ($y < $indice['min']) return array();
    $banda = (int) (($y - $indice['min']) / $indice['alto']);
    if ($banda >= $indice['n']) return array();
    return $indice['bandas'][$banda] ?? array();
}

/** puntoSobreBorde() limitado a los lados $lados (índices del vértice final de cada lado). */
function puntoSobreBordeLados(array $p, array $poly, int $n, array $lados, float $tol = BERTA_TOLERANCIA_BORDE): bool
{
    [$y, $x] = $p;
    foreach ($lados as $i) {
        $j = (0 === $i) ? $n - 1 : $i - 1;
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
        if (abs(($x2 - $x1) * ($y - $y1) - ($y2 - $y1) * ($x - $x1)) / $len <= $tol) return true;
    }
    return false;
}

/** pointInPolygon() limitado a los lados $lados (índices del vértice final de cada lado). */
function puntoEnPoligonoLados(float $y, float $x, array $poly, int $n, array $lados): bool
{
    $inside = false;
    foreach ($lados as $i) {
        $j = (0 === $i) ? $n - 1 : $i - 1;
        $xi = $poly[$i][1]; $yi = $poly[$i][0];
        $xj = $poly[$j][1]; $yj = $poly[$j][0];
        if ((($yi > $y) != ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi)) + $xi)) {
            $inside = !$inside;
        }
    }
    return $inside;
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

/**
 * @param array<string, string> $adjuntos ficheros que usa el KML (nombre => contenido), como la imagen de la
 *        leyenda: van dentro del KMZ o, con KML, al lado del fichero, porque el KML los cita por ruta relativa
 */
function KML_write(string $filename, string $FL, string $content, bool $disableKmz = false, array $adjuntos = array())
{

    if (true === $disableKmz || !class_exists('ZipArchive')) {
        // generar kml y volver
        logger(" V> Guardando fichero {$filename}{$FL}.kml");
        if (!escribirAtomico("{$filename}{$FL}.kml", $content)) {
            logger(" E> Problema al guardar {$filename}{$FL}.kml");
            exit(-1);
            //return false;
        }
        foreach ($adjuntos as $nombre => $datos) {
            $ruta = dirname("{$filename}{$FL}") . DIRECTORY_SEPARATOR . $nombre;
            if (!escribirAtomico($ruta, $datos)) { // con -j todos los niveles escriben la misma leyenda.png
                logger(" E> Problema al guardar {$ruta}");
                exit(-1);
            }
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
    foreach ($adjuntos as $nombre => $datos) {
        if (!$zip->addFromString($nombre, $datos)) {
            logger(" E> Problema al añadir {$nombre} a {$base}.kmz");
            exit(-1);
        }
    }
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
    if (!is_file($fichero) && !escribirAtomico($fichero, $lista)) {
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
        // con -j varios procesos crean a la vez las mismas carpetas (por radar, de caché): si otro la ha
        // creado entre is_dir() y mkdir(), mkdir() falla pero la carpeta existe y no es un error
        if (@mkdir($ruta, BERTA_PERMISOS, true) || is_dir($ruta)) {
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
