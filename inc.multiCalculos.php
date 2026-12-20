<?php
declare(strict_types=1);

use Ifsnop\MartinezRueda as MR;

/** Versión de la caché multiradar (cache/multi): cambia cuando cambia cómo se calculan sus resultados. */
const BERTA_MULTI_CACHE_VERSION = 'v2-entradas-normalizadas';

/**
 * Inicializa un array con las coberturas en polígonos Martinez-Rueda
 * y una lista de sensores que tienen polígonos válidos. 
 */
function init_polygons(array $coberturas, int $fl)
{
	$sensores = array();
	$mr_polygons = array();
	foreach ($coberturas as $sensor => $contornos_por_sensor) {
		if (false === $contornos_por_sensor['polygons'])
			continue;
		$polygons = array();

		foreach ($contornos_por_sensor['polygons'] as $indice => $polygon) {
			if (!is_array($polygon) || count($polygon) < 3) {
				continue; // anillo vacío o degenerado (p. ej. cachés antiguas con [[]])
			}
			$p = ramer_douglas_peucker($polygon, BERTA_RAMER_DOUGLAS_PEUCKER_PRECISION);
			$polygons[] = $p;
		}
		if (0 == count($polygons)) {
			logger(NivelLog::Detalle, "El sensor {$sensor} no tiene cobertura válida a este nivel, se ignora");
			continue;
		}
		$sensores[] = $sensor;
		// print "RADAR:{$sensor} POLYCUENTA:" . count($contornos_por_sensor['polygons']) . PHP_EOL;
		// print json_encode($contornos_por_sensor['polygons']) . PHP_EOL;
		$mr_polygons[$sensor] = MR\Polygon::create()->fillFromArray($polygons);
	}
	sort($sensores);

	if (0 == count($sensores) || 1 == count($sensores)) {
		// no es un fallo: a ese nivel (p. ej. por debajo de los radares) no llegan dos radares (sale un aviso por nivel)
		logger(NivelLog::Aviso, "Sin cobertura multiradar a " . textoNivel($fl) . ": " .
			(0 == count($sensores) ? "ningún radar llega" : "sólo llega {$sensores[0]}"));
		return false;
	}
	return array('sensores' => $sensores, 'mr_polygons' => $mr_polygons);
}

/**
 * Funcion que calcula los distintos polígonos de cobertura a partir de la cobertura individual
 * de los polígonos incluidos en $coberturas y crea el kml correspondiente, con distintos
 * colores dependiendo del tipo de cobertura (simple, doble, triple, cuadruple, etc).
 *
 
 * @param array $coberturas arrays de mallas con coberturas para cada sensor(ENTRADA)
 * @param int $fl nivel de vuelo seleccionado (ENTRADA)
 * @param array $calculoMode array con los modos de cálculo seleccionados (ENTRADA)
 * 'mode' => array('monoradar' => true, 'multiradar' => false, 'multiradar_unica' => false, 'list' => false)
 * @param int $alMenos si es 1 o más, devuelve en $coberturaAlMenos la zona cubierta por al menos ese número de
 *        radares (null si no hay ninguna), para el mapa de altitud mínima (SALIDA)
 * @return string kml completo con el resultado de los cálculos
 */
