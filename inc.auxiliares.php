<?php
declare(strict_types=1);

/**
 * Indica si un resultado de cobertura tiene al menos un anillo con área (3 o más puntos).
 * false, null, [] y [[]] (anillo vacío, como el de cachés antiguas) significan "sin cobertura".
 *
 * @param mixed $polygons lista de anillos [[lat, lon], ...] o false
 * @return bool true si hay cobertura que dibujar
 */
function tieneCobertura($polygons): bool
{
    if (!is_array($polygons)) {
        return false;
    }
    foreach ($polygons as $anillo) {
        if (is_array($anillo) && count($anillo) >= 3) {
            return true;
        }
    }
    return false;
}

/** Radio nominal de la Tierra de la atmósfera estándar ICAO, para pasar de altura geopotencial a geométrica (m). */
const BERTA_RADIO_GEOPOTENCIAL = 6356766.0;

/**
 * Convención de altura de los niveles de vuelo para todo el proceso (--geopotential, experimental). Sin
 * argumento la consulta; con argumento la fija (se hace una vez, al leer las opciones). Por defecto false.
 */
function usarAlturaGeopotencial(?bool $activar = null): bool
{
    static $geopotencial = false;
    if (null !== $activar) {
        $geopotencial = $activar;
    }
    return $geopotencial;
}

/**
 * Niveles AGL para todo el proceso (--agl): cada nivel de -s es una altura en pies sobre el terreno en vez de
 * un FL. Sin argumento la consulta; con argumento la fija (una vez, al leer las opciones). Por defecto false.
 */
function usarNivelesAGL(?bool $activar = null): bool
{
    static $agl = false;
    if (null !== $activar) {
        $agl = $activar;
    }
    return $agl;
}

/**
 * Código de un nivel para directorios y ficheros: "005" (FL005) o, con --agl, "AGL00500ft" (500 ft AGL).
 */
function codigoNivel(int $nivel): string
{
    return usarNivelesAGL() ? "AGL" . str_pad((string) $nivel, 5, "0", STR_PAD_LEFT) . "ft"
        : str_pad((string) $nivel, 3, "0", STR_PAD_LEFT);
}

/**
 * Nombre de un nivel para ficheros y registro: "FL005" o, con --agl, "AGL00500ft".
 */
function nombreNivel(int $nivel): string
{
    return usarNivelesAGL() ? codigoNivel($nivel) : "FL" . codigoNivel($nivel);
}

/**
 * Nombre de un nivel para leer: "FL005" o, con --agl, "500 ft AGL".
 */
function textoNivel(int $nivel): string
{
    return usarNivelesAGL() ? number_format($nivel, 0, ',', '.') . " ft AGL" : nombreNivel($nivel);
}

/**
 * altitudeMode de los polígonos KML: pegados al suelo para los FL; con --agl, a la altura del nivel sobre el
 * terreno (relativeToGround), con la altura en metros de alturaNivelMetros() en cada vértice.
 */
function modoAltitudKML(): string
{
    return usarNivelesAGL() ? "relativeToGround" : "clampToGround";
}

/**
 * Altura en metros a la que BERTA calcula un nivel.
 * Por defecto, sobre el nivel del mar: FL · 100 · 0,3048. Con --geopotential (experimental), ese valor es la
 * altura geopotencial H del nivel con QNH estándar y se devuelve la geométrica h = r·H / (r − H), r = 6.356.766 m,
 * como hace PREDICT (SRS-ALG-MISC 4.2). Ver docs/flight-levels-geopotential-height.md.
 * Con --agl el nivel está en pies y la altura es sobre el terreno: pies · 0,3048.
 */
function alturaNivelMetros(float $fl): float
{
    if (usarNivelesAGL()) {
        return $fl * BERTA_FEET_TO_METERS;
    }
    $h = $fl * 100.0 * BERTA_FEET_TO_METERS;
    return usarAlturaGeopotencial() ? BERTA_RADIO_GEOPOTENCIAL * $h / (BERTA_RADIO_GEOPOTENCIAL - $h) : $h;
}

/**
 * Firma de los datos de los que depende la caché monoradar de un sensor: contenido del .rdb y del .scr,
 * si se calcula el cono y la versión de la caché. Si cualquiera cambia, la firma cambia y la caché
 * guardada deja de valer, aunque las fechas de los ficheros digan lo contrario (p. ej. un .scr
 * restaurado de una copia con una fecha antigua). Se calcula una vez por sensor y ejecución.
 *
 * @param array $radar datos del sensor tal y como los devuelve parseRBKFile()
 * @param bool $cono true si se calcula el cono de silencio (-c)
 * @param bool $geopotencial true con --geopotential (FL como altitud geopotencial ISA, experimental)
 * @param ?string $dted con --agl, la raíz del DTED (su ruta entra en la firma; su contenido, no: son 14 GB)
 * @return string firma sha1
 */
