<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Motor OpenSCAP de los estándares CIS (Nivel 1 / Nivel 2). Solo lectura: nunca instala paquetes ni remedia.
 * - validar(): revisa los requisitos de cada servidor (sudo, openscap-scanner, scap-security-guide, datastream de su RHEL,
 *   perfil CIS y espacio en /dev/shm) y los guarda en servidores.oscap_*.
 * - medir(): corre «oscap xccdf eval» del perfil en /dev/shm, trae el resultado, borra los temporales y lo guarda como medición.
 */
class Oscap
{
    public const PAQUETES = 'openscap-scanner scap-security-guide';
    public const ESTADOS = [
        'listo'       => ['Listo para escanear', 'success'],
        'falta'       => ['Falta OpenSCAP', 'danger'],
        'sin_ds'      => ['Sin datastream para su RHEL', 'danger'],
        'sin_perfil'  => ['Su SSG no trae el perfil CIS', 'warning'],
        'sin_espacio' => ['Poco espacio en /dev/shm', 'warning'],
        'sin_sudo'    => ['Sin acceso o sin sudo', 'danger'],
    ];

    private static function playbook(): string { return BASE_PATH . '/ansible/oscap/site.yml'; }

    /** Cuántos servidores medibles hay en cada estado de requisitos (null = sin validar) */
    public static function resumen(int $cuenta): array
    {
        $r = ['total' => 0, 'sin_validar' => 0] + array_fill_keys(array_keys(self::ESTADOS), 0);
        foreach (Csd::medibles($cuenta) as $s) {
            if ($s['motivo']) continue;
            $r['total']++;
            $e = $s['oscap_estado'] ?? null;
            $r[$e && isset(self::ESTADOS[$e]) ? $e : 'sin_validar']++;
        }
        return $r;
    }

    /** Estado y detalle a partir de lo que reportó el playbook (o del fallo de Ansible) */
    public static function estadoDe(?array $req, ?string $fallo, string $perfil): array
    {
        if (!$req) return ['sin_sudo', $fallo ?: 'No respondió'];
        if ($req['falta'] ?? []) return ['falta', 'Faltan: ' . implode(', ', $req['falta']) . '. Instálalos (yum/dnf install ' . self::PAQUETES . ') y vuelve a validar.'];
        if (!filter_var($req['ds_existe'] ?? false, FILTER_VALIDATE_BOOL)) return ['sin_ds', "No existe {$req['ds']}: el scap-security-guide instalado no cubre esta versión de RHEL."];
        if (!filter_var($req['perfil_existe'] ?? false, FILTER_VALIDATE_BOOL)) return ['sin_perfil', "El datastream no trae el perfil $perfil; actualiza scap-security-guide ({$req['ssg']})."];
        if ((int) ($req['libre_mb'] ?? 0) < 300) return ['sin_espacio', "Solo {$req['libre_mb']} MB libres en /dev/shm (se necesitan 300)."];
        return ['listo', trim(($req['ssg'] ?? '') . ' · ' . (int) $req['libre_mb'] . ' MB libres en /dev/shm', ' ·')];
    }

