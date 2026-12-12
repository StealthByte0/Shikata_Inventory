<?php
namespace App\Services;

use App\Core\{Config, Database as DB};

/**
 * CSD · permisos de archivos en segundo plano para servidores grandes (físicos, HANA, RAC…).
 *
 * En esos servidores la búsqueda de archivos world-writable / sin dueño / directorios sin sticky bit no termina dentro de la
 * medición normal y esos 3 controles quedan en ERROR («no evaluado»). Aquí se corre sola, como corrida aparte que no bloquea
 * a las demás (parámetro segundo_plano), con un tope largo y asíncrona en el servidor (ansible/csd_permisos.yml).
 * Al terminar se parcha el resultado CRUDO de la última medición del servidor y se vuelve a normalizar con el catálogo
 * y los valores acordados vigentes, igual que «Re-evaluar»: el % se recalcula solo.
 */
class CsdPermisos
{
    /** Revisiones crudas del playbook CSD que dependen de la búsqueda: prefijo => qué revisa */
    public const REVISIONES = ['WW' => 'archivos world-writable', 'UO' => 'archivos sin dueño o grupo', 'ST' => 'directorios world-writable sin sticky bit'];

    /** Tope de la búsqueda en segundo plano (s) */
    public static function limite(): int { return max(900, (int) Config::get('csd_permisos_lim', 10800)); }

    /** Tope corto de la búsqueda dentro de la medición normal cuando se pide terminar en segundo plano (s) */
    public static function limiteRapido(): int { return max(15, (int) Config::get('csd_find_rapido', 60)); }

