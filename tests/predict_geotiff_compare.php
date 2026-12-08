<?php
/**
 * BERTA — regresión de coberturas contra referencias de PREDICT (GeoTIFF).
 *
 * Compara una cobertura monoradar de BERTA (KML) con la que PREDICT exporta como GeoTIFF para el mismo sensor
 * y nivel, píxel a píxel en la malla del GeoTIFF. Sirve como prueba automática (cada caso de
 * tests/predict/cases.json debe alcanzar sus umbrales) y para análisis manuales de un par concreto.
 *
 * Uso:
 *   php tests/predict_geotiff_compare.php                     todos los casos de tests/predict/cases.json
 *   php tests/predict_geotiff_compare.php --tif X --kml Y     un par concreto (radar en --lat/--lon, opcional)
 * Un caso con "height_ft" (altura en pies que no es un nivel entero, p. ej. 3 ft) se calcula con
 * tests/predict/berta_altura.php en vez de con main.php -s, que sólo admite niveles enteros.
 *   opciones: --root=DIR (código de BERTA a probar)  --tmp=DIR  --keep
 * Sale con código 1 si algún caso no alcanza sus umbrales.
 *
 * El GeoTIFF de PREDICT es una imagen RGB: un color para «cobertura» y otro para «sin cobertura», con
 * píxeles de transición del remuestreo y elementos del mapa encima (texto, líneas). Cada píxel se clasifica
 * por su matiz (cobertura si R − G > 5, sin cobertura si G − R > 5) salvo que el caso indique sus colores;
 * los píxeles neutros y los trazos finos que cruzan media imagen se excluyen. Ver tests/README.md.
 *
 * También lo incluye tests/verify_fixes.php (ítem R1) con require: sólo define funciones gt_* salvo cuando se
 * ejecuta directamente.
 *
 * Resultado al crearlo (2026-11-30): sesolles FL010 frente a sesolles_1000ft.tif, coincidencia 99,95 %,
 * IoU 99,86 %, desplazamiento (0, 0). El modelo de la Tierra anterior a P2 (esfera de 6.371 km) daba IoU 99,31 %.
 */
declare(strict_types=1);

const GT_WGS84_A = 6378137.0;
const GT_WGS84_F = 1 / 298.257223563;

// ---------------------------------------------------------------- lectura del GeoTIFF

/**
 * Lee un GeoTIFF RGB de 8 bits (teselas o franjas, sin compresión o deflate) y su georreferencia.
 * @return array{w:int,h:int,rows:array<int,string>,sx:float,sy:float,x0:float,y0:float,proj:array}
 *   rows[r] = cadena de w*3 bytes RGB; (x0, y0) = esquina superior izquierda; sx, sy = tamaño de píxel.
 */
