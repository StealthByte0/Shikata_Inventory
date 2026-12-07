<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Descubrimiento de software: qué corre y qué está instalado en cada servidor (servidores de aplicaciones, web, bases de datos,
 * SAP, mensajería, integración, planificadores, agentes, contenedores…). SOLO LECTURA y SIN SUDO: el descubridor
 * (ansible/descubrimiento/files/descubrir.py) viaja dentro del comando, lee /proc y archivos de versión, y no deja nada.
 */
class Descubrimiento
{
    /** categoría => [icono, color]. El orden es el de las pantallas y los reportes. */
    public const CATEGORIAS = [
        'Servidor de aplicaciones' => ['boxes', 'primary'], 'Servidor web' => ['globe2', 'info'], 'Base de datos' => ['database', 'danger'],
        'SAP' => ['grid-3x3-gap', 'warning'], 'Mensajería' => ['envelope-paper', 'success'], 'Integración' => ['diagram-3', 'success'],
        'Planificador de tareas' => ['calendar-check', 'secondary'], 'Aplicación Java' => ['cup-hot', 'primary'], 'Aplicación Node.js' => ['filetype-js', 'primary'],
        'Aplicación Python' => ['filetype-py', 'primary'], 'Contenedores y virtualización' => ['box-seam', 'info'], 'Cluster' => ['diagram-2', 'secondary'],
        'DevOps' => ['git', 'secondary'], 'Servicio de archivos' => ['folder-symlink', 'secondary'], 'Respaldo' => ['archive', 'secondary'],
        'Monitoreo' => ['activity', 'secondary'], 'Seguridad' => ['shield-check', 'secondary'], 'Gestión' => ['gear', 'secondary'],
        'Runtime' => ['cpu', 'secondary'], 'Sin clasificar' => ['question-circle', 'light'],
    ];
    /** Lo que es «la aplicación» (lo demás son agentes, runtimes y plataforma) */
    public const APLICATIVO = ['Servidor de aplicaciones', 'Servidor web', 'Base de datos', 'SAP', 'Mensajería', 'Integración', 'Planificador de tareas',
        'Aplicación Java', 'Aplicación Node.js', 'Aplicación Python', 'Contenedores y virtualización', 'Cluster', 'DevOps', 'Servicio de archivos'];
    public const ESTADOS = ['corriendo' => ['Corriendo', 'success'], 'instalado' => ['Instalado', 'secondary'], 'detenido' => ['Detenido', 'warning']];
    public const REPORTES = [
        'inventario' => ['Inventario de software', 'Aplicaciones, bases de datos, SAP, middleware y planificadores por servidor (sin agentes ni runtimes)'],
        'completo' => ['Descubrimiento completo', 'Todo lo encontrado: aplicaciones, agentes, runtimes y procesos sin clasificar'],
        'agentes' => ['Agentes de monitoreo, seguridad y respaldo', 'Qué agentes tiene cada servidor y en qué versión'],
    ];

    public static function estado(string $e): array { return self::ESTADOS[strtok($e, ' ')] ?? [$e, 'secondary']; }

    /** Salida del descubridor → ['host' => [clave => valor], 'comp' => [...], 'puertos' => [...]] */
    public static function parsear(string $t): array
    {
        $r = ['host' => [], 'comp' => [], 'puertos' => [], 'fin' => str_contains($t, '##FIN')];
        foreach (preg_split('/\r?\n/', $t) as $l) {
            $l = rtrim($l, "\r"); $x = explode("\t", $l);
            if ($x[0] === 'H' && count($x) >= 3) $r['host'][$x[1]] = $x[2];
            elseif ($x[0] === 'L' && count($x) >= 3) $r['puertos'][$x[2]] = (int) $x[2];
            elseif ($x[0] === 'C' && count($x) >= 10) {
                $r['comp'][] = ['categoria' => $x[1], 'producto' => $x[2], 'version' => $x[3], 'instancia' => $x[4], 'usuario' => $x[5], 'ruta' => $x[6],
                    'puertos' => $x[7], 'estado' => $x[8], 'detalle' => $x[9], 'procesos' => (int) ($x[10] ?? 1)];
            }
        }
        ksort($r['puertos'], SORT_NUMERIC);
        return $r;
    }