function firmaCacheMono(array $radar, bool $cono, bool $geopotencial = false, ?string $dted = null): string
{
    static $firmas = array();
    $clave = $radar['radar'] . '|' . ($cono ? 'cono' : 'sin-cono') . '|' . ($geopotencial ? 'geo' : 'fl') . '|' . ($dted ?? '');
    if (!isset($firmas[$clave])) {
        $rdb = isset($radar['fichero_rdb']) ? @sha1_file($radar['fichero_rdb']) : false;
        $scr = isset($radar['screening']) ? @sha1_file($radar['screening']) : false;
        $partes = array(BERTA_VERSION_CACHE, $radar['radar'], $rdb ?: 'sin-rdb', $scr ?: 'sin-scr', $cono ? 'cono' : 'sin-cono');
        // sólo se añade con --geopotential: así las firmas (y las cachés) sin la opción no cambian
        if ($geopotencial) {
            $partes[] = 'geopotencial';
        }
        // ídem con --agl: el cálculo AGL tiene su propia versión y depende del DTED que se use
        if (null !== $dted) {
            array_push($partes, 'agl', BERTA_VERSION_AGL, realpath($dted) ?: $dted);
        }
        $firmas[$clave] = sha1(implode('|', $partes));
    }
    return $firmas[$clave];
}

/**
 * Express number with a byte prefix (byte, Kb, Mb, Gb...)
 * @param float $size number of bytes
 * @return string rounded number with prefix
*/
function convertBytes(float $size) {
        $unit = array('b', 'Kb', 'Mb', 'Gb', 'Tb', 'Pb');
        return @round($size / pow(1024, ($i = (int)floor(log($size, 1024)))), 1) . '' . $unit[$i];
}

/*
 * escribe la cadena enviada a stderr, añadiendo fecha
 * si insert_EOL, añade fecha y salto de línea
 * @param string $str cadena a imprimir
 * @param bool $insert_EOL por defecto pone fecha y salgo de línea, si se pasa false, imprime el texto sin modificar
 * 
 * @return bool siempre verdadero
 */
function logger(string $str, bool $insert_EOL = true) {

    $d = new DateTime();
    if ( $insert_EOL )
        $ret = $d->format("Y-m-d H:i:s.v") . $str . PHP_EOL;
    else
        $ret = $str;
    fwrite(STDERR, $ret);
    return true;
}

/**
 * Escribe un fichero de forma atómica: primero en un temporal del mismo directorio y luego rename(), que
 * sustituye el fichero de una vez. Quien lo lea (otro proceso de -j, otra ejecución) ve el contenido anterior
 * o el nuevo completo, nunca uno a medias, y una ejecución interrumpida no deja cachés truncadas.
 *
 * @return bool false si no se pudo escribir
 */
function escribirAtomico(string $ruta, string $datos): bool
{
    $temporal = $ruta . ".tmp" . getmypid();
    if (false === @file_put_contents($temporal, $datos)) {
        @unlink($temporal);
        return false;
    }
    if (!@rename($temporal, $ruta)) {
        @unlink($temporal);
        return false;
    }
    return true;
}

/*
 * Converts decimal degrees in degree, minute, seconds
 * @param $latitude double latitude in decimal degrees
 * @param $longitude double longitude in decimal degrees
 *
 * @return string latitude and longitude in text, with degrees, minutes, seconds
 */
function DECtoDMS($latitude, $longitude) {
    $lat_direction = $latitude < 0 ? 'S': 'N';
    $lon_direction = $longitude < 0 ? 'W': 'E';

    $latitude = abs($latitude);
    $lat_d = floor($latitude);
    $lat_m = floor(($latitude - $lat_d)*60);
    $lat_s = ($latitude - $lat_d - $lat_m/60)*3600;

    $longitude = abs($longitude);
    $lon_d = floor($longitude);
    $lon_m = floor(($longitude - $lon_d)*60);
    $lon_s = ($longitude - $lon_d - $lon_m/60)*3600;
    return [
	sprintf("%02d:%02d:%06.3f%s", $lat_d, $lat_m, $lat_s, $lat_direction),
	sprintf("%02d:%02d:%06.3f%s", $lon_d, $lon_m, $lon_s, $lon_direction)
    ];
}

/** "45,2 s", "3 min 05 s", "1 h 02 min" */
function formatoDuracion(float $segundos): string
{
    if ($segundos < 60) {
        return number_format($segundos, 1, ',', '.') . " s";
    }
    $s = (int) round($segundos);
    if ($s < 3600) {
        return intdiv($s, 60) . " min " . str_pad((string) ($s % 60), 2, "0", STR_PAD_LEFT) . " s";
    }
    return intdiv($s, 3600) . " h " . str_pad((string) intdiv($s % 3600, 60), 2, "0", STR_PAD_LEFT) . " min";
}
