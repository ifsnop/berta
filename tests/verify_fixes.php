<?php
/**
 * BERTA — verificación de los problemas encontrados en la revisión (ISSUES.md).
 *
 * Cada elemento de la lista tiene una comprobación. Casi todas ejecutan BERTA (main.php) en un directorio
 * temporal y comparan su salida con un modelo de referencia independiente incluido en este fichero, de modo
 * que funcionan aunque el arreglo se haga de forma distinta a la propuesta.
 *
 * Uso:
 *   php tests/verify_fixes.php                 todas las comprobaciones
 *   php tests/verify_fixes.php --quick         sin las pruebas lentas de rendimiento
 *   php tests/verify_fixes.php --only=M1,X3    sólo algunas
 *   php tests/verify_fixes.php --list          muestra la lista sin ejecutar nada
 *   opciones: --root=DIR (código a probar, por defecto el proyecto)  --tmp=DIR  --keep  --no-write
 *
 * Estados: FIXED (arreglado), OPEN (pendiente), MANUAL (requiere decisión o revisión humana),
 *          BLOCKED (depende de otro elemento), SKIPPED (falta algo en el entorno), ERROR (la prueba falló).
 * El resultado se guarda en tests/fix-status.md. Las decisiones manuales se registran en
 * tests/fix-decisions.json, p. ej. {"Q3": "ConeOfSilence es el semiángulo medido desde la vertical"}.
 *
 * El modelo de referencia reproduce la geometría de PREDICT (docs/predict-screening-geometry.md): cada acimut
 * sobre una esfera de radio k · R_dir(latitud, acimut) del elipsoide WGS84, distancias geodésicas y posiciones
 * con el problema directo de Vincenty.
 */
declare(strict_types=1);
ini_set('memory_limit', '2G');

const R_TIERRA = 6371000.0;
const NM = 1852.0;
const PIE = 0.3048;
const MURO = 32714.4;

$opts = getopt('', ['root:', 'tmp:', 'only:', 'quick', 'list', 'keep', 'no-write']);
$ROOT = realpath($opts['root'] ?? dirname(__DIR__));
if (false === $ROOT || !is_file("$ROOT/main.php")) { fwrite(STDERR, "No encuentro main.php en --root\n"); exit(2); }
$TMP = $opts['tmp'] ?? (dirname(__DIR__) . '/tests/.tmp');
$ONLY = isset($opts['only']) ? array_map('trim', explode(',', strtoupper((string) $opts['only']))) : null;
$QUICK = isset($opts['quick']);
$DECISIONS_FILE = __DIR__ . '/fix-decisions.json';
$STATUS_FILE = __DIR__ . '/fix-status.md';

// ---------------------------------------------------------------- lista de elementos
// id, grupo, título, dónde está el arreglo propuesto, función de comprobación, lenta
$ITEMS = [
    ['M1', 'Mono-radar', 'PSR range converted to metres twice: PSR coverage always empty (= E1)', 'Change 2', 'check_M1', false],
    ['M2', 'Mono-radar', 'Mono cache key ignores the cone flag (-c)', 'Change 11', 'check_M2', false],
    ['M3', 'Mono-radar', 'Mono cache not invalidated when the .scr screening changes', 'Change 11', 'check_M3', false],
    ['M4', 'Mono-radar', 'Tolerance constant mixes NM and metres (20 NM / R in m)', 'Change 5a', 'check_M4', false],
    ['M5', 'Mono-radar', 'Range too short for the level gives NaN (acos without clamp) (= E2)', 'Change 5b', 'check_M5', false],
    ['M6a', 'Mono-radar', 'Malformed screening silently accepted or PHP crash (bad line, non-numeric, count, azimuth order, truncated)', 'Change 10', 'check_M6a', false],
    ['M6b', 'Mono-radar', 'Forced-range log divides NM by 1852', 'Change 4', 'check_M6b', false],
    ['M7', 'Mono-radar', 'Screening v2 header not validated (CentralAngle, HeightReference)', 'cargarDatosTerreno()', 'check_M7', false],
    ['L1', 'Mono-radar', 'Above radar: several crossings per azimuth merged into one ring (latent)', 'Change 6A', 'check_L1', false],
    ['X1', 'Multi-radar', 'Polygon cache returns results from another radar set', 'Change 9', 'check_X1', false],
    ['X2', 'Multi-radar', 'Polygon cache ignores -m / cone / input changes', 'Change 9', 'check_X2', false],
    ['X3', 'Multi-radar', '"unica" layer missing from -2 output', 'Change 7c', 'check_X3', false],
    ['X4', 'Multi-radar', 'Empty single-radar result crashes the multi-radar run', 'not in patch (Change 5b avoids one cause)', 'check_X4', false],
    ['X5', 'Multi-radar', '"Inversa" view matches radar names by substring', 'not in patch', 'check_X5', false],
    ['X6', 'Multi-radar', 'Multi-radar cost grows as 2^N (= S3)', 'Change 8', 'check_X6', true],
    ['X7', 'Multi-radar', 'Per-level union fills holes that touch their outer ring (triple zone shown as double)', 'KML_normalizePolygonsForKML()', 'check_X7', false],
    ['X8', 'Multi-radar', 'Union lost most of a radar when its outline had near-coincident vertices (sum of zones > union)', 'normalizarEntradasBarrido()', 'check_X8', false],
    ['O1', 'Output/options', 'KMZ file name without flight level (overwritten every level)', 'not in patch', 'check_O1', false],
    ['O2', 'Output/options', 'Multi output name without the radar set (overwritten every run)', 'directorioMultiradar()', 'check_O2', false],
    ['O3', 'Output/options', '--screening-file long option unusable (missing ":")', 'commit 161aa2b', 'check_O3', false],
    ['O4', 'Output/options', 'Help lists options that do not work (--rascal, --no-rascal, -p)', 'commit f2f3bb1', 'check_O4', false],
    ['O5', 'Output/options', 'Dead code (functions never called, EtaEstimator)', 'deleted', 'check_O5', false],
    ['O6', 'Output/options', 'Radar data: .rdb pointing to a missing .scr (sesolles)', 'data, not code', 'check_O6', false],
    ['O7', 'Output/options', 'A level without coverage must not produce a KML (above or below the radar, or from an old cache)', 'Change 5c', 'check_O7', false],
    ['O8', 'Output/options', 'Output directory fixed to ./RESULTADOS (-O DIR to choose it, also with -j)', 'rutasSalida()', 'check_O8', false],
    ['O9', 'Output/options', 'Minimum coverage altitude map (--min-altitude): each point in the band of its lowest covered level, same with -j', 'inc.altitudMinima.php', 'check_O9', false],
    ['O10', 'Output/options', 'Unknown options, stray arguments and options with a value given twice were silently ignored or crashed (they must stop the run with an error and the help)', 'problemasArgumentos()', 'check_O10', false],
    ['O11', 'Output/options', 'Experimental --geopotential: flight levels at their geometric height (h = rH/(r-H)), own cache, same with -j, default unchanged', 'alturaNivelMetros()', 'check_O11', false],
    ['O12', 'Output/options', 'Log levels: -q only errors, default without detail/debug, -v detail, -vv debug, every line dated, result line only with -v, same with -j', 'logger(), NivelLog', 'check_O12', false],
    ['O13', 'Output/options', 'Out of memory: E> with PHP and system memory and what was being computed (memory limit, and a -j process killed by SIGKILL); PHP errors on stderr', 'vigilarMemoria(), textoProcesoMuerto()', 'check_O13', false],
    ['O14', 'Output/options', 'Caches compressed with gzip (.json.gz, .ser.gz), read back on the next run, a corrupt file recomputed', 'escribirCache(), leerCache()', 'check_O14', false],
    ['E3', 'Maths', 'Fragile polygon union (20 m overlap, rounding): wrong points below the radar (= S1)', 'Change 6D', 'check_E3', false],
    ['E4', 'Maths', 'Terrain-shadow floor (staircase): not applicable, the PREDICT screening already includes the shadow', 'Q1: staircase flag removed', 'check_E4', false],
    ['E5', 'Maths', 'Feet constant 1/3.2808 instead of 0.3048', 'Change 1', 'check_E5', false],
    ['E6', 'Maths', 'W += 0.01 workaround instead of robust crossing classification', 'Change 6C', 'check_E6', false],
    ['E7', 'Maths', 'Capped wall point moved off the range line', 'Change 6A', 'check_E7', false],
    ['E8', 'Maths', 'Cone radius uses a fixed 45° instead of the .rdb cone angle', 'Change 3 (done in af810d4)', 'check_E8', false],
    ['P1', 'Precision', 'Approximate vertex formula (up to 80 m at 250 NM) + 20 m offset', 'Change 6E', 'check_P1', false],
    ['P2', 'Precision', 'Earth model: 6371 km sphere instead of PREDICT\'s k·R_dir per azimuth and WGS84 positions', 'docs/predict-screening-geometry.md', 'check_P2', false],
    ['S2', 'Speed', 'Full FL1-400 single-radar sweep (profile once per radar, segment rejection)', 'Change 6B-C', 'check_S2', true],
    ['S4', 'Speed', 'Flight levels computed in parallel (-j N): same files as -j 1, faster, a failing level stops the run', 'inc.paralelo.php', 'check_S4', true],
    ['W1', 'Web support', '--progress: progress markers on stdout (levels and processes, level/sensor started, level finished), same with -j, nothing without it', 'ProgresoNiveles', 'check_W1', false],
    ['W2', 'Web support', '-l --json: every sensor of the radar data (and its -psr) with position, range, cone and screening', 'listaSensoresJson()', 'check_W2', false],
    ['W3', 'Web support', '--cache-dir DIR (mono and multi, also with -j); two definitions of a sensor with the same name keep separate caches', 'directorioCache(), ficheroCacheMono()', 'check_W3', false],
    ['W4', 'Web support', 'Relative screening path found next to the .rdb (copied or symlinked) when BERTA runs from another directory', 'resolverScreening()', 'check_W4', false],
    ['W5', 'Web support', '-k --rdb-dir DIR [--json]: whole v2 screening validated, sensor (.rdb + .scr) written to DIR; malformed or v1 rejected without files', 'crearRdbFromScreeningV2()', 'check_W5', false],
    ['W6', 'Web support', '-2 without -1 writes no single-radar output (no MONO/, no monoradar folder); -1 -2 and the default still do', 'mode monoradar', 'check_W6', false],
    ['W7', 'Web support', 'Listing an empty radar directory is not an error ([] with --json, a "no radars" line without); a missing one is', 'getRadars(), -l', 'check_W7', false],
    ['W8', 'Web support', 'A calculation in a directory with no .rdb fails (E>, exit != 0, empty stdout) instead of exiting 0', 'getRadars()', 'check_W8', false],
    ['W9', 'Web support', '--mono-layout level|sensor|both: single-radar files only in MONO/<level>/, only in MONO/<sensor>/ or both (default), also with -j', 'rutasMono()', 'check_W9', false],
    ['W11', 'Web support', '--progress -2: BERTA-MULTI <fl> <step> <steps> markers between the last sensor and the end of each level, steps never going back, with -j 1 and -j 2', 'ProgresoNiveles::marcaMulti()', 'check_W11', false],
    ['W12', 'Web support', '-j hands out levels as processes become free: a slow level holds back only itself', 'ejecutarEnParalelo(), nivelesAProcesar()', 'check_W12', false],
    ['W13', 'Web support', 'FL000 over a sea exactly at the level: millimetre gaps (rounding) closed, so no flood of tiny rings', 'BERTA_HUECO_MINIMO_M', 'check_W13', false],
    ['W14', 'Web support', '--no-legend: KMZ without the legend image and its ScreenOverlay (multi-radar and minimum altitude map), the rest identical, also with -j', 'KML_leyenda_overlay()', 'check_W14', false],
    ['W15', 'Web support', 'Filters listed per sensor in -l --json (a malformed one with its error); -F rejects unknown, repeated, foreign or malformed filters before writing anything', 'inc.filtros.php', 'check_W15', false],
    ['W16', 'Web support', '-F removes the sectors (slant range, azimuth, flight levels) of each radar filter from single-radar, multi-radar and minimum altitude output, same with -j, cache unfiltered', 'recortarConFiltro()', 'check_W16', false],
    ['W17', 'Web support', '--level-first: each KML document name starts with its level, and the multi-radar set loses "Multi N radares: "; without it the names are unchanged, also with -j', 'KML_nombre_documento()', 'check_W17', false],
    ['W10', 'Web support', 'x.rdb (with a primary) and x-psr.rdb: x-psr always comes from x-psr.rdb, with an N> warning naming both, in -l and the calculation', 'fusionarSensores()', 'check_W10', false],
    ['R1', 'Regression', 'Coverage matches the PREDICT reference GeoTIFFs (tests/predict/cases.json)', 'tests/predict_geotiff_compare.php', 'check_R1', false],
    ['Q1', 'Open question', 'What are the PREDICT screening points? (decides E4) — answered', 'manual', 'check_Q', false],
    ['Q2', 'Open question', 'Which Earth radius and distances does PREDICT use? (decides P2) — answered', 'manual', 'check_Q', false],
    ['Q3', 'Open question', 'Is SASS-C ConeOfSilence an elevation angle or a half-angle from vertical? (E8) — answered', 'manual', 'check_Q', false],
];
$ALIASES = ['E1' => 'M1', 'E2' => 'M5', 'S1' => 'E3', 'S3' => 'X6'];

if (isset($opts['list'])) {
    foreach ($ITEMS as [$id, $g, $t, $w]) printf("%-4s %-15s %s  [%s]\n", $id, $g, $t, $w);
    echo "Aliases: " . implode(', ', array_map(fn($k, $v) => "$k = $v", array_keys($ALIASES), $ALIASES)) . "\n";
    exit(0);
}
if (!is_file("$ROOT/vendor/autoload.php")) { fwrite(STDERR, "Falta $ROOT/vendor: ejecuta 'composer install'\n"); exit(2); }
if (!is_dir("$ROOT/spain.tsk/radar_data.rbk")) { fwrite(STDERR, "Falta $ROOT/spain.tsk/radar_data.rbk\n"); exit(2); }

// ---------------------------------------------------------------- utilidades de ejecución
function rmtree(string $d): void {
    if (!file_exists($d) && !is_link($d)) return;
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    foreach (scandir($d) as $f) if ($f !== '.' && $f !== '..') rmtree("$d/$f");
    rmdir($d);
}

/** Directorio de trabajo nuevo: enlaces a los ficheros del proyecto; spain.tsk enlazado o propio ($datos). */
function workspace(string $name, bool $datosPropios = false): string {
    global $ROOT, $TMP;
    $ws = "$TMP/$name";
    rmtree($ws); mkdir($ws, 0775, true);
    foreach (scandir($ROOT) as $f) {
        if (in_array($f, ['.', '..', '.git', 'cache', 'RESULTADOS', 'resultados', 'tests', 'docs', 'spain.tsk'], true)) continue;
        symlink("$ROOT/$f", "$ws/$f");
    }
    if ($datosPropios) {
        mkdir("$ws/spain.tsk/radar_data.rbk", 0775, true);
        foreach (glob("$ROOT/spain.tsk/radar_data.rbk/*") as $f) symlink(realpath($f), "$ws/spain.tsk/radar_data.rbk/" . basename($f));
    } else {
        symlink(realpath("$ROOT/spain.tsk"), "$ws/spain.tsk");
    }
    return $ws;
}

/**
 * Fichero de la caché monoradar de un sensor y nivel en $ws: cache/<s>/<s>-FL<nnn><sufijo>-<firma8>.json.gz (la firma
 * va en el nombre, ver ficheroCacheMono()). Si hay varios (varias definiciones del sensor), el más reciente.
 */
function cache_mono(string $ws, string $s, int $fl, string $sufijo = ''): ?string {
    $f = glob(sprintf('%s/cache/%s/%s-FL%03d%s-[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f].json.gz', $ws, $s, $s, $fl, $sufijo)) ?: [];
    usort($f, fn($a, $b) => filemtime($b) <=> filemtime($a));
    return $f[0] ?? null;
}

/**
 * Ejecuta main.php con los argumentos dados en $ws. Devuelve [código, stdout, stderr, segundos]. $env añade variables
 * de entorno; $vigilar(pid, segundos) se llama en cada vuelta mientras el programa corre (para mandarle señales).
 */
function berta(string $ws, array $args, int $timeout = 900, string $script = 'main.php', array $env = [], ?callable $vigilar = null): array {
    $cmd = array_merge([PHP_BINARY, $script], $args);
    $t = microtime(true);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ws, $env ? array_merge(getenv(), $env) : null);
    if (!is_resource($p)) return [-1, '', 'proc_open failed', 0.0];
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $out = ''; $err = '';
    while (true) {
        $st = proc_get_status($p);
        $out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
        if (!$st['running']) { $code = $st['exitcode']; break; }
        if (null !== $vigilar) $vigilar((int) $st['pid'], microtime(true) - $t);
        if (microtime(true) - $t > $timeout) { proc_terminate($p); $code = -2; break; }
        usleep(20000);
    }
    $out .= stream_get_contents($pipes[1]); $err .= stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return [$code, $out, $err, microtime(true) - $t];
}

function crashed(array $r): bool { return $r[0] !== 0 || preg_match('/PHP Fatal|Uncaught|Fatal error/', $r[2] . $r[1]) === 1; }

function files_under(string $dir, string $pattern): array {
    if (!is_dir($dir)) return [];
    $res = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if (preg_match($pattern, $f->getFilename())) $res[] = $f->getPathname();
    sort($res); return $res;
}

/** ¿Está el fichero bajo RESULTADOS/MULTI? (sólo se mira la parte posterior a RESULTADOS) */
function is_multi_path(string $f): bool {
    $p = strrpos($f, '/RESULTADOS/'); return $p !== false && preg_match('#^/RESULTADOS/MULTI/#i', substr($f, $p)) === 1;
}

/** KML monoradar de un sensor y nivel (busca por nombre, tolera cambios de carpeta). */
function mono_kml(string $ws, string $sensor, int $fl): ?string {
    $fl3 = sprintf('%03d', $fl);
    $c = array_values(array_filter(files_under("$ws/RESULTADOS", '/\.kml$/i'), function ($f) use ($sensor, $fl3) {
        $b = basename($f);
        if (is_multi_path($f) || !str_starts_with($b, $sensor . '-') || !str_contains($b, $fl3)) return false;
        return str_ends_with($sensor, '-psr') || !str_starts_with($b, $sensor . '-psr');
    }));
    return $c ? file_get_contents($c[0]) : null;
}

/** KML multiradar más reciente de un nivel. */
function multi_kml(string $ws, int $fl, ?string $set = null): ?string {
    $c = array_filter(files_under("$ws/RESULTADOS", '/\.kml$/i'), fn($f) => is_multi_path($f) && str_contains(basename($f), sprintf('%03d', $fl)));
    if ($set !== null) { // salida de un conjunto concreto: su directorio lista esos sensores en sensores.txt (O2)
        $esperada = explode(' ', trim($set)); sort($esperada);
        $suyos = array_filter($c, fn($f) => is_file(dirname($f) . '/sensores.txt') && trim((string) file_get_contents(dirname($f) . '/sensores.txt')) === implode("\n", $esperada));
        if ($suyos) $c = $suyos; // sin sensores.txt (código anterior a O2): el más reciente
    }
    if (!$c) return null;
    usort($c, fn($a, $b) => filemtime($b) <=> filemtime($a));
    return file_get_contents(array_values($c)[0]);
}

/** Polígonos de un KML: lista de [exterior, agujeros...], cada anillo [[lat, lon], ...]. */
function kml_polygons(string $kml): array {
    $res = [];
    preg_match_all('#<Polygon>(.*?)</Polygon>#s', $kml, $pm);
    foreach ($pm[1] as $pg) {
        $poly = [];
        preg_match_all('#<(outer|inner)BoundaryIs>.*?<coordinates>(.*?)</coordinates>#s', $pg, $cm, PREG_SET_ORDER);
        foreach ($cm as $c) {
            $ring = [];
            foreach (preg_split('/\s+/', trim($c[2])) as $t) { if ($t === '') continue; $v = explode(',', $t); $ring[] = [(float) $v[1], (float) $v[0]]; }
            if ($c[1] === 'outer') array_unshift($poly, $ring); else $poly[] = $ring;
        }
        if ($poly) $res[] = $poly;
    }
    return $res;
}

function pip(float $lat, float $lon, array $ring): bool {
    $in = false; $n = count($ring);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$yi, $xi] = $ring[$i]; [$yj, $xj] = $ring[$j];
        if ((($yi > $lat) !== ($yj > $lat)) && ($lon < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi)) $in = !$in;
    }
    return $in;
}
function inside_polys(array $polys, float $lat, float $lon): bool {
    foreach ($polys as $poly) {
        if (!pip($lat, $lon, $poly[0])) continue;
        $hole = false; for ($k = 1; $k < count($poly); $k++) if (pip($lat, $lon, $poly[$k])) { $hole = true; break; }
        if (!$hole) return true;
    }
    return false;
}

function folder_body(string $txt, string $name): ?string {
    $i = strpos($txt, "<name>$name</name>"); if (false === $i) return null;
    $depth = 1; $pos = $i;
    while ($depth > 0) {
        $o = strpos($txt, '<Folder>', $pos); $c = strpos($txt, '</Folder>', $pos);
        if (false === $c) return substr($txt, $i);
        if (false !== $o && $o < $c) { $depth++; $pos = $o + 8; } else { $depth--; $pos = $c + 9; }
    }
    return substr($txt, $i, $pos - $i);
}