function gt_read(string $file): array
{
    $d = @file_get_contents($file);
    if (false === $d || strlen($d) < 8) throw new RuntimeException("cannot read $file");
    $le = substr($d, 0, 2) === 'II';
    $u16 = fn(int $o): int => unpack($le ? 'v' : 'n', substr($d, $o, 2))[1];
    $u32 = fn(int $o): int => unpack($le ? 'V' : 'N', substr($d, $o, 4))[1];
    $f64 = function (int $o) use ($d, $le): float { $b = substr($d, $o, 8); return unpack('d', $le ? $b : strrev($b))[1]; };
    if ($u16(2) !== 42) throw new RuntimeException("$file: not a classic TIFF (BigTIFF is not supported)");
    $ifd = $u32(4); $n = $u16($ifd); $tags = [];
    $sizes = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 7 => 1, 11 => 4, 12 => 8, 16 => 8];
    for ($i = 0; $i < $n; $i++) {
        $p = $ifd + 2 + 12 * $i; $tag = $u16($p); $typ = $u16($p + 2); $cnt = $u32($p + 4);
        $len = ($sizes[$typ] ?? 1) * $cnt; $off = $len <= 4 ? $p + 8 : $u32($p + 8); $v = [];
        for ($k = 0; $k < $cnt && $typ !== 2; $k++) {
            $v[] = match ($typ) { 3 => $u16($off + 2 * $k), 4 => $u32($off + 4 * $k), 12 => $f64($off + 8 * $k), default => ord($d[$off + $k]) };
        }
        $tags[$tag] = $v;
    }
    $w = $tags[256][0]; $h = $tags[257][0];
    if (($tags[277][0] ?? 1) < 3 || ($tags[258][0] ?? 8) !== 8) throw new RuntimeException("$file: only 8-bit RGB images are supported");
    $spp = $tags[277][0]; $comp = $tags[259][0] ?? 1;
    if (!in_array($comp, [1, 8, 32946], true)) throw new RuntimeException("$file: compression $comp not supported (only none or deflate)");
    if (isset($tags[317]) && $tags[317][0] !== 1) throw new RuntimeException("$file: TIFF predictor not supported");
    $inflate = function (string $b) use ($comp, $file): string {
        if ($comp === 1) return $b;
        $r = @zlib_decode($b); if (false === $r) throw new RuntimeException("$file: corrupt deflate block"); return $r;
    };
    $rows = array_fill(0, $h, str_repeat("\0", $w * 3));
    if (isset($tags[322])) { // teselas
        $tw = $tags[322][0]; $th = $tags[323][0]; $tx = intdiv($w + $tw - 1, $tw);
        foreach ($tags[324] as $t => $off) {
            $buf = $inflate(substr($d, $off, $tags[325][$t])); $r0 = intdiv($t, $tx) * $th; $c0 = ($t % $tx) * $tw;
            $cw = min($tw, $w - $c0);
            for ($r = 0; $r < $th && $r0 + $r < $h; $r++) {
                $seg = gt_rgb(substr($buf, $r * $tw * $spp, $cw * $spp), $spp);
                $rows[$r0 + $r] = substr_replace($rows[$r0 + $r], $seg, $c0 * 3, $cw * 3);
            }
        }
    } else { // franjas
        $rps = $tags[278][0] ?? $h; $r0 = 0;
        foreach ($tags[273] as $s => $off) {
            $buf = $inflate(substr($d, $off, $tags[279][$s]));
            for ($r = 0; $r < $rps && $r0 + $r < $h; $r++) $rows[$r0 + $r] = gt_rgb(substr($buf, $r * $w * $spp, $w * $spp), $spp);
            $r0 += $rps;
        }
    }
    if (!isset($tags[33550], $tags[33922])) throw new RuntimeException("$file: no ModelPixelScale/ModelTiepoint (georeferencing)");
    [$sx, $sy] = $tags[33550]; [$ti, $tj, , $tx0, $ty0] = $tags[33922];
    $gk = []; $kd = $tags[34735] ?? []; $dbl = $tags[34736] ?? [];
    for ($k = 0; $k < ($kd[3] ?? 0); $k++) {
        [$key, $loc, $cnt, $val] = array_slice($kd, 4 + 4 * $k, 4);
        $gk[$key] = $loc === 0 ? $val : ($loc === 34736 ? $dbl[$val] : null);
    }
    $model = $gk[1024] ?? 0;
    if ($model === 2) {
        $proj = ['type' => 'geographic'];
    } elseif ($model === 1 && ($gk[3075] ?? 0) === 14) {
        if (isset($gk[2048]) && $gk[2048] !== 4326 && $gk[2048] !== 32767) throw new RuntimeException("$file: geographic CRS {$gk[2048]} not supported (WGS84 only)");
        $proj = ['type' => 'stereographic', 'lon0' => $gk[3088] ?? $gk[3080] ?? 0.0, 'lat0' => $gk[3089] ?? $gk[3081] ?? 0.0,
            'k0' => $gk[3092] ?? $gk[3093] ?? 1.0, 'fe' => $gk[3082] ?? 0.0, 'fn' => $gk[3083] ?? 0.0];
    } else {
        throw new RuntimeException("$file: projection not supported (ModelType $model, CoordTrans " . ($gk[3075] ?? '-') . '); supported: stereographic (14) and geographic');
    }
    return ['w' => $w, 'h' => $h, 'rows' => $rows, 'sx' => $sx, 'sy' => $sy, 'x0' => $tx0 - $ti * $sx, 'y0' => $ty0 + $tj * $sy, 'proj' => $proj];
}

