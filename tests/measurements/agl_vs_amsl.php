<?php
/**
 * Cobertura AGL frente a la cobertura AMSL ya existente: ¿coinciden punto a punto?
 *
 * Un punto del radial con terreno T tiene cobertura a h metros sobre el terreno si y sólo si la tiene al nivel
 * AMSL T + h. La cobertura AGL (intervalos_agl()) se calcula con la holgura V − T sobre el perfil de terreno;
 * la AMSL, con los cruces de calcula_cruces(), que no sabe nada del DTED. Para puntos al azar del perfil AGL se
 * comparan las dos respuestas, la mitad en puntos con cobertura AGL y la otra mitad sin ella. Comprueba V sobre
 * la cuerda, el alcance y la construcción de intervalos, pero no el terreno (eso es dted_vs_screening.php) ni el
 * resultado frente a PREDICT (el GeoTIFF AGL).
 *
 * Diferencias esperadas: los puntos a menos de 50 m de un borde (los bordes AGL se interpolan entre puntos de
 * malla) se descartan; más allá del último nodo del screening la AMSL sigue con el muro de create_muro() y la
 * AGL se para, así que esos puntos tampoco cuentan. Sin cono en ninguno de los dos.
 *
 * Uso: php tests/measurements/agl_vs_amsl.php [radar1,...] [muestras por nivel] > salida.txt
 *      BERTA_DTED=/ruta (por defecto /mnt/geo/10_COPERNICUS)
 */
require __DIR__ . '/bootstrap.php';
requires('intervalos_agl', 'AGL coverage (inc.agl.php)');

$dted = dted_predict(getenv('BERTA_DTED') ?: '/mnt/geo/10_COPERNICUS');
$names = explode(',', $argv[1] ?? 'aspontes,sesolles,paracuellos1');
$muestras = (int) ($argv[2] ?? 300);
mt_srand(1);

/** ¿Está $x en alguno de los intervalos, y a qué distancia del borde más cercano (NM)? */
function dentro(array $iv, float $x): array
{
    $cerca = INF; $in = false;
    foreach ($iv as [$s, $e]) {
        if ($x >= $s && $x <= $e) $in = true;
        $cerca = min($cerca, abs($x - $s), abs($x - $e));
    }
    return [$in, $cerca];
}

foreach ($names as $name) {
    $r = loadRadar($name);
    $hA = $r['screening']['towerHeight'] + $r['screening']['terrainHeight'];
    $perfil = array_values(perfil_agl($r, $dted));
    $margen = 50 / BERTA_MILLA_NAUTICA_EN_METROS;
    printf("%s (antena a %.0f m)\n", $name, $hA);
    foreach ([30, 300, 1000] as $hft) {
        $hm = $hft * BERTA_FEET_TO_METERS;
        $agl = intervalos_agl($r, $hm, $dted);
        $n = $iguales = $descartados = 0; $cub = 0; $malas = [];
        while ($n < $muestras) {
            $j = mt_rand(0, count($perfil) - 1);
            $d = unpack('g*', $perfil[$j]['d']); $t = unpack('g*', $perfil[$j]['t']);
            $i = mt_rand(2, count($d));
            $x = $d[$i] / BERTA_MILLA_NAUTICA_EN_METROS;
            $flm = $t[$i] + $hm;
            $amsl = intervalos_desde_cruces(calcula_cruces($r, $flm), $flm >= $hA)[$j];
            [$inA, $cercaA] = dentro($agl[$j], $x);
            [$inM, $cercaM] = dentro($amsl, $x);
            $ultimo = $d[count($d)] / BERTA_MILLA_NAUTICA_EN_METROS;
            if (min($cercaA, $cercaM) < $margen || $x > $ultimo - $margen) { $descartados++; continue; }
            if ($inA !== ($n % 2 === 0)) continue;               // la mitad de las muestras, con cobertura AGL
            $n++;
            if ($inA === $inM) $iguales++; else $malas[] = sprintf('j=%d %.2f NM T=%.0f m: AGL %s, AMSL %s', $j, $x, $t[$i], $inA ? 'sí' : 'no', $inM ? 'sí' : 'no');
            if ($inA) $cub++;
        }
        printf("  %4d ft AGL: %d/%d puntos coinciden (%d con cobertura), %d descartados junto a un borde\n", $hft, $iguales, $n, $cub, $descartados);
        foreach (array_slice($malas, 0, 5) as $m) echo "      $m\n";
    }
}