function multicobertura(array &$coberturas, int $fl, array $calculoMode, int $alMenos = 0, ?MR\Polygon &$coberturaAlMenos = null): false|string
{
	$timer = microtime(true);

	if ( count($coberturas) < 2 ) {
		logger(NivelLog::Aviso, "Sin cobertura multiradar a " . textoNivel($fl) . ": hacen falta al menos dos radares");
		return false;
	}

	$coverageNames = array(
		0 => "ninguna",
		"mono",
		"doble",
		"triple",
		"cuadruple",
		"quintuple",
		"sextuple",
		"septuple",
		"octuple",
		"nonuple",
		"decuplo",
		"undecuplo",
		"duodecuplo",
		"terciodecuplo",
	);

	$coverages_per_level_KML = array();
	$union_coverage_per_level_KML = array();

	$ret = init_polygons($coberturas, $fl);
	if (false === $ret)
		return false;

	$sensores = $ret['sensores'];
	$mr_polygons = $ret['mr_polygons'];
	logger(NivelLog::Depuracion, "Polígonos de sensores cacheados: " . implode(',', (array_keys($mr_polygons))));

    $flWithPad = codigoNivel($fl);
    $radarWithFl = implode(',', $sensores) . "-" . $flWithPad;

	// avance para --progress y -j (BERTA_MARCA_MULTI): un paso por radar del refinamiento y otros tantos repartidos
	// entre los grados de cobertura; nunca retrocede (con la caché, el refinamiento salta de una vez)
	$pasos = 2 * count($sensores);
	$ultimoPaso = -1;
	$avance = function (int $paso) use ($fl, $pasos, &$ultimoPaso): void {
		if ($paso > $ultimoPaso) {
			ProgresoNiveles::marcaMulti($fl, $paso, $pasos);
			$ultimoPaso = $paso;
		}
	};
	$avance(0);
	$alAvanzar = fn(int $radar) => $avance($radar);

	// celdas = zonas cubiertas exactamente por un conjunto de radares, más la unión de todos
	$refinado = multi_refinamiento($mr_polygons, $flWithPad, $alAvanzar);
	$avance(count($sensores));

	// zona con al menos $alMenos radares: la unión de las celdas de ese grado o más, que no se solapan
	if ($alMenos >= 1) {
		$celdasAlMenos = array();
		foreach ($refinado['celdas'] as $nombre_grupo_sensores => $poligono) {
			if (count(explode(',', $nombre_grupo_sensores)) >= $alMenos) $celdasAlMenos[] = $poligono;
		}
		if (1 == $alMenos) {
			$coberturaAlMenos = $refinado['union'];
		} elseif (0 == count($celdasAlMenos)) {
			$coberturaAlMenos = null;
		} else {
			$coberturaAlMenos = (1 == count($celdasAlMenos)) ? $celdasAlMenos[0] : MR\Algorithm::unionMany($celdasAlMenos);
		}
	}

	// agrupar las celdas por número de radares que las cubren (mono, doble, triple...)
	$celdas_por_nivel = array();
	foreach ($refinado['celdas'] as $nombre_grupo_sensores => $poligono) {
		$celdas_por_nivel[count(explode(',', $nombre_grupo_sensores))][$nombre_grupo_sensores] = $poligono;
	}
	ksort($celdas_por_nivel);

	// resumen de áreas: km² de cada celda, de cada grado de cobertura (suma de sus celdas, que no se solapan)
	// y de la unión. Va en la descripción de cada polígono.
	$celdas_normalizadas = array();
	$areas_celdas = array();
	$areas_por_grado = array();
	foreach ($celdas_por_nivel as $numero_solape => $celdas) {
		ksort($celdas);
		$celdas_por_nivel[$numero_solape] = $celdas;
		$areas_por_grado[$numero_solape] = 0.0;
		foreach ($celdas as $nombre_grupo_sensores => $poligono) {
			$celdas_normalizadas[$nombre_grupo_sensores] = KML_normalizePolygonsForKML($poligono->getArray());
			$areas_celdas[$nombre_grupo_sensores] = areaElipsoideKm2($celdas_normalizadas[$nombre_grupo_sensores]);
			$areas_por_grado[$numero_solape] += $areas_celdas[$nombre_grupo_sensores];
		}
	}
	$normalized = KML_normalizePolygonsForKML($refinado['union']->getArray());
	$area_union = areaElipsoideKm2($normalized);
	$resumen_grados = array();
	foreach ($areas_por_grado as $numero_solape => $area) {
		$resumen_grados[] = nombreGradoCobertura($numero_solape) . " " . sprintf('%.1f', $area);
	}
	logger(NivelLog::Info, "Áreas " . textoNivel($fl) . " (km²): " . implode(", ", $resumen_grados) . "; unión " . sprintf('%.1f', $area_union));
	$tabla_resumen = KML_tabla_resumen_areas($areas_por_grado, $area_union, $fl);
	$lista_sensores = implode(", ", $sensores);
	$nivel = KML_formato_nivel($fl);

	logger(NivelLog::Detalle, "Creando cobertura única/suma");
	$descripcion = KML_descripcion(array(
		"Radares" => $lista_sensores,
		"Cobertura" => "unión de " . count($sensores) . " radares",
		"Nivel" => $nivel,
		"Área" => KML_formato_km2($area_union),
	), $tabla_resumen);
	$kml_unica = KML_normalized2KML($normalized, 0, $sensores, $fl, modoAltitudKML(), $descripcion);
	$kml_unica = KML_create_folder('unica', $kml_unica);

	// si se selecciona única, sólo se genera la única y se vuelve.
	if (isset($calculoMode['multiradar_unica']) && true === $calculoMode['multiradar_unica']) {
		$avance($pasos);
		return $kml_unica;
	}

	$timerCapas = microtime(true);
	$gradoHecho = 0;
	foreach ($celdas_por_nivel as $numero_solape => $celdas) {
		$coverageNames_fixed = ($numero_solape >= count($coverageNames)) ? "de más de {$numero_solape}" : $coverageNames[$numero_solape];
		logger(NivelLog::Detalle, "Cobertura $coverageNames_fixed: " . count($celdas) . " zonas");
		$grado = nombreGradoCobertura($numero_solape) . " ({$numero_solape} radar" . (1 == $numero_solape ? "" : "es") . ")";
		foreach ($celdas as $nombre_grupo_sensores => $poligono) {
			$descripcion = KML_descripcion(array(
				"Radares" => str_replace(",", ", ", $nombre_grupo_sensores),
				"Cobertura" => $grado,
				"Nivel" => $nivel,
				"Área" => KML_formato_km2($areas_celdas[$nombre_grupo_sensores]) . " (" .
					KML_formato_porcentaje($areas_celdas[$nombre_grupo_sensores], $area_union) . " de la unión)",
			));
			$coverages_per_level_KML[$numero_solape][$nombre_grupo_sensores] = KML_normalized2KML(
				$celdas_normalizadas[$nombre_grupo_sensores], $numero_solape, explode(',', $nombre_grupo_sensores), $fl,
				modoAltitudKML(), $descripcion
			);
		}
		// polígono único del nivel: las celdas de un mismo nivel no se solapan
		$union_nivel = (1 == count($celdas)) ? reset($celdas) : MR\Algorithm::unionMany(array_values($celdas));
		$normalized = KML_normalizePolygonsForKML($union_nivel->getArray());
		$descripcion = KML_descripcion(array(
			"Radares" => $lista_sensores,
			"Cobertura" => $grado . ", " . count($celdas) . " zona" . (1 == count($celdas) ? "" : "s"),
			"Nivel" => $nivel,
			"Área" => KML_formato_km2($areas_por_grado[$numero_solape]) . " (" .
				KML_formato_porcentaje($areas_por_grado[$numero_solape], $area_union) . " de la unión)",
		), $tabla_resumen);
		$union_coverage_per_level_KML[$numero_solape] = KML_normalized2KML($normalized, $numero_solape, [(string) $numero_solape], $fl,
			modoAltitudKML(), $descripcion);
		$gradoHecho++;
		$avance(count($sensores) + intdiv($gradoHecho * count($sensores), count($celdas_por_nivel)));
	}
	logger(NivelLog::Detalle, "Capas multiradar " . textoNivel($fl) . ": " . count($celdas_por_nivel) . " niveles, " . count($refinado['celdas']) .
		" zonas, " . sprintf('%.2f', microtime(true) - $timerCapas) . "s");

	// Estructura para meter los kml de los polígonos en carpetas
	/*
	<Folder>
		<name>Carpeta sin título</name>
		<open>1</open>
		<Placemark>
			<name>Línea de medida</name>
			<styleUrl>#inline</styleUrl>
			<LineString>
				<tessellate>1</tessellate>
				<coordinates>
					-1.481390979352614,40.18070450543358,2014.93172611603 1.102616491258408,37.51228781817466,-4190.136407117736 
				</coordinates>
			</LineString>
		</Placemark>
		<atom:link rel="app" href="https://www.google.com/earth/about/versions/#earth-pro" title="Google Earth Pro 7.3.7.1155"></atom:link>
	</Folder>
	*/
	$kml_directa = "";
	foreach ($coverages_per_level_KML as $numero_solape => $solapes) {
		$kml_per_level = ""; // para cada tipo (mono, doble, triple) guardamos todos los kml
		foreach($solapes as $nombre_grupos_radares => $kml_group) {
			$kml_per_level .= $kml_group;
		}
		if ( !empty($kml_per_level) ) {
			// luego los metemos en un folder
			$kml_directa .= KML_create_folder( str_pad((string) $numero_solape, 2, "0", STR_PAD_LEFT), $kml_per_level);
		}
	}

	$kml = $kml_unica . KML_create_folder('multiradar-directa', $kml_directa);

	// multiradar-inversa: por ejemplo, todas las coberturas en las que esté paracuellos1 ordenadas por niveles
 	$kml_inversa = "";
	foreach ($sensores as $sensor) {
		$kml_per_sensor = ""; 
		foreach ($coverages_per_level_KML as $numero_solape => $solapes) {
			$kml_per_level = "";
			foreach($solapes as $nombre_grupos_radares => $kml_group) {
				// el grupo es una lista de radares separada por comas: se comparan nombres completos, porque
				// strpos() metía en la carpeta de paracuellos1 los grupos que sólo tienen paracuellos1-psr (X5)
				if ( in_array($sensor, explode(',', $nombre_grupos_radares), true) ) {
					$kml_per_level .= $kml_group;
				}
			}

			if ( !empty($kml_per_level) ) {
				$kml_per_sensor .= KML_create_folder(str_pad((string) $numero_solape, 2, "0", STR_PAD_LEFT), $kml_per_level);
			}
		}
		$kml_inversa .= KML_create_folder($sensor, $kml_per_sensor);
	}
	$kml .= KML_create_folder('multiradar-inversa', $kml_inversa);

	$kml_union = "";
	foreach ($union_coverage_per_level_KML as $numero_solape => $solapes) {
		$kml_union .= $solapes; // KML_create_folder( str_pad((string) $numero_solape, 2, "0", STR_PAD_LEFT), $solapes);
	}
	$kml .= KML_create_folder('multiradar-union', $kml_union);
	
	// writeKMZ !!!!
	logger(NivelLog::Depuracion, "Info memory_usage(" . convertBytes(memory_get_usage(false)) . ") " .
		"Memory_peak_usage(" . convertBytes(memory_get_peak_usage(false)) . ")");
	$timer_diff = microtime(true) - $timer;
	logger(NivelLog::Detalle, "Fin del cálculo de la cobertura multiradar, duración " . formatoDuracion($timer_diff));
		
	return $kml;
}