/** Deja sólo los tres primeros canales de cada píxel. */
function gt_rgb(string $buf, int $spp): string
{
    if ($spp === 3) return $buf;
    $out = ''; for ($i = 0, $n = strlen($buf); $i < $n; $i += $spp) $out .= substr($buf, $i, 3);
    return $out;
}

/** Proyecta [lat, lon] (grados) a columna/fila de píxel (coordenadas continuas, 0 = borde superior izquierdo). */
function gt_project(array $g, float $lat, float $lon): array
{
    $p = $g['proj'];
    if ($p['type'] === 'geographic') return [($lon - $g['x0']) / $g['sx'], ($g['y0'] - $lat) / $g['sy']];
    // estereográfica elipsoidal, como PROJ «stere» en aspecto oblicuo (Snyder 1987, 21-24 y 21-25)
    static $cache = [];
    $key = $p['lat0'] . '|' . $p['lon0'];
    if (!isset($cache[$key])) {
        $e2 = GT_WGS84_F * (2 - GT_WGS84_F); $e = sqrt($e2); $phi1 = deg2rad($p['lat0']);
        $chi1 = gt_chi($phi1, $e); $m1 = cos($phi1) / sqrt(1 - $e2 * sin($phi1) ** 2);
        $cache[$key] = [$e, $chi1, $m1];
    }
    [$e, $chi1, $m1] = $cache[$key];
    $chi = gt_chi(deg2rad($lat), $e); $dl = deg2rad($lon - $p['lon0']);
    $A = 2 * GT_WGS84_A * $p['k0'] * $m1 / (cos($chi1) * (1 + sin($chi1) * sin($chi) + cos($chi1) * cos($chi) * cos($dl)));
    $x = $p['fe'] + $A * cos($chi) * sin($dl);
    $y = $p['fn'] + $A * (cos($chi1) * sin($chi) - sin($chi1) * cos($chi) * cos($dl));
    return [($x - $g['x0']) / $g['sx'], ($g['y0'] - $y) / $g['sy']];
}

/** Latitud conforme. */
function gt_chi(float $phi, float $e): float
{
    $s = sin($phi);
    return 2 * atan(tan(M_PI / 4 + $phi / 2) * ((1 - $e * $s) / (1 + $e * $s)) ** ($e / 2)) - M_PI / 2;
}

// ---------------------------------------------------------------- clasificación y rasterizado

/**
 * Clasifica cada píxel: "\1" cobertura, "\0" sin cobertura; devuelve también la máscara de válidos ("\1"/"\0").
 * Sin colores dados, por matiz: cobertura si R − G > 5, sin cobertura si G − R > 5, neutro (excluido) si no.
 * Con colores dados, el más cercano, y excluido si queda a medio camino.
 * @return array{0: array<int,string>, 1: array<int,string>}
 */
function gt_classify(array $g, ?array $covered = null, ?array $uncovered = null): array
{
    $P = []; $V = [];
    foreach ($g['rows'] as $r => $row) {
        $p = str_repeat("\0", $g['w']); $v = str_repeat("\1", $g['w']);
        for ($c = 0; $c < $g['w']; $c++) {
            $R = ord($row[3 * $c]); $G = ord($row[3 * $c + 1]); $B = ord($row[3 * $c + 2]);
            if ($covered === null) {
                if ($R - $G > 5) $p[$c] = "\1"; elseif ($G - $R <= 5) $v[$c] = "\0";
            } else {
                $dc = ($R - $covered[0]) ** 2 + ($G - $covered[1]) ** 2 + ($B - $covered[2]) ** 2;
                $du = ($R - $uncovered[0]) ** 2 + ($G - $uncovered[1]) ** 2 + ($B - $uncovered[2]) ** 2;
                if ($dc < 0.5 * $du) $p[$c] = "\1"; elseif ($du >= 0.5 * $dc) $v[$c] = "\0";
            }
        }
        $P[$r] = $p; $V[$r] = $v;
    }
    return [$P, $V];
}