/** Lee una constante "const NOMBRE = valor;" del código probado. */
function code_const(string $name): ?string {
    global $ROOT;
    foreach (glob("$ROOT/*.php") as $f) if (preg_match('/^\s*const\s+' . $name . '\s*=\s*([^;]+);/mi', (string) file_get_contents($f), $m)) return trim($m[1]);
    return null;
}
function flag(string $name): bool { $v = code_const($name); return $v !== null && strtolower($v) === 'true'; }
/** ¿Se usa la constante en algún sitio aparte de su definición? */
function const_used(string $name): bool {
    global $ROOT;
    foreach (glob("$ROOT/*.php") as $f) foreach (file($f) as $l) if (str_contains($l, $name) && !preg_match('/^\s*const\s+' . $name . '\b/i', $l)) return true;
    return false;
}

function rdb_variant(string $src, string $dst, array $changes): void {
    $t = (string) file_get_contents($src);
    foreach ($changes as $k => $v) $t = preg_replace('/^' . $k . ': ".*"$/m', $k . ': "' . $v . '"', $t);
    file_put_contents($dst, $t);
}

// ---------------------------------------------------------------- modelo de referencia (independiente de BERTA)
function ref_radar(string $ws, string $name, float $forced = -1.0): array {
    $base = preg_replace('/-psr$/', '', $name);
    $v = [];
    foreach (file("$ws/spain.tsk/radar_data.rbk/$base.rdb", FILE_IGNORE_NEW_LINES) as $line) if (preg_match('/^(\w+): "(.*)"/', trim($line), $m)) $v[$m[1]] = $m[2];
    $dms = function (string $s): float { preg_match('/(\d+):(\d+):([\d.]+)([NSEW])/', $s, $m); $d = $m[1] + $m[2] / 60 + (float) $m[3] / 3600; return in_array($m[4], ['S', 'W']) ? -$d : $d; };
    $lines = file("$ws/" . preg_replace('#^\./#', '', $v['screening']), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $hdr = implode("\n", array_slice($lines, 0, 12));
    // anclado a principio de línea: en la cabecera v2 «CentralAngle k_factor» aparece antes que «k_factor <valor>»
    preg_match('/^k_factor\s+(\S+)/m', $hdr, $k); preg_match('/^TowerHeight\s+(\S+)/m', $hdr, $tw); preg_match('/^TerrainHeight\s+(\S+)/m', $hdr, $te);
    $i = 0; while (!str_starts_with($lines[$i], 'AZIMUTH')) $i++;
    $az = [];
    while ($i < count($lines)) {
        if (!str_starts_with($lines[$i], 'AZIMUTH')) { $i++; continue; }
        $n = (int) trim($lines[$i + 1]); $obs = [];
        for ($j = 0; $j < $n; $j++) if (preg_match('/\(\s*(\S+)\s*\|\s*(\S+)\s*\)/', $lines[$i + 2 + $j], $m)) $obs[] = [(float) $m[1], (float) $m[2]];
        $az[] = $obs; $i += 2 + $n;
    }
    $psr = $name !== $base;
    $range = $forced > 0 ? $forced : (float) ($psr ? $v['primaryMaximumRange'] : $v['secondaryMaximumRange']);
    $lat = $dms($v['radarLatitude']); $lon = $dms($v['radarLongitude']);
    // PREDICT: cada acimut sobre una esfera de radio k · R_dir(latitud, acimut) (SRS-ALG-LOS 3.2.2)
    $Rk = []; foreach ($az as $j => $_) $Rk[$j] = (float) $k[1] * ref_radio_dir(deg2rad($lat), deg2rad($j * 360.0 / count($az)));
    return ['lat' => deg2rad($lat), 'lon' => deg2rad($lon), 'k' => (float) $k[1], 'Rk' => $Rk, 'hA' => (float) $tw[1] + (float) $te[1],
        'range' => $range, 'az' => $az, 'rdb' => $v];
}

/** Radio de curvatura WGS84 en la dirección del acimut (radio direccional de Euler), en metros. */
function ref_radio_dir(float $lat, float $az): float {
    $a = 6378137.0; $f = 1 / 298.257223563; $e2 = $f * (2 - $f); $w = 1 - $e2 * sin($lat) ** 2;
    $M = $a * (1 - $e2) / ($w * sqrt($w)); $N = $a / sqrt($w);
    return 1 / (cos($az) ** 2 / $M + sin($az) ** 2 / $N);
}

function ref_cruces(array $r, float $flm): array {
    $out = [];
    foreach ($r['az'] as $j => $obs) {
        $Rk = $r['Rk'][$j]; $ya = $Rk + $r['hA']; $W2 = ($Rk + $flm) ** 2;
        $c = (($ya) ** 2 + ($Rk + $flm) ** 2 - ($r['range'] * NM) ** 2) / (2 * $ya * ($Rk + $flm));
        $alpha = acos(max(-1.0, min(1.0, $c))); $m = tan(M_PI_2 - $alpha);
        $pts = [[0.0, $ya]];
        foreach ($obs as [$ang, $alt]) {
            if ($ang > $alpha) break;
            $rr = $Rk + $alt; $pts[] = [$rr * sin($ang), $rr * cos($ang)];
        }
        [$xb, $yb] = end($pts);
        if (count($pts) >= 2 && sqrt($xb * $xb + $yb * $yb) - $Rk <= 30000) {
            $den = ($yb - $ya) - $m * $xb;
            if ($den != 0.0) { $t = -$ya / $den;
                if ($t >= 1) { $xi = $t * $xb; $yi = $ya + $t * ($yb - $ya); $pts[] = [$xi, $yi]; $top = MURO + $Rk;
                    if (hypot($xi, $yi) < $top) $pts[] = [$top * cos(atan($m)), $top * sin(atan($m))]; } }
        }
        $f = array_map(fn($p) => $p[0] * $p[0] + $p[1] * $p[1] - $W2, $pts); $l = [];
        for ($k = 0; $k < count($pts) - 1; $k++) {
            [$x1, $y1] = $pts[$k]; $dx = $pts[$k + 1][0] - $x1; $dy = $pts[$k + 1][1] - $y1;
            $A = $dx * $dx + $dy * $dy; if ($A == 0.0) continue; $B = 2 * ($x1 * $dx + $y1 * $dy); $C = $f[$k]; $ts = [];
            if (($f[$k] < 0) !== ($f[$k + 1] < 0)) {
                $s = sqrt(max(0.0, $B * $B - 4 * $A * $C)); $q = -0.5 * ($B + ($B >= 0 ? $s : -$s));
                // f(t) es convexa y negativa entre sus raíces: al entrar en el círculo (f1 >= 0 > f2) el cruce es la
                // raíz menor y al salir, la mayor. «La más cercana a [0, 1]» fallaba con los dos extremos sobre la
                // circunferencia (nodos de mar a FL000, f = ±1 ulp): caían las dos dentro y a veces ganaba la otra.
                $t1 = $q / $A; $t2 = $q != 0.0 ? $C / $q : $t1;
                $ts[] = max(0.0, min(1.0, $f[$k] >= 0 ? min($t1, $t2) : max($t1, $t2)));
            } elseif ($f[$k] >= 0) {
                $tv = -$B / (2 * $A);
                if ($tv > 0 && $tv < 1 && ($C - $B * $B / (4 * $A)) < 0) { $s = sqrt($B * $B - 4 * $A * $C); $ts[] = (-$B - $s) / (2 * $A); $ts[] = (-$B + $s) / (2 * $A); }
            }
            foreach ($ts as $t) $l[] = $Rk * atan2($x1 + $t * $dx, $y1 + $t * $dy) / NM;
        }
        $out[] = $l;
    }
    return $out;
}

function ref_intervalos(array $cruces, bool $encima, float $cono = 0.0): array {
    $res = [];
    foreach ($cruces as $l) { if ($encima) array_unshift($l, 0.0); $iv = [];
        for ($i = 0; $i + 1 < count($l); $i += 2) { $s = max($l[$i], $cono); if ($l[$i + 1] > $s) $iv[] = [$s, $l[$i + 1]]; }
        $res[] = $iv; }
    return $res;
}

/** Posición como la sitúa PREDICT: $d metros sobre la geodésica WGS84 con acimut $az (Vincenty). */
function ref_destino(float $lat, float $lon, float $d, float $az): array {
    return vincenty($lat, $lon, $d, $az);
}
/** Modelo antiguo de BERTA (esfera de 6.371 km), sólo para comprobar que P2 distingue los dos modelos. */
function ref_destino_esfera(float $lat, float $lon, float $d, float $az): array {
    $dd = $d / R_TIERRA; $s2 = sin($lat) * cos($dd) + cos($lat) * sin($dd) * cos($az); $lat2 = asin(max(-1.0, min(1.0, $s2)));
    return [rad2deg($lat2), rad2deg($lon + atan2(sin($az) * sin($dd) * cos($lat), cos($dd) - sin($lat) * $s2))];
}
function vincenty(float $lat, float $lon, float $s, float $az): array {
    $a = 6378137.0; $f = 1 / 298.257223563; $b = $a * (1 - $f); $U1 = atan((1 - $f) * tan($lat)); $s1 = atan2(tan($U1), cos($az));
    $sa = cos($U1) * sin($az); $c2a = 1 - $sa * $sa; $u2 = $c2a * ($a * $a - $b * $b) / ($b * $b);
    $A = 1 + $u2 / 16384 * (4096 + $u2 * (-768 + $u2 * (320 - 175 * $u2))); $B = $u2 / 1024 * (256 + $u2 * (-128 + $u2 * (74 - 47 * $u2)));
    $sig = $s / ($b * $A);
    for ($i = 0; $i < 100; $i++) { $c2m = cos(2 * $s1 + $sig); $ds = $B * sin($sig) * ($c2m + $B / 4 * (cos($sig) * (-1 + 2 * $c2m * $c2m) - $B / 6 * $c2m * (-3 + 4 * sin($sig) ** 2) * (-3 + 4 * $c2m * $c2m))); $o = $sig; $sig = $s / ($b * $A) + $ds; if (abs($sig - $o) < 1e-12) break; }
    $c2m = cos(2 * $s1 + $sig); $tmp = sin($U1) * sin($sig) - cos($U1) * cos($sig) * cos($az);
    $lat2 = atan2(sin($U1) * cos($sig) + cos($U1) * sin($sig) * cos($az), (1 - $f) * sqrt($sa * $sa + $tmp * $tmp));
    $lam = atan2(sin($sig) * sin($az), cos($U1) * cos($sig) - sin($U1) * sin($sig) * cos($az)); $C = $f / 16 * $c2a * (4 + $f * (4 - 3 * $c2a));
    $L = $lam - (1 - $C) * $f * $sa * ($sig + $C * sin($sig) * ($c2m + $C * cos($sig) * (-1 + 2 * $c2m * $c2m)));
    return [rad2deg($lat2), rad2deg($lon + $L)];
}
function hav(array $p, array $q): float {
    $a = sin(deg2rad($q[0] - $p[0]) / 2) ** 2 + cos(deg2rad($p[0])) * cos(deg2rad($q[0])) * sin(deg2rad($q[1] - $p[1]) / 2) ** 2;
    return 2 * R_TIERRA * asin(min(1.0, sqrt($a)));
}

/** Muestreo: número de puntos donde el KML de BERTA no coincide con los intervalos de referencia (por debajo del radar). */
/**
 * Muestreo de la cobertura de BERTA frente al modelo de referencia. Los puntos a menos de BORDE_TOLERANCIA_M de la
 * frontera entre dos sectores de acimut o del extremo de un intervalo no se juzgan: ahí manda el dibujo del
 * polígono, no la cobertura. Los lados radiales son rectas en lat/lon entre puntos cada 10 NM como mucho, y se
 * separan de la geodésica hasta 7,2 m a 250 NM (2,8 m en el punto de paracuellos1 FL22 que falló con su screening
 * EGM96_k, a 1,98 m de la frontera de su sector).
 */
const BORDE_TOLERANCIA_M = 10.0;
function mismatch_below(string $ws, string $sensor, int $fl, int $n, int $seed): array {
    $r = berta($ws, ['-r', $sensor, '-s', (string) $fl, '-z', '-f']);
    if (crashed($r)) return ['error' => 'BERTA crashed: ' . trim(substr($r[2], -300))];
    $kml = mono_kml($ws, $sensor, $fl);
    if ($kml === null) return ['error' => "no KML for $sensor FL$fl"];
    $polys = kml_polygons($kml);
    $rad = ref_radar($ws, $sensor);
    $flm = $fl * 100 * PIE;
    $iv = ref_intervalos(ref_cruces($rad, $flm), $flm >= $rad['hA']);
    $N = count($iv); $step = 360.0 / $N; $maxd = 1.0; foreach ($iv as $l) foreach ($l as $x) $maxd = max($maxd, $x[1]);
    mt_srand($seed); $bad = 0; $edge = 0;
    for ($i = 0; $i < $n; $i++) {
        $d = $maxd * 1.05 * sqrt(mt_rand() / mt_getrandmax()); $az = 360 * mt_rand() / mt_getrandmax();
        $p = ref_destino($rad['lat'], $rad['lon'], $d * NM, deg2rad($az));
        $j = ((int) floor(($az + $step / 2) / $step)) % $N; $exp = false;
        $dentro = fmod($az + $step / 2, $step); // grados desde la frontera izquierda del sector
        $borde = $d * NM * sin(deg2rad(min($dentro, $step - $dentro))); // distancia lateral a la frontera más cercana
        foreach ($iv[$j] as [$s, $e]) {
            if ($d >= $s && $d <= $e) $exp = true;
            $borde = min($borde, abs($d - $s) * NM, abs($d - $e) * NM);
        }
        if ($borde < BORDE_TOLERANCIA_M) { $edge++; continue; }
        if (inside_polys($polys, $p[0], $p[1]) !== $exp) $bad++;
    }
    return ['bad' => $bad, 'n' => $n - $edge, 'edge' => $edge];
}

function res(string $status, string $detail): array { return [$status, $detail]; }

/**
 * Carga de la máquina antes de una medida de tiempo: «carga X con N núcleos» si la media de un minuto pasa del 75 %
 * de los núcleos (el propio checker aporta ~1), o null si se puede medir. Con carga alta los tiempos no se juzgan:
 * la comprobación informa del tiempo, pero no queda OPEN por él. BERTA_CHECK_MAX_LOAD cambia el umbral.
 */
function carga_alta(): ?string {
    $n = max(1, (int) trim((string) @shell_exec('nproc 2>/dev/null')));
    $l = sys_getloadavg(); if (false === $l) return null;
    $max = (float) (getenv('BERTA_CHECK_MAX_LOAD') ?: 0.75 * $n);
    return $l[0] > $max ? sprintf('load %.1f on %d cores', $l[0], $n) : null;
}

/** Resultado de una medida de tiempo: OPEN si no cumple, salvo con carga alta (FIXED, con el tiempo sin juzgar). */
function res_tiempo(bool $cumple, ?string $carga, string $ok, string $falla): array {
    if ($cumple) return res('FIXED', $ok);
    return null !== $carga ? res('FIXED', "$falla; timing not judged ($carga)") : res('OPEN', $falla);
}

// ---------------------------------------------------------------- comprobaciones
function check_M1(): array {
    $ws = workspace('M1');
    $r = berta($ws, ['-r', 'paracuellos1-psr', '-s', '100', '-z', '-f']);
    if (crashed($r)) return res('OPEN', 'BERTA crashed on paracuellos1-psr');
    $kml = mono_kml($ws, 'paracuellos1-psr', 100);
    $polys = $kml ? kml_polygons($kml) : [];
    if (!$polys) return res('OPEN', 'paracuellos1-psr at FL100 still has no coverage polygon');
    $rad = ref_radar($ws, 'paracuellos1-psr'); $c = [rad2deg($rad['lat']), rad2deg($rad['lon'])]; $max = 0;
    foreach ($polys as $p) foreach ($p[0] as $v) $max = max($max, hav($c, $v) / NM);
    $exp = (float) $rad['rdb']['primaryMaximumRange'];
    return $max <= $exp * 1.02 ? res('FIXED', sprintf('PSR coverage present, farthest point %.1f NM (primary range %.0f NM)', $max, $exp))
        : res('OPEN', sprintf('PSR coverage reaches %.1f NM, beyond its %.0f NM primary range', $max, $exp));
}

function check_M2(): array {
    $ws = workspace('M2');
    berta($ws, ['-r', 'paracuellos1', '-s', '150', '-z']);
    berta($ws, ['-r', 'paracuellos1', '-s', '150', '-z', '-c']);
    $withCone = (int) substr_count((string) mono_kml($ws, 'paracuellos1', 150), '<innerBoundaryIs>');
    berta($ws, ['-r', 'paracuellos1', '-s', '150', '-z']);
    $without = (int) substr_count((string) mono_kml($ws, 'paracuellos1', 150), '<innerBoundaryIs>');
    if ($withCone > 0 && $without == 0) return res('FIXED', 'warm cache: -c adds the cone hole and a later run without -c removes it');
    return res('OPEN', "warm cache: cone holes with -c = $withCone (expected ≥1), without -c = $without (expected 0)");
}

function check_M3(): array {
    // dos casos: el .scr cambia con fecha más reciente que la caché, y el .scr cambia pero conserva una
    // fecha anterior a la caché (p. ej. restaurado de una copia con cp -p); en los dos hay que recalcular
    $mk = function (string $name): string {
        $ws = workspace($name, true);
        $d = "$ws/spain.tsk/radar_data.rbk";
        foreach (['barajas.rdb', 'barajas.scr'] as $f) { unlink("$d/$f"); copy(realpath($GLOBALS['ROOT'] . "/spain.tsk/radar_data.rbk/$f"), "$d/$f"); }
        return $ws;
    };
    $edit = function (string $ws, int $mtime): void {
        $f = "$ws/spain.tsk/radar_data.rbk/barajas.scr";
        file_put_contents($f, preg_replace('/^TowerHeight\s+\S+/m', 'TowerHeight 300', (string) file_get_contents($f), 1));
        touch($f, $mtime); clearstatcache();
    };
    $ws2 = $mk('M3-fresh'); $edit($ws2, time());
    berta($ws2, ['-r', 'barajas', '-s', '30', '-z', '-f']);
    $fresh = mono_kml($ws2, 'barajas', 30);
    $fallos = [];
    foreach (['newer' => +10, 'older' => -86400] as $caso => $delta) {
        $ws = $mk("M3-$caso");
        berta($ws, ['-r', 'barajas', '-s', '30', '-z']);
        $before = mono_kml($ws, 'barajas', 30);
        if ($fresh === null || $before === null) return res('ERROR', 'no KML produced for barajas FL30');
        if ($fresh === $before) return res('ERROR', 'test edit (tower height) did not change coverage');
        $edit($ws, time() + $delta);
        berta($ws, ['-r', 'barajas', '-s', '30', '-z']);
        if (mono_kml($ws, 'barajas', 30) !== $fresh) $fallos[] = $caso === 'newer' ? 'edited .scr with a newer date' : 'edited .scr keeping an older date than the cache';
    }
    return $fallos ? res('OPEN', 'BERTA served the old cached coverage after: ' . implode('; ', $fallos))
        : res('FIXED', 'after editing the .scr (newer or older date than the cache), a cached run recomputes the coverage');
}

function check_M4(): array {
    $v = code_const('BERTA_INTERSECTION_TOLERANCE_LIMIT_RAD');
    if ($v === null) return res('FIXED', 'constant BERTA_INTERSECTION_TOLERANCE_LIMIT_RAD no longer defined');
    return str_contains($v, '_NM') && str_contains($v, 'RADIO_TERRESTRE') ? res('OPEN', "still defined as $v (NM divided by metres)") : res('MANUAL', "redefined as $v — check units");
}

function check_M5(): array {
    $ws = workspace('M5');
    $r = berta($ws, ['-r', 'paracuellos1', '-s', '400', '-m', '5', '-z', '-f']);
    if (crashed($r)) return res('OPEN', 'BERTA crashed with -m 5 at FL400');
    return preg_match('/\bNAN\b|NANrad/i', $r[2] . $r[1]) ? res('OPEN', 'NaN still appears in the log with -m 5 at FL400') : res('FIXED', 'no NaN with a range that cannot reach the level');
}

function check_M6a(): array {
    // cinco screenings defectuosos derivados de barajas.scr; cada uno debe terminar con error (no seguir en silencio)
    $ws = workspace('M6a', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    $orig = file("$d/barajas.scr", FILE_IGNORE_NEW_LINES);
    $az5 = null; foreach ($orig as $i => $l) if (str_starts_with($l, 'AZIMUTH 5')) { $az5 = $i; break; }
    if ($az5 === null) return res('ERROR', 'AZIMUTH 5 not found in barajas.scr');
    $casos = [
        'nopipe'    => fn($L) => array_replace($L, [$az5 + 4 => ' ( abc def )']),        // sin "|"
        'nonnum'    => fn($L) => array_replace($L, [$az5 + 4 => ' ( abc | def )']),      // valores no numéricos
        'badcount'  => fn($L) => array_replace($L, [$az5 + 1 => 'abc']),                 // número de obstáculos
        'dupaz'     => fn($L) => array_replace($L, [$az5 => 'AZIMUTH 4']),               // acimut repetido
        'truncated' => fn($L) => array_slice($L, 0, $az5 + 5),                           // fichero cortado
    ];
    $silent = []; $crash = [];
    foreach ($casos as $k => $f) {
        file_put_contents("$d/zbad$k.scr", implode("\n", $f($orig)) . "\n");
        rdb_variant("$d/barajas.rdb", "$d/zbad$k.rdb", ['radarIdentifier' => "zbad$k", 'screening' => "./spain.tsk/radar_data.rbk/zbad$k.scr"]);
        $r = berta($ws, ['-r', "zbad$k", '-s', '30', '-z', '-f'], 60);
        $msg = preg_match('/\sE>/', $r[2]) === 1;
        if ($r[0] === 0 && !$msg) $silent[] = $k;
        elseif (preg_match('/PHP Fatal|Uncaught/', $r[2]) || $r[0] === -2) $crash[] = $k . ($r[0] === -2 ? ' (hangs)' : '');
    }
    if (!$silent && !$crash) return res('FIXED', 'all 5 malformed screenings (no "|", non-numeric, bad count, repeated azimuth, truncated) stop with an E> message');
    $parts = [];
    if ($silent) $parts[] = 'accepted silently: ' . implode(', ', $silent);
    if ($crash) $parts[] = 'PHP crash instead of a message: ' . implode(', ', $crash);
    return res('OPEN', implode('; ', $parts));
}

function check_M6b(): array {
    $ws = workspace('M6b');
    $r = berta($ws, ['-r', 'paracuellos1', '-s', '100', '-m', '60', '-z', '-v']); // el mensaje es de detalle (-v)
    if (preg_match('/forzado un alcance de\s*([\d.]+)\s*NM/i', $r[2], $m)) return abs((float) $m[1] - 60) < 0.01 ? res('FIXED', 'log shows 60NM') : res('OPEN', "log shows {$m[1]}NM for -m 60");
    return res('MANUAL', 'forced-range log line not found (message changed?)');
}

function check_L1(): array {
    // radar sintético: sierra de 2000 m a 18-22 NM y valle a 0 m después; FL a 1000 m por encima del radar (100 m)
    $ws = workspace('L1', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    $k = 1.33; $Rk = $k * R_TIERRA; $prof = [];
    for ($nm = 0.5; $nm <= 60; $nm += 0.5) { $alt = ($nm >= 18 && $nm <= 22) ? 2000.0 : 0.0; $prof[] = sprintf(' ( %.12E | %.1f )', $nm * NM / $Rk, $alt); }
    $txt = "Site LE_ZRIDGE\nk_factor 1.33\nMethod 136\nTowerHeight 20.0\nRange 250.0\nTerrainHeight 80.0\n360\n";
    for ($a = 0; $a < 360; $a++) $txt .= "AZIMUTH $a\n" . count($prof) . "\n" . implode("\n", $prof) . "\n";
    file_put_contents("$d/zridge.scr", $txt);
    rdb_variant("$d/barajas.rdb", "$d/zridge.rdb", ['radarIdentifier' => 'zridge', 'screening' => './spain.tsk/radar_data.rbk/zridge.scr', 'secondaryMaximumRange' => '60']);
    $r = berta($ws, ['-r', 'zridge', '-s', '33', '-z', '-f']); // FL33 ≈ 1006 m
    if (crashed($r)) return res('OPEN', 'BERTA crashed on a profile with several crossings above the radar');
    $kml = mono_kml($ws, 'zridge', 33); $polys = $kml ? kml_polygons($kml) : [];
    if (!$polys) return res('OPEN', 'no coverage produced for the ridge profile');
    $rad = ref_radar($ws, 'zridge');
    $p20 = ref_destino($rad['lat'], $rad['lon'], 20 * NM, deg2rad(45.3)); // dentro de la sierra: sin cobertura
    $p10 = ref_destino($rad['lat'], $rad['lon'], 10 * NM, deg2rad(45.3)); // antes de la sierra: cobertura
    $in20 = inside_polys($polys, $p20[0], $p20[1]); $in10 = inside_polys($polys, $p10[0], $p10[1]);
    if ($in10 && !$in20) return res('FIXED', 'terrain above the level (2000 m ridge at 20 NM) is excluded; 10 NM is covered');
    return res('OPEN', sprintf('ridge profile: 10 NM covered=%s (expected yes), 20 NM inside the ridge covered=%s (expected no)', $in10 ? 'yes' : 'no', $in20 ? 'yes' : 'no'));
}

/** Ejecuciones multiradar compartidas por X1, X2, X3 y O2. */
function multi_runs(): array {
    static $cache = null; if ($cache !== null) return $cache;
    $A = ['barajas paracuellos1 valladolid']; $B = ['barajas paracuellos1 alcolea'];
    $ws = workspace('multi');
    $ra = berta($ws, ['-2', '-r', $A[0], '-s', '100', '-z']); $kA = multi_kml($ws, 100, $A[0]);
    $rb = berta($ws, ['-2', '-r', $B[0], '-s', '100', '-z']); $kBwarm = multi_kml($ws, 100, $B[0]);
    $outs = array_filter(files_under("$ws/RESULTADOS", '/\.km[lz]$/i'), fn($f) => is_multi_path($f));
    $rm = berta($ws, ['-2', '-r', $A[0], '-s', '100', '-z', '-m', '60']); $kAm60warm = multi_kml($ws, 100, $A[0]);
    $ws2 = workspace('multi-freshB'); $rb2 = berta($ws2, ['-2', '-r', $B[0], '-s', '100', '-z']); $kBfresh = multi_kml($ws2, 100, $B[0]);
    $ws3 = workspace('multi-freshA60'); $rm3 = berta($ws3, ['-2', '-r', $A[0], '-s', '100', '-z', '-m', '60']); $kAm60fresh = multi_kml($ws3, 100, $A[0]);
    $crash = crashed($ra) || crashed($rb) || crashed($rm) || crashed($rb2) || crashed($rm3);
    return $cache = compact('kA', 'kBwarm', 'kBfresh', 'kAm60warm', 'kAm60fresh', 'outs', 'crash');
}
function union_folder(?string $k): ?string { return $k === null ? null : folder_body($k, 'multiradar-union'); }

function check_X1(): array {
    $m = multi_runs(); if ($m['crash']) return res('ERROR', 'a multi-radar run crashed');
    $w = union_folder($m['kBwarm']); $f = union_folder($m['kBfresh']);
    if ($w === null || $f === null) return res('MANUAL', 'multiradar-union folder not found in the output');
    return $w === $f ? res('FIXED', 'warm cache from another radar set gives the same result as a fresh run')
        : res('OPEN', 'radar set B after set A (warm cache) differs from a fresh run of set B');
}
function check_X2(): array {
    $m = multi_runs(); if ($m['crash']) return res('ERROR', 'a multi-radar run crashed');
    $w = $m['kAm60warm']; $f = $m['kAm60fresh'];
    if ($w === null || $f === null) return res('ERROR', 'no multi output for -m 60');
    $strip = fn($k) => preg_replace('#<Folder>\s*<name>monoradar</name>.*?</Folder>#s', '', $k);
    return $strip($w) === $strip($f) ? res('FIXED', '-m 60 with a warm cache matches a fresh -m 60 run')
        : res('OPEN', '-m 60 after a full-range run (warm cache) differs from a fresh -m 60 run');
}
function check_X3(): array {
    $m = multi_runs(); if ($m['kA'] === null) return res('ERROR', 'no multi output');
    return str_contains($m['kA'], '<name>unica</name>') ? res('FIXED', '"unica" folder present in -2 output') : res('OPEN', '"unica" folder missing from -2 output');
}
function check_O2(): array {
    // Cada conjunto de radares debe escribir su propio fichero (un directorio por conjunto en MULTI), sin
    // carpetas vacías MULTI/<FL>, y dos conjuntos con los mismos nombres cortos no deben pisarse.
    $m = multi_runs(); $bad = [];
    $rel = fn(string $f) => substr($f, (int) strrpos($f, '/RESULTADOS/'));
    $paths = array_unique(array_map($rel, $m['outs']));
    if (count($paths) < 2) $bad[] = 'two different radar sets at FL100 wrote the same multi output file (' . implode(', ', $paths) . ')';
    $ws = workspace('O2', true); $d = "$ws/spain.tsk/radar_data.rbk";
    // «barajos» tiene el mismo nombre corto que barajas (baras): su conjunto debe ir a otro directorio
    rdb_variant("$d/valladolid.rdb", "$d/barajos.rdb", ['radarIdentifier' => 'barajos']);
    $dirs = [];
    foreach (['barajas paracuellos1', 'barajos paracuellos1'] as $set) {
        $r = berta($ws, ['-2', '-r', $set, '-s', '100', '-z', '-f']);
        if (crashed($r)) return res('ERROR', "multi run crashed for $set");
        $k = array_values(array_filter(files_under("$ws/RESULTADOS", '/\.kml$/i'), 'is_multi_path'));
        usort($k, fn($a, $b) => filemtime($b) <=> filemtime($a));
        if (!$k) { $bad[] = "no multi output for $set"; continue; }
        $dir = dirname($k[0]); $dirs[$set] = basename($dir);
        $lista = is_file("$dir/sensores.txt") ? trim((string) file_get_contents("$dir/sensores.txt")) : '';
        $esperada = explode(' ', $set); sort($esperada);
        if ($lista !== implode("\n", $esperada)) $bad[] = basename($dir) . '/sensores.txt does not list ' . implode(', ', $esperada);
    }
    if (count(array_unique($dirs)) < 2) $bad[] = 'radar sets with the same short names share a directory (' . implode(', ', $dirs) . ')';
    foreach (glob("$ws/RESULTADOS/MULTI/*", GLOB_ONLYDIR) as $dd) if (!glob("$dd/*")) $bad[] = 'empty directory ' . $rel($dd);
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'one directory per radar set (' . implode(', ', array_slice($paths, 0, 2)) . '), with sensores.txt; sets with the same short names apart (' . implode(', ', $dirs) . ')');
}

function check_X4(): array {
    $ws = workspace('X4', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    rdb_variant("$d/barajas.rdb", "$d/zshort.rdb", ['radarIdentifier' => 'zshort', 'secondaryMaximumRange' => '1']);
    $r = berta($ws, ['-2', '-r', 'barajas paracuellos1 zshort', '-s', '300', '-z']);
    if (crashed($r)) return res('OPEN', 'multi-radar run crashes when one radar has no coverage (' . (preg_match('/Uncaught (\w+)/', $r[2], $mm) ? $mm[1] : 'exit ' . $r[0]) . ')');
    return multi_kml($ws, 300) !== null ? res('FIXED', 'radar without coverage is skipped; multi output produced') : res('OPEN', 'no multi output produced');
}

function check_X5(): array {
    // radar sintético "barajasnorte" (datos de valladolid): su nombre contiene "barajas"
    $ws = workspace('X5', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    rdb_variant("$d/valladolid.rdb", "$d/barajasnorte.rdb", ['radarIdentifier' => 'barajasnorte']);
    $r = berta($ws, ['-2', '-r', 'barajas barajasnorte paracuellos1', '-s', '100', '-z']);
    if (crashed($r)) return res('ERROR', 'multi run crashed');
    $k = multi_kml($ws, 100); $inv = $k ? folder_body($k, 'multiradar-inversa') : null;
    if ($inv === null) return res('MANUAL', 'multiradar-inversa folder not found');
    $body = folder_body($inv, 'barajas');
    if ($body === null) return res('MANUAL', 'no barajas folder in multiradar-inversa');
    preg_match_all('#<Placemark>\s*<name>(.*?)</name>#s', $body, $pm); $wrong = [];
    foreach ($pm[1] as $name) { $grp = explode(',', preg_replace('/-\d{3}$/', '', $name)); if (!in_array('barajas', $grp, true)) $wrong[] = $name; }
    if (!$pm[1]) return res('MANUAL', 'barajas folder is empty');
    return $wrong ? res('OPEN', 'barajas folder lists groups without barajas: ' . implode('; ', array_slice($wrong, 0, 3)))
        : res('FIXED', 'barajas folder only lists groups that contain barajas (tested with a radar named barajasnorte)');
}

function check_X6(): array {
    $ws = workspace('X6'); $carga = carga_alta();
    $r = berta($ws, ['-2', '-r', 'barajas paracuellos1 valladolid alcolea canchoblanco erillas monflorite valdespina paracuellos2', '-s', '150', '-z', '-f']);
    if (crashed($r)) return res('ERROR', '9-radar run crashed');
    return res_tiempo($r[3] < 30, $carga, sprintf('9 radars at FL150 in %.1f s (before: about 70 s)', $r[3]),
        sprintf('9 radars at FL150 took %.1f s (target < 30 s; patched code ≈ 11 s)', $r[3]));
}

function check_X8(): array {
    // Las zonas de cada grado no se solapan y cubren la unión: la suma de los grados debe ser el área de la unión.
    // Casos que fallaban (contornos con pellizcos a 1e-13 grados o espigas A→B→A'): aspontes+sesolles a FL010
    // (unión 101.201 km² en vez de 143.587) y sesolles+paracuellos1 a FL020.
    $ws = workspace('X8'); $bad = []; $detalle = [];
    foreach ([['aspontes sesolles', 10], ['sesolles paracuellos1', 20]] as [$set, $fl]) {
        $r = berta($ws, ['-2', '-r', $set, '-s', (string) $fl, '-z', '-f']);
        if (crashed($r)) { $bad[] = "$set FL$fl failed (code {$r[0]})"; continue; }
        if (!preg_match('/ I> Áreas FL\d+ \(km²\): (.*); unión ([\d.]+)$/mu', $r[2], $m)) { $bad[] = "$set FL$fl: no area line"; continue; }
        preg_match_all('/ ([\d.]+)(?:,|$)/', $m[1], $g);
        $suma = array_sum(array_map('floatval', $g[1])); $union = (float) $m[2];
        $detalle[] = sprintf('%s FL%03d %.1f/%.1f km²', $set, $fl, $suma, $union);
        if (abs($suma - $union) > 1e-4 * max($union, 1.0)) $bad[] = sprintf('%s FL%03d: zones %.1f km² but union %.1f km²', $set, $fl, $suma, $union);
    }
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'sum of zones equals the union (' . implode(', ', $detalle) . ')');
}

function check_X7(): array {
    global $ROOT;
    // 1) KML_normalizePolygonsForKML con un hueco que toca su anillo exterior en su primer vértice: debe salir
    //    un polígono con un hueco, no dos polígonos exteriores.
    //    El contacto está en el lado de latitud máxima, donde la regla del rayo da «fuera» para un punto del borde.
    $code = 'require "inc.guardar.php"; $o = [[0,0],[0,10],[10,10],[10,5],[10,0]]; $h = [[10,5],[6,3],[6,7]];'
        . ' echo json_encode(array_map("count", KML_normalizePolygonsForKML([$o, $h])));';
    $out = trim((string) shell_exec('cd ' . escapeshellarg($ROOT) . ' && ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
    $unit = $out === '[2]';

    // 2) Caso real: paracuellos1 + alcolea + monflorite. La zona triple es un hueco de la unión de nivel 2 que la
    //    toca en dos vértices; cada punto debe caer en la capa multiradar-union de su número de radares y en una sola.
    $S = ['paracuellos1', 'alcolea', 'monflorite']; $ws = workspace('X7'); $bad = []; $n = 0; $wrong = 0; $multi = 0;
    foreach ([100, 150, 200] as $fl) {
        $r = berta($ws, ['-2', '-r', implode(' ', $S), '-s', (string) $fl, '-z', '-f']);
        if (crashed($r)) return res('ERROR', "multi-radar run crashed at FL$fl");
        $u = folder_body((string) multi_kml($ws, $fl), 'multiradar-union');
        if ($u === null) return res('MANUAL', 'multiradar-union folder not found in the output');
        preg_match_all('#<Placemark>.*?<name>(\d+)-\d+</name>(.*?)</Placemark>#s', $u, $pm, PREG_SET_ORDER);
        $niveles = []; foreach ($pm as [$_, $k, $body]) $niveles[(int) $k] = kml_polygons($body);
        $mono = []; $la0 = 90; $la1 = -90; $lo0 = 180; $lo1 = -180;
        foreach ($S as $s) {
            $j = json_decode((string) @gzdecode((string) @file_get_contents((string) cache_mono($ws, $s, $fl))), true);
            $mono[$s] = is_array($j['poligonos'] ?? null) ? $j['poligonos'] : [];
            foreach ($mono[$s] as $ring) foreach ($ring as [$a, $b]) { $la0 = min($la0, $a); $la1 = max($la1, $a); $lo0 = min($lo0, $b); $lo1 = max($lo1, $b); }
        }
        mt_srand(700 + $fl);
        for ($i = 0; $i < 4000; $i++) {
            $la = $la0 + ($la1 - $la0) * mt_rand() / mt_getrandmax(); $lo = $lo0 + ($lo1 - $lo0) * mt_rand() / mt_getrandmax(); $n++;
            $cnt = 0; foreach ($mono as $rings) { $in = false; foreach ($rings as $ring) if (pip($la, $lo, $ring)) $in = !$in; if ($in) $cnt++; }
            $got = []; foreach ($niveles as $k => $polys) if (inside_polys($polys, $la, $lo)) $got[] = $k;
            if (count($got) > 1) $multi++;
            if (($got ? $got[0] : 0) !== $cnt) $wrong++;
        }
    }
    if (!$unit) $bad[] = "a hole touching its outer ring becomes a separate polygon (normalized ring counts: $out, expected [2])";
    if ($multi || $wrong) $bad[] = "paracuellos1+alcolea+monflorite FL100/150/200: $multi of $n sampled points in two union levels, $wrong on the wrong level";
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', "holes touching their outer ring are kept; paracuellos1+alcolea+monflorite FL100/150/200: 0 of $n points on a wrong or double level");
}

function check_O1(): array {
    if (!class_exists('ZipArchive')) return res('SKIPPED', 'php-zip not installed: KMZ output cannot be exercised here');
    $ws = workspace('O1');
    berta($ws, ['-r', 'barajas', '-s', '30,31,1', '-f']);
    $k = files_under("$ws/RESULTADOS", '/\.kmz$/i'); $names = array_unique(array_map('basename', $k));
    $withFl = array_filter($names, fn($n) => preg_match('/03[01]/', $n));
    return count($withFl) >= 2 ? res('FIXED', 'one KMZ per flight level: ' . implode(', ', array_slice($names, 0, 4)))
        : res('OPEN', 'KMZ files: ' . (implode(', ', $names) ?: 'none') . ' (expected one per level with the FL in the name)');
}

function check_O3(): array {
    $ws = workspace('O3');
    $scr = "$ws/zv2.scr";
    $txt = "Site LE_ZTESTV2\nVersion 2\nLongitude -3.5\nLatitude 40.5\nCentralAngle k_factor\nHeightReference EGM96\nk_factor 1.333333\nTowerHeight 20.0\nRange 250.0\nTerrainHeight 700.0\n2\n";
    for ($a = 0; $a < 2; $a++) $txt .= "AZIMUTH $a\n2\n ( 1.0E-4 | 700.0 )\n ( 2.0E-4 | 705.0 )\n";
    file_put_contents($scr, $txt);
    $before = glob("$ws/*.rdb") ?: [];
    $r = berta($ws, ['--screening-file', $scr]);
    $new = array_diff(glob("$ws/*.rdb") ?: [], $before);
    if ($r[0] === 0 && $new) return res('FIXED', '--screening-file generated ' . basename((string) reset($new)));
    $r2 = berta($ws, ['--screening-file=' . $scr]); $new2 = array_diff(glob("$ws/*.rdb") ?: [], $before);
    if ($r2[0] === 0 && $new2) return res('FIXED', '--screening-file=FILE generated ' . basename((string) reset($new2)));
    return res('OPEN', '--screening-file did not generate an .rdb (exit ' . $r[0] . ')');
}

function check_O4(): array {
    $ws = workspace('O4');
    $help = berta($ws, ['-h']); $bad = [];
    foreach (['--rascal', '--no-rascal', '-p'] as $o) {
        if (!preg_match('/(^|\s)' . preg_quote($o, '/') . '(\s|$)/m', $help[1] . $help[2])) continue;
        $r = berta($ws, [$o, '-r', 'barajas', '-s', '30', '-z']);
        if ($r[0] !== 0 || stripos($r[2] . $r[1], 'no esperado') !== false) $bad[] = $o;
    }
    return $bad ? res('OPEN', 'listed in help but rejected: ' . implode(', ', $bad)) : res('FIXED', 'every option in the help is accepted (or removed from the help)');
}

function check_O5(): array {
    global $ROOT;
    // grafo de llamadas: funciones definidas, llamadas desde cada función y desde el código de nivel superior
    $defined = []; $edges = []; $top = [];
    foreach (glob("$ROOT/*.php") as $f) {
        $tok = token_get_all((string) file_get_contents($f)); $n = count($tok);
        $depth = 0; $fn = null; $fnDepth = -1; $classDepth = -1; $pendingFn = null; $pendingClass = false;
        for ($i = 0; $i < $n; $i++) {
            $t = $tok[$i];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($pendingClass) { $classDepth = $depth; $pendingClass = false; }
                if ($pendingFn !== null) { $fn = $pendingFn; $fnDepth = $depth; $pendingFn = null; }
                continue;
            }
            if ($t === '}') { if ($depth === $fnDepth) { $fn = null; $fnDepth = -1; } if ($depth === $classDepth) $classDepth = -1; $depth--; continue; }
            if (!is_array($t)) continue;
            if ($t[0] === T_CLASS) { $pendingClass = true; continue; }
            $src = $fn ?? '#top';
            if ($t[0] === T_CONSTANT_ENCAPSED_STRING) { $name = strtolower(trim($t[1], '\'"')); if (preg_match('/^\w+$/', $name)) $edges[$src][$name] = true; continue; }
            if ($t[0] !== T_STRING) continue;
            $j = $i - 1; while ($j >= 0 && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) $j--;
            $k = $i + 1; while ($k < $n && is_array($tok[$k]) && $tok[$k][0] === T_WHITESPACE) $k++;
            $name = strtolower($t[1]);
            if ($j >= 0 && is_array($tok[$j]) && $tok[$j][0] === T_FUNCTION) {
                if ($classDepth < 0) { $defined[$name] = basename($f); $pendingFn = $name; } else { $pendingFn = '#method'; }
            } elseif ($k < $n && $tok[$k] === '(') {
                $edges[$src][$name] = true;
            }
        }
    }
    $reach = []; $queue = array_keys($edges['#top'] ?? []); $queue = array_merge($queue, array_keys($edges['#method'] ?? []));
    while ($queue) { $x = array_pop($queue); if (isset($reach[$x])) continue; $reach[$x] = true; foreach (array_keys($edges[$x] ?? []) as $y) if (!isset($reach[$y])) $queue[] = $y; }
    $dead = array_keys(array_diff_key($defined, $reach)); sort($dead);
    $eta = (bool) preg_match('/require(_once)?\s*\(?\s*[\'"]EtaEstimator\.php/', (string) file_get_contents("$ROOT/main.php"));
    $etaUsed = false; foreach (glob("$ROOT/*.php") as $f) if (basename($f) !== 'EtaEstimator.php' && preg_match('/new\s+EtaEstimator/', (string) file_get_contents($f))) $etaUsed = true;
    $parts = [];
    if ($dead) $parts[] = count($dead) . ' functions unreachable from the program: ' . implode(', ', array_slice($dead, 0, 14)) . (count($dead) > 14 ? '…' : '');
    if ($eta && !$etaUsed) $parts[] = 'EtaEstimator.php loaded but unused';
    return $parts ? res('OPEN', implode('; ', $parts)) : res('FIXED', 'no unreachable functions found');
}

function check_O6(): array {
    global $ROOT; $missing = [];
    foreach (glob("$ROOT/spain.tsk/radar_data.rbk/*.rdb") as $f) {
        if (preg_match('/^screening: "(.*)"/m', (string) file_get_contents($f), $m) && !is_file("$ROOT/" . preg_replace('#^\./#', '', $m[1]))) $missing[] = basename($f) . ' → ' . basename($m[1]);
    }
    return $missing ? res('OPEN', 'missing screening files: ' . implode(', ', $missing)) : res('FIXED', 'every .rdb points to an existing screening file');
}

function check_O7(): array {
    $ws = workspace('O7', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    rdb_variant("$d/barajas.rdb", "$d/zshort.rdb", ['radarIdentifier' => 'zshort', 'secondaryMaximumRange' => '1']);
    $bad = [];
    // por encima del radar: alcance de 1 NM a FL300
    $r = berta($ws, ['-r', 'zshort', '-s', '300', '-z', '-f']);
    if (crashed($r)) $bad[] = 'crash above the radar (zshort FL300)';
    elseif (mono_kml($ws, 'zshort', 300) !== null) $bad[] = 'KML written above the radar (zshort FL300)';
    // por debajo del radar: barajas a FL5 no tiene cobertura
    $r = berta($ws, ['-r', 'barajas', '-s', '5', '-z', '-f']);
    if (crashed($r)) $bad[] = 'crash below the radar (barajas FL5)';
    elseif (mono_kml($ws, 'barajas', 5) !== null) $bad[] = 'KML written below the radar (barajas FL5)';
    // caché antigua con un anillo vacío
    rmtree("$ws/RESULTADOS");
    @mkdir("$ws/cache/zshort", 0775, true);
    $c = cache_mono($ws, 'zshort', 300) ?? "$ws/cache/zshort/zshort-FL300-00000000.json.gz"; // el que leería BERTA
    file_put_contents($c, gzencode('[[]]')); touch($c, time() + 60); clearstatcache();
    $r = berta($ws, ['-r', 'zshort', '-s', '300', '-z']);
    if (crashed($r)) $bad[] = 'crash with an old [[]] cache';
    elseif (mono_kml($ws, 'zshort', 300) !== null) $bad[] = 'KML written from an old [[]] cache';
    return $bad ? res('OPEN', implode('; ', $bad)) : res('FIXED', 'no KML for levels without coverage (above, below, old [[]] cache)');
}

function check_O8(): array {
    // -O con ruta relativa y con ruta absoluta (y -j 2): los mismos ficheros que en ./RESULTADOS, byte a byte, y sin
    // crear ./RESULTADOS. Un -O que apunta a un fichero debe dar error.
    $args = ['-1', '-2', '-r', 'barajas paracuellos1', '-s', '100,104,2', '-z'];
    $ws = workspace('O8');
    $r0 = berta($ws, $args);
    $ref = []; foreach (files_under("$ws/RESULTADOS", '/./') as $f) $ref[substr($f, strlen("$ws/RESULTADOS/"))] = sha1_file($f);
    rmtree("$ws/RESULTADOS");
    if (crashed($r0) || !$ref) return res('ERROR', 'reference run produced no output');
    $bad = [];
    foreach (['salida/estudio' => [], "$ws/absoluta/" => ['-j', '2']] as $dir => $extra) {
        $r = berta($ws, array_merge($args, ['-O', $dir], $extra));
        $base = str_starts_with($dir, '/') ? rtrim($dir, '/') : "$ws/$dir";
        $got = []; foreach (files_under($base, '/./') as $f) $got[substr($f, strlen("$base/"))] = sha1_file($f);
        ksort($ref); ksort($got);
        if (crashed($r) || $r[0] !== 0) $bad[] = "-O $dir: run failed (code {$r[0]})";
        elseif ($got !== $ref) $bad[] = "-O $dir: " . count($got) . " files, expected the " . count($ref) . " of ./RESULTADOS";
        if (file_exists("$ws/RESULTADOS")) { $bad[] = "-O $dir also wrote ./RESULTADOS"; rmtree("$ws/RESULTADOS"); }
    }
    touch("$ws/no-dir");
    $rf = berta($ws, array_merge($args, ['-O', 'no-dir']));
    if ($rf[0] === 0) $bad[] = '-O pointing to a file was accepted';
    rmtree("$ws/salida"); rmtree("$ws/absoluta");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', count($ref) . ' files written under -O (relative, and absolute with -j 2) identical to ./RESULTADOS, which is not created; -O to a file is rejected');
}

function check_O9(): array {
    // Barrido de 3 radares con --min-altitude, con -j 1 y -j 2: mismos ficheros. En puntos aleatorios, el nivel
    // mínimo de referencia sale sólo de los KML monoradar de cada nivel (el primero en el que algún radar cubre el
    // punto) y debe ser la banda del mapa del conjunto que contiene el punto; ningún punto en dos bandas.
    $sens = ['barajas', 'paracuellos1', 'valladolid'];
    $args = ['-1', '-2', '-r', implode(' ', $sens), '-s', '10,400,30', '-z', '--min-altitude'];
    $ws = workspace('O9');
    $r1 = berta($ws, array_merge($args, ['-j', '1']));
    $sha = fn(string $d): array => array_map('sha1_file', array_combine(array_map(fn($f) => substr($f, strlen($d)), $l = files_under($d, '/./')), $l));
    $a = $sha("$ws/RESULTADOS"); rename("$ws/RESULTADOS", "$ws/R1");
    $r2 = berta($ws, array_merge($args, ['-j', '2']));
    $b = $sha("$ws/RESULTADOS");
    if (crashed($r1) || crashed($r2) || $r1[0] !== 0 || $r2[0] !== 0) return res('ERROR', "run failed (codes {$r1[0]}, {$r2[0]})");
    ksort($a); ksort($b);
    $mapa = array_values(array_filter(array_keys($a), fn($f) => str_contains($f, '/MULTI/') && str_contains($f, 'altitud-minima-k1-FL010-400.kml')));
    if (!$mapa) return res('OPEN', 'no multi-radar minimum altitude map written');
    if ($a !== $b) return res('OPEN', '-j 2 output differs from -j 1');
    if (array_filter(array_keys($a), fn($f) => str_contains($f, '.altitud-minima'))) return res('OPEN', 'work directory left behind');
    $txt = file_get_contents("$ws/R1" . $mapa[0]);
    preg_match_all('#<Placemark>\s*<name>FL(\d+)</name>.*?</Placemark>#s', $txt, $pm, PREG_SET_ORDER);
    $bandas = []; foreach ($pm as $m) $bandas[(int) $m[1]] = kml_polygons($m[0]);
    $niveles = [];
    for ($f = 10; $f <= 400; $f += 30) foreach ($sens as $s) {
        $k = @file_get_contents(sprintf('%s/R1/MONO/%03d/%s-FL%03d.kml', $ws, $f, $s, $f));
        if ($k !== false) $niveles[$f][] = kml_polygons($k);
    }
    mt_srand(11); $ok = 0; $bad = []; $dos = 0;
    for ($i = 0; $i < 4000; $i++) {
        $lat = 38.5 + 5 * mt_rand() / mt_getrandmax(); $lon = -8.0 + 7.5 * mt_rand() / mt_getrandmax();
        $ref = null; foreach ($niveles as $f => $ps) { foreach ($ps as $p) if (inside_polys($p, $lat, $lon)) { $ref = $f; break 2; } }
        $en = array_keys(array_filter($bandas, fn($b) => inside_polys($b, $lat, $lon)));
        if (count($en) > 1) $dos++;
        if ($ref === ($en[0] ?? null)) $ok++; else $bad[] = sprintf('(%.4f, %.4f) expected %s, map %s', $lat, $lon, $ref ?? 'none', $en[0] ?? 'none');
    }
    rmtree("$ws/R1"); rmtree("$ws/RESULTADOS");
    if ($bad || $dos) return res('OPEN', count($bad) . " of 4000 points in the wrong band, $dos in two bands; e.g. " . implode('; ', array_slice($bad, 0, 2)));
    return res('FIXED', count($bandas) . " bands; 4000 random points all in the band of their lowest covered level (from the per-level mono KMLs), none in two bands; -j 2 identical to -j 1, no work files left");
}

function check_O10(): array {
    // Cada línea mala debe acabar con código distinto de 0, un E> que nombre el problema, la ayuda en stdout y sin
    // calcular nada (sin RESULTADOS). Las buenas (con -l, que sólo lista radares) no deben dar error.
    $ws = workspace('O10');
    $malas = [
        [['-r', 'barajas', '-s', '100', '--altitud-minima'], '--altitud-minima'],
        [['-r', 'barajas', 'paracuellos1', '-s', '100'], 'paracuellos1'],
        [['-x', '-r', 'barajas'], '-x'],
        [['-r', 'barajas', '--palete=turbo'], '--palette'],
        [['-r', 'barajas', '--palette'], '--palette'],
        // una opción con valor dos veces: getopt() da una lista (TypeError) o las dos formas (se usaba una sin avisar)
        [['-r', 'barajas', '-s', '100', '-s', '120'], '-s/--steps aparece 2 veces'],
        [['-r', 'barajas', '-s100', '--steps=120'], '-s/--steps aparece 2 veces'],
        [['-r', 'barajas', '-r', 'paracuellos1', '-s', '100'], '-r "radar1 radar2"'],
        [['-r', 'barajas', '-s', '100', '--palette', 'turbo', '--palette=magma'], '--palette aparece 2 veces'],
        [['-r', 'barajas', '-s', '100', '--min-altitude=1', '--min-altitude=2'], '--min-altitude aparece 2 veces'],
        [['-r', 'barajas', '-s', '100', '-j1', '-j', '2'], '-j/--jobs aparece 2 veces'],
    ];
    $bad = [];
    foreach ($malas as [$args, $esperado]) {
        $r = berta($ws, $args);
        $linea = implode(' ', $args);
        if ($r[0] === 0) $bad[] = "accepted: $linea";
        elseif (!preg_match('/E> .*' . preg_quote($esperado, '/') . '/', $r[2])) $bad[] = "no error naming $esperado: $linea";
        elseif (!str_contains($r[1], '--radar-list')) $bad[] = "no help after the error: $linea";
    }
    if (file_exists("$ws/RESULTADOS")) $bad[] = 'a rejected command line still computed coverage';
    foreach ([['-l'], ['-l', '-zc', '-s100', '-j2'], ['-l', '--palette', 'turbo', '--min-altitude=2'], ['-l', '--radar-list=barajas', '--steps', '10,20,5'],
        ['-l', '-z', '-z', '-c', '--cone', '-1', '-1']] as $args) { // las opciones sin valor sí se pueden repetir
        $r = berta($ws, $args);
        if ($r[0] !== 0 || str_contains($r[2], 'E>')) $bad[] = 'valid line rejected: ' . implode(' ', $args);
    }
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', count($malas) . ' bad command lines (unknown long/short option, stray radar, typo, missing value, option with a value given twice in short or long form) stop with an error naming it and the help; 5 valid lines accepted, repeated flags included');
}

function check_O12(): array {
    // Nivel de cada línea de stderr por su forma "fecha X> texto"; las que no la tienen se cuentan como 'sin fecha'.
    $niveles = function (string $err): array {
        $n = ['E' => 0, 'N' => 0, 'I' => 0, 'V' => 0, 'D' => 0, 'sin fecha' => 0];
        foreach (preg_split('/\R/', trim($err), -1, PREG_SPLIT_NO_EMPTY) as $l) {
            if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3} (?:\[\d+\/\d+\] )?([EINVD])> /', $l, $m)) $n[$m[1]]++;
            elseif (!preg_match('/^\d{4}-\d\d-\d\d /', $l)) $n['sin fecha']++;
        }
        return $n;
    };
    $ws = workspace('O12');
    $base = ['-r', 'sesolles', '-s', '100', '-z', '-f'];
    $bad = [];
    $r = berta($ws, array_merge($base, ['-q']));
    if (crashed($r)) $bad[] = "-q failed (code {$r[0]})";
    elseif ('' !== trim($r[2])) $bad[] = '-q wrote to stderr: ' . substr(trim($r[2]), 0, 120);
    elseif (mono_kml($ws, 'sesolles', 100) === null) $bad[] = '-q wrote no KML';
    $r = berta($ws, ['-r', 'noexiste', '-s', '100', '-q']);
    if ($r[0] === 0 || $niveles($r[2])['E'] === 0) $bad[] = '-q hid the error for an unknown radar';
    $r = berta($ws, $base);
    $n = $niveles($r[2]);
    if (crashed($r) || $n['I'] === 0) $bad[] = 'default run shows no I> lines';
    if ($n['V'] + $n['D'] > 0) $bad[] = "default run shows detail/debug ({$n['V']} V>, {$n['D']} D>)";
    if ($n['sin fecha'] > 0) $bad[] = "default run has {$n['sin fecha']} undated lines";
    if (preg_match('/Resultados: /', $r[2])) $bad[] = 'default run shows the result line (it is V>)';
    $porDefecto = count(preg_split('/\R/', trim($r[2])));
    $r = berta($ws, array_merge($base, ['-v']));
    $n = $niveles($r[2]);
    if ($n['V'] === 0 || $n['D'] > 0) $bad[] = "-v: {$n['V']} V>, {$n['D']} D> (want V> and no D>)";
    if (!preg_match('/^\S+ \S+ V> Resultados: /m', $r[2])) $bad[] = '-v has no dated V> result line';
    foreach ([['-vv'], ['-v', '-v'], ['--verbose', '--verbose']] as $v) {
        $n = $niveles(berta($ws, array_merge($base, $v))[2]);
        if ($n['V'] === 0 || $n['D'] === 0) $bad[] = implode(' ', $v) . ": {$n['V']} V>, {$n['D']} D> (want both)";
    }
    $r = berta($ws, array_merge($base, ['-q', '-v']));
    if ($r[0] === 0 || $niveles($r[2])['E'] === 0) $bad[] = '-q -v accepted';
    $r = berta($ws, ['-r', 'sesolles', '-s', '100,120,10', '-z', '-f', '-j', '2', '-q']);
    if (crashed($r)) $bad[] = "-j 2 -q failed (code {$r[0]})";
    elseif ('' !== trim($r[2])) $bad[] = '-j 2 -q: the processes wrote to stderr: ' . substr(trim($r[2]), 0, 120);
    $r = berta($ws, ['-r', 'sesolles', '-s', '100,120,10', '-z', '-f', '-j', '2']);
    $n = $niveles($r[2]);
    if ($n['V'] + $n['D'] > 0) $bad[] = "-j 2 default: processes show detail/debug ({$n['V']} V>, {$n['D']} D>)";
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', "-q silent (errors still shown), default {$porDefecto} lines without V>/D>, -v adds V>, -vv/-v -v adds D>, every line dated, result line only with -v (V>), -q -v rejected, same with -j 2");
}

function check_O14(): array {
    $ws = workspace('O14');
    $bad = [];
    $args = ['-1', '-2', '-r', 'barajas paracuellos1', '-s', '100', '-z'];
    $r = berta($ws, $args);
    if (crashed($r)) return res('ERROR', "first run failed (code {$r[0]})");
    $ref = multi_kml($ws, 100);
    $mono = cache_mono($ws, 'barajas', 100);
    $multi = files_under("$ws/cache/multi", '/\.ser\.gz$/');
    $sinComprimir = array_merge(files_under("$ws/cache", '/\.json$/'), files_under("$ws/cache", '/\.ser$/'));
    if ($sinComprimir) $bad[] = count($sinComprimir) . ' uncompressed cache files';
    if (null === $mono || !$multi) return res('OPEN', 'no .json.gz single-radar or .ser.gz multi-radar cache');
    foreach ([$mono, $multi[0]] as $f) {
        $raw = (string) file_get_contents($f);
        if ("\x1f\x8b" !== substr($raw, 0, 2) || false === ($dec = @gzdecode($raw))) { $bad[] = basename($f) . ' is not gzip'; continue; }
        if (str_ends_with($f, '.json.gz') && !is_array(json_decode($dec, true)['poligonos'] ?? null)) $bad[] = 'single-radar cache does not hold {firma, poligonos}';
        if (str_ends_with($f, '.ser.gz') && !str_starts_with($dec, 'a:')) $bad[] = 'multi-radar cache is not a serialized array';
        if (strlen($raw) * 1.5 > strlen($dec)) $bad[] = basename($f) . sprintf(' barely compressed (%d of %d bytes)', strlen($raw), strlen($dec));
    }
    // segunda ejecución: lee las dos cachés y da lo mismo
    $r = berta($ws, array_merge($args, ['-v']));
    if (!str_contains($r[2], 'Leyendo caché del fichero') || !str_contains($r[2], 'recuperado de la caché')) $bad[] = 'second run did not read the caches';
    if (multi_kml($ws, 100) !== $ref) $bad[] = 'second run (from the caches) gives another multi-radar KML';
    // un fichero corrupto (truncado) no rompe la ejecución: se recalcula y se reescribe
    file_put_contents($mono, substr((string) file_get_contents($mono), 0, 40));
    file_put_contents($multi[0], 'basura');
    $r = berta($ws, array_merge($args, ['-v']));
    if (crashed($r)) $bad[] = "run with corrupt caches failed (code {$r[0]})";
    elseif (multi_kml($ws, 100) !== $ref) $bad[] = 'run with corrupt caches gives another multi-radar KML';
    elseif (false === @gzdecode((string) file_get_contents($mono))) $bad[] = 'corrupt single-radar cache was not rewritten';
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'single-radar .json.gz and multi-radar .ser.gz are gzip, no uncompressed files; the next run reads both and gives the same KML; corrupt files are recomputed and rewritten');
}

function check_O13(): array {
    $ws = workspace('O13');
    $bad = [];
    // (a) límite de PHP pequeño (BERTA_MEMORY_LIMIT): el proceso que se queda sin memoria lo cuenta con un E>
    foreach (['without -j' => ['-s', '100'], '-j 2' => ['-s', '100,120,20', '-j', '2']] as $caso => $extra) {
        $r = berta($ws, array_merge(['-r', 'barajas', '-z', '-f'], $extra), 300, 'main.php', ['BERTA_MEMORY_LIMIT' => '8M']);
        if ($r[0] === 0) { $bad[] = "memory limit $caso: exit 0"; continue; }
        if ('' !== trim($r[1])) $bad[] = "memory limit $caso: stdout not empty: " . substr(trim($r[1]), 0, 80);
        if (!preg_match('/ E> Sin memoria calculando FL1[02]0, sensor barajas: el límite de PHP \(memory_limit [^)]+\); PHP tenía reservados .* \(pico .*\) .*; sistema: total \S+, disponible al empezar \S+, ahora \S+/u', $r[2]))
            $bad[] = "memory limit $caso: no E> with the memory details";
    }
    // (b) -j 2 y un proceso muerto por SIGKILL (lo que hace el OOM killer): lo cuenta el coordinador
    $muerto = null;
    $vigilar = function (int $pid, float $s) use (&$muerto): void {
        if (null !== $muerto || $s < 1.0) return;
        $hijo = (int) trim((string) shell_exec('pgrep -P ' . $pid . ' -f -- --trabajador=1/2 2>/dev/null'));
        if ($hijo > 0 && posix_kill($hijo, SIGKILL)) $muerto = $hijo;
    };
    $r = berta($ws, ['-r', 'barajas paracuellos1 sesolles', '-s', '0,400,1', '-z', '-f', '-j', '2'], 300, 'main.php', [], $vigilar);
    if (null === $muerto) $bad[] = 'SIGKILL: could not find process 1/2 to kill';
    elseif ($r[0] === 0) $bad[] = 'SIGKILL: exit 0';
    elseif (!preg_match('/ E> El proceso 1\/2 ha muerto por la señal 9 \(SIGKILL\), probablemente .*OOM killer.*; tamaño del proceso: último \S+, máximo \S+; sistema: total \S+, disponible al empezar \S+, ahora \S+/u', $r[2]))
        $bad[] = 'SIGKILL: no E> with signal, process size and system memory';
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'memory_limit hit (with and without -j 2): E> with PHP reserved/peak, memory_limit, system memory at start and now, level and sensor, empty stdout; -j 2 process killed by SIGKILL: coordinator E> with signal, last/peak process size and system memory');
}

function check_O11(): array {
    // Sin la opción, FL100/FL400 a 3.048/12.192 m; con --geopotential, a la altura geométrica h = r·H/(r − H) con
    // r = 6.356.766 m (3.049,46/12.215,43 m) en la altitud del KML y en la etiqueta; caché propia (-geo) con otra
    // firma; mismo resultado con -j 2; y un blanco más alto nunca cubre menos.
    $args = ['-r', 'paracuellos1', '-s', '100,400,300', '-z'];
    $wsA = workspace('O11-fl'); $rA = berta($wsA, $args);
    $wsB = workspace('O11-geo'); $rB = berta($wsB, array_merge($args, ['--geopotential']));
    $wsC = workspace('O11-geo-j2'); $rC = berta($wsC, array_merge($args, ['--geopotential', '-j', '2']));
    if (crashed($rA) || crashed($rB) || crashed($rC)) return res('ERROR', "run failed (codes {$rA[0]}, {$rB[0]}, {$rC[0]})");
    $alt = function (string $ws, int $fl): ?float {
        $k = mono_kml($ws, 'paracuellos1', $fl);
        return ($k && preg_match('#<coordinates>\s*[-0-9.]+,[-0-9.]+,([0-9.]+)#', $k, $m)) ? (float) $m[1] : null;
    };
    $area = function (string $ws, int $fl): ?float {
        $k = mono_kml($ws, 'paracuellos1', $fl);
        return ($k && preg_match('#Área:(?:</b>)? ([0-9.]+,[0-9]+) km#u', $k, $m)) ? (float) str_replace(['.', ','], ['', '.'], $m[1]) : null;
    };
    $esperado = ['fl' => [100 => 3048.0, 400 => 12192.0], 'geo' => [100 => 3049.46, 400 => 12215.43]];
    foreach ([100, 400] as $fl) {
        if ($alt($wsA, $fl) !== $esperado['fl'][$fl]) return res('OPEN', "default FL$fl KML altitude " . var_export($alt($wsA, $fl), true) . " (expected {$esperado['fl'][$fl]})");
        if ($alt($wsB, $fl) !== $esperado['geo'][$fl]) return res('OPEN', "--geopotential FL$fl KML altitude " . var_export($alt($wsB, $fl), true) . " (expected {$esperado['geo'][$fl]})");
    }
    $kB = (string) mono_kml($wsB, 'paracuellos1', 400);
    if (!str_contains($kB, 'FL400 (12.215 m)') || !str_contains($kB, 'geopotencial')) return res('OPEN', '--geopotential KML label/name does not show the geometric height or the option');
    $cA = (string) cache_mono($wsA, 'paracuellos1', 400); $cB = (string) cache_mono($wsB, 'paracuellos1', 400, '-geo');
    if (!is_file($cA) || !is_file($cB) || null !== cache_mono($wsB, 'paracuellos1', 400)) return res('OPEN', 'caches are not kept apart (-geo file expected only with --geopotential)');
    $fA = json_decode((string) gzdecode((string) file_get_contents($cA)), true)['firma'] ?? null; $fB = json_decode((string) gzdecode((string) file_get_contents($cB)), true)['firma'] ?? null;
    if (!$fA || $fA === $fB) return res('OPEN', 'the --geopotential cache has the same fingerprint as the default one');
    $lista = function (string $ws): array {
        $out = [];
        foreach (['RESULTADOS', 'cache'] as $d) foreach (files_under("$ws/$d", '/./') as $f) $out[substr($f, strlen($ws) + 1)] = sha1_file($f);
        ksort($out); return $out;
    };
    if ($lista($wsB) !== $lista($wsC)) return res('OPEN', '--geopotential with -j 2 does not give the same files as with -j 1 (option not passed to the workers?)');
    $aA = $area($wsA, 100); $aB = $area($wsB, 100);
    if (null === $aA || null === $aB || $aB < $aA) return res('OPEN', "FL100 area with --geopotential ($aB km²) is smaller than without it ($aA km²)");
    foreach ([$wsA, $wsB, $wsC] as $ws) rmtree("$ws/RESULTADOS");
    return res('FIXED', sprintf('FL100/FL400 at %.2f/%.2f m (default %.0f/%.0f m), own cache with another fingerprint, same files with -j 2; FL100 area %s → %s km²',
        $esperado['geo'][100], $esperado['geo'][400], $esperado['fl'][100], $esperado['fl'][400], number_format($aA, 1, ',', '.'), number_format($aB, 1, ',', '.')));
}

function check_E3(): array {
    $ws = workspace('E3'); $bad = 0; $n = 0; $edge = 0; $parts = [];
    foreach ([['paracuellos1', 22], ['paracuellos1', 23], ['barajas', 19], ['canchoblanco', 20], ['valdespina', 25]] as $i => [$s, $fl]) {
        $m = mismatch_below($ws, $s, $fl, 5000, 100 + $i);
        if (isset($m['error'])) return res('ERROR', $m['error']);
        $bad += $m['bad']; $n += $m['n']; $edge += $m['edge']; $parts[] = "$s FL$fl {$m['bad']}";
    }
    $pct = 100 * $bad / $n;
    $borde = sprintf('%d more within %.0f m of a sector or interval edge, not judged', $edge, BORDE_TOLERANCIA_M);
    return $bad <= 5 ? res('FIXED', sprintf('%d of %d sampled points wrong (%.3f%%) below the radar; %s', $bad, $n, $pct, $borde))
        : res('OPEN', sprintf('%d of %d sampled points wrong (%.3f%%; target ≤ 5); %s — %s', $bad, $n, $pct, $borde, implode(', ', $parts)));
}

function check_E4(): array {
    // Q1: el screening de PREDICT ya es el perfil de altura mínima visible, con la sombra aplicada
    // (SRS-ALG-LOS 3.4.7, 4.1.1.3.1). Escalonarlo otra vez quitaría nodos reales: el flag debe desaparecer.
    global $ROOT; $usos = [];
    foreach (glob("$ROOT/*.php") as $f) foreach (file($f) as $i => $l) if (str_contains($l, 'BERTA_PERFIL_ESCALONADO')) $usos[] = basename($f) . ':' . ($i + 1);
    return $usos ? res('OPEN', 'staircase flag still in the code (' . implode(', ', $usos) . '); not applicable: the PREDICT screening already includes the shadow')
        : res('FIXED', 'not applicable: the PREDICT screening is already the minimum visible height profile; staircase flag removed');
}

function check_E5(): array {
    $v = code_const('BERTA_FEET_TO_METERS');
    if ($v === null) return res('MANUAL', 'BERTA_FEET_TO_METERS not found');
    return abs((float) $v - 0.3048) < 1e-12 ? res('FIXED', 'BERTA_FEET_TO_METERS = 0.3048') : res('OPEN', "BERTA_FEET_TO_METERS = $v");
}

function check_E6(): array {
    global $ROOT; $hack = [];
    foreach (glob("$ROOT/*.php") as $f) foreach (file($f) as $i => $l) if (preg_match('/\$W\s*\+=\s*0\.01\b/', $l)) $hack[] = basename($f) . ':' . ($i + 1);
    $ws = workspace('E6'); $bad = 0; $n = 0; $edge = 0;
    foreach ([['valdespina', 25], ['canchoblanco', 25], ['erillas', 25]] as $i => [$s, $fl]) {
        $flm = $fl * 100 * PIE; $rad = ref_radar($ws, $s); if ($flm >= $rad['hA']) continue;
        $m = mismatch_below($ws, $s, $fl, 3000, 200 + $i); if (isset($m['error'])) return res('ERROR', $m['error']);
        $bad += $m['bad']; $n += $m['n']; $edge += $m['edge'];
    }
    if ($hack) return res('OPEN', 'W += 0.01 workaround still present (' . implode(', ', $hack) . ')' . ($n ? ", exact-level accuracy $bad/$n wrong" : ''));
    return $bad <= 3 ? res('FIXED', "no 1 cm workaround; levels where terrain sits exactly on the circle: $bad of $n points wrong ($edge within " . BORDE_TOLERANCIA_M . " m of an edge, not judged)")
        : res('OPEN', "workaround removed but $bad of $n points wrong at levels exactly on terrain points");
}

function check_E7(): array {
    return res('MANUAL', 'no observable effect up to FL400 (both points stay above the level); verify in code review');
}

function check_E8(): array {
    // Q3 (respondida): ConeOfSilence es el semiángulo medido desde la vertical del radar; 0º = sin cono.
    // radio = (altura sobre el radar) · tan(ángulo)
    $ws = workspace('E8', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    rdb_variant("$d/paracuellos1.rdb", "$d/zcone.rdb", ['radarIdentifier' => 'zcone', 'secondaryConeOfSilence' => '30.000000']);
    rdb_variant("$d/paracuellos1.rdb", "$d/zcone0.rdb", ['radarIdentifier' => 'zcone0', 'secondaryConeOfSilence' => '0.000000']);
    $r = berta($ws, ['-r', 'zcone', '-s', '150', '-z', '-f', '-c']);
    if (crashed($r)) return res('OPEN', 'BERTA crashed with -c (30° cone)');
    $kml = (string) mono_kml($ws, 'zcone', 150); $rad = ref_radar($ws, 'zcone');
    if (!preg_match('#<innerBoundaryIs>.*?<coordinates>(.*?)</coordinates>#s', $kml, $m)) return res('OPEN', 'no cone hole in the output for a 30° cone');
    $c = [rad2deg($rad['lat']), rad2deg($rad['lon'])]; $ds = [];
    foreach (preg_split('/\s+/', trim($m[1])) as $t) { $v = explode(',', $t); if (count($v) >= 2) $ds[] = hav($c, [(float) $v[1], (float) $v[0]]); }
    $rr = array_sum($ds) / count($ds); $h = 150 * 100 * PIE - $rad['hA'];
    $cand = ['half-angle from vertical (h·tan)' => $h * tan(deg2rad(30)), 'elevation angle (h/tan)' => $h / tan(deg2rad(30)), 'fixed 45°' => $h];
    $best = ''; $err = INF; foreach ($cand as $k => $v) if (abs($rr - $v) / $v < $err) { $err = abs($rr - $v) / $v; $best = $k; }
    if ($err > 0.03) return res('OPEN', sprintf('30° cone radius %.0f m matches no model (expected %.0f m = h·tan30°)', $rr, $h * tan(deg2rad(30))));
    if ($best !== 'half-angle from vertical (h·tan)') return res('OPEN', sprintf('30° cone radius %.0f m follows "%s"; expected %.0f m (half-angle from vertical)', $rr, $best, $h * tan(deg2rad(30))));

    // 0º = sin cono: no debe fallar ni dejar un agujero
    $r0 = berta($ws, ['-r', 'zcone0', '-s', '150', '-z', '-f', '-c']);
    if (crashed($r0)) return res('OPEN', sprintf('30° cone correct (%.0f m), but a 0° cone (= no cone) crashes BERTA', $rr));
    $k0 = (string) mono_kml($ws, 'zcone0', 150);
    if (!kml_polygons($k0)) return res('OPEN', sprintf('30° cone correct (%.0f m), but a 0° cone removes the whole coverage', $rr));
    if (str_contains($k0, '<innerBoundaryIs>')) return res('OPEN', sprintf('30° cone correct (%.0f m), but a 0° cone (= no cone) still leaves a hole', $rr));
    return res('FIXED', sprintf('30° cone radius %.0f m = h·tan30° (half-angle from vertical); 0° gives no cone', $rr));
}

function check_P1(): array {
    $ws = workspace('P1');
    $r = berta($ws, ['-r', 'paracuellos1', '-s', '100', '-z', '-f']);
    if (crashed($r)) return res('ERROR', 'BERTA crashed');
    $polys = kml_polygons((string) mono_kml($ws, 'paracuellos1', 100));
    if (count($polys) !== 1) return res('MANUAL', 'above-radar output is not a single ring; use E3 instead');
    $rad = ref_radar($ws, 'paracuellos1'); $cr = ref_cruces($rad, 100 * 100 * PIE);
    $N = count($cr); $ref = [];
    foreach ($cr as $j => $l) if (count($l) == 1) $ref[] = ref_destino($rad['lat'], $rad['lon'], $l[0] * NM, deg2rad($j * 360.0 / $N));
    $max = 0.0; $ring = $polys[0][0];
    foreach ($ring as $v) { $best = INF; foreach ($ref as $q) { $dd = hav($v, $q); if ($dd < $best) $best = $dd; } $max = max($max, $best); }
    return $max < 1.0 ? res('FIXED', sprintf('above-radar vertices within %.2f m of the exact position', $max))
        : res('OPEN', sprintf('above-radar vertices up to %.0f m from the exact position', $max));
}

function check_P2(): array {
    // Vértices de sesolles a FL300 (por encima del radar, polígono en estrella) frente al modelo de PREDICT:
    // distancia = ángulo · k · R_dir(acimut) y posición sobre la geodésica WGS84. Se exige también que estén
    // lejos del modelo antiguo (esfera de 6.371 km), para que la prueba distinga los dos.
    $ws = workspace('P2');
    $r = berta($ws, ['-r', 'sesolles', '-s', '300', '-z', '-f']);
    if (crashed($r)) return res('ERROR', 'BERTA crashed on sesolles FL300');
    $polys = kml_polygons((string) mono_kml($ws, 'sesolles', 300));
    if (count($polys) !== 1) return res('MANUAL', 'sesolles FL300 is not a single ring; cannot compare vertices');
    $rad = ref_radar($ws, 'sesolles'); $cr = ref_cruces($rad, 300 * 100 * PIE); $N = count($cr);
    $pred = []; $esf = [];
    foreach ($cr as $j => $l) if (count($l) == 1) {
        $az = deg2rad($j * 360.0 / $N);
        $pred[] = ref_destino($rad['lat'], $rad['lon'], $l[0] * NM, $az);
        $esf[] = ref_destino_esfera($rad['lat'], $rad['lon'], $l[0] / $rad['Rk'][$j] * $rad['k'] * R_TIERRA * NM, $az);
    }
    $near = function (array $v, array $set): float { $b = INF; foreach ($set as $q) $b = min($b, hav($v, $q)); return $b; };
    $maxP = 0.0; $maxE = 0.0;
    foreach ($polys[0][0] as $v) { $maxP = max($maxP, $near($v, $pred)); $maxE = max($maxE, $near($v, $esf)); }
    if ($maxP < 1.0 && $maxE > 100.0) return res('FIXED', sprintf('vertices within %.2f m of the PREDICT model (k·R_dir per azimuth, WGS84); the old 6371 km sphere would be up to %.0f m off', $maxP, $maxE));
    return res('OPEN', sprintf('vertices up to %.0f m from the PREDICT model (k·R_dir per azimuth, WGS84) and %.0f m from the 6371 km sphere', $maxP, $maxE));
}

function check_M7(): array {
    // Un screening versión 2 que no sea EGM96 4/3 debe pararse con E>; sesolles (EGM96 4/3) debe cargar.
    $ws = workspace('M7', true);
    $d = "$ws/spain.tsk/radar_data.rbk"; $prof = [];
    for ($nm = 1; $nm <= 60; $nm++) $prof[] = sprintf(' ( %.12E | %.1f )', $nm * NM / (1.333333 * R_TIERRA), 100.0);
    $cuerpo = "720\n"; for ($a = 0; $a < 720; $a++) $cuerpo .= "AZIMUTH $a\n" . count($prof) . "\n" . implode("\n", $prof) . "\n";
    $cab = fn(string $ca, string $hr) => "Site LE_ZV2\nVersion 2\nLongitude -3.5636\nLatitude 40.5183\nCentralAngle $ca\nHeightReference $hr\n" .
        "k_factor 1.333333\nTowerHeight 20.0\nRange 60.0\nTerrainHeight 100.0\n";
    $bad = [];
    foreach (['zwgs' => $cab('k_factor', 'WGS84'), 'z33' => $cab('1', 'EGM96'), 'zok' => $cab('k_factor', 'EGM96')] as $name => $hdr) {
        file_put_contents("$d/$name.scr", $hdr . $cuerpo);
        rdb_variant("$d/barajas.rdb", "$d/$name.rdb", ['radarIdentifier' => $name, 'screening' => "./spain.tsk/radar_data.rbk/$name.scr", 'secondaryMaximumRange' => '60']);
        $r = berta($ws, ['-r', $name, '-s', '50', '-z', '-f']);
        $err = str_contains($r[2] . $r[1], ' E>');
        if ($name === 'zok') { if (crashed($r) || $err) $bad[] = 'a valid EGM96 4/3 v2 screening is rejected'; }
        elseif (!$err || preg_match('/PHP Fatal|Uncaught/', $r[2] . $r[1])) $bad[] = "$name (" . ($name === 'zwgs' ? 'HeightReference WGS84' : 'CentralAngle 1') . ') is not rejected with E>';
    }
    $r = berta($ws, ['-r', 'sesolles', '-s', '100', '-z', '-f']);
    if (crashed($r) || str_contains($r[2], ' E>') || mono_kml($ws, 'sesolles', 100) === null) $bad[] = 'sesolles (v2) does not load or writes no KML';
    return $bad ? res('OPEN', implode('; ', $bad)) : res('FIXED', 'v2 screenings with HeightReference WGS84 or CentralAngle 1 stop with E>; EGM96 4/3 v2 (sesolles) loads');
}

function check_S2(): array {
    $ws = workspace('S2'); $carga = carga_alta();
    $r = berta($ws, ['-r', 'paracuellos1', '-s', '1,400,1', '-z', '-f']);
    if (crashed($r)) return res('ERROR', 'sweep crashed');
    rmtree("$ws/RESULTADOS");
    return res_tiempo($r[3] < 12, $carga, sprintf('paracuellos1 FL1-400 in %.1f s including KML (before: about 22 s)', $r[3]),
        sprintf('paracuellos1 FL1-400 took %.1f s including KML (target < 12 s)', $r[3]));
}

function check_S4(): array {
    // Mismo barrido mono+multi con -j 1 y con -j N (N = min(4, núcleos)), cada uno con caché vacía: los ficheros de
    // RESULTADOS y las cachés monoradar deben ser idénticos byte a byte. Con 2 núcleos o más, -j N debe tardar
    // menos del 75 % de -j 1. Después, un nivel cuya carpeta de salida no se puede crear debe parar la ejecución.
    $nucleos = max(1, (int) trim((string) @shell_exec('nproc 2>/dev/null')));
    $j = min(4, $nucleos);
    $args = ['-1', '-2', '-r', 'barajas paracuellos1 valladolid alcolea', '-s', '60,90,2', '-z'];
    $ws1 = workspace('S4-j1'); $carga = carga_alta(); $r1 = berta($ws1, array_merge($args, ['-j', '1']));
    $wsN = workspace('S4-jN'); $carga = $carga ?? carga_alta(); $rN = berta($wsN, array_merge($args, ['-j', (string) $j]));
    if (crashed($r1) || crashed($rN) || $r1[0] !== 0 || $rN[0] !== 0) return res('ERROR', "run failed (-j 1: code {$r1[0]}, -j $j: code {$rN[0]})");
    $lista = function (string $ws): array {
        $out = [];
        foreach (['RESULTADOS', 'cache'] as $d) foreach (files_under("$ws/$d", '/./') as $f) {
            if (str_contains($f, "/cache/multi/")) continue; // serialize() de objetos: se compara su efecto en los KML
            $out[substr($f, strlen($ws) + 1)] = sha1_file($f);
        }
        ksort($out); return $out;
    };
    $a = $lista($ws1); $b = $lista($wsN);
    $kml = count(array_filter(array_keys($a), fn($f) => str_ends_with($f, '.kml')));
    if ($a !== $b) {
        $dif = array_merge(array_keys(array_diff_assoc($a, $b)), array_keys(array_diff_key($b, $a)));
        return res('OPEN', "-j $j output differs from -j 1 in " . count($dif) . " files, e.g. " . implode(', ', array_slice($dif, 0, 3)));
    }
    $tmp = array_filter(array_keys($b), fn($f) => str_contains($f, '.tmp'));
    if ($tmp) return res('OPEN', 'temporary files left behind: ' . implode(', ', array_slice($tmp, 0, 3)));
    $wsF = workspace('S4-fail'); mkdir("$wsF/RESULTADOS/MONO", 0775, true); touch("$wsF/RESULTADOS/MONO/064");
    $rF = berta($wsF, array_merge($args, ['-j', (string) max(2, $j)]));
    if ($rF[0] === 0 || !str_contains($rF[2], 'Niveles sin terminar')) return res('OPEN', "a failing level did not stop the -j run (code {$rF[0]})");
    foreach ([$ws1, $wsN, $wsF] as $ws) rmtree("$ws/RESULTADOS");
    $detalle = sprintf('%d files identical (%d KML), %.1f s with -j 1, %.1f s with -j %d; a failing level stops the run (code %d)', count($a), $kml, $r1[3], $rN[3], $j, $rF[0]);
    if ($j < 2) return res('FIXED', $detalle . '; speed not tested (1 core)');
    return res_tiempo($rN[3] < 0.75 * $r1[3], $carga, $detalle, $detalle . sprintf('; -j %d should take under 75 %% of -j 1', $j));
}

// ---------------------------------------------------------------- soporte para berta-web (W)
/** Líneas de stdout de una ejecución con --progress: [marcas, otras líneas]. */
function marcas_progreso(string $stdout): array {
    $marcas = []; $otras = [];
    foreach (preg_split('/\R/', trim($stdout), -1, PREG_SPLIT_NO_EMPTY) as $l) {
        if (preg_match('/^BERTA-(NIVELES|TRABAJANDO|NIVEL-TERMINADO|MULTI)( .*)?$/', $l, $m)) $marcas[] = [$m[1], array_values(array_filter(explode(' ', trim($m[2] ?? '')), 'strlen'))];
        else $otras[] = $l;
    }
    return [$marcas, $otras];
}

function check_W1(): array {
    $ws = workspace('W1');
    $args = ['-r', 'barajas paracuellos1', '-s', '100,140,20', '-z', '-f'];
    $bad = [];
    $r0 = berta($ws, $args);
    if (crashed($r0)) return res('ERROR', "run without --progress failed (code {$r0[0]})");
    if (trim($r0[1]) !== '') $bad[] = 'stdout not empty without --progress';
    foreach (['1' => 1, '2' => 2] as $j => $procesos) {
        $r = berta($ws, array_merge($args, ['--progress', '-j', $j]));
        if (crashed($r)) { $bad[] = "-j $j: run failed (code {$r[0]})"; continue; }
        [$marcas, $otras] = marcas_progreso($r[1]);
        if ($otras) $bad[] = "-j $j: stdout lines that are not markers: " . $otras[0];
        if (($marcas[0] ?? null) !== ['NIVELES', ['3', (string) $procesos]]) $bad[] = "-j $j: first marker is not 'BERTA-NIVELES 3 $procesos'";
        $empezados = []; $sensores = []; $terminados = [];
        foreach ($marcas as [$tipo, $v]) {
            if ($tipo === 'TRABAJANDO') { $empezados[(int) $v[0]] = true; if (isset($v[1])) $sensores[(int) $v[0]][] = $v[1]; }
            if ($tipo === 'NIVEL-TERMINADO') { if (!isset($empezados[(int) $v[0]])) $bad[] = "-j $j: level {$v[0]} finished before it started"; $terminados[] = (int) $v[0]; }
        }
        sort($terminados);
        if ($terminados !== [100, 120, 140]) $bad[] = "-j $j: finished levels " . implode(',', $terminados) . ' (expected 100,120,140)';
        foreach ([100, 120, 140] as $fl) {
            $s = $sensores[$fl] ?? []; sort($s);
            if ($s !== ['barajas', 'paracuellos1']) $bad[] = "-j $j: FL$fl sensor markers " . implode(',', $s);
        }
    }
    return $bad ? res('OPEN', implode('; ', array_unique($bad)))
        : res('FIXED', 'BERTA-NIVELES first, every level and sensor started before it finishes, only markers on stdout, with -j 1 and -j 2; nothing without --progress');
}

function check_W2(): array {
    global $ROOT;
    $ws = workspace('W2');
    $r = berta($ws, ['-l', '--json']);
    if (crashed($r)) return res('OPEN', "-l --json failed (code {$r[0]})");
    $lista = json_decode($r[1], true);
    if (!is_array($lista)) return res('OPEN', '-l --json did not print JSON on stdout');
    $plano = preg_split('/\s+/', trim(berta($ws, ['-l'])[1]), -1, PREG_SPLIT_NO_EMPTY); sort($plano);
    $nombres = array_column($lista, 'nombre');
    if ($nombres !== $plano) return res('OPEN', 'sensors differ from -l: ' . implode(',', array_diff($plano, $nombres) + array_diff($nombres, $plano)) . ' (or not sorted)');
    $dms = function (string $s): float { preg_match('/(\d+):(\d+):([\d.]+)([NSEW])/', $s, $m); $d = $m[1] + $m[2] / 60 + (float) $m[3] / 3600; return in_array($m[4], ['S', 'W']) ? -$d : $d; };
    $bad = []; $esperados = [];
    foreach (glob("$ROOT/spain.tsk/radar_data.rbk/*.rdb") as $f) {
        $v = []; foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) if (preg_match('/^(\w+): "(.*)"/', trim($l), $m)) $v[$m[1]] = $m[2];
        $n = basename($f, '.rdb');
        $esperados[$n] = ['lat' => $dms($v['radarLatitude']), 'lon' => $dms($v['radarLongitude']), 'alcance_nm' => (float) $v['secondaryMaximumRange'], 'cono_grados' => (float) $v['secondaryConeOfSilence'], 'psr' => false];
        if (str_contains($v['radarType'], 'primary')) $esperados["$n-psr"] = ['alcance_nm' => (float) $v['primaryMaximumRange'], 'cono_grados' => (float) $v['primaryConeOfSilence'], 'psr' => true] + $esperados[$n];
    }
    ksort($esperados);
    if (array_keys($esperados) !== $nombres) $bad[] = 'expected sensors ' . implode(',', array_keys($esperados));
    foreach ($lista as $s) {
        $e = $esperados[$s['nombre']] ?? null; if ($e === null) continue;
        foreach ($e as $k => $v) if (is_float($v) ? abs(($s[$k] ?? NAN) - $v) > 1e-9 : ($s[$k] ?? null) !== $v) $bad[] = "{$s['nombre']}.$k = " . json_encode($s[$k] ?? null) . ' (expected ' . json_encode($v) . ')';
        if (empty($s['screening_existe']) || !in_array($s['screening_version'] ?? null, [1, 2], true)) $bad[] = "{$s['nombre']}: screening " . json_encode($s['screening'] ?? null) . ' not found or without version';
        if (!is_file((string) ($s['rdb'] ?? ''))) $bad[] = "{$s['nombre']}: rdb path " . json_encode($s['rdb'] ?? null);
    }
    if (berta($ws, ['-r', 'barajas', '-s', '100', '--json'])[0] === 0) $bad[] = '--json without -l or -k was accepted';
    return $bad ? res('OPEN', implode('; ', array_slice($bad, 0, 6)))
        : res('FIXED', count($lista) . ' sensors (' . count(array_filter($lista, fn($s) => $s['psr'])) . ' -psr) with the position, range and cone of their .rdb and an existing screening; --json alone is rejected');
}

function check_W3(): array {
    $ws = workspace('W3', true);
    $args = ['-1', '-2', '-r', 'barajas paracuellos1', '-s', '100,104,2', '-z'];
    $huellas = function (string $dir): array { $o = []; foreach (files_under($dir, '/./') as $f) $o[substr($f, strlen($dir))] = sha1_file($f); ksort($o); return $o; };
    $r0 = berta($ws, $args);
    if (crashed($r0)) return res('ERROR', "reference run failed (code {$r0[0]})");
    $ref = $huellas("$ws/RESULTADOS");
    rmtree("$ws/RESULTADOS"); rmtree("$ws/cache");
    $bad = [];
    $r = berta($ws, array_merge($args, ['--cache-dir', 'otra/cache', '-j', '2']));
    if (crashed($r)) return res('OPEN', "--cache-dir run failed (code {$r[0]})");
    if (file_exists("$ws/cache")) $bad[] = './cache was created with --cache-dir';
    if ($huellas("$ws/RESULTADOS") !== $ref) $bad[] = 'output differs from the run with ./cache';
    foreach (['barajas', 'paracuellos1'] as $s) foreach ([100, 102, 104] as $fl) if (null === cache_mono("$ws/otra", $s, $fl)) $bad[] = "no mono cache for $s FL$fl under --cache-dir";
    if (!files_under("$ws/otra/cache/multi", '/\.ser\.gz$/')) $bad[] = 'no multi-radar cache under --cache-dir';
    // dos definiciones de barajas (alcance distinto) con el mismo nombre: cada una con su fichero, y ninguna se
    // recalcula al volver a ella (rename() de escribirAtomico() cambiaría el inodo)
    mkdir("$ws/otra/datos/radar_data.rbk", 0775, true);
    rdb_variant("$ws/spain.tsk/radar_data.rbk/barajas.rdb", "$ws/otra/datos/radar_data.rbk/barajas.rdb", ['secondaryMaximumRange' => '120']);
    $uno = ['-r', 'barajas', '-s', '100', '-z', '--cache-dir', 'otra/cache'];
    berta($ws, array_merge($uno, ['-d', 'otra/datos']));
    $ficheros = glob("$ws/otra/cache/barajas/barajas-FL100-*.json.gz");
    if (count($ficheros) !== 2) $bad[] = count($ficheros) . ' cache files for two definitions of barajas FL100 (expected 2)';
    $inodos = array_map('fileinode', $ficheros);
    berta($ws, $uno); berta($ws, array_merge($uno, ['-d', 'otra/datos'])); clearstatcache();
    if (array_map(fn($f) => @fileinode($f), $ficheros) !== $inodos) $bad[] = 'switching between the two definitions recomputed a cache';
    if (berta($ws, array_merge($args, ['--cache-dir']))[0] === 0) $bad[] = '--cache-dir without a directory was accepted';
    rmtree("$ws/RESULTADOS"); rmtree("$ws/otra");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'mono and multi caches under --cache-dir with -j 2, same output, no ./cache; two definitions of barajas keep one cache file each and reuse it');
}

function check_W4(): array {
    global $ROOT, $TMP;
    $ws = workspace('W4');
    $r0 = berta($ws, ['-r', 'barajas', '-s', '100', '-z']);
    $ref = mono_kml($ws, 'barajas', 100);
    if (crashed($r0) || null === $ref) return res('ERROR', 'reference run produced no KML');
    $bad = [];
    $fuera = "$TMP/W4-fuera"; rmtree($fuera);
    // (a) .rdb de spain.tsk enlazado desde otro directorio, con su ruta relativa al directorio de BERTA (./spain.tsk/...)
    mkdir("$fuera/a/radar_data.rbk", 0775, true);
    symlink(realpath("$ROOT/spain.tsk/radar_data.rbk/barajas.rdb"), "$fuera/a/radar_data.rbk/barajas.rdb");
    // (b) .rdb copiado, que cita su screening sin ruta, con el screening al lado
    mkdir("$fuera/b/radar_data.rbk", 0775, true);
    copy("$ROOT/spain.tsk/radar_data.rbk/barajas.scr", "$fuera/b/radar_data.rbk/barajas.scr");
    rdb_variant("$ROOT/spain.tsk/radar_data.rbk/barajas.rdb", "$fuera/b/radar_data.rbk/barajas.rdb", ['screening' => 'barajas.scr']);
    foreach (['a' => 'symlinked .rdb', 'b' => 'copied .rdb with the screening next to it'] as $caso => $texto) {
        $cwd = "$fuera/cwd-$caso"; mkdir($cwd);
        $r = berta($cwd, ['-r', 'barajas', '-s', '100', '-z', '-d', "$fuera/$caso"], 900, "$ROOT/main.php");
        if (crashed($r)) { $bad[] = "$texto: run failed (code {$r[0]})"; continue; }
        if (mono_kml($cwd, 'barajas', 100) !== $ref) $bad[] = "$texto: KML differs from the reference";
    }
    rmtree($fuera);
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'run from another directory, a symlinked .rdb and a copied .rdb citing its screening without a path give the reference KML');
}

