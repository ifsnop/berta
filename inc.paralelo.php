<?php
declare(strict_types=1);

/**
 * Cálculo de varios niveles de vuelo en paralelo (-j N).
 *
 * Cada nivel se calcula sin depender de los demás, así que se reparten entre N procesos PHP que ejecutan este
 * mismo main.php: el proceso k de N calcula los niveles min+(k-1)·paso, min+(k-1+N)·paso... con la opción -s
 * de siempre (-s min+(k-1)·paso,max,N·paso). El coste de un nivel cambia poco de un nivel al siguiente, así que
 * el reparto intercalado queda equilibrado sin cola de trabajo. Se usan procesos (proc_open) y no hilos: este
 * PHP no tiene hilos (NTS) y cada proceso queda aislado.
 *
 * El proceso que lanza el usuario hace de coordinador: crea antes los directorios compartidos, lanza los
 * procesos, reenvía sus líneas de log con una etiqueta [k/N], lleva la cuenta de niveles terminados (cada
 * proceso escribe una marca por stdout al acabar un nivel) y, si uno falla, para los demás y dice qué niveles
 * faltan. Las cachés y los KML se escriben con escribirAtomico() y las carpetas se crean con
 * crearCarpetaResultados(), que admite que otro proceso las cree a la vez.
 */

/** Marca que un proceso de -j escribe por stdout al terminar un nivel, seguida del nivel de vuelo. */
const BERTA_MARCA_NIVEL_TERMINADO = "BERTA-NIVEL-TERMINADO";
/**
 * Marca que un proceso de -j escribe por stdout al empezar un nivel ("<marca> <fl>") o un sensor
 * ("<marca> <fl> <sensor>"): el coordinador la usa en el aviso de espera, sea cual sea la verbosidad del log.
 */
const BERTA_MARCA_TRABAJANDO = "BERTA-TRABAJANDO";
/**
 * Con --progress, el proceso que lanza el usuario escribe por stdout esta marca al empezar, seguida del número de
 * niveles del barrido y del de procesos ("<marca> <niveles> <procesos>"), y después las dos marcas anteriores de
 * todos los niveles, con o sin -j. Es lo que usan otros programas (berta-web) para seguir el progreso.
 */
const BERTA_MARCA_NIVELES = "BERTA-NIVELES";
/**
 * Avance de la parte multiradar de un nivel ("<marca> <fl> <paso> <pasos>"), que va después del último sensor y es
 * la más larga: 0 al empezar, uno por radar añadido en el refinamiento y el resto repartido entre los grados de
 * cobertura. pasos = 2 × radares con cobertura; el paso nunca retrocede y el último es igual a pasos. Como las otras
 * marcas: siempre en los procesos de -j, y con --progress en el proceso que lanza el usuario.
 */
const BERTA_MARCA_MULTI = "BERTA-MULTI";
/** Memoria aproximada de un proceso por cada radar (multiradar con 10 radares: unos 560 MB), para -j auto. */
const BERTA_MEMORIA_POR_RADAR = 60 * 1024 * 1024;
/** Con --agl, además: el perfil de terreno de cada radar (unos 300 MB con 720 acimuts y 250 NM)... */
const BERTA_MEMORIA_AGL_POR_RADAR = 300 * 1024 * 1024;
/** ...y las hojas DTED abiertas, compartidas por todos los radares del proceso (24 hojas DTED2). */
const BERTA_MEMORIA_AGL_DTED = 650 * 1024 * 1024;
/** Segundos sin que termine ningún nivel antes de que el coordinador de -j diga a qué procesos espera (y cada cuánto). */
const BERTA_AVISO_ESPERA_SEGUNDOS = 60.0;

/**
 * Opciones de PHP que activan el JIT. OPcache viene cargado pero apagado en CLI, y el JIT acelera ~1,5 veces el
 * cálculo (barridos de la multiradar sobre todo). No se puede activar con ini_set(): se fija al arrancar PHP.
 */
const BERTA_OPCIONES_JIT = array('-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=128M');

/** ¿Está el JIT de OPcache funcionando en este proceso? */
function jitActivo(): bool
{
    if (!function_exists('opcache_get_status')) {
        return false;
    }
    $estado = @opcache_get_status(false);
    return is_array($estado) && !empty($estado['jit']['on']);
}