/** Rasteriza los polígonos de un KML (todos los anillos, regla par-impar) en los centros de píxel de la malla. */
function gt_kml_raster(array $g, string $kmlFile): array
{
    $txt = @file_get_contents($kmlFile);
    if (false === $txt) throw new RuntimeException("cannot read $kmlFile");
    preg_match_all('#<coordinates>(.*?)</coordinates>#s', $txt, $m);
    $edges = []; // [ymin, ymax, x1, y1, x2, y2]
    foreach ($m[1] as $coords) {
        $pts = [];
        foreach (preg_split('/\s+/', trim($coords)) as $t) {
            if ($t === '') continue;
            [$lon, $lat] = array_map('floatval', explode(',', $t));
            $pts[] = gt_project($g, $lat, $lon);
        }
        for ($i = 0, $n = count($pts); $i < $n; $i++) {
            [$x1, $y1] = $pts[$i]; [$x2, $y2] = $pts[($i + 1) % $n];
            if ($y1 != $y2) $edges[] = [min($y1, $y2), max($y1, $y2), $x1, $y1, $x2, $y2];
        }
    }
    $byRow = array_fill(0, $g['h'], []); // cada lado en las filas que atraviesa
    foreach ($edges as $k => $e) for ($r = max(0, (int) floor($e[0] - 0.5)); $r <= min($g['h'] - 1, (int) ceil($e[1] - 0.5)); $r++) $byRow[$r][] = $k;
    $K = [];
    for ($r = 0; $r < $g['h']; $r++) {
        $yc = $r + 0.5; $xs = []; $row = str_repeat("\0", $g['w']);
        foreach ($byRow[$r] as $k) {
            [, , $x1, $y1, $x2, $y2] = $edges[$k];
            if (($y1 > $yc) !== ($y2 > $yc)) $xs[] = $x1 + ($yc - $y1) * ($x2 - $x1) / ($y2 - $y1);
        }
        sort($xs);
        for ($i = 0; $i + 1 < count($xs); $i += 2) {
            $a = max(0, (int) ceil($xs[$i] - 0.5)); $b = min($g['w'] - 1, (int) floor($xs[$i + 1] - 0.5));
            if ($b >= $a) $row = substr_replace($row, str_repeat("\1", $b - $a + 1), $a, $b - $a + 1);
        }
        $K[$r] = $row;
    }
    return $K;
}

// ---------------------------------------------------------------- comparación

/** Excluye (en $V) los trazos finos de «cobertura» ausentes en BERTA que cruzan media imagen: líneas del mapa. */
function gt_exclude_lines(array $g, array $P, array $K, array &$V): int
{
    $w = $g['w']; $h = $g['h']; $seen = []; $excl = 0;
    for ($r = 0; $r < $h; $r++) for ($c = 0; $c < $w; $c++) {
        if ($P[$r][$c] !== "\1" || $K[$r][$c] === "\1" || $V[$r][$c] === "\0" || isset($seen[$r * $w + $c])) continue;
        $st = [[$r, $c]]; $seen[$r * $w + $c] = true; $pix = []; $r0 = $r1 = $r; $c0 = $c1 = $c;
        while ($st) {
            [$y, $x] = array_pop($st); $pix[] = [$y, $x]; $r0 = min($r0, $y); $r1 = max($r1, $y); $c0 = min($c0, $x); $c1 = max($c1, $x);
            for ($dy = -1; $dy <= 1; $dy++) for ($dx = -1; $dx <= 1; $dx++) {
                $yy = $y + $dy; $xx = $x + $dx;
                if ($yy < 0 || $yy >= $h || $xx < 0 || $xx >= $w || isset($seen[$yy * $w + $xx])) continue;
                if ($P[$yy][$xx] === "\1" && $K[$yy][$xx] !== "\1" && $V[$yy][$xx] === "\1") { $seen[$yy * $w + $xx] = true; $st[] = [$yy, $xx]; }
            }
        }
        $span = max($r1 - $r0, $c1 - $c0) + 1;
        if ($span > min($w, $h) / 2 && count($pix) / $span <= 3) {
            foreach ($pix as [$y, $x]) $V[$y][$x] = "\0";
            $excl += count($pix);
        }
    }
    return $excl;
}

