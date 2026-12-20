<?php
declare(strict_types=1);

/**
 * Utilizando la lógica del SASS-C, busca un fichero recording_details.par y
 * obtiene los radares configurados para la evaluación. Luego busca en el
 * directorio donde estén definidos todos los radares y extrae, dependiendo
 * de $parse_all, o bien de todos o bien de sólo los definidos en la
 * evaluación, un array con la información.
 *
 * Un directorio sin ningún .rdb da una lista vacía: con -l no es un error (se lista "nada") y en el cálculo
 * main.php falla porque el sensor pedido no existe. Un directorio que no existe es un error.
 *
 * Dos .rdb pueden dar el mismo sensor: el primario de x.rdb es "x-psr", igual que el de un x-psr.rdb. Gana
 * siempre el .rdb que se llama como el sensor (x-psr.rdb), sea cual sea el orden en que los devuelve find, y se
 * avisa con los dos ficheros.
 *
 * @param string $eval_dir Directorio donde está configurada la evaluación
 * @param bool   $parse_all Ignora recording_details.par y lee todos los radares definidos
 *
 * @return array Listado de radares configurado
 */
function getRadars($eval_dir, $parse_all = false) {

    $radars = array();

    if ( !file_exists($eval_dir) ) {
        logger(NivelLog::Error, "El path >$eval_dir< no existe"); exit(-1);
    }

    if ( false === $parse_all) { // código muerto, lo normal es recorrer todos los radares definidos y no sólo los de la grabación
		// obtenemos el nombre del fichero que contiene todos los radares activos en la evaluación
		exec("/usr/bin/find $eval_dir -name  \"recording_details.par\" | grep -v \"\\.eva\" | grep -v \"\\.cfg\" 2> /dev/null", $recording_details_file);
		if ( 0 == count($recording_details_file) ) {
            logger(NivelLog::Error, "No hay ningún recording_details.par en >{$eval_dir}<"); exit(-1);
		}
		$recording_details_file = $recording_details_file[0]; // $eval_dir . "/recording_details.par";
		if ( false === ( $recording_details_content = file_get_contents($recording_details_file)) ) {
	    	logger(NivelLog::Error, "No se puede abrir >{$recording_details_file}<"); exit(-1);
		}
		// quita las terminaciones de línea msdos/unix y separa por líneas en un array
		$recording_details_content = preg_split("/[\r\n|\n\r|\n]/", $recording_details_content, 0 /*NULL*/, PREG_SPLIT_NO_EMPTY);

        foreach( $recording_details_content as $recording_details_line ) { // por cada radar, abre el fichero .rdb correspondiente
	    	if ( (($count1 = preg_match("/^RADAR_DATAFILE_NAME(\d+)\s+(\w+)/", $recording_details_line, $m1, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count1>0) ) {
	        	$name = $m1[2][0];
	        	$sassc_id = $m1[1][0];
	        	exec("/usr/bin/find -L $eval_dir -name \"{$name}.rdb\" 2> /dev/null", $radar_rbk_file);
	        	if ( 0 == count($radar_rbk_file) ) {
	            	logger(NivelLog::Error, "No hay ningún {$name}.rdb en >{$eval_dir}<"); exit(-1);
            	}
	        	$radar_rbk_file = $radar_rbk_file[0] . $eval_dir . "/radar_data.rbk/" . $name . ".rdb";
				print $radar_rbk_file . PHP_EOL; exit(-1); // comprobar este código porque 
	        	$radars = array_merge( $radars, parseRBKFile($radar_rbk_file, $name, $sassc_id) );
	    	}
        }
    } else {
        exec("/usr/bin/find -L " . escapeshellarg((string) $eval_dir) . " -maxdepth 2 -name \"*.rdb\" 2> /dev/null", $radar_rbk_files);
		sort($radar_rbk_files); // el mismo orden siempre, también para los nombres repetidos
		if ( 0 == count($radar_rbk_files) ) {
            logger(NivelLog::Detalle, "No hay ningún .rdb en >{$eval_dir}<");
        }
		foreach($radar_rbk_files as $radar_rbk_file) {
        	$pathinfo = pathinfo($radar_rbk_file);
    	    $name = $pathinfo['filename'];
    	    if ( $name[0] == "%" )
    	        continue;
            $radars = fusionarSensores($radars, parseRBKFile($radar_rbk_file, $name));
		}
    }
    return $radars;
}

/**
 * Añade a $radares los sensores de un .rdb. Si un nombre ya estaba, gana el sensor cuyo .rdb se llama como él
 * (x-psr.rdb sobre el primario de x.rdb); si ninguno o los dos se llaman así, el que ya estaba. Se avisa con los
 * dos ficheros.
 */
function fusionarSensores(array $radares, array $nuevos): array
{
	foreach ($nuevos as $nombre => $sensor) {
		if (!isset($radares[$nombre])) {
			$radares[$nombre] = $sensor;
			continue;
		}
		$propio = fn(array $s): bool => pathinfo((string) $s['fichero_rdb'], PATHINFO_FILENAME) === (string) $nombre;
		$gana = (!$propio($radares[$nombre]) && $propio($sensor)) ? $sensor : $radares[$nombre];
		$pierde = ($gana === $sensor) ? $radares[$nombre] : $sensor;
		logger(NivelLog::Aviso, "El sensor {$nombre} está en >{$gana['fichero_rdb']}< y en >{$pierde['fichero_rdb']}<; " .
			"se usa el de >" . basename((string) $gana['fichero_rdb']) . "<");
		$radares[$nombre] = $gana;
	}
	return $radares;
}

/**
 * Helper para getRadars(). Lee un fichero .rbk y lo devuelve en array,
 * realizando conversiones para los parámetros que lo necesiten.
 * (Convierte altitud total y posición a grados WGS-84)
 *
 * @param string $radar_rbk_file Directorio donde está configurada la evaluación
 * @param string $name Nombre del radar para el SASS-C, que se corresponde con el nombre del fichero .rbk sin la extensión
 * @param string $sassc_id Identificador del radar para el SASS-C
 *
 * @return array Listado de parámetros asociados a un radar
 */
function parseRBKFile(string $radar_rbk_file, string $name, string $sassc_id = "none")
{

	if (false === ($radar_rbk_contents = file_get_contents($radar_rbk_file))) {
		logger(NivelLog::Error, "No se puede acceder al contenido de >{$radar_rbk_file}<");
		exit(-1);
	}
	clearstatcache();
	if (false === ($fechaUltimaModificacion = filemtime($radar_rbk_file))) {
		logger(NivelLog::Error, "No se pudo obtener fecha de última modificación de >{$radar_rbk_file}<");
		exit(-1);
	};

	logger(NivelLog::Depuracion, "Última modificación de >" . basename($radar_rbk_file) . "< el " .
		date("Y/m/d H:i:s", $fechaUltimaModificacion));

    $lat = $lon = ""; $radarGroundAltitude = 0; $values = array(); $radar = array();
    // quita las terminaciones de línea msdos/unix y separa por líneas en un array
    $radar_rbk_contents = preg_split("/[\r\n|\n\r|\n]/", $radar_rbk_contents, 0, PREG_SPLIT_NO_EMPTY);
	
    foreach($radar_rbk_contents as $line) {
        //print $line . PHP_EOL;
		
        if ( (($count2 = preg_match("/^radarLatitude: \"(\d+):(\d+):(\d+).(\d+)([N|S])\"/", $line, $m2, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count2>0) ) {
			$lat = $m2[1][0] + $m2[2][0]/60 + ($m2[3][0] + $m2[4][0]/pow(10, strlen((string)$m2[4][0])))/3600;
	    	if ($m2[5][0]=="N") $lat *=1; else if ($m2[5][0]=="S") $lat *=-1;
	    	continue;
        }
        if ( (($count2 = preg_match("/^radarLongitude: \"(\d+):(\d+):(\d+).(\d+)([E|W])\"/", $line, $m2, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count2>0) ) {
	    	$lon = $m2[1][0] + $m2[2][0]/60 + ($m2[3][0] + $m2[4][0]/pow(10, strlen((string)$m2[4][0])))/3600;
	    	if ($m2[5][0]=="E") $lon *=1; else if ($m2[5][0]=="W") $lon *=-1;
	    	continue;
        }
        /*
        // Vamos a capturar las alturas en el grupo genérico, y luego
        // sumarlas cuando calculemos la cobertura
        if ( (($count2 = preg_match("/^radarGroundAltitude: \"([-+]?[0-9]*\.?[0-9]+)/", $line, $m2, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count2>0) ) {
	    $radarGroundAltitude = $m2[1][0];
	    continue;
        }
	if ( (($count2 = preg_match("/^secondaryElectricalHeight: \"([-+]?[0-9]*\.?[0-9]+)/", $line, $m2, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count2>0) ) {
	    $h += $m2[1][0];
	    continue;
	}
	if ( (($count2 = preg_match("/^primaryElectricalHeight: \"([-+]?[0-9]*\.?[0-9]+)/", $line, $m2, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count2>0) ) {
	    $h += $m2[1][0];
	    continue;
	}
	*/
	// este grupo captura el resto de valores que no necesitan transformación
	if ( (($count2 = preg_match("/^(\w+): \"(.*)\"/", $line, $m2, PREG_OFFSET_CAPTURE)) !== FALSE) && ($count2>0) ) {
            $values[$m2[1][0]] = $m2[2][0];
	    continue;
	}
    }

    if ( !empty($lat) && !empty($lon) ) {
	$radar[$name] = array(
	    'radar' => $name,
	    'lat' => $lat,
	    'lon' => $lon,
		'lat_deg' => $lat,
		'lon_deg' => $lon,
		'lat_rad' => deg2rad($lat),
		'lon_rad' => deg2rad($lon),
	    'sassc_id' => $sassc_id,
	);
	$radar[$name] = array_merge($radar[$name], $values);
	$radar[$name]['fecha_modificado'] = $fechaUltimaModificacion;
	$radar[$name]['fichero_rdb'] = $radar_rbk_file; // para la firma de la caché monoradar
	// la ruta del screening puede ser relativa al .rdb o al directorio actual (ver resolverScreening())
	if (isset($radar[$name]['screening'])) {
		$radar[$name]['screening'] = resolverScreening($radar[$name]['screening'], $radar_rbk_file);
	}
	$radar[$name]['coneOfSilence'] = doubleval($radar[$name]['secondaryConeOfSilence']);

	// si en el fichero se definen dos radares (PSR y SSR, hay que devolver dos radares, no uno!)
	if ( false !== strpos($radar[$name]['radarType'], "primary") ) {
            // copiamos en un radar nuevo los datos
            $radar[$name . "-psr"] = $radar[$name];
            $radar[$name . "-psr"]['coneOfSilence'] = doubleval($radar[$name]['primaryConeOfSilence']);
            // le cambiamos el nombre para reflejar que ahora tiene PSR
            $radar[$name . "-psr"]['radar'] = $radar[$name . "-psr"]['radar'] . "-psr";
	}
    } else {
        logger(NivelLog::Detalle, "El radar {$name} no tiene coordenadas definidas, se ignora");
    }
    return $radar;
}

/**
 * Versión del formato de un screening según su cabecera: 2 si el segundo registro es "Version 2", 1 si no, y null
 * si no se puede leer. Sólo lee el principio del fichero.
 */
function versionScreening(string $fichero): ?int
{
	if (!is_file($fichero) || false === ($f = @fopen($fichero, 'r'))) {
		return null;
	}
	$registros = array();
	while (count($registros) < 2 && false !== ($linea = fgets($f, 4096))) {
		if ("" !== trim($linea)) {
			$registros[] = trim($linea);
		}
	}
	fclose($f);
	return (2 == count($registros) && "Version 2" === $registros[1]) ? 2 : 1;
}

/**
 * Datos de los sensores de getRadars() para -l --json, ordenados por nombre. Un radar con primario da dos
 * sensores (<nombre> y <nombre>-psr), como en el cálculo. El alcance es el que usará el cálculo sin -m: el
 * primario para los -psr y el secundario para el resto, en NM. 'filtros' son los que admite -F para el sensor.
 *
 * @return list<array<string, mixed>>
 */
function listaSensoresJson(array $radares): array
{
	ksort($radares);
	$filtros = filtrosDisponibles($radares);
	$lista = array();
	foreach ($radares as $nombre => $r) {
		$psr = str_ends_with((string) $nombre, "-psr");
		$screening = (string) ($r['screening'] ?? "");
		$lista[] = array(
			'nombre' => (string) $nombre,
			'identificador' => $r['radarIdentifier'] ?? null,
			'tipo' => $r['radarType'] ?? null,
			'psr' => $psr,
			'lat' => (float) $r['lat'],
			'lon' => (float) $r['lon'],
			'altitud_terreno_m' => isset($r['radarGroundAltitude']) ? (float) $r['radarGroundAltitude'] : null,
			'alcance_nm' => (float) ($psr ? ($r['primaryMaximumRange'] ?? 0) : ($r['secondaryMaximumRange'] ?? 0)),
			'cono_grados' => (float) ($r['coneOfSilence'] ?? 0),
			'rdb' => $r['fichero_rdb'],
			'screening' => $screening,
			'screening_existe' => "" !== $screening && is_file($screening),
			'screening_version' => ("" !== $screening) ? versionScreening($screening) : null,
			'filtros' => listaFiltrosJson($filtros[$nombre]),
		);
	}
	return $lista;
}
