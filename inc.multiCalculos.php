<?php
declare(strict_types=1);

use Ifsnop\MartinezRueda as MR;

/*
// Quick test code
$region_a =  [[[0,0], [0,1], [1,1], [1,0]]];
$region_b = [[[1,0], [2,0], [2,1], [1,1]]];
$pa = MR\Polygon::create()->fillFromArray($region_a);
$pb = MR\Polygon::create()->fillFromArray($region_b);
$result = MR\Algorithm::union($pa, $pb)->getArray();
print_r($result);
exit(0);

*/

/**
 * Inicializa un array con las coberturas en polígonos Martinez-Rueda
 * y una lista de sensores que tienen polígonos válidos. 
 */
function init_polygons(array $coberturas)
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
			logger(" N> El sensor {$sensor} no tiene cobertura válida a este nivel, se ignora");
			continue;
		}
		$sensores[] = $sensor;
		// print "RADAR:{$sensor} POLYCUENTA:" . count($contornos_por_sensor['polygons']) . PHP_EOL;
		// print json_encode($contornos_por_sensor['polygons']) . PHP_EOL;
		$mr_polygons[$sensor] = MR\Polygon::create()->fillFromArray($polygons);
	}
	sort($sensores);

	if (0 == count($sensores) || 1 == count($sensores)) {
		logger(" E> No existen coberturas suficientes para seguir calculando (init_polygons)");
		return false;
	}
	return array('sensores' => $sensores, 'mr_polygons' => $mr_polygons);
}

/**
 * Genera la cobertura suma de todos los radares
 * Devuelve un array normalizado
 *
 */