/** Cuenta [tp, fp, fn, tn] comparando K[r][c] con P[r+dy][c+dx] sobre los píxeles válidos. */
function gt_counts(array $g, array $P, array $K, array $V, int $dx = 0, int $dy = 0): array
{
    $w = $g['w']; $tp = $fp = $fn = $tn = 0;
    for ($r = 0; $r < $g['h']; $r++) {
        $rr = $r + $dy; if ($rr < 0 || $rr >= $g['h']) continue;
        $a = max(0, -$dx); $len = $w - abs($dx);
        $k = substr($K[$r], $a, $len); $p = substr($P[$rr], $a + $dx, $len); $v = substr($V[$rr], $a + $dx, $len);
        $x = $k ^ $p;
        $tp += substr_count($k & $p & $v, "\1"); $fp += substr_count($x & $k & $v, "\1");
        $fn += substr_count($x & $p & $v, "\1"); $tn += substr_count($v, "\1");
    }
    return [$tp, $fp, $fn, $tn - $tp - $fp - $fn];
}

/**
 * Compara una rasterización de BERTA con la clasificación del GeoTIFF.
 * @return array métricas: agreement, iou, kappa, both, only_berta, only_predict, excluded, area_berta_km2,
 *   area_predict_km2, best_shift [dx, dy], mismatch_within_1px (fracción), reach_km por octante (si hay radar)
 */
function gt_compare(array $g, array $P, array $V, array $K, ?array $radar = null): array
{
    gt_exclude_lines($g, $P, $K, $V); // líneas del mapa, además de los píxeles neutros ya excluidos
    $excluded = 0; foreach ($V as $v) $excluded += substr_count($v, "\0");
    [$tp, $fp, $fn, $tn] = gt_counts($g, $P, $K, $V);
    $n = $tp + $fp + $fn + $tn; $acc = ($tp + $tn) / $n;
    $pe = (($tp + $fp) * ($tp + $fn) + ($fn + $tn) * ($fp + $tn)) / ($n * $n);
    $best = [0, 0]; $bestIou = $tp / max(1, $tp + $fp + $fn);
    for ($dy = -5; $dy <= 5; $dy++) for ($dx = -5; $dx <= 5; $dx++) {
        if (!$dx && !$dy) continue;
        [$a, $b, $c] = gt_counts($g, $P, $K, $V, $dx, $dy); $iou = $a / max(1, $a + $b + $c);
        if ($iou > $bestIou + 1e-12) { $bestIou = $iou; $best = [$dx, $dy]; }
    }
    // distancia de cada discrepancia al borde de PREDICT (≤ 1 píxel = efecto de la resolución)
    $near = 0; $mis = 0;
    for ($r = 0; $r < $g['h']; $r++) for ($c = 0; $c < $g['w']; $c++) {
        if ($V[$r][$c] !== "\1" || $K[$r][$c] === $P[$r][$c]) continue;
        $mis++; $v = $P[$r][$c];
        for ($rr = max(0, $r - 1); $rr <= min($g['h'] - 1, $r + 1); $rr++) for ($cc = max(0, $c - 1); $cc <= min($g['w'] - 1, $c + 1); $cc++)
            if ($P[$rr][$cc] !== $v) { $near++; break 2; }
    }
    $pxArea = function (int $r) use ($g): float {
        if ($g['proj']['type'] !== 'geographic') return $g['sx'] * $g['sy'] / 1e6;
        $lat = deg2rad($g['y0'] - ($r + 0.5) * $g['sy']);
        return ($g['sx'] * 111.320 * cos($lat)) * ($g['sy'] * 110.574);
    };
    $aB = $aP = 0.0; $reach = null;
    if ($radar !== null) { $reach = array_fill(0, 8, 0.0); [$xr, $yr] = gt_project($g, $radar[0], $radar[1]); }
    for ($r = 0; $r < $g['h']; $r++) {
        $pa = $pxArea($r); $aB += $pa * substr_count($K[$r] & $V[$r], "\1"); $aP += $pa * substr_count($P[$r] & $V[$r], "\1");
        if ($reach === null) continue;
        for ($c = 0; $c < $g['w']; $c++) {
            if ($P[$r][$c] !== "\1" || $V[$r][$c] !== "\1") continue;
            $az = fmod(rad2deg(atan2($c + 0.5 - $xr, $yr - ($r + 0.5))) + 360, 360);
            $o = intdiv((int) fmod($az + 22.5, 360), 45);
            $reach[$o] = max($reach[$o], hypot($c + 0.5 - $xr, $r + 0.5 - $yr) * sqrt($pa));
        }
    }
    return ['agreement' => $acc, 'iou' => $tp / max(1, $tp + $fp + $fn), 'kappa' => ($acc - $pe) / (1 - $pe),
        'both' => $tp, 'only_berta' => $fp, 'only_predict' => $fn, 'excluded' => $excluded,
        'area_berta_km2' => $aB, 'area_predict_km2' => $aP, 'best_shift' => $best,
        'mismatch_within_1px' => $mis ? $near / $mis : 1.0, 'reach_km' => $reach];
}