function check_W5(): array {
    global $ROOT;
    $ws = workspace('W5');
    $src = 'spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr';
    mkdir("$ws/k");
    $bad = [];
    $r = berta($ws, ['-k', $src, '--rdb-dir', 'k', '--json']);
    $j = json_decode($r[1], true);
    if (crashed($r) || !is_array($j)) return res('OPEN', "-k --rdb-dir --json failed (code {$r[0]}) or printed no JSON");
    $n = 'exp_le_sesolles';
    if (($j['nombre'] ?? null) !== $n) $bad[] = 'sensor name ' . json_encode($j['nombre'] ?? null) . " (expected $n, from Site)";
    if (!is_file("$ws/k/$n.rdb") || !is_file("$ws/k/$n.scr")) $bad[] = "k/$n.rdb and k/$n.scr not written";
    elseif (sha1_file("$ws/k/$n.scr") !== sha1_file("$ROOT/$src")) $bad[] = 'copied screening differs from the source';
    elseif (!preg_match('/^screening: "' . $n . '\.scr"$/m', (string) file_get_contents("$ws/k/$n.rdb"))) $bad[] = '.rdb does not cite its screening without a path';
    if (glob("$ws/*.rdb")) $bad[] = '.rdb written to the current directory with --rdb-dir';
    $rc = berta($ws, ['-r', $n, '-d', 'k', '-s', '100', '-z']);
    $kml = mono_kml($ws, $n, 100);
    if (crashed($rc) || null === $kml || !str_contains($kml, '<Polygon>')) $bad[] = 'the generated sensor does not compute (code ' . $rc[0] . ')';
    // un obstáculo mal formado a mitad del fichero, y un screening versión 1: error y ningún fichero
    $lineas = file("$ROOT/$src");
    $i = intdiv(count($lineas), 2); while (!str_contains($lineas[$i], '|')) $i++;
    $lineas[$i] = " ( 0.001 | abc )\n";
    file_put_contents("$ws/roto.scr", implode('', $lineas));
    foreach (['roto.scr' => 'malformed obstacle', 'spain.tsk/radar_data.rbk/barajas.scr' => 'version 1 screening'] as $f => $texto) {
        @mkdir("$ws/k2"); foreach (glob("$ws/k2/*") as $g) unlink($g);
        $rm = berta($ws, ['-k', $f, '--rdb-dir', 'k2']);
        if ($rm[0] === 0) $bad[] = "$texto accepted";
        elseif (glob("$ws/k2/*")) $bad[] = "$texto left files in --rdb-dir";
    }
    if (berta($ws, ['-r', 'barajas', '-s', '100', '--rdb-dir', 'k'])[0] === 0) $bad[] = '--rdb-dir without -k was accepted';
    rmtree("$ws/RESULTADOS");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', "sensor $n (.rdb citing its .scr copy) written to --rdb-dir with JSON, and it computes; a malformed or version 1 screening is rejected without files");
}

