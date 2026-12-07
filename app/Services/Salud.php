<?php
namespace App\Services;

use App\Core\{Auth, Config, Database as DB};

/**
 * Healthcheck de servidores y de clusters. SOLO LECTURA: el script (ansible/salud/files/salud.py) viaja dentro del comando,
 * no deja nada en el servidor y no cambia nada. Con sudo (si la credencial lo tiene) ve más; sin sudo marca «sin permiso».
 * Modos: todo (general + cluster), general, cluster (solo la salud del cluster, en sus nodos).
 */
class Salud
{
    /** estado => [texto, color, icono, peso] */
    public const ESTADOS = [
        'CRIT' => ['Crítico', 'danger', 'x-octagon-fill', 4], 'ERROR' => ['Sin respuesta', 'dark', 'plug', 3], 'WARN' => ['Advertencia', 'warning', 'exclamation-triangle-fill', 2],
        'NA' => ['Sin permiso / no aplica', 'secondary', 'dash-circle', 1], 'INFO' => ['Aviso', 'info', 'info-circle-fill', 1], 'OK' => ['Bien', 'success', 'check-circle-fill', 0],
    ];
    public const GRUPOS = ['Sistema' => 'cpu', 'Memoria' => 'memory', 'Discos' => 'device-hdd', 'Montajes' => 'folder-symlink', 'Hora' => 'clock',
        'Servicios' => 'gear', 'Red' => 'ethernet', 'Procesos' => 'list-task', 'Kernel' => 'motherboard', 'Cluster' => 'diagram-3'];
    public const MODOS = ['todo' => 'Healthcheck completo', 'general' => 'Healthcheck general', 'cluster' => 'Healthcheck de clusters'];
    /** Umbrales por omisión (se pueden cambiar en config: salud_umbrales) */
    public const UMBRALES = ['carga_warn' => 1.5, 'carga_crit' => 3.0, 'cpu_warn' => 90, 'cpu_crit' => 98, 'iowait_warn' => 20, 'iowait_crit' => 40,
        'mem_warn' => 10, 'mem_crit' => 5, 'swap_warn' => 50, 'swap_crit' => 80, 'disco_warn' => 85, 'disco_crit' => 95, 'inodos_warn' => 85, 'inodos_crit' => 95,
        'zombies_warn' => 10, 'zombies_crit' => 50, 'bloqueados_warn' => 5, 'offset_warn' => 1.0, 'offset_crit' => 30.0, 'uptime_info' => 1,
        /** Unidades systemd que no cuentan como falla (insights-client falla en todo servidor sin registro en Red Hat Insights) */
        'servicios_ignorar' => ['insights-client.service']];

    public static function est(?string $e): array { return self::ESTADOS[$e ?? 'NA'] ?? self::ESTADOS['NA']; }
    public static function peso(?string $e): int { return self::est($e)[3]; }
    public static function umbrales(): array { return array_merge(self::UMBRALES, (array) Config::get('salud_umbrales', [])); }

    /** Revisión agrupada para las gráficas: «Espacio /u01» → «Espacio en disco» */
    public static function familia(string $clave, string $rev): string
    {
        return match (true) { str_starts_with($clave, 'fs:') => 'Espacio en disco', str_starts_with($clave, 'ino:') => 'Inodos', default => $rev };
    }

    public static function parsear(string $t): array
    {
        $r = ['host' => [], 'res' => [], 'k' => [], 'fin' => str_contains($t, '##FIN')];
        foreach (preg_split('/\r?\n/', $t) as $l) {
            $x = explode("\t", rtrim($l, "\r"));
            if ($x[0] === 'H' && count($x) >= 3) $r['host'][$x[1]] = $x[2];
            elseif ($x[0] === 'K' && count($x) >= 4) $r['k'][$x[1]][$x[2]] = $x[3];
            elseif ($x[0] === 'R' && count($x) >= 6) $r['res'][] = ['grupo' => $x[1], 'clave' => $x[2], 'revision' => $x[3], 'estado' => $x[4], 'valor' => $x[5], 'detalle' => $x[6] ?? ''];
        }
        return $r;
    }