/**
 * Si el JIT no está activo y se puede activar, vuelve a ejecutar este mismo programa con BERTA_OPCIONES_JIT
 * (pcntl_exec sustituye el proceso: mismo PID, salida y entorno). Sin pcntl (Windows) o sin OPcache sigue sin
 * JIT. BERTA_JIT=0 en el entorno lo desactiva. Los procesos de -j reciben las opciones al lanzarse.
 */
function relanzarConJit(): void
{
    if (PHP_SAPI !== 'cli' || '0' === getenv('BERTA_JIT') || jitActivo()) {
        return;
    }
    if (!function_exists('pcntl_exec') || !extension_loaded('Zend OPcache')) {
        return;
    }
    if ('1' === getenv('BERTA_JIT_RELANZADO')) {
        // ya se relanzó una vez y sigue sin JIT (PHP sin soporte JIT): no insistir
        logger(NivelLog::Aviso, "No se pudo activar el JIT de PHP, se calcula sin él");
        return;
    }
    putenv('BERTA_JIT_RELANZADO=1');
    @pcntl_exec(PHP_BINARY, array_merge(BERTA_OPCIONES_JIT, $_SERVER['argv'] ?? array()));
    // pcntl_exec sólo vuelve si falla: se sigue sin JIT
    logger(NivelLog::Aviso, "No se pudo relanzar PHP con el JIT, se calcula sin él");
}

/** Número de niveles de vuelo de un barrido min,max,paso. */
function numeroNiveles(array $fl): int
{
    if ($fl['step'] <= 0 || $fl['max'] < $fl['min']) {
        return ($fl['max'] == $fl['min']) ? 1 : 0;
    }
    return intdiv($fl['max'] - $fl['min'], $fl['step']) + 1;
}

/** Núcleos disponibles para este proceso (nproc respeta la afinidad y los límites del contenedor). */
function numeroNucleos(): int
{
    if ('Windows' === PHP_OS_FAMILY) {
        return max(1, (int) getenv('NUMBER_OF_PROCESSORS'));
    }
    if (function_exists('shell_exec')) {
        $n = (int) @shell_exec('nproc 2>/dev/null');
        if ($n > 0) return $n;
    }
    if (is_readable('/proc/cpuinfo')) {
        $n = preg_match_all('/^processor\s*:/m', (string) file_get_contents('/proc/cpuinfo'));
        if ($n > 0) return $n;
    }
    if (function_exists('shell_exec')) {
        $n = (int) @shell_exec('sysctl -n hw.ncpu 2>/dev/null');
        if ($n > 0) return $n;
    }
    return 1;
}

/** Memoria disponible en bytes (MemAvailable de Linux), o null si no se sabe. */
function memoriaDisponible(): ?int
{
    return memoriaSistema()['disponible'];
}

/**
 * Memoria del sistema en bytes: total y disponible (MemTotal y MemAvailable de Linux) y el límite del cgroup, que en
 * un contenedor es el que cuenta y no se ve en /proc/meminfo. null lo que no se sabe (o un cgroup sin límite).
 *
 * @return array{total: ?int, disponible: ?int, limite: ?int}
 */
function memoriaSistema(): array
{
    $memoria = array('total' => null, 'disponible' => null, 'limite' => null);
    $meminfo = is_readable('/proc/meminfo') ? (string) @file_get_contents('/proc/meminfo') : '';
    foreach (array('total' => 'MemTotal', 'disponible' => 'MemAvailable') as $clave => $campo) {
        if (preg_match('/^' . $campo . ':\s+(\d+)\s+kB/m', $meminfo, $m)) {
            $memoria[$clave] = (int) $m[1] * 1024;
        }
    }
    foreach (array('/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes') as $fichero) {
        $valor = is_readable($fichero) ? trim((string) @file_get_contents($fichero)) : '';
        // cgroup v1 sin límite da un número enorme (PAGE_COUNTER_MAX): se trata como sin límite
        if (ctype_digit($valor) && (null === $memoria['total'] || (int) $valor < $memoria['total'])) {
            $memoria['limite'] = (int) $valor;
            break;
        }
    }
    return $memoria;
}