function create_unica(array $mr_polygons, string $sensores, string $flWithPad): array
{
	$timer = microtime(true);
	logger(" D> Generando cobertura única");
	// function cache_operation(MR\Polygon $polygon1, MR\Polygon $polygon2, string $nombre_grupo_sensores, string $operation): MR\Polygon
	// $p_mr1 = MR\Algorithm::unionMany($mr_polygons);
	$p_mr1 = cache_operation($mr_polygons, null, $sensores, 'unionMany', $flWithPad);
	$normalized = KML_normalizePolygonsForKML($p_mr1->getArray());
	logger(" V> Finalizada cobertura única: " . round(microtime(true) - $timer, 3) . "s");
	return $normalized;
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
 * @return string kml completo con el resultado de los cálculos
 */
function multicobertura(array &$coberturas, int $fl, array $calculoMode): false|string
{
	$timer = microtime(true);

	if ( count($coberturas) < 2 ) {
		logger(" E> No existen coberturas suficientes para seguir calculando (multicobertura)");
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

	$ret = init_polygons($coberturas);
	if (false === $ret)
		return false;

	$sensores = $ret['sensores'];
	$mr_polygons = $ret['mr_polygons'];
	logger(" D> Polígonos de sensores cacheados: " . implode(',', (array_keys($mr_polygons))));

	$flm = round($fl * 100.0 * BERTA_FEET_TO_METERS, 2);
    $flWithPad = str_pad((string) $fl, 3, "0", STR_PAD_LEFT);
    $radarWithFl = implode(',', $sensores) . "-" . $flWithPad;

	// celdas = zonas cubiertas exactamente por un conjunto de radares, más la unión de todos
	$refinado = multi_refinamiento($mr_polygons, $flWithPad);

	logger(" I> Creando cobertura única/suma");
	$normalized = KML_normalizePolygonsForKML($refinado['union']->getArray());
	$kml_unica = KML_normalized2KML($normalized, 0, $sensores, $fl);
	$kml_unica = KML_create_folder('unica', $kml_unica);

	// si se selecciona única, sólo se genera la única y se vuelve.
	if (isset($calculoMode['multiradar_unica']) && true === $calculoMode['multiradar_unica']) {
		return $kml_unica;
	}

	// agrupar las celdas por número de radares que las cubren (mono, doble, triple...)
	$celdas_por_nivel = array();
	foreach ($refinado['celdas'] as $nombre_grupo_sensores => $poligono) {
		$celdas_por_nivel[count(explode(',', $nombre_grupo_sensores))][$nombre_grupo_sensores] = $poligono;
	}
	ksort($celdas_por_nivel);

	$timerCapas = microtime(true);
	foreach ($celdas_por_nivel as $numero_solape => $celdas) {
		$coverageNames_fixed = ($numero_solape >= count($coverageNames)) ? "de más de {$numero_solape}" : $coverageNames[$numero_solape];
		logger(" N> == Cobertura $coverageNames_fixed: " . count($celdas) . " zonas");
		ksort($celdas);
		foreach ($celdas as $nombre_grupo_sensores => $poligono) {
			$normalized = KML_normalizePolygonsForKML($poligono->getArray());
			$coverages_per_level_KML[$numero_solape][$nombre_grupo_sensores] =
				KML_normalized2KML($normalized, $numero_solape, explode(',', $nombre_grupo_sensores), $fl);
		}
		// polígono único del nivel: las celdas de un mismo nivel no se solapan
		$union_nivel = (1 == count($celdas)) ? reset($celdas) : MR\Algorithm::unionMany(array_values($celdas));
		$normalized = KML_normalizePolygonsForKML($union_nivel->getArray());
		$union_coverage_per_level_KML[$numero_solape] = KML_normalized2KML($normalized, $numero_solape, [(string) $numero_solape], $fl);
	}
	logger(" I> Capas multiradar FL{$flWithPad}: " . count($celdas_por_nivel) . " niveles, " . count($refinado['celdas']) .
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
	logger(" D> " . "Info memory_usage(" . convertBytes(memory_get_usage(false)) . ") " .
		"Memory_peak_usage(" . convertBytes(memory_get_peak_usage(false)) . ")");
	$timer_diff = microtime(true) - $timer;
	logger(" V> Fin del cálculo de la cobertura multiradar, duración " . timer_unidades($timer_diff));
		
	return $kml;
}

/**
 * Función que genera la cache de intersecciones y sumas de radares, para poder calcular
 * la cobertura multiradar de forma más eficiente.
 * 
 * No se puede optimizar usando las funciones de unionMany y DifferenceMany porque
 * necesitamos guardar todos los resultados intermedios, dado que los usaremos más adelante
 * @param array $vsr array de variaciones sin repetición
 * @param int $vsr_count número total de combinaciones
 * @param array $mr_polygons array de polígonos Martinez-Rueda por radar
 * @param array &$sensores_interseccion_cache array de cache de intersecciones (referencia)
 * @param array &$sensores_suma_cache array de cache de sumas (referencia)
 * @return bool true si se ha generado la cache correctamente, false si no.
 * 
 */
function populate_cache(array $vsr, int $vsr_count, array &$mr_polygons, array &$sensores_interseccion_cache, array &$sensores_suma_cache, string $flWithPad)
{
	$sensores_interseccion_cache = array();
	$sensores_suma_cache = array();

	$count = 1;
	$debug = false;

	foreach ($vsr as $numero_solape => $grupo_solape) {
		logger(" N> == Calculando cache para cobertura nivel {$numero_solape}"); // mono, doble, triple, etc...

		foreach ($grupo_solape as $grupo_sensores) {
			logger("$count/$vsr_count ", false);
			$count++;
			// print json_encode($grupo_radares) . " ";
			$count_grupo_sensores = count($grupo_sensores);
			// $grupo_sensores ya viene ordenado: clave canónica garantizada,
            // dos grupos con los mismos sensores generan siempre la misma clave.
			$nombre_grupo_sensores_suma = implode('+', $grupo_sensores);
			$nombre_grupo_sensores_interseccion = implode('^', $grupo_sensores);

			// Evita recalcular si este conjunto exacto ya salió en otra
            // rama (otro nivel de solape, otro grupo) con el mismo resultado.
            if (isset($sensores_interseccion_cache[$nombre_grupo_sensores_interseccion])
                && isset($sensores_suma_cache[$nombre_grupo_sensores_suma])) {
                if ($debug) logger(" D> hit directo de grupo completo: $nombre_grupo_sensores_interseccion");
                continue;
            }


			// cacheamos en funcion de cuantos radares haya.
			// si es solo uno, es directo
			if ($count_grupo_sensores == 1) {
				$result_interseccion = $mr_polygons[$grupo_sensores[0]];
				$result_suma = $mr_polygons[$grupo_sensores[0]];
				// si son dos radares, hay que coger los dos (serán los dos primeros)
			} else if ($count_grupo_sensores == 2) { // estos nunca estarán en caché
				// PRIMERO CACHEAMOS LA INTERSECCION
				$subject = $mr_polygons[$grupo_sensores[0]];
				$clipping = $mr_polygons[$grupo_sensores[1]];
				// CACHEAR AQUI!!!!!
				$result_interseccion = cache_operation($subject, $clipping, $nombre_grupo_sensores_interseccion, 'intersect', $flWithPad); //MR\Algorithm::intersect($subject, $clipping);
				// LUEGO CACHEAMOS LA SUMA
				$result_suma = cache_operation($subject, $clipping, $nombre_grupo_sensores_suma, 'union', $flWithPad); //MR\Algorithm::union($subject, $clipping);
			} else { // 3 o más
				// los anteriores ya están en la caché, sólo hay que calcular la suma/intersección con el nuevo
				// se cogen todos los radares menos el último y se generan dos listas, subgrupo y el resto.
				$subgrupo_sensores = array_slice(
					$grupo_sensores,
					0,
					$count_grupo_sensores - 1
				);
				// nombre del último radar, para la intersección
				$ultimo_sensor = $grupo_sensores[$count_grupo_sensores - 1]; // resto
				$nombre_subgrupo_sensores_interseccion = implode('^', $subgrupo_sensores);
				$nombre_subgrupo_sensores_suma = implode('+', $subgrupo_sensores);

				$clipping = $mr_polygons[$ultimo_sensor];
				$subject = $sensores_interseccion_cache[$nombre_subgrupo_sensores_interseccion];
				if ($debug)
					logger(" D> retrieved interseccion_cache: {$nombre_subgrupo_sensores_interseccion} md5: " . md5(serialize($subject)));
				$result_interseccion = cache_operation($subject, $clipping, $nombre_grupo_sensores_interseccion, 'intersect', $flWithPad);
				if ($debug)
					logger(" D> stored interseccion_cache: $nombre_grupo_sensores_interseccion md5: " . md5(serialize($result_interseccion)));

				$subject = $sensores_suma_cache[$nombre_subgrupo_sensores_suma];
				if ($debug)
					logger(" D> retrieved suma_cache: {$nombre_subgrupo_sensores_suma} md5: " . md5(serialize($subject)));
				$result_suma = cache_operation($subject, $clipping, $nombre_grupo_sensores_suma, 'union', $flWithPad);
				if ($debug)
					logger(" D> stored suma_cache: $nombre_grupo_sensores_suma md5: " . md5(serialize($result_suma)));
			}
			if ( $debug ) {
				logger("radares para interseccion: " . $nombre_grupo_sensores_interseccion . " ", false);
				logger("radares para suma: " . $nombre_grupo_sensores_suma . " ", false);
			}

			$sensores_interseccion_cache[$nombre_grupo_sensores_interseccion] = $result_interseccion;
			$sensores_suma_cache[$nombre_grupo_sensores_suma] = $result_suma;
		}
		logger(PHP_EOL, false);
	}
	if ($debug) {
		foreach (array_keys($sensores_interseccion_cache) as $k)
			logger(" D> cache interseccion: $k");
		foreach (array_keys($sensores_suma_cache) as $k)
			logger(" D> cache suma: $k");
	}
	return true;
}

function cache_operation(array|MR\Polygon $polygon1, ?MR\Polygon $polygon2, string $nombre_grupo_sensores, string $operation, string $nivelVuelo): MR\Polygon
{
	// La clave depende de la operación, del nivel y del CONTENIDO de los polígonos de entrada, no del nombre:
	// otro conjunto de radares, un -m, el cono o un screening nuevo dan polígonos distintos y, por tanto,
	// otra clave, así que nunca se reutiliza un resultado que no corresponde (X1, X2). El nombre sólo
	// sirve para los logs.
	$sha1 = sha1($operation . '|' . $nivelVuelo . '|' . sha1(serialize($polygon1)) . '|' .
		(null === $polygon2 ? '-' : sha1(serialize($polygon2))));
	$pathname = "cache" . DIRECTORY_SEPARATOR . "polygons" . DIRECTORY_SEPARATOR . $sha1[0] . $sha1[1] . DIRECTORY_SEPARATOR;
	$filename = $pathname . $sha1 . ".json";
	if (is_file($filename)) {
		//logger(" D> Recuperando {$operation} de diskcache: {$nombre_grupo_sensores}");
		$cached = unserialize(
			file_get_contents($filename),
			['allowed_classes' => [Ifsnop\MartinezRueda\Polygon::class, Ifsnop\MartinezRueda\Point::class]]
		);
		if (false !== $cached) {
			//logger(" D> Cache HIT!");
			return $cached;
		}
	}

	if (null === $polygon2) {
		$result = MR\Algorithm::$operation($polygon1);
	} else {
		$result = MR\Algorithm::$operation($polygon1, $polygon2);
	}
	//logger(" D> Cache MISS! Guardando {$operation} en diskcache: {$nombre_grupo_sensores}");
	crearCarpetaResultados($pathname);
	file_put_contents($filename, serialize($result));
	return $result;
}

/**
 * Cobertura multiradar por refinamiento incremental.
 * Al añadir el radar S, cada celda P se parte en P∩S (pasa a tener S) y P−S (se queda igual), y se añade
 * S−(unión de los anteriores). Las celdas vacías se descartan, así que el trabajo depende del número de zonas
 * de solape que existen y no de las 2^N−1 combinaciones de radares.
 * El resultado se guarda en disco con una clave que incluye el nivel de vuelo, los radares y el contenido de
 * sus polígonos, de modo que un cambio en cualquier cobertura monoradar invalida la caché.
 *
 * @param array<string, MR\Polygon> $mr_polygons polígono de cada sensor
 * @return array{celdas: array<string, MR\Polygon>, union: MR\Polygon} celdas: "a,b" => zona cubierta exactamente por a y b
 */
function multi_refinamiento(array $mr_polygons, string $flWithPad): array
{
	ksort($mr_polygons);
	$clave = sha1($flWithPad . '|' . implode(',', array_keys($mr_polygons)) . '|' . serialize($mr_polygons));
	$ruta = "cache" . DIRECTORY_SEPARATOR . "multi" . DIRECTORY_SEPARATOR . $clave[0] . $clave[1] . DIRECTORY_SEPARATOR;
	$fichero = $ruta . $clave . ".ser";
	if (is_file($fichero)) {
		$cacheado = unserialize(
			(string) file_get_contents($fichero),
			['allowed_classes' => [MR\Polygon::class, MR\Point::class]]
		);
		if (is_array($cacheado) && isset($cacheado['celdas'], $cacheado['union'])) {
			logger(" D> Multicobertura recuperada de la caché {$fichero}");
			logger(" I> Refinamiento FL{$flWithPad}: recuperado de la caché, " . count($cacheado['celdas']) . " zonas");
			return $cacheado;
		}
	}

	$timer = microtime(true);
	$operaciones = 0;
	$celdas = array();
	$union = null;
	$totalRadares = count($mr_polygons);
	logger(" I> Refinamiento multiradar FL{$flWithPad}: {$totalRadares} radares (" . implode(', ', array_keys($mr_polygons)) . ")");
	// progreso: como mucho una línea cada BERTA_PROGRESO_SEGUNDOS, al acabar un radar o dentro de uno largo
	$ultimoProgreso = $timer;
	$progreso = function (string $detalle) use (&$ultimoProgreso, $timer, $flWithPad): void {
		$ahora = microtime(true);
		if ($ahora - $ultimoProgreso >= BERTA_PROGRESO_SEGUNDOS) {
			logger(" I> Refinamiento FL{$flWithPad}: {$detalle}, " . sprintf('%.1f', $ahora - $timer) . "s");
			$ultimoProgreso = $ahora;
		}
	};
	$numeroRadar = 0;
	foreach ($mr_polygons as $sensor => $S) {
		$numeroRadar++;
		$nuevas = array();
		$numeroZona = 0;
		$totalZonas = count($celdas);
		foreach ($celdas as $nombre => $P) {
			$numeroZona++;
			$progreso("radar {$numeroRadar}/{$totalRadares} ({$sensor}), zona {$numeroZona}/{$totalZonas}");
			$interseccion = MR\Algorithm::intersect($P, $S); $operaciones++;
			if ($interseccion->numPoints > 0) {
				$nuevas[$nombre . ',' . $sensor] = $interseccion;
				$resta = MR\Algorithm::difference($P, $S); $operaciones++;
				if ($resta->numPoints > 0) {
					$nuevas[$nombre] = $resta;
				}
			} else {
				$nuevas[$nombre] = $P; // S no toca esta celda
			}
		}
		if (null === $union) {
			$solo = $S;
			$union = $S;
		} else {
			$solo = MR\Algorithm::difference($S, $union); $operaciones++;
			$union = MR\Algorithm::union($union, $S); $operaciones++;
		}
		if ($solo->numPoints > 0) {
			$nuevas[$sensor] = $solo;
		}
		$celdas = $nuevas;
		if ($numeroRadar < $totalRadares) {
			$progreso("radar {$numeroRadar}/{$totalRadares} ({$sensor}), " . count($celdas) . " zonas");
		}
	}
	logger(" I> Refinamiento FL{$flWithPad}: " . count($celdas) . " zonas, {$operaciones} operaciones, " . sprintf('%.2f', microtime(true) - $timer) . "s");

	$resultado = array('celdas' => $celdas, 'union' => $union);
	crearCarpetaResultados($ruta);
	file_put_contents($fichero, serialize($resultado));
	return $resultado;
}
