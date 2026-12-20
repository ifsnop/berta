<?php
declare(strict_types=1);

// distancias a las palabras indicadas en el fichero desde donde se va a leer la informacion del terreno
CONST DISTANCIA_A_SITE = 5;
CONST DISTANCIA_A_K_FACTOR = 9;
CONST DISTANCIA_A_METHOD = 7;
CONST DISTANCIA_A_TOWER_HEIGHT = 12;
CONST DISTANCIA_A_RANGE = 6;
CONST DISTANCIA_A_TERRAIN_HEIGHT = 14;
CONST DISTANCIA_A_LONGITUDE = 10;
CONST DISTANCIA_A_LATITUDE = 9;
CONST DISTANCIA_A_VERSION = 8;
CONST DISTANCIA_A_CENTRALANGLE = 13;
CONST DISTANCIA_A_HEIGHTREFERENCE = 16;

/*
// VERSION 1
Site LE_PARACUELLOS1
k_factor 1.33
Method 136
TowerHeight 20.24
Range 250.0
TerrainHeight 706.0
720

// VERSION 2
Site EXP_LE_SESOLLES
Version 2
Longitude 2.437613888888889
Latitude 41.77376388888889
CentralAngle k_factor
HeightReference EGM96
k_factor 1.333333
TowerHeight 35.0
Range 250.0
TerrainHeight 1661.2135000000321
360
*/


/**
 * Nombre de sensor para el campo Site de un screening: en minúsculas, con los espacios como "_" y sin caracteres
 * que no valgan en un nombre de fichero (se sustituyen por "_"). No puede empezar por "%" ni por "." (getRadars()
 * se salta esos .rdb).
 */
function nombreSensorScreening(string $site): string
{
	$nombre = strtolower(preg_replace('/\s+/', '_', trim($site)));
	$nombre = (string) preg_replace('/[^a-z0-9_.-]/', '_', $nombre);
	return ltrim($nombre, '.');
}

/**
 * -k: comprueba un screening versión 2 entero (los errores de formato paran con un mensaje claro, igual que al
 * calcular) y genera el .rdb del sensor, con el nombre que viene en su campo Site.
 *
 * Sin $directorio, el .rdb se escribe en el directorio actual y su línea screening: cita el fichero tal y como se
 * pasó. Con $directorio (--rdb-dir), se dejan allí <nombre>.rdb y una copia del screening, <nombre>.scr, y el .rdb
 * lo cita sin ruta: el sensor queda completo en ese directorio (ver resolverScreening()). Los ficheros se escriben
 * de forma atómica y sustituyen a los que hubiera con el mismo nombre. Con $json, escribe por stdout los datos del
 * sensor generado. Termina el programa.
 */