/** "sistema: total 15.5Gb, disponible al empezar 9.1Gb, ahora 0.2Gb[, límite del contenedor 8Gb]". */
function textoMemoriaSistema(array $inicio, array $ahora): string
{
    $b = fn(?int $bytes): string => (null === $bytes) ? "?" : convertBytes((float) $bytes);
    return "sistema: total {$b($ahora['total'])}, disponible al empezar {$b($inicio['disponible'])}, ahora {$b($ahora['disponible'])}" .
        ((null !== $ahora['limite']) ? ", límite del contenedor {$b($ahora['limite'])}" : "");
}

/** Memoria del sistema al empezar este proceso (la primera llamada la fija; vigilarMemoria() la hace al arrancar). */
function memoriaAlEmpezar(): array
{
    static $inicio = null;
    return $inicio ??= memoriaSistema();
}

/**
 * Qué está calculando este proceso: con argumentos lo fija (ProgresoNiveles::trabajando()), sin ellos devuelve el
 * texto ("FL100, sensor barajas") o "" si aún no ha empezado ningún nivel. Lo usa el aviso de falta de memoria.
 */
function contextoCalculo(?int $fl = null, ?string $sensor = null): string
{
    static $texto = "";
    if (null !== $fl) {
        $texto = textoNivel($fl) . (null === $sensor ? "" : ", sensor {$sensor}");
    }
    return $texto;
}

/**
 * Si el proceso se queda sin memoria (memory_limit de PHP o el sistema no da más), PHP termina con un error fatal.
 * Esto registra una función de cierre que lo reconoce y escribe una línea E> con la memoria que tenía PHP, la del
 * sistema al empezar y en ese momento, y lo que se estaba calculando. Guarda un colchón de memoria para poder
 * escribirla. Si al proceso lo mata el sistema (OOM killer, SIGKILL) no puede escribir nada: con -j lo cuenta el
 * coordinador (ejecutarEnParalelo()).
 */
function vigilarMemoria(): void
{
    static $colchon = null;
    memoriaAlEmpezar();
    $colchon = str_repeat(' ', 2 * 1024 * 1024);
    register_shutdown_function(function () use (&$colchon): void {
        $error = error_get_last();
        if (null === $error || E_ERROR !== $error['type']) {
            return;
        }
        if (preg_match('/^Allowed memory size of (\d+) bytes exhausted.*tried to allocate (\d+) bytes/', $error['message'], $m)) {
            $causa = "el límite de PHP (memory_limit " . convertBytes((float) $m[1]) . ")";
        } elseif (preg_match('/^Out of memory \(allocated (\d+)\).*tried to allocate (\d+) bytes/', $error['message'], $m)) {
            $causa = "el sistema no dio más memoria";
        } else {
            return;
        }
        $colchon = null;
        ini_set('memory_limit', '-1');
        $donde = contextoCalculo();
        logger(NivelLog::Error, "Sin memoria" . ("" === $donde ? "" : " calculando {$donde}") . ": {$causa}; PHP tenía reservados " .
            convertBytes((float) memory_get_usage(true)) . " (pico " . convertBytes((float) memory_get_peak_usage(true)) .
            ") e intentaba reservar " . convertBytes((float) $m[2]) . " más; " . textoMemoriaSistema(memoriaAlEmpezar(), memoriaSistema()));
    });
}

/** Memoria residente (VmRSS) de un proceso en bytes, o null si no se puede leer (ya terminó, o no es Linux). */
function memoriaProceso(int $pid): ?int
{
    $status = @file_get_contents("/proc/{$pid}/status");
    return (false !== $status && preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $m)) ? (int) $m[1] * 1024 : null;
}

/**
 * Procesos para -j auto: tantos como núcleos, sin pasar del número de niveles ni de lo que cabe en el 80 % de la
 * memoria disponible (BERTA_MEMORIA_POR_RADAR por radar y proceso, y lo que añade --agl).
 */
function trabajadoresAuto(int $radares, int $niveles, bool $agl = false): int
{
    $nucleos = numeroNucleos();
    $n = min($nucleos, max(1, $niveles));
    $libre = memoriaDisponible();
    $detalle = "{$nucleos} núcleos";
    if (null !== $libre) {
        $porProceso = max(150 * 1024 * 1024, $radares * BERTA_MEMORIA_POR_RADAR);
        if ($agl) {
            $porProceso += $radares * BERTA_MEMORIA_AGL_POR_RADAR + BERTA_MEMORIA_AGL_DTED;
        }
        $n = min($n, max(1, intdiv((int) ($libre * 0.8), $porProceso)));
        $detalle .= ", " . sprintf('%.1f', $libre / 1024 ** 3) . " GB de memoria libre, ~" .
            round($porProceso / 1024 ** 2) . " MB por proceso";
    }
    logger(NivelLog::Info, "-j auto: {$n} procesos ({$detalle})");
    return $n;
}