/**
 * Cobertura multiradar por refinamiento incremental, con caché en disco.
 * El resultado se guarda con una clave que incluye el nivel de vuelo, los radares y el contenido de sus
 * polígonos, de modo que un cambio en cualquier cobertura monoradar invalida la caché. El cálculo está en
 * multi_refinar().
 *
 * @param array<string, MR\Polygon> $mr_polygons polígono de cada sensor
 * @return array{celdas: array<string, MR\Polygon>, union: MR\Polygon} celdas: "a,b" => zona cubierta exactamente por a y b
 */
function multi_refinamiento(array $mr_polygons, string $flWithPad, ?callable $alAvanzar = null): array
{
	ksort($mr_polygons);
	// BERTA_MULTI_CACHE_VERSION: los resultados de antes de normalizar las entradas (multi_refinar) no se reutilizan
	$clave = sha1(BERTA_MULTI_CACHE_VERSION . '|' . $flWithPad . '|' . implode(',', array_keys($mr_polygons)) . '|' . serialize($mr_polygons));
	$ruta = directorioCache() . "multi" . DIRECTORY_SEPARATOR . $clave[0] . $clave[1] . DIRECTORY_SEPARATOR;
	$fichero = $ruta . $clave . ".ser.gz"; // comprimido con gzip, ver escribirCache()
	if (is_file($fichero) && null !== ($contenido = leerCache($fichero))) {
		$cacheado = @unserialize($contenido, ['allowed_classes' => [MR\Polygon::class, MR\Point::class]]);
		if (is_array($cacheado) && isset($cacheado['celdas'], $cacheado['union'])) {
			logger(NivelLog::Depuracion, "Multicobertura recuperada de la caché {$fichero}");
			logger(NivelLog::Detalle, "Refinamiento " . (ctype_digit($flWithPad) ? "FL" : "") . "{$flWithPad}: recuperado de la caché, " . count($cacheado['celdas']) . " zonas");
			return $cacheado;
		}
	}

	$resultado = multi_refinar($mr_polygons, $flWithPad, $alAvanzar);
	crearCarpetaResultados($ruta);
	if (!escribirCache($fichero, serialize($resultado))) {
		logger(NivelLog::Aviso, "No se pudo guardar la caché multiradar >{$fichero}<");
	}
	return $resultado;
}