    /** Última medición OK (del estándar en uso) de cada servidor que tiene alguna de las 3 revisiones sin evaluar: [servidor_id => medición] */
    public static function pendientes(int $cuenta, ?array $soloIds = null): array
    {
        $out = [];
        $meds = DB::all("SELECT m.* FROM csd_mediciones m JOIN (SELECT servidor_id, MAX(id) id FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? AND estado = 'ok' GROUP BY servidor_id) u ON u.id = m.id
                         WHERE m.crudo IS NOT NULL AND (m.crudo LIKE '%\"WW.%' OR m.crudo LIKE '%\"UO.%' OR m.crudo LIKE '%\"ST.%')", [$cuenta, (int) Csd::est()['id']]);
        foreach ($meds as $m) {
            if ($soloIds !== null && !in_array((int) $m['servidor_id'], $soloIds, true)) continue;
            foreach (json_decode((string) $m['crudo'], true) ?: [] as $r)
                if (isset(self::REVISIONES[strtok((string) ($r['id'] ?? ''), '.')]) && ($r['status'] ?? '') === 'ERROR') { $out[(int) $m['servidor_id']] = $m; break; }
        }
        return $out;
    }

    /** Lanza la corrida en segundo plano (no bloquea a las demás). Devuelve su id. */
    public static function lanzar(int $cuenta, array $ids, bool $prod, ?int $cred, int $estandar): int
    {
        return Trabajos::lanzar($cuenta, 'csd', ['accion' => 'permisos', 'segundo_plano' => 1, 'servidores' => array_values(array_map('intval', $ids)),
                                                  'prod' => $prod ? 1 : 0, 'credencial_id' => $cred, 'estandar_id' => $estandar], true);
    }

    /** Corrida tipo csd / accion permisos (bin/trabajo.php) */
    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        if ($e = Recoleccion::disponible()) throw new \RuntimeException($e);
        $est = Csd::usar(!empty($par['estandar_id']) ? (int) $par['estandar_id'] : Estandar::defecto($cuenta)['id']);
        if ($est['motor'] !== 'playbook') return 'Permisos en segundo plano: solo aplica a CSD con playbook';
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        [$sel, $saltados] = Csd::seleccionar($cuenta, $par['servidores'] ?? [], !empty($par['prod']), $cred);
        $pend = self::pendientes($cuenta, array_keys($sel));
        foreach ($sel as $id => $s) if (!isset($pend[$id])) { $saltados[] = "{$s['hostname']}: su última medición ya tiene los permisos evaluados (o no tiene medición)"; unset($sel[$id]); }
        $lim = self::limite();
        $log("Permisos de archivos en segundo plano · {$est['nombre']} · " . count($sel) . ' servidor(es) · tope ' . round($lim / 3600, 1) . ' h por servidor · solo lectura, no deja nada en el servidor');
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'Permisos en segundo plano: ningún servidor pendiente';
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_perm"; @mkdir("$dir/out", 0700, true);
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = fn(string $fase) => Progreso::escribir($corrida, ['tipo' => 'csd', 'fase' => $fase, 'tareas' => 3, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        $escribir('Buscando archivos (puede tardar horas en servidores grandes)…');
        $extra = json_encode(['perm_lim' => $lim, 'perm_out' => "$dir/out"]) . "\n";
        $ok = 0; $pb = null;
        try {
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/csd_permisos.yml', BASE_PATH . '/ansible', $dir, $extra, $log, $escribir);
            $escribir('Actualizando las mediciones…');
            $pb = Csd::materializar();
            foreach ($sel as $id => $s) {
                $f = "$dir/out/s$id.txt";
                if (!is_file($f)) { $log("  ✖ {$s['hostname']}: " . ($fallos[$id] ?? 'no devolvió resultado')); continue; }
                $m = DB::one('SELECT * FROM csd_mediciones WHERE id = ?', [$pend[$id]['id']]);
                $antes = $m['pct'];
                [$crudo, $res] = self::parchar((string) $m['crudo'], (string) file_get_contents($f), $lim);
                DB::run('UPDATE csd_mediciones SET crudo = ? WHERE id = ?', [$crudo, $m['id']]);
                $m['crudo'] = $crudo;
                if ($e = Csd::renormalizar($m, $pb)) { $log("  ✖ {$s['hostname']}: no se pudo re-evaluar: $e"); continue; }
                $ok++;
                $despues = DB::val('SELECT pct FROM csd_mediciones WHERE id = ?', [$m['id']]);
                $log("  ✔ {$s['hostname']}: $res · medición #{$m['id']} {$antes} % → {$despues} %");
            }
        } finally {
            if ($pb) Csd::borrarDir($pb);
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        return "Permisos en segundo plano: $ok de " . count($sel) . ' servidor(es) evaluados' . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    /**
     * Cambia en el crudo las 3 revisiones según la salida de la búsqueda (mismas reglas que el playbook: si encontró algo es FAIL;
     * si se cortó sin hallazgos sigue en ERROR, nunca PASS). Devuelve [crudo nuevo, resumen legible].
     */
    public static function parchar(string $crudo, string $salida, int $lim): array
    {
        $l = preg_split('/\R/', $salida); $lst = ['WWF' => [], 'UNO' => []]; $n = ['WWF' => 0, 'UNO' => 0, 'STK' => 0]; $rc = 999;
        foreach ($l as $x) {
            if (preg_match('/^(WWF|UNO) (.+)$/', $x, $m)) $lst[$m[1]][] = $m[2];
            elseif (preg_match('/^(WWF|UNO|STK)_COUNT (\d+)/', $x, $m)) $n[$m[1]] = (int) $m[2];
            elseif (preg_match('/^FIND_RC (\d+)/', $x, $m)) $rc = (int) $m[1];
        }
        $cortado = in_array($rc, [124, 137, 999], true);
        $nota = 'not evaluated: the background file search did not finish in ' . $lim . ' s';
        $corta = fn(array $a) => mb_strimwidth(implode("\n", $a), 0, 120, '...');
        $d = json_decode($crudo, true) ?: [];
        foreach ($d as &$r) {
            switch (strtok((string) ($r['id'] ?? ''), '.')) {
                case 'WW': $r['status'] = $lst['WWF'] ? 'FAIL' : ($cortado ? 'ERROR' : 'PASS'); $r['current'] = $lst['WWF'] ? $corta($lst['WWF']) : ($cortado ? $nota : 'none found'); break;
                case 'UO': $r['status'] = $lst['UNO'] ? 'FAIL' : ($cortado ? 'ERROR' : 'PASS'); $r['current'] = $lst['UNO'] ? $corta($lst['UNO']) : ($cortado ? $nota : 'none found'); break;
                case 'ST': $r['status'] = $n['STK'] ? 'FAIL' : ($cortado ? 'ERROR' : 'PASS'); $r['current'] = ($n['STK'] || !$cortado) ? $n['STK'] . ' dirs missing sticky bit' : $nota; break;
            }
        }
        unset($r);
        $res = ($cortado ? 'búsqueda cortada por el tope' : 'búsqueda completa') . ": {$n['WWF']} world-writable, {$n['UNO']} sin dueño, {$n['STK']} dirs sin sticky";
        return [json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), $res];
    }
}