/** Lee el GeoTIFF, rasteriza el KML y compara; $case puede traer covered_rgb/uncovered_rgb. */
function gt_compare_files(string $tif, string $kml, ?array $radar = null, array $case = []): array
{
    $g = gt_read($tif);
    [$P, $V] = gt_classify($g, $case['covered_rgb'] ?? null, $case['uncovered_rgb'] ?? null);
    return gt_compare($g, $P, $V, gt_kml_raster($g, $kml), $radar);
}

/** ¿Cumple el caso sus umbrales? Devuelve la lista de incumplimientos (vacía si pasa). */
function gt_failures(array $m, array $case): array
{
    $f = [];
    if ($m['iou'] < ($case['min_iou'] ?? 0.995)) $f[] = sprintf('IoU %.4f < %.4f', $m['iou'], $case['min_iou'] ?? 0.995);
    if ($m['agreement'] < ($case['min_agreement'] ?? 0.998)) $f[] = sprintf('agreement %.4f < %.4f', $m['agreement'], $case['min_agreement'] ?? 0.998);
    $ms = $case['max_shift_px'] ?? 0;
    if (abs($m['best_shift'][0]) > $ms || abs($m['best_shift'][1]) > $ms) $f[] = sprintf('best shift (%d, %d) px > %d', $m['best_shift'][0], $m['best_shift'][1], $ms);
    return $f;
}

/** Una línea legible con las métricas. */
function gt_summary(array $m): string
{
    return sprintf('agreement %.3f%%, IoU %.3f%%, kappa %.4f, only BERTA %d / only PREDICT %d px, areas %.0f / %.0f km2, shift (%d, %d), %.1f%% of mismatches within 1 px of the edge',
        100 * $m['agreement'], 100 * $m['iou'], $m['kappa'], $m['only_berta'], $m['only_predict'], $m['area_berta_km2'], $m['area_predict_km2'],
        $m['best_shift'][0], $m['best_shift'][1], 100 * $m['mismatch_within_1px']);
}

/** Casos de tests/predict/cases.json. */
function gt_cases(): array
{
    $f = __DIR__ . '/predict/cases.json';
    $c = json_decode((string) @file_get_contents($f), true);
    if (!is_array($c)) throw new RuntimeException("cannot read $f");
    return $c;
}

/**
 * Cobertura de BERTA a una altura en pies que no es un nivel de vuelo entero (casos con "height_ft"), con el
 * código de $root: ver tests/predict/berta_altura.php. Devuelve false si no la produce.
 */
function gt_berta_kml_altura(string $root, string $radar, float $pies, string $kml): bool
{
    $cmd = 'BERTA_WORK=' . escapeshellarg($root) . ' ' . escapeshellarg(PHP_BINARY) . ' ' .
        escapeshellarg(__DIR__ . '/predict/berta_altura.php') . ' ' . escapeshellarg($radar) . ' ' .
        escapeshellarg((string) $pies) . ' ' . escapeshellarg($kml) . ' 2>/dev/null';
    exec($cmd, $out, $rc);
    return 0 === $rc && is_file($kml);
}