/**
 * Prepara los polígonos de los radares para el barrido directo de multi_refinar() exactamente como lo hacen las
 * operaciones públicas de la librería (union(), difference(), unionMany()...): Algorithm::normalizeInputs(),
 * pública desde martinez-rueda-php 3.1, con todos los radares a la vez para que también se unifiquen los vértices
 * casi coincidentes entre radares distintos.
 *
 * multi_refinar() usa las piezas internas (segments(), combine(), select*()) para reutilizar un barrido, y esas
 * piezas no normalizan. Sin esto, los contornos de calculosFL() con vértices casi coincidentes (pellizcos a 1e-13
 * grados, espigas A→B→A' con A' a 1e-12 de A) confundían el barrido: la unión de aspontes y sesolles a FL010 perdía
 * el 90 % de aspontes (101.201 km² en vez de 143.536). Con coordenadas de precisión completa, como las de BERTA,
 * la tolerancia es Algorithm::TOLERANCE (1e-12): ningún vértice se mueve más que eso. Las celdas y la unión que
 * salen del barrido no se vuelven a normalizar; las operaciones públicas que se hagan después con ellas
 * (unionMany() de las capas por grado) normalizan por su cuenta.
 *
 * @param array<string, MR\Polygon> $mr_polygons
 * @return array<string, MR\Polygon> mismas claves; sin los radares que se queden sin anillos
 */