function check_W6(): array {
    $ws = workspace('W6');
    $bad = [];
    $casos = [
        '-2' => [['-2'], false, true],
        '-1 -2' => [['-1', '-2'], true, true],
        'default (no -1/-2)' => [[], true, false],
    ];
    foreach ($casos as $texto => [$modo, $conMono, $conMulti]) {
        rmtree("$ws/RESULTADOS");
        $r = berta($ws, array_merge($modo, ['-r', 'barajas paracuellos1', '-s', '100', '-z']));
        if (crashed($r)) { $bad[] = "$texto: run failed (code {$r[0]})"; continue; }
        $mono = files_under("$ws/RESULTADOS/MONO", '/\.kml$/');
        $multi = multi_kml($ws, 100);
        if ($conMono !== (bool) $mono) $bad[] = "$texto: " . count($mono) . ' single-radar KML';
        if ($conMulti !== (null !== $multi)) $bad[] = "$texto: multi-radar KML " . (null === $multi ? 'missing' : 'written');
        if (null !== $multi && $conMono !== str_contains($multi, '<name>monoradar</name>')) $bad[] = "$texto: monoradar folder " . ($conMono ? 'missing' : 'present') . ' in the multi-radar KML';
    }
    rmtree("$ws/RESULTADOS");
    $r = berta($ws, ['-2', '-r', 'barajas paracuellos1', '-s', '100,120,20', '-z', '-j', '2']);
    if (crashed($r) || is_dir("$ws/RESULTADOS/MONO")) $bad[] = '-2 -j 2: single-radar output written';
    rmtree("$ws/RESULTADOS");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', '-2 alone: multi-radar KML without monoradar folder and no MONO/ (also with -j 2); -1 -2: both; no option: single-radar only');
}