/**
 * Argumentos de main.php para el proceso $k de $n. Lleva el barrido entero (-s), pero calcula sólo los niveles que el
 * coordinador le da por stdin (ver nivelesAProcesar()).
 */
function argumentosTrabajador(array $config, int $k, int $n): array
{
    $fl = $config['fl'];
    $args = array('-r', implode(' ', $config['sensores']), '-d', $config['radar-data'], '-s', "{$fl['min']},{$fl['max']},{$fl['step']}");
    if (!empty($config['mode']['monoradar'])) $args[] = '-1';
    if (!empty($config['mode']['multiradar'])) $args[] = '-2';
    if (!empty($config['mode']['multiradar_unica'])) $args[] = '-u';
    if (-1 != $config['max-range']) array_push($args, '-m', (string) $config['max-range']);
    if ($config['force']) $args[] = '-f';
    if ($config['cone']) $args[] = '-c';
    if ($config['filtros']) array_push($args, '-F', implode(' ', array_column($config['filtros'], 'nombre')));
    if ($config['geopotencial']) $args[] = '--geopotential';
    if ($config['agl']) array_push($args, '--agl', '--dted', (string) $config['dted']);
    if ($config['disable-kmz']) $args[] = '-z';
    if (!$config['leyenda']) $args[] = '--no-legend';
    if ($config['nivel-primero']) $args[] = '--level-first';
    array_push($args, '-O', $config['path']['resultados']);
    array_push($args, '--cache-dir', directorioCache());
    array_push($args, '--mono-layout', $config['mono-layout']);
    if ($config['altitud-minima'] >= 1) $args[] = "--min-altitude={$config['altitud-minima']}";
    // la misma verbosidad del log: cada proceso filtra sus mensajes y el coordinador los reenvía tal cual
    $verbosidad = array(BERTA_LOG_SILENCIOSO => '-q', BERTA_LOG_DETALLE => '-v', BERTA_LOG_DEPURACION => '-vv');
    if (isset($verbosidad[nivelLog()])) $args[] = $verbosidad[nivelLog()];
    $args[] = "--trabajador={$k}/{$n}";
    return $args;
}

/**
 * Mensaje para un proceso de -j que ha muerto por una señal que no le mandó el coordinador. SIGKILL suele ser el
 * OOM killer del sistema, que mata al proceso que más memoria usa: se da su último tamaño conocido.
 */
function textoProcesoMuerto(array $p, string $etiqueta, int $senal): string
{
    $nombres = array(9 => 'SIGKILL', 15 => 'SIGTERM', 11 => 'SIGSEGV', 6 => 'SIGABRT', 2 => 'SIGINT', 1 => 'SIGHUP');
    $texto = "El proceso {$etiqueta} ha muerto por la señal {$senal}" . (isset($nombres[$senal]) ? " ({$nombres[$senal]})" : "");
    if (9 === $senal) {
        $texto .= ", probablemente el sistema lo mató por falta de memoria (OOM killer)";
    }
    if (null !== $p['nivel']) {
        $texto .= ", calculando " . textoNivel((int) $p['nivel']) . (null === $p['sensor'] ? "" : ", sensor {$p['sensor']}");
    }
    if (null !== $p['rss']) {
        $texto .= "; tamaño del proceso: último " . convertBytes((float) $p['rss']) . ", máximo " . convertBytes((float) $p['rssMax']);
    }
    return $texto . "; " . textoMemoriaSistema(memoriaAlEmpezar(), memoriaSistema());
}

/** Línea de log de un proceso con su etiqueta detrás de la fecha: "2026-12-01 10:00:00.000 [2/4] I> ...". */
function etiquetarLinea(string $linea, string $etiqueta): string
{
    if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3})(.*)$/s', $linea, $m)) {
        return "{$m[1]} [{$etiqueta}]{$m[2]}";
    }
    return "[{$etiqueta}] {$linea}";
}