function normalizarEntradasBarrido(array $mr_polygons): array
{
	return array_filter(MR\Algorithm::normalizeInputs($mr_polygons), fn(MR\Polygon $p): bool => $p->numPoints > 0);
}

/**
 * Refinamiento incremental: al añadir el radar S, cada celda P se parte en P∩S (pasa a tener S) y P−S (se
 * queda igual), y se añade S−(unión de los anteriores). Las celdas vacías se descartan, así que el trabajo
 * depende del número de zonas de solape que existen y no de las 2^N−1 combinaciones de radares.
 *
 * Tres atajos que no cambian el resultado (medidos con 30 radares a FL200: 239 s antes, 14 s después):
 *  - una celda cuya caja no toca la de S no se opera (la librería sólo mira las cajas después de normalizar y
 *    segmentar los dos polígonos, así que no se ahorraba nada);
 *  - P∩S y P−S salen del mismo barrido (combine), igual que S−unión y unión∪S;
 *  - S se recorta antes a la caja de P (recortarACaja): P∩S = P∩(S∩caja) y P−S = P−(S∩caja) cuando P está
 *    dentro de la caja, y el barrido sólo recorre los segmentos de S cercanos a P.
 * Los segmentos de una celda que no cambia se reutilizan mientras siga igual.
 *
 * @param array<string, MR\Polygon> $mr_polygons polígono de cada sensor
 * @return array{celdas: array<string, MR\Polygon>, union: MR\Polygon}
 */