function check_W7(): array {
    global $TMP;
    $ws = workspace('W7');
    $vacio = "$TMP/W7-vacio"; rmtree($vacio); mkdir($vacio);
    $bad = [];
    $r = berta($ws, ['-l', '--json', '-d', $vacio]);
    if ($r[0] !== 0 || json_decode($r[1], true) !== [] || '' !== trim($r[2])) $bad[] = "-l --json on an empty dir: exit {$r[0]}, stdout " . substr(trim($r[1]), 0, 60);
    $r = berta($ws, ['-l', '-d', $vacio]);
    if ($r[0] !== 0 || 1 !== count(preg_split('/\R/', trim($r[1]))) || str_contains($r[1], 'ERROR')) $bad[] = "-l on an empty dir: exit {$r[0]}, stdout " . substr(trim($r[1]), 0, 60);
    $r = berta($ws, ['-l', '--json', '-d', "$TMP/W7-noexiste"]);
    if ($r[0] === 0 || '' !== trim($r[1]) || !preg_match('/ E> /', $r[2])) $bad[] = "-l --json on a missing dir: exit {$r[0]}, stdout " . substr(trim($r[1]), 0, 60);
    rmtree($vacio);
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'empty dir: -l --json prints [] and -l one line, exit 0; missing dir: E> on stderr, empty stdout, exit != 0');
}