function crearRdbFromScreeningV2(string $filepath, ?string $directorio = null, bool $json = false): never
{
    if (false === ($contenidoFichero = @file($filepath, FILE_SKIP_EMPTY_LINES | FILE_IGNORE_NEW_LINES))) {
	logger(NivelLog::Error, "No ha sido posible leer el fichero: >" . $filepath . "<");
	exit(-1);
    }

    if (count($contenidoFichero) < 11 || "Version 2" != trim($contenidoFichero[1])) {
	logger(NivelLog::Error, "Solo válido para screenings v2: >{$filepath}< no tiene la cabecera 'Version 2'");
	exit(-1);
    }

    logger(NivelLog::Depuracion, "Procesando fichero screening versión 2");
    $screening = array(
	'site'     	=> substr(trim($contenidoFichero[0]), DISTANCIA_A_SITE),
	'version' => (int) substr(trim($contenidoFichero[1]), DISTANCIA_A_VERSION),
	'longitude' 	=> doubleval(substr(trim($contenidoFichero[2]), DISTANCIA_A_LONGITUDE)),
	'latitude' 	=> doubleval(substr(trim($contenidoFichero[3]), DISTANCIA_A_LATITUDE)),
	'centralAngle' => substr(trim($contenidoFichero[4]), DISTANCIA_A_CENTRALANGLE),
	'heightReference' => substr(trim($contenidoFichero[5]), DISTANCIA_A_HEIGHTREFERENCE),
	'k-factor' 	=> doubleval(substr(trim($contenidoFichero[6]), DISTANCIA_A_K_FACTOR)),
	'towerHeight' 	=> doubleval(substr(trim($contenidoFichero[7]), DISTANCIA_A_TOWER_HEIGHT)),
	'range' 	=> doubleval(substr(trim($contenidoFichero[8]), DISTANCIA_A_RANGE)),
	'terrainHeight' => doubleval(substr(trim($contenidoFichero[9]), DISTANCIA_A_TERRAIN_HEIGHT)),
	'totalAzimuths' => (int) trim($contenidoFichero[10]),
	'method'   	=> false,
    );
    if (0 !== strpos(trim($contenidoFichero[0]), 'Site ')) {
	errorScreening($filepath, $contenidoFichero, 0, "se esperaba la línea 'Site <nombre>' de la cabecera versión 2");
    }
    $screening['name'] = nombreSensorScreening($screening['site']);
    if ("" === $screening['name']) {
	errorScreening($filepath, $contenidoFichero, 0, "el campo Site no da un nombre de sensor válido");
    }
    if ($screening['range'] <= 0) {
	errorScreening($filepath, $contenidoFichero, 8, "el alcance (Range) debe ser mayor que 0 NM");
    }

    // el fichero entero, como al calcular: cabecera (M7) y todos los acimuts y obstáculos (M6a)
    cargarDatosTerreno(array('radar' => $screening['name'], 'screening' => $filepath, 'secondaryMaximumRange' => $screening['range']));

    logger(NivelLog::Depuracion, "Generando .rdb asociado");
    [$lat, $lon] = DECtoDMS($screening['latitude'], $screening['longitude']);
    if (null === $directorio) {
	$rutaRdb = $screening['name'] . ".rdb";
	$rutaScr = $filepath;
	$citaScr = $filepath;
    } else {
	$base = rtrim($directorio, "/\\") . DIRECTORY_SEPARATOR;
	$rutaRdb = $base . $screening['name'] . ".rdb";
	$rutaScr = $base . $screening['name'] . ".scr";
	$citaScr = $screening['name'] . ".scr";
    }
    $content = "radarIdentifier: \"{$screening['name']}\"
radarLatitude: \"{$lat}\"
radarLongitude: \"{$lon}\"
radarGroundAltitude: \"{$screening['terrainHeight']}\"
radarType: \"ModeS\"
antennaType: \"single\"
radarRevolutionTime: \"-1\"
screening: \"{$citaScr}\"
surveillanceMap: \"\"
nodeNumber: \"\"
interrogationMode: \"Single Interrogation mode\"
acquisitionMode: \"Normal Acquisition mode\"
primaryElectricalHeight: \"0\"
primaryConeOfSilence: \"45.000000\"
primaryMinimumRange: \"0.50\"
primaryMaximumRange: \"100\"
secondaryElectricalHeight: \"{$screening['towerHeight']}\"
secondaryConeOfSilence: \"45.000000\"
secondaryMinimumRange: \"0.250000\"
secondaryMaximumRange: \"{$screening['range']}\"
coordinateType: \"polar\"
validationBit: \"0\"
rangePrecision: \"256\"
azimuthPrecision: \"16384\"
xPrecision: \"19.770000\"
yPrecision: \"19.770000\"
usage: \"civil en-route\"
sic: \"-1\"
sac: \"-1\"
uap: \"-1\"
appl: \"-1\"
comments: \"RADAR: \"
";

    // primero el screening y después el .rdb que lo cita: quien lea el directorio nunca ve un .rdb sin su screening
    if ($rutaScr !== $filepath && realpath($filepath) !== realpath($rutaScr)) {
	$datos = @file_get_contents($filepath);
	if (false === $datos || !escribirAtomico($rutaScr, $datos)) {
	    logger(NivelLog::Error, "No se pudo copiar el screening a >{$rutaScr}<");
	    exit(-1);
	}
    }
    if (!escribirAtomico($rutaRdb, $content)) {
	logger(NivelLog::Error, "No se pudo escribir >{$rutaRdb}<");
	exit(-1);
    }
    logger(NivelLog::Info, "Generado fichero >{$rutaRdb}<");

    if ($json) {
	print json_encode(array(
	    'nombre' => $screening['name'],
	    'site' => $screening['site'],
	    'rdb' => $rutaRdb,
	    'screening' => $rutaScr,
	    'lat' => $screening['latitude'],
	    'lon' => $screening['longitude'],
	    'altitud_terreno_m' => $screening['terrainHeight'],
	    'altura_torre_m' => $screening['towerHeight'],
	    'alcance_nm' => $screening['range'],
	    'k_factor' => $screening['k-factor'],
	    'acimuts' => $screening['totalAzimuths'],
	), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
    exit(0);
}

/**
 * Error de formato en un fichero de screening: informa del fichero, del registro y de su contenido, y termina.
 * Un screening mal formado no se corrige ni se ignora en silencio, porque daría coberturas falsas.
 *
 * @param string $fichero ruta del screening
 * @param array $lineas contenido del fichero (sin líneas vacías)
 * @param int $indice registro en $lineas donde se detectó el problema (se muestra empezando en 1)
 * @param string $motivo qué se esperaba
 */
function errorScreening(string $fichero, array $lineas, int $indice, string $motivo): never
{
	$contenido = $lineas[$indice] ?? '(fin de fichero)';
	logger(NivelLog::Error, "Screening >{$fichero}< mal formado en el registro " . ($indice + 1) .
		" (sin contar líneas vacías): {$motivo}. Contenido: >" . trim((string) $contenido) . "<");
	exit(-1);
}

/**
 * Alturas de la antena y factor k de la cabecera de un screening (versión 1 o 2), con las claves que usa
 * cargarDatosTerreno(). No lee los acimuts: sirve cuando la cobertura sale de la caché y el terreno no se ha cargado.
 *
 * @return array{'k-factor': float, towerHeight: float, terrainHeight: float}
 */
function cabeceraScreening(string $fichero): array
{
	static $leidas = array();
	if (isset($leidas[$fichero])) {
		return $leidas[$fichero];
	}
	$claves = array('k_factor' => 'k-factor', 'TowerHeight' => 'towerHeight', 'TerrainHeight' => 'terrainHeight');
	$cabecera = array();
	$f = @fopen($fichero, 'r');
	while (false !== $f && count($cabecera) < count($claves) && false !== ($linea = fgets($f)) && !str_starts_with($linea, 'AZIMUTH')) {
		if (preg_match('/^(k_factor|TowerHeight|TerrainHeight)\s+(\S+)/', trim($linea), $m)) {
			$cabecera[$claves[$m[1]]] = doubleval($m[2]);
		}
	}
	if (false !== $f) {
		fclose($f);
	}
	if (count($cabecera) < count($claves)) {
		logger(NivelLog::Error, "No se pueden leer k_factor, TowerHeight y TerrainHeight de la cabecera de >{$fichero}<");
		exit(-1);
	}
	return $leidas[$fichero] = $cabecera;
}

/**
 * Esta funcion se encarga de abrir el fichero de terrenos y leer la informacion para almacenarla en memoria.
 * @param array $radar información del radar que vamos a procesar
 * @param float $forzarAlcance Forzar un alcance en millas náuticas (que viene de la definición del radar) si no queremos usar el del screening
 * @return array $radar datos del radar con la información del fichero de screening incorporado
 */
function cargarDatosTerreno($radar, float $forzarAlcance = -1.0)
{

	$first_warning_wallnode = true; // para imprimir el aviso de terreno corrupto una sola vez
	$first_warning_distance = true; // para imprimir el aviso de distancia duplicada

	// esta funcion guarda el contenido del fichero en un array 
	if (false === ($contenidoFichero = @file($radar['screening'], FILE_SKIP_EMPTY_LINES | FILE_IGNORE_NEW_LINES))) {
		logger(NivelLog::Error, "No ha sido posible leer el fichero: >" . $radar['screening'] . "<");
		exit(-1);
	}

	if ("Version 2" == trim($contenidoFichero[1])) {
		logger(NivelLog::Depuracion, "Procesando fichero screening versión 2");
		$screening = array(
			'site'     	=> substr(trim($contenidoFichero[0]), DISTANCIA_A_SITE),
			'version' => (int) substr(trim($contenidoFichero[1]), DISTANCIA_A_VERSION),
			'longitude' 	=> doubleval(substr(trim($contenidoFichero[2]), DISTANCIA_A_LONGITUDE)),
			'latitude' 	=> doubleval(substr(trim($contenidoFichero[3]), DISTANCIA_A_LATITUDE)),
			'centralAngle' => substr(trim($contenidoFichero[4]), DISTANCIA_A_CENTRALANGLE),
			'heightReference' => substr(trim($contenidoFichero[5]), DISTANCIA_A_HEIGHTREFERENCE),
			'k-factor' 	=> doubleval(substr(trim($contenidoFichero[6]), DISTANCIA_A_K_FACTOR)),
			'towerHeight' 	=> doubleval(substr(trim($contenidoFichero[7]), DISTANCIA_A_TOWER_HEIGHT)),
			'range' 	=> doubleval(substr(trim($contenidoFichero[8]), DISTANCIA_A_RANGE)),
			'terrainHeight' => doubleval(substr(trim($contenidoFichero[9]), DISTANCIA_A_TERRAIN_HEIGHT)),
			'totalAzimuths' => (int) trim($contenidoFichero[10]),
			'method'   	=> false,
			'listaAzimuths' => array(),
		);
		$lineaActual = 11; // primera línea donde comienzan los AZIMUT

		// M7: BERTA sólo interpreta el formato «EGM96 – 4/3 Earth model» de PREDICT (SRS-ALG-LOS 4.1.1.3.1,
		// tabla 2). Con CentralAngle 1 los ángulos están en la esfera 3/3 y con HeightReference WGS84 las
		// alturas están sobre el elipsoide (en España, unos 50 m por encima del nivel del mar), así que la
		// cobertura saldría mal sin avisar. Se para en vez de corregirlo.
		foreach ([4 => 'CentralAngle', 5 => 'HeightReference'] as $linea => $campo) {
			if (0 !== strpos(trim($contenidoFichero[$linea]), $campo . ' ')) {
				errorScreening($radar['screening'], $contenidoFichero, $linea, "se esperaba la línea '{$campo} <valor>' de la cabecera versión 2");
			}
		}
		if ('k_factor' !== trim($screening['centralAngle'])) {
			errorScreening($radar['screening'], $contenidoFichero, 4,
				"CentralAngle debe ser 'k_factor' (modelo de Tierra 4/3); BERTA no interpreta otros modelos");
		}
		if ('EGM96' !== strtoupper(trim($screening['heightReference']))) {
			errorScreening($radar['screening'], $contenidoFichero, 5,
				"HeightReference debe ser 'EGM96' (alturas sobre el nivel medio del mar, como los niveles de vuelo)");
		}
		// la posición del screening debe ser la del radar: el radio de cada acimut depende de la latitud
		if (isset($radar['lat'], $radar['lon']) &&
			(abs($screening['latitude'] - $radar['lat']) > 0.001 || abs($screening['longitude'] - $radar['lon']) > 0.001)) {
			logger(NivelLog::Aviso, "El screening >{$radar['screening']}< está en lat {$screening['latitude']} lon {$screening['longitude']}" .
				" y el radar en lat {$radar['lat']} lon {$radar['lon']}: se usa la posición del .rdb");
		}
	} else {
		logger(NivelLog::Depuracion, "Procesando fichero screening versión 1");
		$screening = array(
			'site'     	=> substr(trim($contenidoFichero[0]), DISTANCIA_A_SITE),
			'k-factor' 	=> doubleval(substr(trim($contenidoFichero[1]), DISTANCIA_A_K_FACTOR)),
			'method'   	=> doubleval(substr(trim($contenidoFichero[2]), DISTANCIA_A_METHOD)),
			'towerHeight' 	=> doubleval(substr(trim($contenidoFichero[3]), DISTANCIA_A_TOWER_HEIGHT)),
			'range' 	=> doubleval(substr(trim($contenidoFichero[4]), DISTANCIA_A_RANGE)),
			'terrainHeight' => doubleval(substr(trim($contenidoFichero[5]), DISTANCIA_A_TERRAIN_HEIGHT)),
			'totalAzimuths' => (int) trim($contenidoFichero[6]),
			'latitude' => false,
			'longitude' => false,
			'version' => 1,
			'centralAngle' => false,
			'heightReference' => false,
			'listaAzimuths' => array(),
		);
		$lineaActual = 7; // primera línea donde comienzan los AZIMUT
	}
	//TRATAMIENTO DE LOS DATOS DE LOS AZIMUTHS (Segunda parte del fichero)
	// recorremos los azimuths
	logger(NivelLog::Detalle, "Cargado contenido de >" . $radar['screening'] . "< totalAzimuths(" . $screening['totalAzimuths'] . ")");
	$timer = microtime(true);
	for ($i = 0; $i < $screening['totalAzimuths']; $i++) {
		$listaObstaculos = array();
		// buscamos el bloque que comienza por AZIMUTH (sin salirnos del fichero)
		while (isset($contenidoFichero[$lineaActual]) && "AZIMUTH" != substr($contenidoFichero[$lineaActual], 0, 7)) {
			$lineaActual++;
		}
		if (!isset($contenidoFichero[$lineaActual])) {
			errorScreening($radar['screening'], $contenidoFichero, $lineaActual,
				"el fichero termina tras {$i} de {$screening['totalAzimuths']} acimuts");
		}
		// anotamos el acimut actual: deben ir seguidos desde 0 (0, 1, 2... totalAzimuths-1),
		// porque el resto del cálculo usa el número de acimut como índice
		if (1 !== preg_match('/^AZIMUTH\s+(\d+)\s*$/', trim($contenidoFichero[$lineaActual]), $m)) {
			errorScreening($radar['screening'], $contenidoFichero, $lineaActual, "se esperaba 'AZIMUTH <número>'");
		}
		$acimutActual = (int) $m[1];
		if ($acimutActual !== $i) {
			errorScreening($radar['screening'], $contenidoFichero, $lineaActual,
				"se esperaba el acimut {$i} y aparece el {$acimutActual}");
		}
		$lineaActual++;

		// anotamos el número de obstaculos para ese acimut: entero positivo
		$contadorObstaculos = trim((string) ($contenidoFichero[$lineaActual] ?? ''));
		if (!ctype_digit($contadorObstaculos) || 0 == (int) $contadorObstaculos) {
			errorScreening($radar['screening'], $contenidoFichero, $lineaActual,
				"se esperaba el número de obstáculos (entero mayor que 0) del acimut {$acimutActual}");
		}
		$contadorObstaculos = (int) $contadorObstaculos;
		$lineaActual++;

		// insertamos el radar como primer obstaculo, para resolver el caso de que
		// el primer obstaculo este muy alejado. 

		$listaObstaculos[] = array(
			'angulo' => 0,
			'altura' => $screening['towerHeight'] + $screening['terrainHeight']
		);

		// recorre el numero de obstaculos para cada azimut
		$oldAngulo = false;
		for ($j = 0; $j < $contadorObstaculos; $j++) {
			$pattern = '/\(\s+(\S+)\s+\|\s+(\S+)\s+\)/';
			// la línea debe existir, tener la forma "( ángulo | altura )" y ambos valores deben ser numéricos;
			// antes una línea que no encajaba (preg_match devuelve 0) se aceptaba como el obstáculo (0, 0)
			if (!isset($contenidoFichero[$lineaActual])) {
				errorScreening($radar['screening'], $contenidoFichero, $lineaActual,
					"el fichero termina tras " . $j . " de {$contadorObstaculos} obstáculos del acimut {$acimutActual}");
			}
			if (1 !== preg_match($pattern, $contenidoFichero[$lineaActual], $salida)
				|| !is_numeric($salida[1]) || !is_numeric($salida[2])) {
				// $salida tiene 3 posiciones, las dos ultimas contienen los strings que necesitamos
				errorScreening($radar['screening'], $contenidoFichero, $lineaActual,
					"se esperaba un obstáculo '( ángulo | altura )' numérico (" . ($j + 1) .
					" de {$contadorObstaculos} del acimut {$acimutActual})");
			}
			// convierte el string a numero y los almacena en el array
			$angulo = doubleval($salida[1]);
			$altura = doubleval($salida[2]);

			$listaObstaculos[] = array(
				'angulo' => $angulo,
				'altura' => $altura
			);
			$lineaActual++;
		}
		// anadimos un obstaculo mas por que hemos insertado el radar como primer obstaculo
		$screening['listaAzimuths'][$acimutActual] = $listaObstaculos;
	} // end for exterior

	logger(NivelLog::Detalle, "Cargado contenido de >" . $radar['screening'] . "< en " . round(microtime(true) - $timer, 3) . "s");
	// Radio medio aumentado, sólo para estimaciones y herramientas de medida. El cálculo de coberturas usa el
	// radio de cada acimut, k · R_dir(latitud, acimut), como PREDICT (P2, ver radioDireccionalWGS84()).
	$screening['radioTerrestreAumentado'] = $screening['k-factor'] * BERTA_RADIO_TERRESTRE;
	$alcanceScreening = $screening['range'];

	// tenemos tres alcances posibles: el que viene definido en el screening, el definido en el .rdb o uno forzado por línea de comandos
	// vamos a descartar siempre el que viene en el screening, y usaremos el que viene del .rdb
	if ($forzarAlcance > 0) {
		// utiliza el alcance que pasamos a la función
		$radar['range'] = $forzarAlcance;
		logger(NivelLog::Detalle, "Se ha forzado un alcance de " . $radar['range'] .
			"NM / " . ($radar['range'] * BERTA_MILLA_NAUTICA_EN_METROS) . "m");
	} else {
		// utiliza el alcance definido en el .rdb para un radar secundario
		$radar['range'] = $radar['secondaryMaximumRange'];
		logger(NivelLog::Detalle, "El alcance definido en el fichero del radar es {$radar['range']}NM / " .
			$radar['range'] * BERTA_MILLA_NAUTICA_EN_METROS . "m");
	}
	// PREDICT corta el perfil con un muro vertical en su propio alcance oblicuo (SRS-ALG-LOS 3.6): si el del .rdb
	// es mayor, más allá de ese alcance no habrá cobertura. Los screenings antiguos traen Range 0.
	if ($forzarAlcance <= 0 && $alcanceScreening > 0 && abs($alcanceScreening - (float) $radar['range']) > 0.01) {
		logger(NivelLog::Aviso, "El screening >{$radar['screening']}< se calculó con un alcance de {$alcanceScreening}NM" .
			" y el .rdb define {$radar['range']}NM");
	}
	$screening['range'] = $radar['range'];
	$radar['screening_file'] = $radar['screening'];
	$radar['screening'] = $screening;

	/*
        if ( false !== strpos($radar['radar'], "-psr") ) {
            logger(NivelLog::Info, "Detectado PSR, ajustando nombre, REVISAR porque ahora screening|site no se usa"); exit(-1);
            $radar['screening']['site'] = $radar['screening']['site'] . "_PSR";
        }
       */
	return $radar;
}