function multi_refinar(array $mr_polygons, string $flWithPad, ?callable $alAvanzar = null): array
{
	ksort($mr_polygons);
	$timer = microtime(true);
	$mr_polygons = normalizarEntradasBarrido($mr_polygons);
	$barridos = 0;
	$celdas = array();
	$cajas = array();      // nombre => caja de la celda
	$segmentos = array();  // nombre => segmentos de la celda (MR\Algorithm::segments), mientras no cambie
	$union = null;
	$totalRadares = count($mr_polygons);
	logger(NivelLog::Detalle, "Refinamiento multiradar " . (ctype_digit($flWithPad) ? "FL" : "") . "{$flWithPad}: {$totalRadares} radares (" . implode(', ', array_keys($mr_polygons)) . ")");
	// progreso: como mucho una línea cada BERTA_PROGRESO_SEGUNDOS, al acabar un radar o dentro de uno largo
	$ultimoProgreso = $timer;
	$progreso = function (string $detalle) use (&$ultimoProgreso, $timer, $flWithPad): void {
		$ahora = microtime(true);
		if ($ahora - $ultimoProgreso >= BERTA_PROGRESO_SEGUNDOS) {
			logger(NivelLog::Info, "Refinamiento " . (ctype_digit($flWithPad) ? "FL" : "") . "{$flWithPad}: {$detalle}, " . sprintf('%.1f', $ahora - $timer) . "s");
			$ultimoProgreso = $ahora;
		}
	};
	$numeroRadar = 0;
	foreach ($mr_polygons as $sensor => $S) {
		$numeroRadar++;
		$cajaS = MR\Algorithm::polygonBounds($S);
		$anillosS = $S->getArray();
		$nuevas = array();
		$nuevasCajas = array();
		$numeroZona = 0;
		$totalZonas = count($celdas);
		foreach ($celdas as $nombre => $P) {
			$numeroZona++;
			$progreso("radar {$numeroRadar}/{$totalRadares} ({$sensor}), zona {$numeroZona}/{$totalZonas}");
			$recorte = MR\Algorithm::boundsOverlap($cajas[$nombre], $cajaS) ? recortarACaja($anillosS, $cajas[$nombre]) : null;
			if (null !== $recorte) {
				$segmentos[$nombre] ??= MR\Algorithm::segments($P);
				$barrido = MR\Algorithm::combine($segmentos[$nombre], MR\Algorithm::segments($recorte)); $barridos++;
				$interseccion = MR\Algorithm::polygon(MR\Algorithm::selectIntersect($barrido, false, false));
				if ($interseccion->numPoints > 0) {
					$nuevas[$nombre . ',' . $sensor] = $interseccion;
					$nuevasCajas[$nombre . ',' . $sensor] = MR\Algorithm::polygonBounds($interseccion);
					$resta = MR\Algorithm::polygon(MR\Algorithm::selectDifference($barrido, false, false));
					unset($segmentos[$nombre]); // la celda cambia (o desaparece)
					if ($resta->numPoints > 0) {
						$nuevas[$nombre] = $resta;
						$nuevasCajas[$nombre] = MR\Algorithm::polygonBounds($resta);
					}
					continue;
				}
			}
			$nuevas[$nombre] = $P; // S no toca esta celda
			$nuevasCajas[$nombre] = $cajas[$nombre];
		}
		if (null === $union) {
			$solo = $S;
			$union = $S;
		} else {
			$barrido = MR\Algorithm::combine(MR\Algorithm::segments($S), MR\Algorithm::segments($union)); $barridos++;
			$solo = MR\Algorithm::polygon(MR\Algorithm::selectDifference($barrido, false, false));
			$union = MR\Algorithm::polygon(MR\Algorithm::selectUnion($barrido, false, false));
		}
		if ($solo->numPoints > 0) {
			$nuevas[$sensor] = $solo;
			$nuevasCajas[$sensor] = MR\Algorithm::polygonBounds($solo);
		}
		$celdas = $nuevas;
		$cajas = $nuevasCajas;
		if (null !== $alAvanzar) {
			$alAvanzar($numeroRadar); // avance para --progress y -j (BERTA_MARCA_MULTI)
		}
		if ($numeroRadar < $totalRadares) {
			$progreso("radar {$numeroRadar}/{$totalRadares} ({$sensor}), " . count($celdas) . " zonas");
		}
	}
	logger(NivelLog::Detalle, "Refinamiento " . (ctype_digit($flWithPad) ? "FL" : "") . "{$flWithPad}: " . count($celdas) . " zonas, {$barridos} barridos, " . sprintf('%.2f', microtime(true) - $timer) . "s");
	return array('celdas' => $celdas, 'union' => $union);
}