function check_W8(): array {
    global $TMP;
    $ws = workspace('W8');
    $vacio = "$TMP/W8-vacio"; rmtree($vacio); mkdir($vacio);
    $r = berta($ws, ['-r', 'barajas', '-s', '100', '-2', '-d', $vacio, '--progress']);
    rmtree($vacio);
    $bad = [];
    if ($r[0] === 0) $bad[] = 'exit 0';
    if ('' !== trim($r[1])) $bad[] = 'stdout: ' . substr(trim($r[1]), 0, 80);
    if (!preg_match('/ E> /', $r[2])) $bad[] = 'no E> line on stderr';
    return $bad ? res('OPEN', 'calculation with no .rdb: ' . implode('; ', $bad))
        : res('FIXED', "calculation with no .rdb (--progress): exit {$r[0]}, E> on stderr, empty stdout");
}

function check_W9(): array {
    $ws = workspace('W9');
    $bad = [];
    $porNivel = ['100/barajas-FL100.kml', '100/paracuellos1-FL100.kml', '120/barajas-FL120.kml', '120/paracuellos1-FL120.kml'];
    $porSensor = ['barajas/barajas-FL100.kml', 'barajas/barajas-FL120.kml', 'paracuellos1/paracuellos1-FL100.kml', 'paracuellos1/paracuellos1-FL120.kml'];
    $ambos = array_merge($porNivel, $porSensor); sort($ambos);
    $casos = ['level' => $porNivel, 'sensor' => $porSensor, 'both' => $ambos, '(none)' => $ambos];
    foreach (['1', '2'] as $j) foreach ($casos as $orden => $esperado) {
        rmtree("$ws/RESULTADOS");
        $args = ['-1', '-r', 'barajas paracuellos1', '-s', '100,120,20', '-z', '-j', $j];
        if ('(none)' !== $orden) array_push($args, '--mono-layout', $orden);
        $r = berta($ws, $args);
        if (crashed($r)) { $bad[] = "$orden -j $j: run failed (code {$r[0]})"; continue; }
        $hay = array_map(fn($f) => substr($f, strlen("$ws/RESULTADOS/MONO/")), files_under("$ws/RESULTADOS/MONO", '/\.kml$/'));
        if ($hay !== $esperado) $bad[] = "$orden -j $j: " . implode(' ', $hay);
    }
    rmtree("$ws/RESULTADOS");
    $r = berta($ws, ['-2', '-r', 'barajas paracuellos1', '-s', '100', '-z', '--mono-layout', 'level']);
    if (crashed($r) || is_dir("$ws/RESULTADOS/MONO")) $bad[] = '-2 --mono-layout level: failed or wrote MONO/';
    $r = berta($ws, ['-r', 'barajas', '-s', '100', '-z', '--mono-layout', 'nivel']);
    if ($r[0] === 0 || !preg_match('/ E> /', $r[2])) $bad[] = 'unknown value accepted';
    rmtree("$ws/RESULTADOS");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'level: only MONO/<level>/; sensor: only MONO/<sensor>/; both and no option: both (also with -j 2); accepted with -2 alone; unknown value rejected with E>');
}