/**
 * Progreso de un barrido: tiempo transcurrido y restante (como mucho una línea cada BERTA_PROGRESO_SEGUNDOS)
 * y resumen final. En un proceso de -j sólo escribe la marca de nivel terminado; el coordinador lleva la cuenta.
 * Con --progress ($marcas), el proceso principal escribe además las marcas por stdout (ver BERTA_MARCA_NIVELES).
 */
final class ProgresoNiveles
{
    /** El de este proceso, para las marcas que se escriben desde el cálculo (marcaMulti()). */
    private static ?self $actual = null;
    private float $inicio;
    private float $ultimaLinea = 0.0;
    private int $hechos = 0;

    public function __construct(private int $total, private int $procesos = 1, private ?string $trabajador = null,
        private bool $marcas = false)
    {
        $this->inicio = microtime(true);
        self::$actual = $this;
        if ($this->marcas && null === $this->trabajador) {
            $this->marca(BERTA_MARCA_NIVELES . " {$this->total} {$this->procesos}");
        }
    }

    /**
     * Escribe una marca por stdout. Si nadie la lee (han matado al coordinador o al programa que lanzó BERTA con
     * --progress), no tiene sentido seguir calculando.
     */
    private function marca(string $linea): void
    {
        if (false === @fwrite(STDOUT, $linea . PHP_EOL) || !@fflush(STDOUT)) {
            exit(-1);
        }
    }

    /** En un proceso de -j (o con --progress), avisa del nivel (y sensor) que empieza a calcular. */
    public function trabajando(int $fl, ?string $sensor = null): void
    {
        contextoCalculo($fl, $sensor); // para el aviso de falta de memoria, con o sin marcas
        if (null !== $this->trabajador || $this->marcas) {
            @fwrite(STDOUT, BERTA_MARCA_TRABAJANDO . " {$fl}" . (null === $sensor ? "" : " {$sensor}") . PHP_EOL);
            @fflush(STDOUT);
        }
    }

    /** Avance de la parte multiradar del nivel $fl (BERTA_MARCA_MULTI), en un proceso de -j o con --progress. */
    public static function marcaMulti(int $fl, int $paso, int $pasos): void
    {
        $p = self::$actual;
        if (null !== $p && (null !== $p->trabajador || $p->marcas)) {
            @fwrite(STDOUT, BERTA_MARCA_MULTI . " {$fl} {$paso} {$pasos}" . PHP_EOL);
            @fflush(STDOUT);
        }
    }

    public function terminado(int $fl): void
    {
        if (null !== $this->trabajador || $this->marcas) {
            $this->marca(BERTA_MARCA_NIVEL_TERMINADO . " {$fl}");
        }
        if (null !== $this->trabajador) {
            return;
        }
        $this->hechos++;
        $ahora = microtime(true);
        if ($this->hechos < $this->total && $ahora - $this->ultimaLinea < BERTA_PROGRESO_SEGUNDOS) {
            return;
        }
        $this->ultimaLinea = $ahora;
        $transcurrido = $ahora - $this->inicio;
        $quedan = $this->total - $this->hechos;
        $resto = ($quedan > 0) ? ", quedan ~" . formatoDuracion($transcurrido / $this->hechos * $quedan) : "";
        logger(NivelLog::Info, "Progreso: {$this->hechos}/{$this->total} niveles (último " . textoNivel($fl) .
            "), " . formatoDuracion($transcurrido) . $resto);
    }

    public function hechos(): int
    {
        return $this->hechos;
    }

    public function resumen(): void
    {
        if (null !== $this->trabajador) {
            return;
        }
        $t = microtime(true) - $this->inicio;
        $media = ($this->hechos > 0) ? ", " . formatoDuracion($t / $this->hechos) . " por nivel de media" : "";
        logger(NivelLog::Info, "Fin: {$this->hechos} de {$this->total} niveles en " . formatoDuracion($t) . $media .
            " (" . $this->procesos . " proceso" . (1 == $this->procesos ? "" : "s") . ")");
    }
}

/**
 * Niveles que calcula este proceso, en orden. Da cada nivel por terminado (ProgresoNiveles::terminado()) al pedir el
 * siguiente, porque el cuerpo del bucle de main.php tiene varios continue.
 * - Sin -j (o en el coordinador): todos los del barrido.
 * - En un proceso de -j: los que el coordinador le manda por stdin, un número por línea, cada vez que termina el
 *   anterior; acaba cuando el coordinador cierra el pipe. Así un nivel lento sólo retrasa ese nivel.
 * BERTA_RETRASO_NIVEL=fl:segundos (sólo para el checker) hace lento a propósito un nivel.
 *
 * @return Generator<int, int>
 */