    public static function guardar(int $cuenta, ?int $corrida, string $modo, array $s, ?string $crudo, ?string $error = null): int
    {
        $d = ['cuenta_id' => $cuenta, 'servidor_id' => $s['id'], 'corrida_id' => $corrida, 'host' => $s['hostname'], 'modo' => $modo];
        $p = $crudo !== null ? self::parsear($crudo) : null;
        if (!$p || !$p['fin'] || isset($p['host']['error']))
            return DB::insert('sal_escaneos', $d + ['estado' => 'error', 'peor' => 'ERROR', 'error' => mb_substr($p['host']['error'] ?? (string) ($error ?? 'La salida del healthcheck vino incompleta'), 0, 1000)]);
        // Copia de VM de un nodo (clon HIST/test): corre pacemaker sola y se ve «sin quórum». No es falla del cluster real: va como aviso.
        $cl = DB::all('SELECT c.estado, c.nombre FROM cluster_nodos n JOIN clusters c ON c.id = n.cluster_id WHERE n.servidor_id = ?', [$s['id']]);
        if ($cl && !array_filter($cl, fn($c) => $c['estado'] !== 'aislado')) {
            foreach ($p['res'] as &$x) if ($x['grupo'] === 'Cluster' && in_array($x['estado'], ['CRIT', 'WARN'], true)) { $x['estado'] = 'INFO'; $x['detalle'] = trim('Copia aislada: ' . $x['detalle']); }
            unset($x);
            $p['res'][] = ['grupo' => 'Cluster', 'clave' => 'copia_aislada', 'revision' => 'Copia aislada de un cluster', 'estado' => 'INFO', 'valor' => $cl[0]['nombre'] ?: 'clon',
                'detalle' => 'Clon de VM de un nodo que corre el software de cluster solo (no se ve con el cluster real). Lo de cluster se muestra como aviso. Revisa que no tenga la IP ni las VIPs del nodo original.'];
        }
        return DB::transaccion(function () use ($d, $p, $crudo, $s, $cuenta) {
            DB::run('UPDATE sal_escaneos SET crudo = NULL WHERE cuenta_id = ? AND servidor_id = ? AND crudo IS NOT NULL', [$cuenta, $s['id']]);
            $cnt = array_count_values(array_column($p['res'], 'estado'));
            $peor = 'OK'; foreach ($p['res'] as $x) if (self::peso($x['estado']) > self::peso($peor) && $x['estado'] !== 'NA') $peor = $x['estado'];
            $id = DB::insert('sal_escaneos', $d + ['estado' => 'ok', 'root' => (int) ($p['host']['root'] ?? 0), 'so' => $p['host']['so'] ?? null, 'kernel' => $p['host']['kernel'] ?? null,
                'uptime' => isset($p['host']['uptime']) ? (int) $p['host']['uptime'] : null, 'crit' => $cnt['CRIT'] ?? 0, 'warn' => $cnt['WARN'] ?? 0, 'na' => $cnt['NA'] ?? 0, 'peor' => $peor,
                'cluster' => (int) ($p['host']['cluster'] ?? 0), 'cluster_info' => $p['k'] ? json_encode($p['k'], JSON_UNESCAPED_UNICODE) : null, 'crudo' => base64_encode(gzencode($crudo, 6))]);
            $st = DB::pdo()->prepare('INSERT INTO sal_resultados (escaneo_id, servidor_id, grupo, clave, revision, estado, valor, detalle) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($p['res'] as $x) $st->execute([$id, $s['id'], $x['grupo'], $x['clave'], $x['revision'], $x['estado'], $x['valor'] !== '' ? $x['valor'] : null, $x['detalle'] !== '' ? $x['detalle'] : null]);
            return $id;
        });
    }

    /** Se guardan los resultados de los últimos 30 healthchecks por servidor (para la tendencia); lo más viejo se borra */
    public static function podar(int $cuenta): void
    {
        DB::run('DELETE FROM sal_resultados WHERE escaneo_id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM sal_escaneos WHERE cuenta_id = ?) WHERE n > 30)', [$cuenta]);
        DB::run('DELETE FROM sal_escaneos WHERE id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM sal_escaneos WHERE cuenta_id = ?) WHERE n > 60)', [$cuenta]);
    }

    /** Último healthcheck de cada servidor. $vista: general (modos todo/general) o cluster (modos todo/cluster) */
    public static function ultimos(int $cuenta, string $vista = 'general'): array
    {
        $modos = $vista === 'cluster' ? "'todo','cluster'" : "'todo','general'";
        return array_column(DB::all("SELECT e.id, e.servidor_id, e.host, e.fecha, e.modo, e.estado, e.error, e.root, e.so, e.kernel, e.uptime, e.crit, e.warn, e.na, e.peor, e.cluster, e.cluster_info, e.corrida_id
                FROM sal_escaneos e JOIN (SELECT servidor_id, MAX(id) id FROM sal_escaneos WHERE cuenta_id = ? AND modo IN ($modos) GROUP BY servidor_id) u ON u.id = e.id", [$cuenta]), null, 'servidor_id');
    }

    /** El healthcheck anterior del mismo servidor y vista, para decir qué es nuevo */
    public static function anterior(array $e): ?array
    {
        $modos = $e['modo'] === 'cluster' ? ['todo', 'cluster'] : ['todo', 'general'];
        return DB::one("SELECT * FROM sal_escaneos WHERE servidor_id = ? AND id < ? AND estado = 'ok' AND modo IN (?, ?) ORDER BY id DESC LIMIT 1", [$e['servidor_id'], $e['id'], ...$modos]);
    }

    /** Resultados de varios escaneos: [escaneo_id => [filas]] (solo grupo de cluster si $soloCluster) */
    public static function resultados(array $ids, ?bool $soloCluster = null): array
    {
        $ids = array_map('intval', $ids) ?: [0];
        $w = $soloCluster === true ? " AND grupo = 'Cluster'" : ($soloCluster === false ? " AND grupo <> 'Cluster'" : '');
        $r = [];
        foreach (DB::all('SELECT * FROM sal_resultados WHERE escaneo_id IN (' . implode(',', $ids) . ")$w ORDER BY id") as $x) $r[$x['escaneo_id']][] = $x;
        return $r;
    }

    /** Servidores que se pueden revisar (cualquier Linux con credencial) con su sitio y ambiente */
    public static function revisables(int $cuenta): array { return Descubrimiento::escaneables($cuenta); }

    /**
     * Clusters: los que encontró la recolección (tabla clusters) con la salud de cada nodo según su último healthcheck de cluster.
     * Además revisa entre nodos: que todos vean lo mismo (si no, hay partición / split-brain).
     */
    public static function clusters(int $cuenta): array
    {
        $ult = self::ultimos($cuenta, 'cluster');
        $res = self::resultados(array_column(array_filter($ult, fn($e) => $e['estado'] === 'ok'), 'id'), true);
        $map = Descubrimiento::mapa($cuenta);
        $out = [];
        foreach (DB::all('SELECT * FROM clusters WHERE cuenta_id = ? ORDER BY estado = \'aislado\', nombre COLLATE NOCASE', [$cuenta]) as $c) {
            $nodos = DB::all('SELECT n.*, s.hostname FROM cluster_nodos n LEFT JOIN servidores s ON s.id = n.servidor_id WHERE n.cluster_id = ? ORDER BY n.nodo', [$c['id']]);
            $peor = null; $revs = []; $vistas = []; $fecha = null; $sitio = ''; $prod = false; $sinRev = 0;
            foreach ($nodos as &$n) {
                $e = $n['servidor_id'] ? ($ult[$n['servidor_id']] ?? null) : null;
                $n['esc'] = $e; $n['res'] = $e && $e['estado'] === 'ok' ? ($res[$e['id']] ?? []) : [];
                $m = $map[$n['servidor_id']] ?? null; if ($m) { $sitio = $m['sitio']; $prod = $prod || $m['prod']; }
                if (!$e) { $sinRev++; continue; }
                $fecha = max($fecha ?? '', $e['fecha']);
                if ($e['estado'] !== 'ok') { $peor = self::peor($peor, 'ERROR'); continue; }
                $ki = json_decode((string) $e['cluster_info'], true) ?: [];
                $k = $ki[$c['tipo']] ?? reset($ki) ?: [];
                if (!empty($k['visible']) && isset($k['online'])) { $on = preg_split('/\s+/', strtolower(trim($k['online']))); sort($on); $vistas[$n['nodo']] = implode(' ', array_filter($on)); }
                if (!$n['res']) $n['res'][] = ['grupo' => 'Cluster', 'clave' => 'sin_cluster', 'revision' => 'Software de cluster', 'estado' => 'WARN', 'valor' => 'no se encontró', 'detalle' => 'El healthcheck no encontró software de cluster en este nodo'];
                foreach ($n['res'] as $x) {
                    $peor = self::peor($peor, $x['estado'] === 'NA' ? 'OK' : $x['estado']);
                    $revs[$x['clave']] ??= ['revision' => $x['revision'], 'estados' => []];
                    $revs[$x['clave']]['estados'][$n['nodo']] = $x;
                }
            }
            unset($n);
            $avisos = [];
            if (count(array_unique($vistas)) > 1) { $peor = self::peor($peor, 'CRIT'); $avisos[] = ['CRIT', 'Los nodos no ven lo mismo (posible partición / split-brain): ' . implode(' · ', array_map(fn($k, $v) => "$k ve [$v]", array_keys($vistas), $vistas))]; }
            $nr = array_filter($nodos, fn($n) => $n['esc'] && $n['esc']['estado'] === 'ok');
            if ($nr && !array_filter($nr, fn($n) => array_filter($n['res'], fn($x) => $x['estado'] !== 'NA' && in_array($x['clave'], ['quorum', 'nodos', 'recursos', 'crs'], true))))
                $avisos[] = ['NA', 'Ningún nodo dejó ver el estado del cluster: lanza el healthcheck con una credencial que tenga sudo.'];
            $out[] = $c + ['nodos' => $nodos, 'salud' => $peor ?? ($sinRev ? null : 'OK'), 'revs' => $revs, 'avisos' => $avisos, 'fecha' => $fecha, 'sitio' => $sitio, 'prod' => $prod, 'sin_revisar' => $sinRev,
                'alertas_rec' => json_decode((string) $c['alertas'], true) ?: [], 'vips_l' => json_decode((string) $c['vips'], true) ?: []];
        }
        return $out;
    }

    public static function peor(?string $a, ?string $b): ?string { return $a === null ? $b : ($b === null ? $a : (self::peso($b) > self::peso($a) ? $b : $a)); }

    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $modo = isset(self::MODOS[$par['modo'] ?? '']) ? $par['modo'] : 'todo';
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        $sudo = !isset($par['sudo']) || !empty($par['sudo']);
        $todos = array_column(self::revisables($cuenta), null, 'id');
        $sel = []; $saltados = [];
        foreach (array_unique(array_map('intval', $par['servidores'] ?? [])) as $id) {
            $s = $todos[$id] ?? null; if (!$s) continue;
            if ($s['motivo']) { $saltados[] = "{$s['hostname']}: {$s['motivo']}"; continue; }
            if ($s['prod'] && empty($par['prod'])) { $saltados[] = "{$s['hostname']}: producción sin autorización"; continue; }
            if (!$cred && $s['sin_cred']) { $saltados[] = "{$s['hostname']}: ninguna credencial ha entrado; escoge una al revisar"; continue; }
            $sel[$id] = $s;
        }
        foreach ($saltados as $x) $log("  · se salta $x");
        $nom = self::MODOS[$modo];
        if (!$sel) return "$nom: ningún servidor" . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');
        $log("$nom en " . count($sel) . ' servidor(es) · solo lectura: no copia ni deja archivos, no cambia nada' . ($sudo ? ' · con sudo donde la credencial lo permita' : ' · sin sudo'));
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_sal"; @mkdir("$dir/rep", 0700, true);
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $dir) {
            if ($fase === 'Revisando controles…') $fase = 'Revisando la salud…';
            Progreso::escribir($corrida, ['tipo' => 'sal', 'fase' => $fase, 'tareas' => 4, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $ok = 0; $nc = 0; $nw = 0; $peores = [];
        try {
            Descubrimiento::scriptRemoto(BASE_PATH . '/ansible/salud/files/salud.py');
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/salud/site.yml', BASE_PATH . '/ansible/salud', $dir,
                json_encode(['report_dir' => "$dir/rep", 'salud_modo' => $modo, 'salud_sudo' => $sudo, 'salud_umbrales' => self::umbrales()]) . "\n", $log, $escribir, false);
            $escribir('Guardando…');
            foreach ($sel as $id => $s) {
                $f = "$dir/rep/s$id.txt";
                $crudo = is_file($f) ? (string) file_get_contents($f) : null;
                $eid = self::guardar($cuenta, $corrida, $modo, $s, $crudo, $crudo === null ? ($fallos[$id] ?? 'No se trajo el resultado (revisa el log de Ansible)') : null);
                $e = DB::one('SELECT * FROM sal_escaneos WHERE id = ?', [$eid]);
                if ($e['estado'] !== 'ok') { $log("  ✖ {$s['hostname']}: " . mb_substr((string) $e['error'], 0, 300)); continue; }
                $ok++; $nc += $e['crit'] ? 1 : 0; $nw += !$e['crit'] && $e['warn'] ? 1 : 0;
                $mal = DB::all("SELECT revision, valor FROM sal_resultados WHERE escaneo_id = ? AND estado IN ('CRIT','WARN') ORDER BY estado = 'WARN', id LIMIT 4", [$eid]);
                $ic = ['CRIT' => '✖', 'WARN' => '⚠'][$e['peor']] ?? '✔';
                $log("  $ic {$s['hostname']}" . ($e['root'] ? '' : ' (sin sudo)') . ': '
                    . ($mal ? implode(' · ', array_map(fn($m) => "{$m['revision']} {$m['valor']}", $mal)) : 'todo bien'));
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        self::podar($cuenta);
        if ($modo !== 'general') { try { Clusters::reconstruir($cuenta); } catch (\Throwable) {} }
        $np = count(array_filter($sel, fn($s) => $s['prod']));
        if ($np) Auth::evento('sal_produccion', "$nom (solo lectura) en $np servidor(es) de producción, corrida #$corrida");
        return "$nom: $ok de " . count($sel) . " servidor(es) · $nc con críticos · $nw con advertencias" . (count($sel) - $ok ? ' · ' . (count($sel) - $ok) . ' sin respuesta' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    private static function c(string $t, ?string $color): array { return ['t' => $t, 'c' => $color]; }
    private static function colorEst(string $e): ?string { return ['CRIT' => 'danger', 'ERROR' => 'dark', 'WARN' => 'warning', 'OK' => 'success', 'INFO' => 'info'][$e] ?? null; }

    /** Reporte para Excel y PDF (formato común Accesos::xlsx / Accesos::pdf). $tipo: general | clusters */
    public static function reporte(string $tipo, int $cuenta, ?int $servidor = null): array
    {
        if ($tipo === 'clusters') {
            $cl = array_filter(self::clusters($cuenta), fn($c) => $c['estado'] !== 'aislado');
            $r = ['titulo' => 'Healthcheck de clusters', 'subtitulo' => count($cl) . ' cluster(s) · solo lectura',
                'resumen' => [['Clusters', (string) count($cl), 'primary'], ['Críticos', (string) count(array_filter($cl, fn($c) => in_array($c['salud'], ['CRIT', 'ERROR'], true))), 'danger'],
                    ['Advertencias', (string) count(array_filter($cl, fn($c) => $c['salud'] === 'WARN')), 'warning'], ['Bien', (string) count(array_filter($cl, fn($c) => $c['salud'] === 'OK')), 'success']], 'secciones' => []];
            $fil = [];
            foreach ($cl as $c) foreach ($c['nodos'] as $n) foreach ($n['res'] ?: [['revision' => $n['esc'] ? ($n['esc']['estado'] === 'ok' ? '—' : 'Conexión') : 'Sin revisar', 'estado' => $n['esc'] && $n['esc']['estado'] !== 'ok' ? 'ERROR' : 'NA', 'valor' => (string) ($n['esc']['error'] ?? ''), 'detalle' => '']] as $x)
                $fil[] = [$c['nombre'] ?: $c['clave'], Clusters::TIPOS[$c['tipo']][0] ?? $c['tipo'], $n['hostname'] ?: $n['nodo'], $x['revision'], self::c(self::est($x['estado'])[0], self::colorEst($x['estado'])), (string) $x['valor'], (string) $x['detalle']];
            $r['secciones'][] = ['titulo' => 'Revisiones por nodo', 'nota' => 'Último healthcheck de cluster de cada nodo.', 'columnas' => [['Cluster', 14], ['Tipo', 10], ['Nodo', 13], ['Revisión', 16], ['Estado', 9], ['Valor', 14], ['Detalle', 34]], 'filas' => $fil];
            return $r;
        }
        $ult = array_filter(self::ultimos($cuenta), fn($e) => !$servidor || (int) $e['servidor_id'] === $servidor);
        $res = self::resultados(array_column(array_filter($ult, fn($e) => $e['estado'] === 'ok'), 'id'), false);
        $map = Descubrimiento::mapa($cuenta);
        $f = array_column($ult, 'fecha');
        $r = ['titulo' => 'Healthcheck de servidores' . ($servidor && $ult ? ' · ' . reset($ult)['host'] : ''),
            'subtitulo' => count($ult) . ' servidor(es) · ' . ($f ? substr(min($f), 0, 16) . (substr(max($f), 0, 10) !== substr(min($f), 0, 10) ? ' al ' . substr(max($f), 0, 16) : '') : '—') . ' · solo lectura',
            'resumen' => [['Servidores', (string) count($ult), 'primary'], ['Con críticos', (string) count(array_filter($ult, fn($e) => $e['peor'] === 'CRIT')), 'danger'],
                ['Con advertencias', (string) count(array_filter($ult, fn($e) => $e['peor'] === 'WARN')), 'warning'], ['Sin respuesta', (string) count(array_filter($ult, fn($e) => $e['estado'] !== 'ok')), 'secondary']], 'secciones' => []];
        $hall = []; $todo = [];
        foreach ($ult as $e) {
            $m = $map[$e['servidor_id']] ?? ['sitio' => '', 'prod' => false];
            $h = $e['host'] . ($m['prod'] ? ' (PROD)' : '');
            if ($e['estado'] !== 'ok') { $hall[] = [$h, $m['sitio'], 'Conexión', self::c('Sin respuesta', 'dark'), '', (string) $e['error']]; continue; }
            foreach ($res[$e['id']] ?? [] as $x) {
                $fila = [$h, $m['sitio'], $x['revision'], self::c(self::est($x['estado'])[0], self::colorEst($x['estado'])), (string) $x['valor'], (string) $x['detalle']];
                if (in_array($x['estado'], ['CRIT', 'WARN'], true)) $hall[] = $fila;
                if ($servidor) $todo[] = $fila;
            }
        }
        usort($hall, fn($a, $b) => [$a[3]['t'] !== 'Crítico' && $a[3]['t'] !== 'Sin respuesta', $a[0]] <=> [$b[3]['t'] !== 'Crítico' && $b[3]['t'] !== 'Sin respuesta', $b[0]]);
        $cols = [['Servidor', 14], ['Sitio', 9], ['Revisión', 20], ['Estado', 9], ['Valor', 12], ['Detalle', 36]];
        $r['secciones'][] = ['titulo' => 'Hallazgos (críticos, advertencias y sin respuesta)', 'nota' => 'Último healthcheck general de cada servidor.', 'columnas' => $cols, 'filas' => $hall];
        if ($servidor) $r['secciones'][] = ['titulo' => 'Todas las revisiones', 'nota' => '', 'columnas' => $cols, 'filas' => $todo];
        return $r;
    }
}