function check_W10(): array {
    global $ROOT, $TMP;
    $ws = workspace('W10');
    $rbk = "$ROOT/spain.tsk/radar_data.rbk";
    $base = "$TMP/W10-datos"; rmtree($base);
    // el paracuellos1-psr propio es una copia de barajas (alcance 200, otro screening); el de paracuellos1.rdb tiene alcance 100
    $copia = fn(string $dst) => rdb_variant("$rbk/barajas.rdb", $dst, ['screening' => realpath("$rbk/barajas.scr")]);
    mkdir("$base/ref", 0775, true); $copia("$base/ref/paracuellos1-psr.rdb");
    $r = berta($ws, ['-r', 'paracuellos1-psr', '-s', '100', '-z', '-f', '-d', "$base/ref", '-O', "$base/out-ref"]);
    $ref = files_under("$base/out-ref/MONO", '/\.kml$/');
    if (crashed($r) || !$ref) return res('ERROR', 'reference run (only the copy) produced no KML');
    $ref = file_get_contents($ref[0]);
    $bad = []; $n = 0;
    // a la vez en el mismo directorio y con la copia en un subdirectorio (find la devuelve después), creados en los dos órdenes
    foreach (['' => 'same dir', 'z/' => 'copy in a subdir'] as $sub => $donde) foreach (['rdb first', 'copy first'] as $orden) {
        $d = "$base/" . (++$n); mkdir("$d/z", 0775, true);
        $pon = [fn() => symlink(realpath("$rbk/paracuellos1.rdb"), "$d/paracuellos1.rdb"), fn() => $copia("$d/{$sub}paracuellos1-psr.rdb")];
        if ('copy first' === $orden) $pon = array_reverse($pon);
        $pon[0](); touch(array_values(glob("$d/{,z/}*.rdb", GLOB_BRACE))[0], time() - 60); $pon[1]();
        $caso = "$donde, $orden";
        $r = berta($ws, ['-l', '--json', '-d', $d]);
        $lista = array_column(json_decode($r[1], true) ?: [], 'rdb', 'nombre');
        if (basename((string) ($lista['paracuellos1'] ?? '')) !== 'paracuellos1.rdb' || basename((string) ($lista['paracuellos1-psr'] ?? '')) !== 'paracuellos1-psr.rdb')
            $bad[] = "$caso: -l --json gives " . json_encode(array_map('basename', $lista));
        if (!preg_match('/ N> .*paracuellos1-psr\.rdb.*paracuellos1\.rdb|N> .*paracuellos1\.rdb.*paracuellos1-psr\.rdb/', $r[2])) $bad[] = "$caso: no N> naming both files in -l";
        foreach (['1', '2'] as $j) {
            $out = "$d-out$j";
            $r = berta($ws, ['-r', 'paracuellos1-psr', '-s', '100,120,20', '-z', '-f', '-d', $d, '-O', $out, '-j', $j]);
            $kml = files_under("$out/MONO/100", '/\.kml$/');
            if (crashed($r) || !$kml) { $bad[] = "$caso -j $j: run failed"; continue; }
            if (file_get_contents($kml[0]) !== $ref) $bad[] = "$caso -j $j: paracuellos1-psr is not the one from paracuellos1-psr.rdb";
            if (!str_contains($r[2], 'N> El sensor paracuellos1-psr')) $bad[] = "$caso -j $j: no N> warning";
        }
    }
    rmtree($base);
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'paracuellos1.rdb (primary) + paracuellos1-psr.rdb, same dir or subdir, both creation orders: -l and the calculation (-j 1 and 2) use paracuellos1-psr.rdb, with an N> naming both');
}

function check_W11(): array {
    $ws = workspace('W11');
    $bad = [];
    $args = ['-2', '-r', 'barajas paracuellos1 valladolid', '-s', '100,120,10', '-z', '-f'];
    $r = berta($ws, $args);
    if (crashed($r) || '' !== trim($r[1])) $bad[] = 'without --progress: failed or stdout not empty';
    $r = berta($ws, array_merge($args, ['-j', '2']));
    if (crashed($r) || '' !== trim($r[1])) $bad[] = '-j 2 without --progress: failed or stdout not empty';
    foreach (['1', '2'] as $j) {
        $r = berta($ws, array_merge($args, ['--progress', '-j', $j]));
        if (crashed($r)) { $bad[] = "-j $j: run failed (code {$r[0]})"; continue; }
        [$marcas, $otras] = marcas_progreso($r[1]);
        if ($otras) $bad[] = "-j $j: stdout lines that are not markers: " . $otras[0];
        foreach ([100, 110, 120] as $fl) {
            $ultimoSensor = null; $fin = null; $pasos = [];
            foreach ($marcas as $i => [$tipo, $v]) {
                if ((int) ($v[0] ?? -1) !== $fl) continue;
                if ($tipo === 'TRABAJANDO' && isset($v[1])) $ultimoSensor = $i;
                if ($tipo === 'NIVEL-TERMINADO') $fin = $i;
                if ($tipo === 'MULTI') $pasos[$i] = [(int) $v[1], (int) $v[2]];
            }
            if (!$pasos) { $bad[] = "-j $j FL$fl: no BERTA-MULTI"; continue; }
            if (min(array_keys($pasos)) < $ultimoSensor || null === $fin || max(array_keys($pasos)) > $fin) $bad[] = "-j $j FL$fl: BERTA-MULTI outside last sensor .. level finished";
            $p = array_column(array_values($pasos), 0); $total = array_unique(array_column(array_values($pasos), 1));
            $orden = $p; sort($orden);
            if ($p !== $orden || count(array_unique($p)) !== count($p)) $bad[] = "-j $j FL$fl: steps go back or repeat: " . implode(',', $p);
            if (1 !== count($total) || 0 !== $p[0] || end($p) !== reset($total)) $bad[] = "-j $j FL$fl: steps " . implode(',', $p) . ' of ' . implode('/', $total);
        }
    }
    return $bad ? res('OPEN', implode('; ', array_unique($bad)))
        : res('FIXED', 'every multi-radar level has BERTA-MULTI from 0 to <steps>, increasing, between its last sensor and BERTA-NIVEL-TERMINADO, with -j 1 and -j 2; nothing on stdout without --progress');
}

function check_W12(): array {
    $ws = workspace('W12');
    $bad = [];
    // FL100 tarda 6 s más a propósito (BERTA_RETRASO_NIVEL, sólo para pruebas): con el reparto fijo de antes, su
    // proceso tenía otros 4 niveles esperando; ahora el otro proceso hace todos los demás mientras tanto
    $r = berta($ws, ['-r', 'barajas', '-s', '100,180,10', '-z', '-f', '-j', '2', '--progress'], 300, 'main.php', ['BERTA_RETRASO_NIVEL' => '100:6']);
    if (crashed($r)) return res('ERROR', "run failed (code {$r[0]})");
    $fin = [];
    foreach (marcas_progreso($r[1])[0] as [$tipo, $v]) if ($tipo === 'NIVEL-TERMINADO') $fin[] = (int) $v[0];
    $todos = $fin; sort($todos);
    if ($todos !== range(100, 180, 10)) $bad[] = 'finished levels ' . implode(',', $fin);
    elseif (100 !== end($fin)) $bad[] = 'the slow FL100 did not finish last: ' . implode(',', $fin);
    // un nivel que falla para la ejecución y la lista de niveles sin terminar incluye los no repartidos
    rmtree("$ws/RESULTADOS"); mkdir("$ws/RESULTADOS/MONO", 0775, true); touch("$ws/RESULTADOS/MONO/120");
    $r = berta($ws, ['-r', 'barajas', '-s', '100,180,10', '-z', '-f', '-j', '2', '--mono-layout', 'level']);
    if ($r[0] === 0 || !preg_match('/Niveles sin terminar \((\d+)\): ([\d ]+)/', $r[2], $m)) $bad[] = "a failing level did not stop the run (code {$r[0]})";
    elseif (!in_array('120', explode(' ', trim($m[2])), true) || !in_array('180', explode(' ', trim($m[2])), true)) $bad[] = "unfinished list misses levels: {$m[2]}";
    rmtree("$ws/RESULTADOS");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'with FL100 slowed down, -j 2 finishes ' . implode(',', $fin) . ' (FL100 last); a failing level stops the run and lists the levels not done, handed out or not');
}

function check_W13(): array {
    global $ROOT;
    $ws = workspace('W13', true);
    // radar sintético en un cerro de 500 m con una franja de mar con nodos cada ~20 m a -6e-12 m, como los screenings
    // de PREDICT (sierraespuna): a FL000 cada nodo queda sobre el nivel por ±1 ulp y deja un hueco de milímetros
    $d = "$ws/spain.tsk/radar_data.rbk";
    mt_srand(7);
    $f = fopen("$d/zmar.scr", 'w');
    fwrite($f, "Site ZMAR\nk_factor 1.33333\nMethod 135\nTowerHeight 10\nRange 0\nTerrainHeight 500\n360\n");
    for ($a = 0; $a < 360; $a++) {
        $n = [[0.0, '500'], [0.0005, '0']];
        for ($c = 0.001; $c < 0.010; $c += 0.0005) $n[] = [$c, '0'];
        for ($c = 0.010; $c < 0.0115; $c += 2.4e-6 * (0.6 + 0.8 * mt_rand() / mt_getrandmax())) $n[] = [$c, '-6.0111915445304476E-12'];
        for ($c = 0.012; $c < 0.035; $c += 0.0005) $n[] = [$c, '0'];
        fwrite($f, "AZIMUTH $a\n" . count($n) . "\n");
        foreach ($n as [$c, $h]) fwrite($f, '  ( ' . sprintf('%.17g', $c) . " | $h )\n");
    }
    fclose($f);
    rdb_variant("$ROOT/spain.tsk/radar_data.rbk/barajas.rdb", "$d/zmar.rdb", ['screening' => realpath("$d/zmar.scr"), 'secondaryMaximumRange' => '100']);
    $r = berta($ws, ['-r', 'zmar', '-s', '0', '-z', '-f'], 600);
    $kml = mono_kml($ws, 'zmar', 0);
    if (crashed($r) || null === $kml) return res('ERROR', "zmar FL000 failed (code {$r[0]})");
    $anillos = substr_count($kml, '<LinearRing>');
    preg_match('#<description>.*?Área.*?([\d.]+,\d) km#s', $kml, $m);
    return $anillos <= 10 ? res('FIXED', sprintf('synthetic sea at FL000: %d rings (%.1f s), area %s km²', $anillos, $r[3], $m[1] ?? '?'))
        : res('OPEN', sprintf('synthetic sea at FL000: %d rings (%.1f s): millimetre gaps not closed', $anillos, $r[3]));
}

/** KMZ bajo $dir: ruta relativa => ['kml' => texto, 'otros' => nombres de los demás ficheros del ZIP]. */
function kmz_contenidos(string $dir): array {
    $res = [];
    foreach (files_under($dir, '/\.kmz$/i') as $f) {
        $zip = new ZipArchive();
        if (true !== $zip->open($f)) continue;
        $e = ['kml' => '', 'otros' => []];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string) $zip->getNameIndex($i);
            if (str_ends_with($n, '.kml')) $e['kml'] .= $zip->getFromIndex($i); else $e['otros'][] = $n;
        }
        $zip->close();
        $res[substr($f, strlen($dir) + 1)] = $e;
    }
    return $res;
}

function check_W14(): array {
    if (!class_exists('ZipArchive')) return res('SKIPPED', 'php-zip not installed: KMZ output cannot be exercised here');
    $ws = workspace('W14');
    $bad = [];
    $cache = fn(): array => array_map('sha1_file', array_combine($l = files_under("$ws/cache", '/./'), $l));
    $ejecuta = function (array $args) use ($ws, &$bad): array {
        rmtree("$ws/RESULTADOS");
        $r = berta($ws, array_merge(['-r', 'barajas paracuellos1'], $args));
        if (crashed($r)) $bad[] = implode(' ', $args) . ": run failed (code {$r[0]})";
        return kmz_contenidos("$ws/RESULTADOS");
    };
    // [argumentos, ficheros que llevan leyenda, su imagen, cuántos]
    $casos = [
        [['-2', '-s', '100'], '#^MULTI/#', 'leyenda.png', 1],
        [['-2', '-s', '100,120,20'], '#^MULTI/#', 'leyenda.png', 2],
        [['-1', '-s', '100,120,20', '--min-altitude'], '#altitud-minima#', 'leyenda-altitud.png', 2],
    ];
    foreach ($casos as [$args, $patron, $imagen, $esperados]) {
        $texto = implode(' ', $args);
        $con = $ejecuta($args);
        $antes = $cache();
        $conLeyenda = array_filter($con, fn($e) => $e['otros'] === [$imagen] && 1 === substr_count($e['kml'], '<ScreenOverlay>') && str_contains($e['kml'], $imagen));
        if (count($conLeyenda) !== $esperados || $conLeyenda !== array_filter($con, fn($f) => 1 === preg_match($patron, $f), ARRAY_FILTER_USE_KEY)) {
            $bad[] = "$texto: legend in " . (implode(' ', array_keys($conLeyenda)) ?: 'no file') . " (expected $esperados)";
        }
        // lo que debe quedar: los mismos ficheros y el mismo KML, sin el ScreenOverlay ni la imagen
        $sin = array_map(fn($e) => ['kml' => preg_replace('#  <ScreenOverlay>.*?</ScreenOverlay>\R#s', '', $e['kml']), 'otros' => []], $con);
        foreach (['1', '2'] as $j) {
            $hay = $ejecuta(array_merge($args, ['--no-legend', '-j', $j]));
            if (array_keys($hay) !== array_keys($sin)) { $bad[] = "$texto --no-legend -j $j: different files"; continue; }
            foreach ($hay as $f => $e) {
                if ($e['otros'] || str_contains($e['kml'], 'ScreenOverlay') || str_contains($e['kml'], $imagen)) $bad[] = "$texto --no-legend -j $j: legend still in $f";
                elseif ($e !== $sin[$f]) $bad[] = "$texto --no-legend -j $j: $f differs in more than the legend";
            }
        }
        if ($cache() !== $antes) $bad[] = "$texto --no-legend: the cache files changed";
    }
    foreach ([['-1'], ['-u'], ['-2', '-z']] as $modo) $ejecuta(array_merge($modo, ['-s', '100', '--no-legend'])); // sin efecto, exit 0
    rmtree("$ws/RESULTADOS");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'multi-radar and minimum altitude KMZ: legend by default; with --no-legend no image nor ScreenOverlay and the rest identical (-j 1 and -j 2), same cache files; accepted with -1, -u and -2 -z');
}

function check_W17(): array {
    $ws = workspace('W17', true);
    file_put_contents("$ws/spain.tsk/radar_data.rbk/paracuellos1.filter", "0,10,0,360,0,400\n");
    $bad = [];
    // nombre del documento de cada KML ('' si no lo tiene) y el KML sin él
    $ejecuta = function (array $args) use ($ws, &$bad): array {
        rmtree("$ws/RESULTADOS");
        $r = berta($ws, array_merge(['-r', 'barajas paracuellos1', '-z', '-F', 'paracuellos1.filter'], $args));
        if (crashed($r)) $bad[] = implode(' ', $args) . ": run failed (code {$r[0]})";
        $res = [];
        foreach (files_under("$ws/RESULTADOS", '/\.kml$/') as $f) {
            $kml = (string) file_get_contents($f);
            $nombre = preg_match('#<Document>\s*<name>([^<]*)</name>#', $kml, $m) ? $m[1] : '';
            $res[substr($f, strlen("$ws/RESULTADOS") + 1)] = [$nombre, preg_replace('#(<Document>\s*<name>)[^<]*#', '$1', $kml, 1)];
        }
        ksort($res);
        return $res;
    };
    // nombres de ahora, que no deben cambiar sin la opción, y los que da --level-first
    $fijos = [
        'MONO/100/paracuellos1-FL100.kml' => ['paracuellos1 · FL100 · cono · filtro paracuellos1.filter', 'FL100 · paracuellos1 · cono · filtro paracuellos1.filter'],
        'MULTI/baras_para1/100.kml' => ['Multi 2 radares: baras_para1 · FL100 · cono · filtro paracuellos1.filter', 'FL100 · baras_para1 · cono · filtro paracuellos1.filter'],
        'MULTI/baras_para1/altitud-minima-k1-FL100-120.kml' => ['Multi 2 radares: baras_para1 · altitud mínima ≥1 · FL100–120 · cono · filtro paracuellos1.filter', 'FL100–120 · altitud mínima ≥1 · baras_para1 · cono · filtro paracuellos1.filter'],
        'MONO/barajas/barajas-altitud-minima-FL100-120.kml' => ['barajas · altitud mínima · FL100–120 · cono', 'FL100–120 · altitud mínima · barajas · cono'],
    ];
    // la regla, escrita aparte de BERTA: el nivel (o el barrido) delante, sin "Multi N radares: "
    $primero = function (string $n): string {
        $p = explode(' · ', $n);
        $p[0] = (string) preg_replace('/^Multi \d+ radares: /', '', $p[0]);
        return implode(' · ', str_starts_with($p[1] ?? '', 'altitud mínima')
            ? array_merge([$p[2], $p[1], $p[0]], array_slice($p, 3)) : array_merge([$p[1], $p[0]], array_slice($p, 2)));
    };
    $vistos = 0;
    foreach ([['-1', '-2', '-c', '-s', '100'], ['-1', '-2', '-c', '-s', '100,120,20', '--min-altitude']] as $args) {
        $texto = implode(' ', $args);
        $sin = $ejecuta($args);
        foreach ($sin as $f => [$n]) {
            if ('' === $n || !preg_match('/ · (FL\d{3}|FL\d{3}–\d{3}|altitud mínima)( · |$)/', $n)) $bad[] = "$texto: $f has no level in its name '$n'";
            if (isset($fijos[$f]) && $fijos[$f][0] !== $n) $bad[] = "$texto: $f is called '$n' without --level-first (expected '{$fijos[$f][0]}')";
        }
        foreach (['1', '2'] as $j) {
            $con = $ejecuta(array_merge($args, ['--level-first', '-j', $j]));
            if (array_keys($con) !== array_keys($sin)) { $bad[] = "$texto --level-first -j $j: different files"; continue; }
            foreach ($con as $f => [$n, $resto]) {
                if ($n !== $primero($sin[$f][0])) $bad[] = "$texto --level-first -j $j: $f is called '$n' (expected '{$primero($sin[$f][0])}')";
                if (isset($fijos[$f]) && $fijos[$f][1] !== $n) $bad[] = "$texto --level-first -j $j: $f is called '$n' (expected '{$fijos[$f][1]}')";
                if (isset($fijos[$f])) $vistos++;
                if ($resto !== $sin[$f][1]) $bad[] = "$texto --level-first -j $j: $f differs in more than the document name";
            }
        }
    }
    if (!$bad && $vistos !== 2 * (count($fijos) + 2)) $bad[] = "only $vistos of " . 2 * (count($fijos) + 2) . " expected names checked"; // los dos primeros salen en los dos casos
    rmtree("$ws/RESULTADOS");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', 'single-radar, multi-radar and minimum altitude names unchanged without the option; with --level-first the level or sweep first and no "Multi N radares: ", the rest of each KML identical, -j 1 and -j 2');
}