/**
 * Recorta cada anillo a la caja, ampliada un poco para que el polígono que la define quede estrictamente
 * dentro (Sutherland–Hodgman contra los cuatro lados). Dentro de la caja, el resultado cubre exactamente los
 * mismos puntos que el polígono original (también con agujeros); los tramos que añade van sobre el borde de
 * la caja ampliada, fuera de la celda. Coste lineal en el número de vértices.
 *
 * @param array<int, array<int, array{0: float, 1: float}>> $anillos MR\Polygon::getArray()
 * @param array{0: float, 1: float, 2: float, 3: float} $caja
 * @return ?MR\Polygon null si no queda nada dentro de la caja
 */
function recortarACaja(array $anillos, array $caja): ?MR\Polygon
{
	$margen = 1e-7 * max(1.0, $caja[2] - $caja[0], $caja[3] - $caja[1]); // ~1 cm en grados
	// eje (0 = x, 1 = y), valor del lado y sentido del interior
	$lados = array(
		array(0, $caja[0] - $margen, 1.0), array(0, $caja[2] + $margen, -1.0),
		array(1, $caja[1] - $margen, 1.0), array(1, $caja[3] + $margen, -1.0),
	);
	$recortados = array();
	foreach ($anillos as $anillo) {
		foreach ($lados as [$eje, $valor, $sentido]) {
			$n = count($anillo);
			if ($n < 3) break;
			$salida = array();
			$a = $anillo[$n - 1];
			$dentroA = ($a[$eje] - $valor) * $sentido >= 0;
			foreach ($anillo as $b) {
				$dentroB = ($b[$eje] - $valor) * $sentido >= 0;
				if ($dentroA !== $dentroB) {
					$t = ($valor - $a[$eje]) / ($b[$eje] - $a[$eje]);
					$corte = array($a[0] + $t * ($b[0] - $a[0]), $a[1] + $t * ($b[1] - $a[1]));
					$corte[$eje] = $valor; // exacto sobre el lado
					$salida[] = $corte;
				}
				if ($dentroB) {
					$salida[] = $b;
				}
				$a = $b;
				$dentroA = $dentroB;
			}
			$anillo = $salida;
		}
		if (count($anillo) >= 3) {
			$recortados[] = $anillo;
		}
	}
	return $recortados ? MR\Polygon::create()->fillFromArray($recortados) : null;
}
