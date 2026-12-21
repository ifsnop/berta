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

/** --level-first: el nombre de cada documento KML empieza por su nivel (ver KML_nombre_documento()). */
function nivelPrimero(?bool $activar = null): bool
{
    static $activo = false;
    if (null !== $activar) {
        $activo = $activar;
    }
    return $activo;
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

// Verbosidad del log (-q, por defecto, -v, -vv): cada mensaje se escribe si su nivel lo permite (NivelLog::minima()).
/** Valores de --mono-layout: ficheros monoradar en MONO/<nivel>/, en MONO/<sensor>/ o en los dos. */
const BERTA_MONO_ORGANIZACIONES = array('level', 'sensor', 'both');

const BERTA_LOG_SILENCIOSO = 0;
const BERTA_LOG_NORMAL = 1;
const BERTA_LOG_DETALLE = 2;
const BERTA_LOG_DEPURACION = 3;

/**
 * Nivel de un mensaje de log. Todas las líneas llevan fecha y letra ("2026-12-14 15:43:51.487 I> texto").
 */
enum NivelLog
{
    case Error;       // la ejecución falla; se ve siempre, también con -q
    case Aviso;       // hay resultado, pero conviene saber algo
    case Info;        // hitos y pasadas largas
    case Detalle;     // por radar, nivel o fichero (-v)
    case Depuracion;  // memoria, tiempos internos, parámetros (-vv)

    /** Letra de la línea. */
    public function letra(): string
    {
        return match ($this) {
            self::Error => 'E', self::Aviso => 'N', self::Info => 'I',
            self::Detalle => 'V', self::Depuracion => 'D',
        };
    }

    /** Verbosidad mínima a la que se escribe. */
    public function minima(): int
    {
        return match ($this) {
            self::Error => BERTA_LOG_SILENCIOSO,
            self::Aviso, self::Info => BERTA_LOG_NORMAL,
            self::Detalle => BERTA_LOG_DETALLE,
            self::Depuracion => BERTA_LOG_DEPURACION,
        };
    }
}

/**
 * Verbosidad activa del log. Sin argumento la devuelve; con uno, la cambia (la fija main.php con -q, -v o -vv,
 * antes de procesar el resto de opciones). Por defecto, BERTA_LOG_NORMAL.
 */
function nivelLog(?int $nuevo = null): int
{
    static $nivel = BERTA_LOG_NORMAL;
    if (null !== $nuevo) {
        $nivel = max(BERTA_LOG_SILENCIOSO, min(BERTA_LOG_DEPURACION, $nuevo));
    }
    return $nivel;
}

/**
 * Escribe un mensaje en stderr si la verbosidad activa lo permite: "fecha letra> texto". stdout queda para lo que no es log (la lista de -l, la ayuda, las marcas internas de -j).
 */
function logger(NivelLog $nivel, string $texto): void
{
    if ($nivel->minima() > nivelLog()) {
        return;
    }
    fwrite(STDERR, (new DateTime())->format("Y-m-d H:i:s.v") . " {$nivel->letra()}> {$texto}" . PHP_EOL);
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

/**
 * Directorio de la caché (monoradar y multiradar) para todo el proceso, terminado en separador. Sin argumento lo
 * consulta; con argumento lo fija (--cache-dir, una vez, al leer las opciones). Por defecto ./cache/, relativo al
 * directorio actual, que heredan los procesos de -j.
 */
function directorioCache(?string $nuevo = null): string
{
    static $directorio = "." . DIRECTORY_SEPARATOR . "cache" . DIRECTORY_SEPARATOR;
    if (null !== $nuevo) {
        $nuevo = rtrim($nuevo, "/\\");
        $directorio = ("" === $nuevo ? DIRECTORY_SEPARATOR : $nuevo . DIRECTORY_SEPARATOR);
    }
    return $directorio;
}

/**
 * Fichero de la caché monoradar de un sensor y nivel: <caché>/<sensor>/<sensor>-<nivel>[-cono][-geo]-<firma8>.json.
 * La firma va en el nombre para que dos definiciones distintas de un sensor con el mismo nombre (por ejemplo, la
 * de SASSC y la de un proyecto con otro alcance o screening) tengan cada una su caché, en vez de pisarse y
 * recalcularse cada vez que se alterna entre ellas. Que la firma del contenido coincida se sigue comprobando al leer.
 */
function ficheroCacheMono(string $sensor, int $fl, bool $cono, bool $geopotencial, string $firma): string
{
    return directorioCache() . $sensor . DIRECTORY_SEPARATOR . "{$sensor}-" . nombreNivel($fl) .
        ($cono ? "-cono" : "") . ($geopotencial ? "-geo" : "") . "-" . substr($firma, 0, 8) . ".json.gz";
}

/**
 * Las dos cachés (monoradar .json.gz y multiradar .ser.gz) se guardan con gzip de nivel BERTA_CACHE_GZIP_NIVEL:
 * ocupan unas 3 veces menos y comprimir y descomprimir cuesta menos del 1 % de una ejecución (el nivel 6 o 9 apenas
 * ahorra más y es varias veces más lento). Se pueden ver con zcat.
 */
const BERTA_CACHE_GZIP_NIVEL = 1;

/** Escribe un fichero de caché comprimido (de forma atómica, ver escribirAtomico()). */
function escribirCache(string $ruta, string $datos): bool
{
    $comprimido = gzencode($datos, BERTA_CACHE_GZIP_NIVEL);
    return false !== $comprimido && escribirAtomico($ruta, $comprimido);
}

/** Contenido de un fichero de caché comprimido, o null si no existe o no se puede descomprimir (se recalcula). */
function leerCache(string $ruta): ?string
{
    $comprimido = @file_get_contents($ruta);
    if (false === $comprimido) {
        return null;
    }
    $datos = @gzdecode($comprimido);
    return (false === $datos) ? null : $datos;
}

/**
 * Ruta del screening que cita un .rdb (línea screening:). Una ruta absoluta se usa tal cual. Una relativa se busca,
 * por este orden: junto al .rdb (en su directorio y, si es un enlace simbólico, en el del fichero real), desde el
 * directorio actual (lo que hacía siempre BERTA, p. ej. ./spain.tsk/radar_data.rbk/x.scr) y, por último, su nombre
 * de fichero junto al .rdb. Así un .rdb vale enlazado o copiado en otro directorio, y ejecutando BERTA desde
 * cualquier sitio. Si no existe en ninguno, devuelve la ruta tal cual: el error lo da quien lo lea.
 */
function resolverScreening(string $screening, string $ficheroRdb): string
{
    if ("" === $screening || str_starts_with($screening, "/") || preg_match('#^[A-Za-z]:[/\\\\]#', $screening)) {
        return $screening;
    }
    $directorios = array(dirname($ficheroRdb));
    $real = realpath($ficheroRdb);
    if (false !== $real && dirname($real) !== $directorios[0]) {
        $directorios[] = dirname($real);
    }
    $candidatos = array();
    foreach ($directorios as $d) {
        $candidatos[] = $d . DIRECTORY_SEPARATOR . $screening;
    }
    $candidatos[] = $screening;
    foreach ($directorios as $d) {
        $candidatos[] = $d . DIRECTORY_SEPARATOR . basename($screening);
    }
    foreach ($candidatos as $candidato) {
        if (is_file($candidato)) {
            return $candidato;
        }
    }
    return $screening;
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