function nivelesAProcesar(array $config, ProgresoNiveles $progreso): Generator
{
    $retraso = preg_match('/^(\d+):(\d+(?:\.\d+)?)$/', (string) getenv('BERTA_RETRASO_NIVEL'), $m) ? array((int) $m[1], (float) $m[2]) : null;
    $anterior = null;
    $siguiente = function () use ($config, &$anterior): ?int {
        if (null === $config['trabajador']) {
            $fl = (null === $anterior) ? $config['fl']['min'] : $anterior + $config['fl']['step'];
            return ($fl <= $config['fl']['max']) ? $fl : null;
        }
        $linea = fgets(STDIN);
        if (false === $linea) {
            return null; // el coordinador ha cerrado el pipe: no quedan niveles
        }
        if (!ctype_digit(trim($linea))) {
            logger(NivelLog::Error, "Nivel no válido recibido del coordinador: «" . trim($linea) . "»");
            exit(-1);
        }
        return (int) trim($linea);
    };
    while (true) {
        if (null !== $anterior) {
            $progreso->terminado($anterior);
        }
        $fl = $siguiente();
        if (null === $fl) {
            return;
        }
        if (null !== $retraso && $retraso[0] === $fl) {
            usleep((int) ($retraso[1] * 1e6));
        }
        yield $fl;
        $anterior = $fl;
    }
}

/**
 * Coordinador de -j: lanza $n procesos de $script y les va dando los niveles de uno en uno por stdin, cada vez que
 * uno termina el suyo (los niveles cuestan muy distinto: FL000 puede tardar minutos y los demás segundos). Reenvía su
 * salida y espera.
 *
 * @return int 0 si todos los procesos terminan bien; -1 si alguno falla (se paran los demás)
 */