/** Nombre del caso: «FL010», con height_ft «3 ft» y en los de bandas AGL el GeoTIFF. */
function gt_case_label(array $case): string
{
    if (gt_is_agl_bands($case)) return 'AGL ' . $case['geotiff'];
    return isset($case['height_ft']) ? "{$case['height_ft']} ft" : sprintf('FL%03d', $case['fl']);
}

/** ¿Es un caso de mapa 2.5D de altura mínima sobre el terreno («type": "agl_bands")? */
function gt_is_agl_bands(array $case): bool
{
    return ($case['type'] ?? null) === 'agl_bands';
}

/**
 * Cuentas de los casos de bandas AGL de un radar con el código de $root (tests/predict/berta_agl_bandas.php), en
 * una sola llamada para que compartan el perfil de terreno: [geotiff => ['mar' => [n, misma, una], 'tierra' =>
 * ...]]. Devuelve null si no hay DTED (BERTA_DTED) y false si el script falla.
 */
function gt_agl_bands_counts(string $root, string $radar, array $cases): array|false|null
{
    $args = '';
    foreach ($cases as $c) $args .= ' ' . escapeshellarg(__DIR__ . "/predict/{$c['geotiff']}:" . ($c['step_m'] ?? 500) . ':' . ($c['max_km'] ?? 470));
    $cmd = 'BERTA_WORK=' . escapeshellarg($root) . ' ' . escapeshellarg(PHP_BINARY) . ' ' .
        escapeshellarg(__DIR__ . '/predict/berta_agl_bandas.php') . ' ' . escapeshellarg($radar) . $args . ' 2>/dev/null';
    exec($cmd, $out, $rc);
    if (3 === $rc) return null;
    $r = 0 === $rc ? json_decode(implode('', $out), true) : null;
    return is_array($r) ? $r : false;
}

/** Incumplimientos de un caso de bandas AGL (umbrales min_same y min_within_one por "sea" y "land"). */
function gt_agl_bands_failures(array $counts, array $case): array
{
    $f = [];
    foreach (['sea' => 'mar', 'land' => 'tierra'] as $zona => $clave) {
        $c = $counts[$clave] ?? ['n' => 0];
        if (!isset($case['min_same'][$zona])) continue;
        if ($c['n'] < 1000) { $f[] = "$zona: only {$c['n']} samples"; continue; }
        foreach (['min_same' => 'misma', 'min_within_one' => 'una'] as $umbral => $k) {
            $v = $c[$k] / $c['n'];
            if (isset($case[$umbral][$zona]) && $v < $case[$umbral][$zona]) $f[] = sprintf('%s %s %.4f < %.4f', $zona, $umbral === 'min_same' ? 'same band' : 'within one band', $v, $case[$umbral][$zona]);
        }
    }
    return $f;
}

/** Una línea con las cuentas de un caso de bandas AGL. */
function gt_agl_bands_summary(array $counts): string
{
    $p = [];
    foreach (['sea' => 'mar', 'land' => 'tierra'] as $zona => $clave) {
        $c = $counts[$clave] ?? ['n' => 0];
        if ($c['n'] > 0) $p[] = sprintf('%s same band %.4f, within one %.4f (%d)', $zona, $c['misma'] / $c['n'], $c['una'] / $c['n'], $c['n']);
    }
    return implode('; ', $p);
}

/** Posición del radar (grados) desde su .rdb. */
function gt_radar_position(string $root, string $radar): ?array
{
    $f = "$root/spain.tsk/radar_data.rbk/$radar.rdb"; if (!is_file($f)) return null;
    $txt = (string) file_get_contents($f); $dms = function (string $k) use ($txt): ?float {
        if (!preg_match('/^' . $k . ': "(\d+):(\d+):([\d.]+)([NSEW])"/m', $txt, $m)) return null;
        $v = $m[1] + $m[2] / 60 + (float) $m[3] / 3600; return in_array($m[4], ['S', 'W'], true) ? -$v : $v;
    };
    $lat = $dms('radarLatitude'); $lon = $dms('radarLongitude');
    return ($lat === null || $lon === null) ? null : [$lat, $lon];
}