    public static function guardar(int $cuenta, ?int $corrida, array $s, ?string $crudo, ?string $error = null): int
    {
        $d = ['cuenta_id' => $cuenta, 'servidor_id' => $s['id'], 'corrida_id' => $corrida, 'host' => $s['hostname']];
        $p = $crudo !== null ? self::parsear($crudo) : null;
        if (!$p || !$p['fin'] || isset($p['host']['error'])) return DB::insert('dsc_escaneos', $d + ['estado' => 'error', 'error' => mb_substr($p['host']['error'] ?? (string) ($error ?? 'La salida del descubrimiento vino incompleta'), 0, 1000)]);
        return DB::transaccion(function () use ($d, $p, $crudo, $s, $cuenta) {
            DB::run('UPDATE dsc_escaneos SET crudo = NULL WHERE cuenta_id = ? AND servidor_id = ? AND crudo IS NOT NULL', [$cuenta, $s['id']]);
            $sc = count(array_filter($p['comp'], fn($c) => $c['categoria'] === 'Sin clasificar'));
            $id = DB::insert('dsc_escaneos', $d + ['estado' => 'ok', 'so' => $p['host']['so'] ?? null, 'kernel' => $p['host']['kernel'] ?? null,
                'componentes' => count($p['comp']) - $sc, 'sin_clasificar' => $sc, 'puertos' => implode(',', array_keys($p['puertos'])), 'crudo' => base64_encode(gzencode($crudo, 6))]);
            $st = DB::pdo()->prepare('INSERT INTO dsc_componentes (escaneo_id, servidor_id, categoria, producto, version, instancia, usuario, ruta, puertos, estado, detalle, procesos) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($p['comp'] as $c) $st->execute([$id, $s['id'], $c['categoria'], $c['producto'], $c['version'] ?: null, $c['instancia'] ?: null, $c['usuario'] ?: null,
                $c['ruta'] ?: null, $c['puertos'] ?: null, $c['estado'], $c['detalle'] ?: null, $c['procesos']]);
            return $id;
        });
    }

    /** Se guardan los componentes de los últimos 5 escaneos por servidor (para comparar); lo más viejo se borra */
    public static function podar(int $cuenta): void
    {
        DB::run('DELETE FROM dsc_componentes WHERE escaneo_id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM dsc_escaneos WHERE cuenta_id = ?) WHERE n > 5)', [$cuenta]);
    }

    public static function ultimos(int $cuenta): array
    {
        return array_column(DB::all('SELECT e.id, e.servidor_id, e.host, e.fecha, e.estado, e.error, e.so, e.kernel, e.componentes, e.sin_clasificar, e.puertos, e.corrida_id
                FROM dsc_escaneos e JOIN (SELECT servidor_id, MAX(id) id FROM dsc_escaneos WHERE cuenta_id = ? GROUP BY servidor_id) u ON u.id = e.id', [$cuenta]), null, 'servidor_id');
    }

    /** IDs de los últimos escaneos buenos (para consultas de flota) */
    public static function idsUltimos(int $cuenta): string
    {
        return implode(',', array_map('intval', array_column(array_filter(self::ultimos($cuenta), fn($e) => $e['estado'] === 'ok'), 'id')) ?: [0]);
    }

    /** Servidores que se pueden escanear: cualquier Linux con credencial (no hace falta sudo) */
    /** El script remoto viaja como texto en «python -c»: se usa una copia ASCII (escapes \uXXXX) para que Python 2 y 3 lo lean igual
     *  con cualquier locale. Se regenera sola cuando el .py cambia (bin/py_ascii.py). */
    public static function scriptRemoto(string $py): void
    {
        $run = preg_replace('/\.py$/', '.run.py', $py);
        if (is_file($run) && filemtime($run) >= filemtime($py) && filemtime($run) >= filemtime(BASE_PATH . '/bin/py_ascii.py')) return;
        exec('python3 ' . escapeshellarg(BASE_PATH . '/bin/py_ascii.py') . ' ' . escapeshellarg($py) . ' ' . escapeshellarg($run) . ' 2>&1', $o, $rc);
        if ($rc !== 0) throw new \RuntimeException('No se pudo preparar el script remoto: ' . implode(' ', $o));
    }

    public static function escaneables(int $cuenta): array
    {
        $r = [];
        foreach (Csd::medibles($cuenta) as $s) {
            if ($s['motivo'] && (str_starts_with($s['motivo'], 'SO no soportado') || preg_match('/^RHEL \d+: no soportado/', $s['motivo'])) && !preg_match('/windows/i', (string) $s['so'])) $s['motivo'] = null;
            $s['sk'] = Csd::sitioClave($s); $s['sitio_n'] = Csd::sitioNombre($s['sk'], $s);
            $r[] = $s;
        }
        return $r;
    }

    /** Componentes del último escaneo de cada servidor, con su servidor, sitio y ambiente */
    public static function flota(int $cuenta, array $f = []): array
    {
        $ids = self::idsUltimos($cuenta);
        $w = []; $a = [];
        if (!empty($f['categoria'])) { $w[] = 'c.categoria = ?'; $a[] = $f['categoria']; }
        if (!empty($f['producto'])) { $w[] = 'c.producto = ?'; $a[] = $f['producto']; }
        if (!empty($f['servidor'])) { $w[] = 'c.servidor_id = ?'; $a[] = (int) $f['servidor']; }
        if (!empty($f['aplicativo'])) $w[] = 'c.categoria IN (' . implode(',', array_map(fn($x) => DB::pdo()->quote($x), self::APLICATIVO)) . ')';
        if (!empty($f['agentes'])) $w[] = "c.categoria IN ('Monitoreo','Seguridad','Gestión','Respaldo')";
        if (!empty($f['sin_otros'])) $w[] = "c.categoria <> 'Sin clasificar'";
        $rows = DB::all("SELECT c.*, e.host, e.fecha FROM dsc_componentes c JOIN dsc_escaneos e ON e.id = c.escaneo_id WHERE c.escaneo_id IN ($ids)" . ($w ? ' AND ' . implode(' AND ', $w) : '') . ' ORDER BY e.host COLLATE NOCASE', $a);
        $map = self::mapa($cuenta);
        foreach ($rows as &$r) $r += $map[$r['servidor_id']] ?? ['sitio' => '', 'prod' => false, 'amb' => null];
        return $rows;
    }

    /** servidor_id => sitio y ambiente (de Csd::medibles, que ya resuelve Administración → Ambientes) */
    public static function mapa(int $cuenta): array
    {
        static $m = [];
        if (isset($m[$cuenta])) return $m[$cuenta];
        $r = [];
        foreach (Csd::medibles($cuenta) as $s) $r[$s['id']] = ['sitio' => Csd::sitioNombre(Csd::sitioClave($s), $s), 'prod' => (bool) $s['prod'], 'amb' => $s['amb']['clave'] ?? null];
        return $m[$cuenta] = $r;
    }

    /** Resumen por producto: cuántos servidores, versiones y estados */
    public static function porProducto(array $rows): array
    {
        $p = [];
        foreach ($rows as $r) {
            $k = $r['categoria'] . '|' . $r['producto'];
            $p[$k] ??= ['categoria' => $r['categoria'], 'producto' => $r['producto'], 'srv' => [], 'versiones' => [], 'corriendo' => 0, 'instalado' => 0, 'detenido' => 0, 'instancias' => 0];
            $p[$k]['srv'][$r['servidor_id']] = $r['host'];
            if ($r['version']) $p[$k]['versiones'][$r['version']] = ($p[$k]['versiones'][$r['version']] ?? 0) + 1;
            $p[$k][strtok((string) $r['estado'], ' ')] = ($p[$k][strtok((string) $r['estado'], ' ')] ?? 0) + 1;
            $p[$k]['instancias']++;
        }
        $orden = array_flip(array_keys(self::CATEGORIAS));
        uasort($p, fn($a, $b) => [$orden[$a['categoria']] ?? 99, -count($a['srv']), $a['producto']] <=> [$orden[$b['categoria']] ?? 99, -count($b['srv']), $b['producto']]);
        foreach ($p as &$x) arsort($x['versiones']);
        return $p;
    }

    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        $todos = array_column(self::escaneables($cuenta), null, 'id');
        $sel = []; $saltados = [];
        foreach (array_unique(array_map('intval', $par['servidores'] ?? [])) as $id) {
            $s = $todos[$id] ?? null; if (!$s) continue;
            if ($s['motivo']) { $saltados[] = "{$s['hostname']}: {$s['motivo']}"; continue; }
            if ($s['prod'] && empty($par['prod'])) { $saltados[] = "{$s['hostname']}: producción sin autorización"; continue; }
            if (!$cred && $s['sin_cred']) { $saltados[] = "{$s['hostname']}: ninguna credencial ha entrado; escoge una al escanear"; continue; }
            $sel[$id] = $s;
        }
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'Descubrimiento: ningún servidor' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');
        $log('Descubrimiento de software en ' . count($sel) . ' servidor(es) · solo lectura: sin sudo, no copia ni deja archivos, no cambia nada');
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_dsc"; @mkdir("$dir/rep", 0700, true);
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $dir) {
            if ($fase === 'Revisando controles…') $fase = 'Descubriendo software…';
            Progreso::escribir($corrida, ['tipo' => 'dsc', 'fase' => $fase, 'tareas' => 3, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $ok = 0; $tot = 0; $sc = 0;
        try {
            self::scriptRemoto(BASE_PATH . '/ansible/descubrimiento/files/descubrir.py');
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/descubrimiento/site.yml', BASE_PATH . '/ansible/descubrimiento', $dir,
                json_encode(['report_dir' => "$dir/rep"]) . "\n", $log, $escribir, false);
            $escribir('Guardando…');
            foreach ($sel as $id => $s) {
                $f = "$dir/rep/s$id.txt";
                $crudo = is_file($f) ? (string) file_get_contents($f) : null;
                $eid = self::guardar($cuenta, $corrida, $s, $crudo, $crudo === null ? ($fallos[$id] ?? 'No se trajo el descubrimiento (revisa el log de Ansible)') : null);
                $e = DB::one('SELECT * FROM dsc_escaneos WHERE id = ?', [$eid]);
                if ($e['estado'] !== 'ok') { $log("  ✖ {$s['hostname']}: " . mb_substr((string) $e['error'], 0, 300)); continue; }
                $ok++; $tot += $e['componentes']; $sc += $e['sin_clasificar'];
                $prin = DB::all("SELECT producto, COUNT(*) n FROM dsc_componentes WHERE escaneo_id = ? AND categoria IN ('" . implode("','", self::APLICATIVO) . "') GROUP BY producto ORDER BY n DESC LIMIT 6", [$eid]);
                $log("  ✔ {$s['hostname']}: {$e['componentes']} componentes" . ($prin ? ' · ' . implode(', ', array_map(fn($p) => $p['producto'] . ($p['n'] > 1 ? " ×{$p['n']}" : ''), $prin)) : '') . ($e['sin_clasificar'] ? " · {$e['sin_clasificar']} sin clasificar" : ''));
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        self::podar($cuenta);
        if (array_filter($sel, fn($s) => $s['prod'])) Auth::evento('dsc_produccion', 'Descubrimiento de software (solo lectura) en ' . count(array_filter($sel, fn($s) => $s['prod'])) . " servidor(es) de producción, corrida #$corrida");
        return "Descubrimiento: $ok de " . count($sel) . " servidor(es) · $tot componentes · $sc procesos sin clasificar" . (count($sel) - $ok ? ', ' . (count($sel) - $ok) . ' con error' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    private static function c(string $t, ?string $color): array { return ['t' => $t, 'c' => $color]; }

    /** Reporte para Excel y PDF (mismo formato que Cuentas y sudo: Accesos::xlsx / Accesos::pdf) */
    public static function reporte(string $tipo, int $cuenta, ?int $servidor = null): array
    {
        $f = ['servidor' => $servidor] + match ($tipo) { 'inventario' => ['aplicativo' => 1], 'agentes' => ['agentes' => 1], default => [] };
        $rows = self::flota($cuenta, $f);
        $ult = array_filter(self::ultimos($cuenta), fn($e) => $e['estado'] === 'ok' && (!$servidor || (int) $e['servidor_id'] === $servidor));
        $fechas = array_column($ult, 'fecha');
        $prods = self::porProducto($rows);
        [$titulo, $desc] = self::REPORTES[$tipo];
        $col = fn($e) => self::c(self::estado((string) $e)[0], self::estado((string) $e)[1]);
        $r = ['titulo' => $titulo . ($servidor && $ult ? ' · ' . reset($ult)['host'] : ''),
            'subtitulo' => count($ult) . ' servidor(es) · descubrimiento del ' . ($fechas ? substr(min($fechas), 0, 10) . (substr(max($fechas), 0, 10) !== substr(min($fechas), 0, 10) ? ' al ' . substr(max($fechas), 0, 10) : '') : '—') . ' · ' . $desc,
            'resumen' => [['Servidores', (string) count($ult), 'primary'], ['Productos distintos', (string) count($prods), 'info'], ['Instancias', (string) count($rows), 'secondary'],
                ['Corriendo', (string) count(array_filter($rows, fn($x) => $x['estado'] === 'corriendo')), 'success']],
            'secciones' => []];
        $r['secciones'][] = ['titulo' => 'Resumen por producto', 'nota' => 'Cuántos servidores tienen cada producto y en qué versiones.',
            'columnas' => [['Categoría', 14], ['Producto', 22], ['Servidores', 7], ['Instancias', 7], ['Corriendo', 7], ['Detenido / instalado', 9], ['Versiones', 34]],
            'filas' => array_values(array_map(fn($p) => [$p['categoria'], $p['producto'], count($p['srv']), $p['instancias'], $p['corriendo'], $p['detenido'] + $p['instalado'],
                implode(', ', array_map(fn($v, $n) => "$v ($n)", array_keys(array_slice($p['versiones'], 0, 8, true)), array_slice($p['versiones'], 0, 8, true)))], $prods))];
        $r['secciones'][] = ['titulo' => 'Detalle por servidor', 'nota' => 'Una fila por instancia. Las rutas y puertos salen de la línea de comando y de los archivos de configuración que se pudieron leer sin sudo.',
            'columnas' => [['Servidor', 13], ['Sitio', 8], ['Categoría', 12], ['Producto', 18], ['Versión', 9], ['Instancia', 14], ['Usuario', 9], ['Ruta', 20], ['Puertos', 9], ['Estado', 8]],
            'filas' => array_map(fn($x) => [$x['host'] . ($x['prod'] ? ' (PROD)' : ''), $x['sitio'], $x['categoria'], $x['producto'], (string) $x['version'], (string) $x['instancia'],
                (string) $x['usuario'], (string) $x['ruta'], (string) $x['puertos'], $col($x['estado'])], $rows)];
        return $r;
    }
}