function ejecutarEnParalelo(array $config, string $script, int $n): int
{
    $fl = $config['fl'];
    $total = numeroNiveles($fl);
    logger(NivelLog::Info, "Calculando {$total} niveles en {$n} procesos (-j {$n})");
    $progreso = new ProgresoNiveles($total, $n, null, $config['progreso']);

    $todos = array(); // niveles del barrido, en orden: es la cola de la que se reparten
    for ($f = $fl['min']; $f <= $fl['max']; $f += $fl['step']) $todos[] = $f;
    $cola = $todos;
    if (function_exists('pcntl_signal')) {
        pcntl_signal(SIGPIPE, SIG_IGN); // escribir a un proceso que acaba de morir: lo dice su código, no una señal
    }

    $procesos = array();
    $duenoPipe = array(); // id del recurso del pipe => [proceso, descriptor]
    // siguiente nivel de la cola para el proceso $k, o cierra su stdin si no quedan (entonces termina)
    $darNivel = function (int $k) use (&$procesos, &$cola): void {
        if (null === $procesos[$k]['stdin']) {
            return;
        }
        if (!$cola) {
            fclose($procesos[$k]['stdin']);
            $procesos[$k]['stdin'] = null;
            return;
        }
        $nivel = array_shift($cola);
        $procesos[$k]['niveles'][] = $nivel;
        if (false === @fwrite($procesos[$k]['stdin'], $nivel . "\n") || !@fflush($procesos[$k]['stdin'])) {
            array_unshift($cola, $nivel); // el proceso ya no lee: se queda para otro (su fallo lo cuenta su código)
            array_pop($procesos[$k]['niveles']);
            @fclose($procesos[$k]['stdin']);
            $procesos[$k]['stdin'] = null;
        }
    };
    for ($k = 1; $k <= $n; $k++) {
        $cmd = array_merge(array(PHP_BINARY), jitActivo() ? BERTA_OPCIONES_JIT : array(), array($script), argumentosTrabajador($config, $k, $n));
        $proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($proc)) {
            logger(NivelLog::Error, "No se pudo lanzar el proceso {$k}/{$n}");
            foreach ($procesos as $p) proc_terminate($p['proc']);
            return -1;
        }
        foreach (array(1, 2) as $d) {
            stream_set_blocking($pipes[$d], false);
            $duenoPipe[(int) $pipes[$d]] = array($k, $d);
        }
        $procesos[$k] = array('proc' => $proc, 'stdin' => $pipes[0], 'pipes' => array(1 => $pipes[1], 2 => $pipes[2]),
            'buffer' => array(1 => '', 2 => ''), 'niveles' => array(), 'terminados' => array(), 'codigo' => null,
            'ultimo' => '', 'ultimoCuando' => microtime(true), 'nivel' => null, 'sensor' => null,
            'pid' => (int) (proc_get_status($proc)['pid'] ?? 0), 'rss' => null, 'rssMax' => null, 'parado' => false);
        logger(NivelLog::Detalle, "Proceso {$k}/{$n} (" . implode(' ', array_slice($cmd, array_search($script, $cmd, true) + 1)) . ")");
        $darNivel($k);
    }

    // si matan al coordinador (kill, cierre de la sesión), para también a los procesos: sin esto seguirían
    // calculando hasta su siguiente escritura en el pipe cerrado. Ctrl-C ya llega a todo el grupo de procesos.
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        $parar = function (int $senal) use (&$procesos): void {
            foreach ($procesos as $j => $p) {
                if (null === $p['codigo']) { $procesos[$j]['parado'] = true; proc_terminate($p['proc']); }
            }
            logger(NivelLog::Error, "Interrumpido (señal {$senal}), procesos parados");
            exit(-1);
        };
        foreach (array(SIGTERM, SIGINT, SIGHUP) as $senal) pcntl_signal($senal, $parar);
    }

    $ultimoNivelTerminado = microtime(true); // para avisar de a quién se espera si pasa mucho rato sin avances
    $tratarLinea = function (int $k, int $d, string $linea) use (&$procesos, &$ultimoNivelTerminado, $progreso, $n, $darNivel, $config): void {
        if (1 == $d && preg_match('/^' . BERTA_MARCA_NIVEL_TERMINADO . ' (\d+)$/', $linea, $m)) {
            $procesos[$k]['terminados'][] = (int) $m[1];
            $ultimoNivelTerminado = microtime(true);
            $progreso->terminado((int) $m[1]);
            $darNivel($k); // libre: el siguiente nivel de la cola
        } elseif (1 == $d && str_starts_with($linea, BERTA_MARCA_MULTI . ' ')) {
            if ($config['progreso']) {
                fwrite(STDOUT, $linea . PHP_EOL); // sólo para quien lanzó BERTA con --progress
                fflush(STDOUT);
            }
        } elseif (1 == $d && preg_match('/^' . BERTA_MARCA_TRABAJANDO . ' (\d+)(?: (\S+))?$/', $linea, $m)) {
            // qué está haciendo cada proceso, para el aviso de espera (y, con --progress, para quien lanzó BERTA)
            $procesos[$k]['nivel'] = (int) $m[1];
            $procesos[$k]['sensor'] = $m[2] ?? null;
            $progreso->trabajando((int) $m[1], $m[2] ?? null);
        } elseif (1 == $d) {
            fwrite(STDOUT, $linea . PHP_EOL);
        } else {
            $procesos[$k]['ultimo'] = $linea;
            $procesos[$k]['ultimoCuando'] = microtime(true);
            fwrite(STDERR, etiquetarLinea($linea, "{$k}/{$n}") . PHP_EOL);
        }
    };
    // una línea por proceso que sigue vivo: nivel, sensor y su último mensaje (un proceso colgado se ve aquí)
    $avisarEspera = function () use (&$procesos, &$cola, $n): void {
        $ahora = microtime(true);
        foreach ($procesos as $k => $p) {
            if (null !== $p['codigo']) continue;
            $donde = (null === $p['nivel']) ? "arrancando" : textoNivel((int) $p['nivel']) .
                (null === $p['sensor'] ? "" : ", sensor {$p['sensor']}");
            $ultimo = trim(preg_replace('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}/', '', $p['ultimo']));
            logger(NivelLog::Info, "Esperando al proceso {$k}/{$n} (" . count($p['terminados']) . " niveles hechos, " . count($cola) .
                " sin repartir): {$donde}; último mensaje hace " .
                formatoDuracion($ahora - $p['ultimoCuando']) . ('' === $ultimo ? "" : ": «{$ultimo}»"));
        }
    };
    $ultimoAviso = 0.0;
    // tamaño de cada proceso, para contarlo si el sistema lo mata por falta de memoria (entonces ya no se puede leer)
    $ultimaMedida = 0.0;
    $medirProcesos = function () use (&$procesos): void {
        foreach ($procesos as $k => $p) {
            if (null === $p['codigo'] && $p['pid'] > 0 && null !== ($rss = memoriaProceso($p['pid']))) {
                $procesos[$k]['rss'] = $rss;
                $procesos[$k]['rssMax'] = max($rss, (int) $p['rssMax']);
            }
        }
    };

    $fallo = false;
    while (true) {
        $abiertos = array();
        foreach ($procesos as $p) foreach ($p['pipes'] as $pipe) $abiertos[] = $pipe;
        if (0 == count($abiertos)) {
            break;
        }
        $ahora = microtime(true);
        if ($ahora - $ultimaMedida >= 0.5) {
            $medirProcesos();
            $ultimaMedida = $ahora;
        }
        if ($ahora - max($ultimoNivelTerminado, $ultimoAviso) >= BERTA_AVISO_ESPERA_SEGUNDOS) {
            $avisarEspera();
            $ultimoAviso = $ahora;
        }
        $escritura = $excepcion = null;
        if (false === @stream_select($abiertos, $escritura, $excepcion, 1)) {
            continue; // interrumpido por una señal
        }
        foreach ($abiertos as $pipe) {
            [$k, $d] = $duenoPipe[(int) $pipe];
            $datos = fread($pipe, 65536);
            if (false !== $datos && '' !== $datos) {
                $procesos[$k]['buffer'][$d] .= $datos;
                while (false !== ($pos = strpos($procesos[$k]['buffer'][$d], "\n"))) {
                    $linea = rtrim(substr($procesos[$k]['buffer'][$d], 0, $pos), "\r");
                    $procesos[$k]['buffer'][$d] = substr($procesos[$k]['buffer'][$d], $pos + 1);
                    $tratarLinea($k, $d, $linea);
                }
            } elseif (feof($pipe)) {
                if ('' !== $procesos[$k]['buffer'][$d]) {
                    $tratarLinea($k, $d, $procesos[$k]['buffer'][$d]);
                    $procesos[$k]['buffer'][$d] = '';
                }
                fclose($pipe);
                unset($procesos[$k]['pipes'][$d]);
                if (0 == count($procesos[$k]['pipes'])) {
                    // la señal que lo terminó sólo se sabe con proc_get_status() antes de proc_close(), que la
                    // devolvería como si fuera un código de salida
                    $fin = microtime(true) + 1.0;
                    while (($estado = proc_get_status($procesos[$k]['proc']))['running'] && microtime(true) < $fin) {
                        usleep(10000);
                    }
                    $cerrado = proc_close($procesos[$k]['proc']);
                    $senal = (!$estado['running'] && $estado['signaled']) ? (int) $estado['termsig'] : null;
                    $procesos[$k]['codigo'] = $estado['running'] ? $cerrado : ((null !== $senal) ? 128 + $senal : (int) $estado['exitcode']);
                    if (0 === $procesos[$k]['codigo']) {
                        logger(NivelLog::Detalle, "Proceso {$k}/{$n} terminado (" . count($procesos[$k]['terminados']) . " niveles)");
                    }
                    if (0 !== $procesos[$k]['codigo'] && !$fallo) {
                        $fallo = true;
                        if (null !== $senal && !$procesos[$k]['parado']) {
                            logger(NivelLog::Error, textoProcesoMuerto($procesos[$k], "{$k}/{$n}", $senal) . "; se paran los demás");
                        } else {
                            logger(NivelLog::Error, "El proceso {$k}/{$n} ha terminado con error (código {$procesos[$k]['codigo']}), se paran los demás");
                        }
                        foreach ($procesos as $j => $p) {
                            if (null === $p['codigo'] && $j != $k) { $procesos[$j]['parado'] = true; proc_terminate($p['proc']); }
                        }
                    }
                }
            }
        }
    }

    if ($fallo) {
        $hechos = array();
        foreach ($procesos as $p) {
            $hechos = array_merge($hechos, $p['terminados']);
        }
        $faltan = array_values(array_diff($todos, $hechos)); // los que tenía cada proceso y los que no llegó a repartir
        sort($faltan);
        logger(NivelLog::Error, "Niveles sin terminar (" . count($faltan) . "): " . implode(' ', $faltan));
        return -1;
    }
    $progreso->resumen();
    return 0;
}