// ---------------------------------------------------------------- ejecución directa

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    ini_set('memory_limit', '2G');
    $o = getopt('', ['tif:', 'kml:', 'lat:', 'lon:', 'root:', 'tmp:', 'keep']);
    if (isset($o['tif'], $o['kml'])) {
        $radar = isset($o['lat'], $o['lon']) ? [(float) $o['lat'], (float) $o['lon']] : null;
        $m = gt_compare_files($o['tif'], $o['kml'], $radar);
        echo gt_summary($m), "\n";
        if ($m['reach_km']) echo 'PREDICT reach by octant N..NW (km): ', implode(' ', array_map(fn($v) => round($v), $m['reach_km'])), "\n";
        exit(0);
    }
    $root = realpath($o['root'] ?? dirname(__DIR__));
    $tmp = $o['tmp'] ?? __DIR__ . '/.tmp/predict';
    $fail = 0;
    $agl = [];
    foreach (gt_cases() as $case) if (gt_is_agl_bands($case)) $agl[$case['radar']][] = $case;
    foreach ($agl as $radar => $casos) {
        $cuentas = gt_agl_bands_counts($root, $radar, $casos);
        foreach ($casos as $case) {
            $label = gt_case_label($case);
            if (null === $cuentas) { printf("skip %s %s: no DTED (BERTA_DTED)\n", $radar, $label); continue; }
            $c = $cuentas[basename($case['geotiff'])] ?? null;
            if (false === $cuentas || null === $c) { printf("FAIL %s %s: berta_agl_bandas.php failed\n", $radar, $label); $fail++; continue; }
            $f = gt_agl_bands_failures($c, $case);
            printf("%s %s %s: %s%s\n", $f ? 'FAIL' : 'ok  ', $radar, $label, gt_agl_bands_summary($c), $f ? ' -- ' . implode('; ', $f) : '');
            if ($f) $fail++;
        }
    }
    foreach (gt_cases() as $case) {
        if (gt_is_agl_bands($case)) continue;
        $label = gt_case_label($case);
        $ws = "$tmp/{$case['radar']}-" . str_replace(' ', '', $label);
        if (is_dir($ws)) exec('rm -rf ' . escapeshellarg($ws));
        mkdir($ws, 0775, true);
        if (isset($case['height_ft'])) { // altura que no es un nivel entero: calculosFL() directamente
            $kml = "$ws/berta.kml";
            $rc = gt_berta_kml_altura($root, $case['radar'], (float) $case['height_ft'], $kml) ? 0 : 1;
        } else {
            foreach (scandir($root) as $f) {
                if (in_array($f, ['.', '..', '.git', 'cache', 'RESULTADOS', 'resultados', 'tests', 'docs'], true)) continue;
                symlink("$root/$f", "$ws/$f");
            }
            $cmd = escapeshellarg(PHP_BINARY) . ' main.php -r ' . escapeshellarg($case['radar']) . ' -s ' . (int) $case['fl'] . ' -z -f';
            exec('cd ' . escapeshellarg($ws) . " && $cmd 2>&1", $out, $rc);
            $kml = sprintf('%s/RESULTADOS/MONO/%03d/%s-FL%03d.kml', $ws, $case['fl'], $case['radar'], $case['fl']);
        }
        if ($rc !== 0 || !is_file($kml)) { printf("FAIL %s %s: BERTA did not produce %s\n", $case['radar'], $label, $kml); $fail++; continue; }
        $m = gt_compare_files(__DIR__ . '/predict/' . $case['geotiff'], $kml, gt_radar_position($root, $case['radar']), $case);
        $f = gt_failures($m, $case);
        printf("%s %s %s vs %s: %s%s\n", $f ? 'FAIL' : 'ok  ', $case['radar'], $label, $case['geotiff'], gt_summary($m), $f ? ' -- ' . implode('; ', $f) : '');
        if ($f) $fail++;
        if (!isset($o['keep'])) exec('rm -rf ' . escapeshellarg($ws));
    }
    exit($fail ? 1 : 0);
}