    /** Corrida «Validar requisitos»: solo lectura, no instala nada */
    public static function validar(int $corrida, int $cuenta, array $ids, bool $prod, callable $log, ?int $credForzada): string
    {
        $est = Csd::est();
        [$sel, $saltados] = Csd::seleccionar($cuenta, $ids, $prod, $credForzada);
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'OpenSCAP: ningún servidor que validar' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');
        $log('Validando requisitos de OpenSCAP en ' . count($sel) . " servidor(es) para {$est['nombre']} (solo lectura: no se instala nada)…");
        $listos = 0;
        self::correr($corrida, $cuenta, $sel, $credForzada, false, $log, function (int $id, array $s, ?array $req, ?string $fallo) use ($est, $log, &$listos) {
            [$e, $d] = self::estadoDe($req, $fallo, (string) $est['perfil']);
            DB::run("UPDATE servidores SET oscap_estado = ?, oscap_detalle = ?, oscap_revisado_en = datetime('now','localtime') WHERE id = ?", [$e, mb_substr($d, 0, 600), $id]);
            if ($e === 'listo') $listos++;
            $log(($e === 'listo' ? '  ✔ ' : '  ✖ ') . "{$s['hostname']}: " . self::ESTADOS[$e][0] . " — $d");
        });
        $n = count($sel);
        return "OpenSCAP: $listos de $n listo(s) para escanear" . ($n - $listos ? ', ' . ($n - $listos) . ' necesitan OpenSCAP o acceso' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    /** Medición con el perfil CIS del estándar en uso ($sel ya viene filtrado por Csd::seleccionar) */
    public static function medir(int $corrida, int $cuenta, array $sel, array $saltados, callable $log, ?int $credForzada): string
    {
        $est = Csd::est();
        // Los que ya sabemos que no tienen OpenSCAP no se intentan: se avisa qué falta
        foreach ($sel as $id => $s) {
            $e = $s['oscap_estado'] ?? null;
            if ($e && $e !== 'listo' && $e !== 'sin_sudo') {
                $saltados[] = "{$s['hostname']}: se necesita OpenSCAP — {$s['oscap_detalle']}";
                $log("  · se salta {$s['hostname']}: se necesita OpenSCAP (" . self::ESTADOS[$e][0] . ')');
                unset($sel[$id]);
            }
        }
        if (!$sel) return "{$est['nombre']}: ningún servidor listo para OpenSCAP" . ($saltados ? ' (' . count($saltados) . ' saltados; valida los requisitos)' : '');
        $log("{$est['nombre']}: " . count($sel) . " servidor(es) con OpenSCAP, perfil {$est['perfil']} (solo lectura; los que no tengan OpenSCAP se reportan y no se tocan)");
        $ok = 0; $err = 0;
        self::correr($corrida, $cuenta, $sel, $credForzada, true, $log, function (int $id, array $s, ?array $req, ?string $fallo, ?string $res, ?string $html) use ($est, $cuenta, $corrida, $log, &$ok, &$err) {
            [$e, $d] = self::estadoDe($req, $fallo, (string) $est['perfil']);
            if ($req) DB::run("UPDATE servidores SET oscap_estado = ?, oscap_detalle = ?, oscap_revisado_en = datetime('now','localtime') WHERE id = ?", [$e, mb_substr($d, 0, 600), $id]);
            $msg = $e !== 'listo' ? 'Se necesita OpenSCAP: ' . $d : ($fallo ?: 'OpenSCAP no generó resultados (revisa el log de Ansible)');
            $mid = self::guardar($est, $cuenta, $corrida, $s, $res, $html, $msg, $req['ssg'] ?? null);
            $m = DB::one('SELECT estado, pct, pass, evaluables, error FROM csd_mediciones WHERE id = ?', [$mid]);
            if ($m['estado'] === 'ok') { $ok++; $log("  ✔ {$s['hostname']}: {$m['pct']} % ({$m['pass']} de {$m['evaluables']} controles CIS)"); }
            else { $err++; $log("  ✖ {$s['hostname']}: " . mb_substr((string) $m['error'], 0, 300)); }
        });
        return "{$est['nombre']}: $ok de " . count($sel) . ' servidor(es) medidos' . ($err ? ", $err con error" : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    /** Guarda una medición CIS (o el error si no hubo resultado) y su reporte HTML. Devuelve el id de la medición. */
    public static function guardar(array $est, int $cuenta, ?int $corrida, array $s, ?string $res, ?string $html, string $errorSiNo, ?string $ssg = null): int
    {
        $base = ['estandar_id' => $est['id'], 'cuenta_id' => $cuenta, 'corrida_id' => $corrida, 'servidor_id' => $s['id'], 'host' => $s['hostname'], 'ip' => $s['ip_acceso'], 'so' => $s['so'], 'ver' => $s['ver']];
        $j = $res ? self::parsear($res, $est['nombre']) : null;
        if (!$j) return DB::insert('csd_mediciones', $base + ['estado' => 'error', 'error' => mb_substr($errorSiNo, 0, 1000)]);
        $mid = DB::insert('csd_mediciones', $base + ['estado' => 'ok', 'parametros' => json_encode(['perfil' => $est['perfil'], 'ssg' => $ssg, 'score_oscap' => $j['resumen']['score_oscap'] ?? null])]);
        Csd::cargarFilas($mid, $j['resumen'], $j['filas']);
        if ($html && ($h = @gzdecode((string) file_get_contents($html))) !== false) { @mkdir(BASE_PATH . '/storage/csd/reportes', 0700, true); file_put_contents(BASE_PATH . "/storage/csd/reportes/$mid.html", $h); }
        return $mid;
    }

    /** Resultado XCCDF por regla → {id corto: resultado} */
    public static function reglas(string $arch): array
    {
        $out = []; $rc = 0;
        exec('python3 -I ' . escapeshellarg(BASE_PATH . '/bin/oscap_resultados.py') . ' ' . escapeshellarg($arch) . ' --reglas 2>/dev/null', $out, $rc);
        return $rc === 0 ? (json_decode(implode("\n", $out), true) ?: []) : [];
    }

    /** Resultado XCCDF → {resumen, filas} (bin/oscap_resultados.py) */
    public static function parsear(string $arch, string $nombre): ?array
    {
        $out = []; $rc = 0;
        exec('python3 -I ' . escapeshellarg(BASE_PATH . '/bin/oscap_resultados.py') . ' ' . escapeshellarg($arch) . ' ' . escapeshellarg($nombre) . ' 2>/dev/null', $out, $rc);
        $j = $rc === 0 ? json_decode(implode("\n", $out), true) : null;
        return is_array($j) && isset($j['filas']) ? $j : null;
    }

    /** Corre el playbook y llama $cada(id, servidor, req|null, fallo|null, res.xml.gz|null, rep.html.gz|null) por servidor */
    private static function correr(int $corrida, int $cuenta, array $sel, ?int $credForzada, bool $evaluar, callable $log, callable $cada): void
    {
        $est = Csd::est();
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_oscap"; @mkdir("$dir/rep", 0700, true);
        $tareas = $evaluar ? 13 : 6;
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $tareas, $dir) {
            Progreso::escribir($corrida, ['tipo' => 'csd', 'fase' => $fase, 'tareas' => $tareas, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $vers = []; foreach ($sel as $id => $s) $vers["s$id"] = (int) $s['ver'];
        $extra = json_encode(['evaluar' => $evaluar, 'perfil' => (string) $est['perfil'], 'report_dir' => "$dir/rep", 'vers' => $vers]) . "\n";
        try {
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $credForzada, self::playbook(), dirname(self::playbook()), $dir, $extra, $log, $escribir);
            $escribir($evaluar ? 'Leyendo resultados de OpenSCAP…' : 'Guardando requisitos…');
            foreach ($sel as $id => $s) {
                $req = is_file($f = "$dir/rep/s{$id}_req.json") ? json_decode((string) file_get_contents($f), true) : null;
                $res = is_file($f = "$dir/rep/s{$id}_res.xml.gz") ? $f : null;
                $html = is_file($f = "$dir/rep/s{$id}_rep.html.gz") ? $f : null;
                $cada($id, $s, $req, $fallos[$id] ?? null, $res, $html);
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
    }
}