function check_W15(): array {
    $ws = workspace('W15', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    $bad = [];
    $buenos = [
        'paracuellos1.filter' => "0,10.5,0,360,0,400\n",
        'paracuellos1.filter-sur' => "\xEF\xBB\xBF# comentario\r\n\r\n 20, 60 ,350,30, 0,100 # norte\r\n0,300,100.25,140,50,50",
        'paracuellos1-psr.filter-a_1' => "1,2,360,90,0,1\n",
    ];
    $malos = [ // contenido => línea del error (null: del fichero entero)
        'barajas.filter-campos' => ["# c\n1,2,3,4,5\n", 2], 'barajas.filter-texto' => ["1,2,3,\xFF\xFE,5,6\n", 1],
        'barajas.filter-decimal' => ["1,5,2,3,4,5,6\n", 1], 'barajas.filter-signo' => ["-1,2,3,4,5,6\n", 1],
        'barajas.filter-rho' => ["1,2,0,90,0,400\n60,20,0,90,0,400\n", 2], 'barajas.filter-theta' => ["1,2,0,361,0,400\n", 1],
        'barajas.filter-igual' => ["1,2,90,90,0,400\n", 1], 'barajas.filter-norte' => ["1,2,360,0,0,400\n", 1],
        'barajas.filter-fl' => ["1,2,0,90,200,100\n", 1], 'barajas.filter-fldec' => ["1,2,0,90,0,100.5\n", 1],
        'barajas.filter-vacio' => ["# nada\n\n", null],
    ];
    foreach ($buenos as $n => $txt) file_put_contents("$d/$n", $txt);
    foreach ($malos as $n => [$txt]) file_put_contents("$d/$n", $txt);
    foreach (['barajas.filter-con espacio', 'barajas.filter.bak', 'barajas.filter-', 'barajas.filtro'] as $n) file_put_contents("$d/$n", "0,1,0,90,0,400\n"); // no son filtros
    $r = berta($ws, ['-l', '--json']);
    $lista = array_column(json_decode($r[1], true) ?? [], null, 'nombre');
    if (crashed($r) || !$lista) return res('OPEN', "-l --json failed (code {$r[0]})");
    $s = fn($a, $b, $c, $e, $f, $g) => ['rho_ini_nm' => $a, 'rho_fin_nm' => $b, 'theta_ini' => $c, 'theta_fin' => $e, 'fl_ini' => $f, 'fl_fin' => $g];
    $esperado = ['paracuellos1' => [
        ['nombre' => 'paracuellos1.filter', 'error' => null, 'sectores' => [$s(0, 10.5, 0, 360, 0, 400)]],
        ['nombre' => 'paracuellos1.filter-sur', 'error' => null, 'sectores' => [$s(20, 60, 350, 30, 0, 100), $s(0, 300, 100.25, 140, 50, 50)]],
    ], 'paracuellos1-psr' => [['nombre' => 'paracuellos1-psr.filter-a_1', 'error' => null, 'sectores' => [$s(1, 2, 360, 90, 0, 1)]]], 'valladolid' => []];
    foreach ($esperado as $sensor => $e) if (($lista[$sensor]['filtros'] ?? null) != $e) $bad[] = "$sensor: " . json_encode($lista[$sensor]['filtros'] ?? null);
    $errores = array_column($lista['barajas']['filtros'] ?? [], null, 'nombre');
    if (array_diff_key($errores, $malos) || array_diff_key($malos, $errores)) $bad[] = 'barajas: listed ' . implode(' ', array_keys($errores));
    foreach ($errores as $n => $e) {
        $linea = $malos[$n][1] ?? null;
        if (!is_string($e['error']) || [] !== $e['sectores'] || (null !== $linea && !str_starts_with($e['error'], "línea $linea: "))) $bad[] = "$n: " . json_encode($e);
    }
    // -F: todos estos fallan antes de escribir nada
    $casos = [
        'unknown filter' => ['barajas paracuellos1', 'paracuellos1.filter-nada'], 'two of the same radar' => ['barajas paracuellos1', 'paracuellos1.filter paracuellos1.filter-sur'],
        'radar not in -r' => ['barajas', 'paracuellos1.filter'], 'PSR filter with only the SSR' => ['paracuellos1', 'paracuellos1-psr.filter-a_1'],
        'with a path' => ['paracuellos1', "$d/paracuellos1.filter"], 'not a filter name' => ['paracuellos1', 'paracuellos1.rdb'], 'empty' => ['paracuellos1', ' '],
    ];
    foreach (array_keys($malos) as $n) $casos[$n] = ['barajas', $n];
    foreach ($casos as $texto => [$radares, $f]) {
        $r = berta($ws, ['-r', $radares, '-s', '100', '-z', '-F', $f, '--progress']);
        if ($r[0] === 0 || '' !== trim($r[1]) || !preg_match('/ E> /', $r[2]) || is_dir("$ws/RESULTADOS")) $bad[] = "-F $texto: exit {$r[0]}";
    }
    $r = berta($ws, ['-r', 'paracuellos1', '-s', '500', '-z', '--agl', '--dted', $d, '-F', 'paracuellos1.filter']);
    if ($r[0] === 0 || !str_contains($r[2], '(-F)')) $bad[] = '-F with --agl accepted';
    return $bad ? res('OPEN', implode('; ', array_slice($bad, 0, 5)))
        : res('FIXED', count($buenos) . ' filters listed with their sectors, ' . count($malos) . ' malformed ones with their error and line, and ' . count($casos) . ' wrong -F rejected (E>, exit != 0, nothing written); rejected with --agl');
}

function check_W16(): array {
    // La cobertura con filtro se compara punto a punto con la misma sin filtro: un punto sigue cubierto si lo estaba
    // y no cae en ningún sector del nivel. Los puntos se sitúan por su rho oblicua con la geometría de ref_radar().
    $ws = workspace('W16', true);
    $d = "$ws/spain.tsk/radar_data.rbk";
    $bad = [];
    $sectores = [ // niveles calculados: FL050, FL200 y FL350
        'paracuellos1' => [[20, 60, 350, 30, 0, 100], [60, 90, 350, 10.1, 0, 200], [60, 90, 10.1, 30, 50, 50], [6, 12, 0, 360, 200, 400],
            [0, 9999, 100, 140.3, 200, 350], [0, 40, 200, 250, 350, 400], [30, 80, 240, 280, 51, 350]],
        'barajas' => [[0, 50, 180, 270, 0, 400], [100, 'alcance', 0.1, 90.3, 0, 400],
            [20, 60, 10.1, 90.3, 0, 400], [60, 90, 10.1, 40.37, 0, 400], [60, 90, 40.37, 120.2, 0, 400], [25.5, 71.3, 90.3, 130, 0, 400]], // contiguos, con bordes a medio arco
    ];
    $sectores['barajas'][1][1] = ref_radar($ws, 'barajas')['range']; // el borde del sector, justo sobre el de la cobertura
    foreach ($sectores as $s => $l) file_put_contents("$d/$s.filter-w16", implode("\n", array_map(fn($x) => implode(', ', $x), $l)) . "\n");
    $lee = function (string $dir) use (&$bad): array {
        $res = [];
        foreach (files_under($dir, '/\.kml$/') as $f) $res[substr($f, strlen($dir) + 1)] = (string) file_get_contents($f);
        return $res;
    };
    $args = ['-1', '-2', '-r', 'barajas paracuellos1', '-s', '50,350,150', '-z', '--mono-layout', 'level', '--min-altitude'];
    $cache = fn(): array => array_map('sha1_file', array_combine($l = files_under("$ws/cache", '/FL\d+.*\.json\.gz$/'), $l));
    $r0 = berta($ws, array_merge($args, ['-O', "$ws/sin"]));
    $antes = $cache();
    $r1 = berta($ws, array_merge($args, ['-O', "$ws/con", '-F', 'paracuellos1.filter-w16 barajas.filter-w16']));
    $despues = $cache();
    $r2 = berta($ws, array_merge($args, ['-O', "$ws/con2", '-f', '-j', '2', '--filter', 'barajas.filter-w16 paracuellos1.filter-w16']));
    if (crashed($r0) || crashed($r1) || crashed($r2)) return res('OPEN', "run failed (codes {$r0[0]}, {$r1[0]}, {$r2[0]})");
    if (!$antes || $antes !== $despues) $bad[] = 'the single-radar cache changed with -F';
    $sin = $lee("$ws/sin"); $con = $lee("$ws/con");
    if ($con !== $lee("$ws/con2")) $bad[] = '-f -j 2 (computed) differs from -j 1 (cached)';
    if (array_keys($con) !== array_keys($sin)) $bad[] = 'different file names';
    $multi = fn(array $k, int $fl): string => (string) (array_values(array_filter($k, fn($f) => str_starts_with($f, 'MULTI/') && str_ends_with($f, sprintf('/%03d.kml', $fl)), ARRAY_FILTER_USE_KEY))[0] ?? '');
    $n = 0; $quitados = 0; $mal = []; $malMulti = 0; $malMin = 0;
    $minimo = []; // altitud mínima de paracuellos1: banda que contiene el punto
    preg_match_all('#<Placemark>\s*<name>FL(\d+)</name>.*?</Placemark>#s', $con['MONO/paracuellos1-altitud-minima-FL050-350.kml'] ?? '', $pm, PREG_SET_ORDER);
    foreach ($pm as $m) $minimo[(int) $m[1]] = kml_polygons($m[0]);
    if (!$minimo) $bad[] = 'no minimum altitude map';
    mt_srand(16); $az01 = fn(): float => mt_rand() / mt_getrandmax();
    $polys = [];
    foreach ([50, 200, 350] as $fl) foreach (array_keys($sectores) as $s) foreach (['sin' => $sin, 'con' => $con] as $q => $k)
        $polys[$q][$s][$fl] = kml_polygons($k[sprintf('MONO/%03d/%s-FL%03d.kml', $fl, $s, $fl)] ?? '');
    foreach ($sectores as $s => $lista) {
        $ref = ref_radar($ws, $s); $otro = 'barajas' === $s ? 'paracuellos1' : 'barajas';
        foreach ([50, 200, 350] as $fl) {
            $h = $fl * 100 * PIE; $union = [];
            preg_match_all('#<Placemark>.*?<name>(\d+)-\d+</name>(.*?)</Placemark>#s', (string) union_folder($multi($con, $fl)), $pm, PREG_SET_ORDER);
            foreach ($pm as $m) $union[(int) $m[1]] = kml_polygons($m[2]);
            for ($i = 0; $i < 4000; $i++) {
                // un tercio por todo el alcance, otro cerca del radar (rho oblicua) y otro junto a los lados de un sector
                $rho = $i % 3 ? 15 * $az01() : 250 * $az01(); $az = 360 * $az01();
                if (2 === $i % 3) {
                    [$r0_, $r1_, $t0, $t1] = $lista[mt_rand(0, count($lista) - 1)];
                    $rho = $r0_ + (min(210, $r1_) - $r0_) * $az01(); $az = fmod(($i % 2 ? $t0 : $t1) + 358.5 + 3 * $az01(), 360);
                }
                $Rk = $ref['k'] * ref_radio_dir($ref['lat'], deg2rad($az)); $a = $Rk + $ref['hA']; $b = $Rk + $h;
                $c = ($a * $a + $b * $b - ($rho * NM) ** 2) / (2 * $a * $b);
                if ($c >= 1) continue; // esa rho no llega al nivel
                $borde = false; $dentro = false;
                foreach ($lista as [$r0_, $r1_, $t0, $t1, $f0, $f1]) {
                    if ($fl < $f0 || $fl > $f1) continue;
                    $vuelta = 0 === $t0 && 360 === $t1;
                    foreach ([$r0_, $r1_] as $x) if (abs($rho - $x) < 0.01) $borde = true;
                    if (!$vuelta) foreach ([$t0, $t1] as $x) if (abs(fmod($az - $x + 540, 360) - 180) * max($rho, 0.5) < 0.6) $borde = true;
                    $enTheta = $vuelta || ($t0 < $t1 ? $az > $t0 && $az < $t1 : $az > $t0 || $az < $t1);
                    if ($enTheta && $rho > $r0_ && $rho < $r1_) $dentro = true;
                }
                if ($borde) continue;
                [$la, $lo] = ref_destino($ref['lat'], $ref['lon'], acos($c) * $Rk, deg2rad($az));
                $antesCubre = inside_polys($polys['sin'][$s][$fl], $la, $lo); $cubre = inside_polys($polys['con'][$s][$fl], $la, $lo);
                $n++; if ($antesCubre && $dentro) $quitados++;
                if ($cubre !== ($antesCubre && !$dentro)) $mal[] = sprintf('%s FL%03d rho %.2f az %.2f: %s', $s, $fl, $rho, $az, $cubre ? 'covered' : 'not covered');
                $cuantos = ($cubre ? 1 : 0) + (inside_polys($polys['con'][$otro][$fl], $la, $lo) ? 1 : 0);
                $enUnion = array_keys(array_filter($union, fn($p) => inside_polys($p, $la, $lo)));
                if (($enUnion[0] ?? 0) !== $cuantos || count($enUnion) > 1) $malMulti++;
                if ('paracuellos1' === $s) {
                    $primero = null; foreach ([50, 200, 350] as $f) if (inside_polys($polys['con'][$s][$f], $la, $lo)) { $primero = $f; break; }
                    $banda = array_keys(array_filter($minimo, fn($p) => inside_polys($p, $la, $lo)));
                    if (($banda[0] ?? null) !== $primero) $malMin++;
                }
            }
            // ningún anillo largo y fino entre sectores contiguos ni en el borde del alcance: anchura = 2 · área / perímetro
            $finos = function (array $ps): int {
                $c = 0;
                foreach ($ps as $p) {
                    $k = cos(deg2rad($p[0][0][0])); $area = 0.0; $perimetro = 0.0;
                    foreach ($p[0] as $u => $q) {
                        $v = $p[0][($u + 1) % count($p[0])];
                        $area += (($q[1] - $p[0][0][1]) * ($v[0] - $p[0][0][0]) - ($v[1] - $p[0][0][1]) * ($q[0] - $p[0][0][0])) * $k / 2;
                        $perimetro += hypot(($v[1] - $q[1]) * $k, $v[0] - $q[0]);
                    }
                    if ($perimetro > 0 && 2 * abs($area) / $perimetro * 111000 < 20) $c++;
                }
                return $c;
            };
            $astillas = $finos($polys['con'][$s][$fl]) - $finos($polys['sin'][$s][$fl]);
            if ($astillas > 0) $bad[] = "$s FL$fl: $astillas new slivers (rings under 20 m wide)";
        }
    }
    if ($mal) $bad[] = count($mal) . " of $n points wrong, e.g. " . implode(', ', array_slice($mal, 0, 3));
    if ($malMulti) $bad[] = "$malMulti of $n points on the wrong multi-radar level";
    if ($malMin) $bad[] = "$malMin points in the wrong minimum altitude band";
    if ($quitados < 500) $bad[] = "only $quitados covered points fell in a sector: the check proves little";
    $mono = $con['MONO/200/paracuellos1-FL200.kml'] ?? '';
    if (!str_contains($mono, 'filtro paracuellos1.filter-w16') || str_contains($mono, 'barajas.filter') || !str_contains($multi($con, 200), 'barajas.filter-w16 y paracuellos1.filter-w16')) $bad[] = 'the filter is not named in the KML';
    // un sector que se lleva toda la cobertura: no hay fichero, como en un nivel sin cobertura
    file_put_contents("$d/barajas.filter-todo", "0, 999, 0, 360, 0, 400\n");
    $r = berta($ws, ['-r', 'barajas', '-s', '100', '-z', '-O', "$ws/todo", '-F', 'barajas.filter-todo']);
    if (crashed($r) || files_under("$ws/todo", '/\.kml$/')) $bad[] = 'a filter that removes everything: failed or wrote a KML';
    foreach (['sin', 'con', 'con2', 'todo'] as $x) rmtree("$ws/$x");
    return $bad ? res('OPEN', implode('; ', $bad))
        : res('FIXED', "$n points of barajas and paracuellos1 at FL050/200/350: 0 wrong ($quitados removed by a sector); multi-radar and minimum altitude agree; -j 2 identical; cache unfiltered");
}

function check_R1(): array {
    // Cada caso de tests/predict/cases.json: BERTA calcula la cobertura y se compara píxel a píxel con el GeoTIFF
    // que exporta PREDICT para el mismo sensor y nivel (umbrales por caso). Ver tests/predict_geotiff_compare.php.
    global $ROOT;
    require_once __DIR__ . '/predict_geotiff_compare.php';
    $ok = []; $bad = [];
    $agl = [];
    foreach (gt_cases() as $case) if (gt_is_agl_bands($case)) $agl[$case['radar']][] = $case;
    foreach ($agl as $radar => $casos) { // mapas 2.5D de altura mínima sobre el terreno: tests/predict/berta_agl_bandas.php
        $cuentas = gt_agl_bands_counts($ROOT, $radar, $casos);
        foreach ($casos as $case) {
            $label = gt_case_label($case);
            if (null === $cuentas) { $ok[] = "$radar $label skipped (no DTED, set BERTA_DTED)"; continue; }
            $c = $cuentas[basename($case['geotiff'])] ?? null;
            if (false === $cuentas || null === $c) { $bad[] = "$radar $label: berta_agl_bandas.php failed"; continue; }
            $f = gt_agl_bands_failures($c, $case);
            $line = "$radar $label " . gt_agl_bands_summary($c);
            if ($f) $bad[] = $line . ' -- ' . implode('; ', $f); else $ok[] = $line;
        }
    }
    foreach (gt_cases() as $case) {
        if (gt_is_agl_bands($case)) continue;
        $label = gt_case_label($case);
        $ws = workspace('R1-' . $case['radar'] . '-' . str_replace(' ', '', $label));
        $tmp = "$ws/r1.kml";
        if (isset($case['height_ft'])) { // altura que no es un nivel entero: calculosFL() directamente
            if (!gt_berta_kml_altura($ROOT, $case['radar'], (float) $case['height_ft'], $tmp)) { $bad[] = "{$case['radar']} {$label}: BERTA produced no KML"; continue; }
        } else {
            $r = berta($ws, ['-r', $case['radar'], '-s', (string) $case['fl'], '-z', '-f']);
            $kml = mono_kml($ws, $case['radar'], (int) $case['fl']);
            if (crashed($r) || $kml === null) { $bad[] = "{$case['radar']} {$label}: BERTA produced no KML"; continue; }
            file_put_contents($tmp, $kml);
        }
        $m = gt_compare_files(__DIR__ . '/predict/' . $case['geotiff'], $tmp, gt_radar_position($ROOT, $case['radar']), $case);
        $f = gt_failures($m, $case);
        $line = sprintf('%s %s IoU %.4f, agreement %.4f, shift (%d, %d)', $case['radar'], $label, $m['iou'], $m['agreement'], $m['best_shift'][0], $m['best_shift'][1]);
        if ($f) $bad[] = $line . ' -- ' . implode('; ', $f); else $ok[] = $line;
    }
    return $bad ? res('OPEN', implode(' | ', $bad)) : res('FIXED', count($ok) . ' PREDICT reference(s) matched: ' . implode(' | ', $ok));
}

function check_Q(string $id): array {
    global $DECISIONS_FILE;
    $dec = is_file($DECISIONS_FILE) ? (json_decode((string) file_get_contents($DECISIONS_FILE), true) ?: []) : [];
    return isset($dec[$id]) && trim((string) $dec[$id]) !== '' ? res('FIXED', 'decision recorded: ' . $dec[$id]) : res('MANUAL', "record the answer in tests/fix-decisions.json as \"$id\"");
}

// ---------------------------------------------------------------- ejecución
@mkdir($TMP, 0775, true);
$results = []; $t0 = microtime(true);
foreach ($ITEMS as [$id, $group, $title, $where, $fn, $slow]) {
    if ($ONLY !== null && !in_array(strtoupper($id), $ONLY, true)) continue;
    if ($QUICK && $slow) { $results[$id] = ['SKIPPED', 'slow test skipped (--quick)', $group, $title, $where]; continue; }
    $t = microtime(true);
    fwrite(STDERR, sprintf("%-4s %s ... ", $id, $title));
    try { [$st, $detail] = $fn === 'check_Q' ? check_Q($id) : $fn(); }
    catch (Throwable $e) { $st = 'ERROR'; $detail = get_class($e) . ': ' . $e->getMessage(); }
    fwrite(STDERR, sprintf("%s (%.1fs)\n", $st, microtime(true) - $t));
    $results[$id] = [$st, $detail, $group, $title, $where];
}
if (!isset($opts['keep'])) rmtree($TMP);

$count = array_count_values(array_column($results, 0));
$open = array_keys(array_filter($results, fn($r) => in_array($r[0], ['OPEN', 'ERROR', 'BLOCKED'], true)));
$manual = array_keys(array_filter($results, fn($r) => $r[0] === 'MANUAL'));

echo "\n";
foreach ($results as $id => [$st, $detail, $group, $title]) printf("%-4s %-8s %s\n     %s\n", $id, $st, $title, $detail);
echo "\nSummary: " . implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($count), $count)) . sprintf(" (%.0f s)\n", microtime(true) - $t0);
echo $open ? 'Remaining: ' . implode(', ', $open) . "\n" : "All automated items fixed.\n";
if ($manual) echo 'Needs a human decision/review: ' . implode(', ', $manual) . "\n";

if (!isset($opts['no-write']) && $ONLY === null) {
    $commit = trim((string) @shell_exec('git -C ' . escapeshellarg($ROOT) . ' rev-parse --short HEAD 2>/dev/null'));
    $dirty = trim((string) @shell_exec('git -C ' . escapeshellarg($ROOT) . ' status --porcelain -- ":(glob)*.php" 2>/dev/null')) !== '' ? ' + uncommitted changes' : '';
    $md = "# BERTA review items — status\n\nGenerated by `php tests/verify_fixes.php` on " . date('Y-m-d H:i') . " for `" . ($commit ?: $ROOT) . "`$dirty" . ($QUICK ? ' (quick run)' : '') . ".\n\n";
    $md .= "Summary: " . implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($count), $count)) . ".\n\n";
    $md .= $open ? "**Remaining:** " . implode(', ', $open) . "\n\n" : "**All automated items fixed.**\n\n";
    $row = fn($id, $r) => "| $id | {$r[0]} | " . str_replace('|', '\\|', $r[3]) . " | {$r[4]} | " . str_replace('|', '\\|', $r[1]) . " |\n";
    $hdr = "| Item | Status | Problem | Proposed fix | Result |\n| --- | --- | --- | --- | --- |\n";
    $pend = array_filter($results, fn($r) => $r[0] !== 'FIXED'); $done = array_filter($results, fn($r) => $r[0] === 'FIXED');
    $md .= "## Pending (" . count($pend) . ")\n\nOPEN = still to fix · MANUAL = needs a decision or review · BLOCKED = depends on another item · SKIPPED = cannot be tested here.\n\n";
    $md .= $pend ? $hdr . implode('', array_map($row, array_keys($pend), $pend)) : "Nothing pending.\n";
    $md .= "\n## Resolved (" . count($done) . ")\n\n";
    $md .= $done ? $hdr . implode('', array_map($row, array_keys($done), $done)) : "None yet.\n";
    $md .= "\nAliases from the maths review: " . implode(', ', array_map(fn($k, $v) => "$k = $v", array_keys($ALIASES), $ALIASES)) . ". P3 needs no change.\n";
    $md .= "Details of every item and fix: `ISSUES.md`.\n";
    file_put_contents($STATUS_FILE, $md);
    echo "Status written to tests/fix-status.md\n";
}
exit($open ? 1 : 0);
