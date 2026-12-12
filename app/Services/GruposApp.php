<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Grupos de aplicación: servidores que forman un mismo aplicativo (web, app, BD…).
 * Junta en un solo lugar lo último que se sabe de cada miembro: cumplimiento (CSD / CIS por estándar),
 * vulnerabilidades, software descubierto, healthcheck y cuentas/sudo; y saca el reporte Excel del grupo.
 * Siempre se usa la ÚLTIMA medición válida (estado ok) de cada servidor; nada se vuelve a escanear aquí.
 */
class GruposApp
{
    public const CRITICIDAD = ['alta' => 'danger', 'media' => 'warning', 'baja' => 'secondary'];
    public const ROLES = ['web', 'app', 'bd', 'batch', 'middleware', 'balanceador', 'archivos', 'otro'];

    public static function uno(int $cuenta, int $id): ?array
    {
        return DB::one('SELECT * FROM grupos_app WHERE id = ? AND cuenta_id = ?', [$id, $cuenta]);
    }

    /** Grupos con sus indicadores (para la lista) */
    public static function lista(int $cuenta): array
    {
        $grupos = DB::all('SELECT g.*, (SELECT COUNT(*) FROM grupo_app_servidores x WHERE x.grupo_id = g.id) n
                           FROM grupos_app g WHERE g.cuenta_id = ? ORDER BY g.nombre COLLATE NOCASE', [$cuenta]);
        if (!$grupos) return [];
        $miem = [];
        foreach (DB::all('SELECT x.grupo_id, x.servidor_id FROM grupo_app_servidores x JOIN grupos_app g ON g.id = x.grupo_id WHERE g.cuenta_id = ?', [$cuenta]) as $r)
            $miem[$r['grupo_id']][] = (int) $r['servidor_id'];
        $todos = array_values(array_unique(array_merge([], ...array_values($miem))));
        $m = self::metricas($cuenta, $todos);
        foreach ($grupos as &$g) $g['res'] = self::resumir($miem[$g['id']] ?? [], $m);
        return $grupos;
    }

    /** Miembros del grupo con sus datos de inventario, ambiente (producción) y métricas */
    public static function miembros(int $cuenta, int $grupo): array
    {
        $rows = DB::all("SELECT s.id, s.hostname, s.fqdn, s.ip_acceso, s.so, s.kernel, s.cpu, s.ram_mb, s.entorno, s.aplicativo, s.responsable, s.ultima_recoleccion, s.conexion,
                    x.rol, x.agregado_por, x.agregado_en
                FROM grupo_app_servidores x JOIN servidores s ON s.id = x.servidor_id
                WHERE x.grupo_id = ? AND s.cuenta_id = ? ORDER BY s.hostname COLLATE NOCASE", [$grupo, $cuenta]);
        if (!$rows) return [];
        // Ambiente y sitio (mismo criterio que Cumplimiento: «protegido» = producción)
        $med = array_column(Csd::medibles($cuenta), null, 'id');
        foreach ($rows as &$r) {
            $x = $med[$r['id']] ?? null;
            $r['prod'] = (bool) ($x['prod'] ?? false);
            $r['ambiente'] = $x['amb']['clave'] ?? null;
            $r['sitio_ef'] = $x['sitio_ef'] ?? null;
        }
        return $rows;
    }

    /** IDs de la última fila «ok» de cada servidor en una tabla de escaneos (opcionalmente por una columna extra) */
    private static function ultimos(string $tabla, int $cuenta, array $ids, string $extra = '', string $ok = "estado = 'ok'"): array
    {
        if (!$ids) return [];
        $in = implode(',', array_map('intval', $ids));
        $g = 'servidor_id' . ($extra ? ", $extra" : '');
        return array_map('intval', array_column(DB::all("SELECT MAX(id) id FROM $tabla WHERE cuenta_id = ? AND servidor_id IN ($in) AND $ok GROUP BY $g", [$cuenta]), 'id'));
    }

    private static function inList(array $ids): string { return $ids ? implode(',', array_map('intval', $ids)) : '0'; }

    /** Últimas métricas por servidor: csd[estandar] · cve · dsc · sal · acc */
    public static function metricas(int $cuenta, array $ids): array
    {
        $m = array_fill_keys($ids, ['csd' => [], 'cve' => null, 'dsc' => null, 'sal' => null, 'acc' => null]);
        if (!$ids) return $m;
        foreach (DB::all('SELECT id, servidor_id, estandar_id, pct, fail, pass, evaluables, fecha FROM csd_mediciones WHERE id IN (' . self::inList(self::ultimos('csd_mediciones', $cuenta, $ids, 'estandar_id')) . ')') as $r)
            $m[$r['servidor_id']]['csd'][(int) $r['estandar_id']] = $r;
        foreach (DB::all('SELECT id, servidor_id, criticos, importantes, moderados, bajos, avisos, cves, cvss_max, reinicio, fecha FROM cve_escaneos WHERE id IN (' . self::inList(self::ultimos('cve_escaneos', $cuenta, $ids)) . ')') as $r)
            $m[$r['servidor_id']]['cve'] = $r;
        foreach (DB::all('SELECT id, servidor_id, componentes, fecha FROM dsc_escaneos WHERE id IN (' . self::inList(self::ultimos('dsc_escaneos', $cuenta, $ids)) . ')') as $r)
            $m[$r['servidor_id']]['dsc'] = $r;
        foreach (DB::all('SELECT id, servidor_id, estado, crit, warn, peor, uptime, fecha FROM sal_escaneos WHERE id IN (' . self::inList(self::ultimos('sal_escaneos', $cuenta, $ids, '', "estado <> 'error'")) . ')') as $r)
            $m[$r['servidor_id']]['sal'] = $r;
        foreach (DB::all('SELECT id, servidor_id, cuentas, root_total, criticos, altos, vencidas, sfit_estado, fecha FROM acc_escaneos WHERE id IN (' . self::inList(self::ultimos('acc_escaneos', $cuenta, $ids)) . ')') as $r)
            $m[$r['servidor_id']]['acc'] = $r;
        return $m;
    }

    /** Indicadores del grupo a partir de las métricas de sus miembros */
    public static function resumir(array $ids, array $m): array
    {
        $r = ['n' => count($ids), 'csd' => [], 'cve' => ['criticos' => 0, 'importantes' => 0, 'moderados' => 0, 'bajos' => 0, 'escaneados' => 0, 'reinicio' => 0],
              'dsc' => 0, 'sal' => ['crit' => 0, 'warn' => 0, 'revisados' => 0], 'acc' => ['criticos' => 0, 'altos' => 0, 'revisados' => 0]];
        $pcts = [];
        foreach ($ids as $id) {
            $x = $m[$id] ?? null; if (!$x) continue;
            foreach ($x['csd'] as $e => $c) $pcts[$e][] = (float) $c['pct'];
            if ($c = $x['cve']) { $r['cve']['escaneados']++; foreach (['criticos', 'importantes', 'moderados', 'bajos'] as $k) $r['cve'][$k] += (int) $c[$k]; $r['cve']['reinicio'] += (int) $c['reinicio'] ? 1 : 0; }
            if ($x['dsc']) $r['dsc']++;
            if ($s = $x['sal']) { $r['sal']['revisados']++; $r['sal']['crit'] += (int) $s['crit']; $r['sal']['warn'] += (int) $s['warn']; }
            if ($a = $x['acc']) { $r['acc']['revisados']++; $r['acc']['criticos'] += (int) $a['criticos']; $r['acc']['altos'] += (int) $a['altos']; }
        }
        foreach ($pcts as $e => $v) $r['csd'][$e] = ['prom' => round(array_sum($v) / count($v), 1), 'min' => min($v), 'medidos' => count($v)];
        return $r;
    }

    /**
     * Tendencia del % del grupo por estándar. En cada día en que se midió algún miembro, el promedio de la ÚLTIMA medición válida
     * de cada servidor hasta ese día (así el % no brinca porque un día se midió solo un servidor).
     * @return array<int, array{0:string,1:float,2:int}[]> estandar_id => [[AAAA-MM-DD, % promedio, servidores con medición], …]
     */
    public static function tendencia(int $cuenta, array $ids, int $dias = 365): array
    {
        if (!$ids) return [];
        $desde = date('Y-m-d', strtotime("-$dias days"));
        $out = []; $ult = []; $pts = [];
        foreach (DB::all("SELECT servidor_id, estandar_id, pct, substr(fecha, 1, 10) d FROM csd_mediciones WHERE cuenta_id = ? AND estado = 'ok' AND pct IS NOT NULL
                          AND estandar_id IS NOT NULL AND servidor_id IN (" . self::inList($ids) . ') ORDER BY estandar_id, fecha, id', [$cuenta]) as $r) {
            $e = (int) $r['estandar_id'];
            $ult[$e][(int) $r['servidor_id']] = (float) $r['pct'];
            $pts[$e][$r['d']] = [$r['d'], round(array_sum($ult[$e]) / count($ult[$e]), 1), count($ult[$e])];
        }
        foreach ($pts as $e => $p) { ksort($p); if ($p = array_values(array_filter($p, fn($x) => $x[0] >= $desde))) $out[$e] = $p; }
        return $out;
    }

    /** Avisos de seguridad (CVE) del grupo: uno por aviso, con en cuántos y cuáles servidores está */
    public static function vulnerabilidades(array $m, array $hosts): array
    {
        $esc = array_filter(array_map(fn($x) => $x['cve']['id'] ?? null, $m));
        if (!$esc) return [];
        $porEsc = array_flip($esc);   // escaneo_id => servidor_id
        $out = [];
        foreach (DB::all('SELECT escaneo_id, aviso, severidad, titulo, fecha_aviso, url, cves, n_cves, cvss_max, paquetes, reinicio FROM cve_hallazgos WHERE escaneo_id IN (' . self::inList($esc) . ')') as $h) {
            $a = &$out[$h['aviso']];
            $a ??= ['aviso' => $h['aviso'], 'severidad' => $h['severidad'], 'titulo' => $h['titulo'], 'fecha' => $h['fecha_aviso'], 'url' => $h['url'], 'cvss' => 0.0, 'cves' => [], 'paquetes' => [], 'srv' => []];
            $a['cvss'] = max($a['cvss'], (float) $h['cvss_max']);
            foreach (json_decode((string) $h['cves'], true) ?: [] as $c) $a['cves'][$c[0]] = 1;
            foreach (json_decode((string) $h['paquetes'], true) ?: [] as $p) $a['paquetes'][$p[0]] = 1;
            $a['srv'][$porEsc[$h['escaneo_id']]] = $hosts[$porEsc[$h['escaneo_id']]] ?? ('#' . $porEsc[$h['escaneo_id']]);
            unset($a);
        }
        $peso = ['Critical' => 4, 'Important' => 3, 'Moderate' => 2, 'Low' => 1];
        usort($out, fn($a, $b) => [($peso[$b['severidad']] ?? 0), count($b['srv']), $b['cvss']] <=> [($peso[$a['severidad']] ?? 0), count($a['srv']), $a['cvss']]);
        return array_values($out);
    }

    /** Controles que fallan en el grupo para un estándar: uno por control, con los servidores donde falla */
    public static function controlesFallidos(array $m, int $estandar, array $hosts): array
    {
        $med = [];
        foreach ($m as $sid => $x) if (isset($x['csd'][$estandar])) $med[(int) $x['csd'][$estandar]['id']] = $sid;
        if (!$med) return [];
        $out = [];
        foreach (DB::all("SELECT medicion_id, control_id, seccion, titulo, actual, esperado, remediacion FROM csd_resultados WHERE estado = 'FAIL' AND medicion_id IN (" . self::inList(array_keys($med)) . ')') as $r) {
            $c = &$out[$r['control_id']];
            $c ??= ['control' => $r['control_id'], 'seccion' => $r['seccion'], 'titulo' => $r['titulo'], 'esperado' => $r['esperado'], 'remediacion' => $r['remediacion'], 'srv' => []];
            $c['srv'][$med[$r['medicion_id']]] = $hosts[$med[$r['medicion_id']]] ?? '';
            unset($c);
        }
        usort($out, fn($a, $b) => count($b['srv']) <=> count($a['srv']) ?: strnatcmp($a['control'], $b['control']));
        return $out;
    }

    /** Software descubierto en el grupo: uno por producto y versión, con dónde está y cómo está */
    public static function software(array $m, array $hosts): array
    {
        $esc = array_filter(array_map(fn($x) => $x['dsc']['id'] ?? null, $m));
        if (!$esc) return [];
        $out = [];
        foreach (DB::all('SELECT servidor_id, categoria, producto, version, instancia, estado, puertos FROM dsc_componentes WHERE escaneo_id IN (' . self::inList($esc) . ')') as $c) {
            $k = $c['categoria'] . '|' . $c['producto'] . '|' . $c['version'];
            $p = &$out[$k];
            $p ??= ['categoria' => $c['categoria'], 'producto' => $c['producto'], 'version' => $c['version'], 'srv' => [], 'estados' => [], 'puertos' => []];
            $p['srv'][$c['servidor_id']] = $hosts[$c['servidor_id']] ?? '';
            $p['estados'][$c['estado']] = ($p['estados'][$c['estado']] ?? 0) + 1;
            foreach (preg_split('/[\s,]+/', (string) $c['puertos'], -1, PREG_SPLIT_NO_EMPTY) as $pt) $p['puertos'][$pt] = 1;
            unset($p);
        }
        $orden = array_flip(Descubrimiento::APLICATIVO);
        usort($out, fn($a, $b) => [($orden[$a['categoria']] ?? 99), $a['categoria'], $a['producto'], (string) $a['version']] <=> [($orden[$b['categoria']] ?? 99), $b['categoria'], $b['producto'], (string) $b['version']]);
        return $out;
    }

    // ------------------------------------------------------------------ cambios

    public static function guardar(int $cuenta, array $d, ?int $id = null): int
    {
        $nombre = trim(mb_substr((string) ($d['nombre'] ?? ''), 0, 120));
        if ($nombre === '') throw new \RuntimeException('El grupo necesita un nombre.');
        $dup = DB::val('SELECT id FROM grupos_app WHERE cuenta_id = ? AND nombre = ? COLLATE NOCASE AND id <> ?', [$cuenta, $nombre, (int) $id]);
        if ($dup) throw new \RuntimeException("Ya existe un grupo llamado «{$nombre}».");
        $crit = in_array($d['criticidad'] ?? '', array_keys(self::CRITICIDAD), true) ? $d['criticidad'] : null;
        $f = ['nombre' => $nombre, 'descripcion' => trim(mb_substr((string) ($d['descripcion'] ?? ''), 0, 1000)) ?: null,
              'responsable' => trim(mb_substr((string) ($d['responsable'] ?? ''), 0, 200)) ?: null, 'criticidad' => $crit, 'actualizado_en' => date('Y-m-d H:i:s')];
        if ($id) { DB::update('grupos_app', $id, $f); Auth::evento('grupo_app_editado', $nombre); return $id; }
        $id = DB::insert('grupos_app', $f + ['cuenta_id' => $cuenta, 'creado_por' => Auth::usuario()['usuario'] ?? null]);
        Auth::evento('grupo_app_creado', $nombre);
        return $id;
    }

    /** Agrega servidores (por id) al grupo; devuelve cuántos entraron nuevos */
    public static function agregar(int $cuenta, int $grupo, array $ids, ?string $rol = null): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return 0;
        $validos = array_map('intval', array_column(DB::all('SELECT id FROM servidores WHERE cuenta_id = ? AND id IN (' . self::inList($ids) . ')', [$cuenta]), 'id'));
        $rol = $rol !== null && in_array($rol, self::ROLES, true) ? $rol : null;
        $quien = Auth::usuario()['usuario'] ?? null; $n = 0;
        foreach ($validos as $sid)
            $n += DB::run('INSERT OR IGNORE INTO grupo_app_servidores (grupo_id, servidor_id, rol, agregado_por) VALUES (?, ?, ?, ?)', [$grupo, $sid, $rol, $quien]);
        if ($n) DB::run('UPDATE grupos_app SET actualizado_en = ? WHERE id = ?', [date('Y-m-d H:i:s'), $grupo]);
        return $n;
    }

    /**
     * Resuelve una lista pegada (hostnames, FQDN o IPs, separados por coma, espacio o renglón) contra el inventario.
     * Devuelve [ids encontrados, textos que no se encontraron].
     */
    public static function resolverLista(int $cuenta, string $texto): array
    {
        $items = array_values(array_unique(array_filter(array_map(fn($t) => mb_strtolower(trim($t)), preg_split('/[\s,;]+/', $texto)))));
        if (!$items) return [[], []];
        $porNombre = $porIp = [];
        foreach (DB::all('SELECT id, hostname, fqdn, ip_acceso, ips FROM servidores WHERE cuenta_id = ?', [$cuenta]) as $s) {
            foreach ([$s['hostname'], $s['fqdn'], strtok((string) $s['fqdn'], '.')] as $n) if ($n) $porNombre[mb_strtolower($n)][] = (int) $s['id'];
            foreach (array_merge([$s['ip_acceso']], json_decode((string) $s['ips'], true) ?: []) as $ip) if ($ip) $porIp[$ip][] = (int) $s['id'];
        }
        $ids = []; $faltan = [];
        foreach ($items as $t) {
            $hit = $porIp[$t] ?? $porNombre[$t] ?? $porNombre[strtok($t, '.')] ?? null;
            if ($hit) array_push($ids, ...$hit); else $faltan[] = $t;
        }
        return [array_values(array_unique($ids)), $faltan];
    }

    /** Crea un grupo por cada valor distinto de la columna «Aplicativo» del inventario (y mete ahí sus servidores) */
    public static function desdeAplicativo(int $cuenta): array
    {
        $creados = 0; $agregados = 0;
        $porApp = [];
        foreach (DB::all("SELECT id, TRIM(aplicativo) app FROM servidores WHERE cuenta_id = ? AND TRIM(COALESCE(aplicativo, '')) <> ''", [$cuenta]) as $s) $porApp[$s['app']][] = (int) $s['id'];
        foreach ($porApp as $app => $ids) {
            $gid = (int) DB::val('SELECT id FROM grupos_app WHERE cuenta_id = ? AND nombre = ? COLLATE NOCASE', [$cuenta, $app]);
            if (!$gid) { $gid = self::guardar($cuenta, ['nombre' => $app, 'descripcion' => 'Creado desde la columna «Aplicativo» del inventario.']); $creados++; }
            $agregados += self::agregar($cuenta, $gid, $ids);
        }
        return [$creados, $agregados, count($porApp)];
    }

    // ------------------------------------------------------------------ reporte

    public static function reporte(int $cuenta, array $g): Xlsx
    {
        $cta = DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]) ?? '';
        $mi = self::miembros($cuenta, (int) $g['id']);
        $ids = array_map(fn($s) => (int) $s['id'], $mi);
        $hosts = array_column($mi, 'hostname', 'id');
        $m = self::metricas($cuenta, $ids);
        $res = self::resumir($ids, $m);
        $est = array_column(Estandar::lista($cuenta), null, 'id');
        $x = new Xlsx("Grupo de aplicación {$g['nombre']} · $cta");

        $pares = [['Cuenta', $cta], ['Grupo de aplicación', $g['nombre']], ['Descripción', $g['descripcion']], ['Responsable', $g['responsable']], ['Criticidad', $g['criticidad']],
            ['Servidores', $res['n']], ['De producción', count(array_filter($mi, fn($s) => $s['prod']))], ['Generado', date('Y-m-d H:i')]];
        foreach ($res['csd'] as $e => $c) $pares[] = [($est[$e]['nombre'] ?? "Estándar $e") . ' · promedio', $c['prom'] . ' % (' . $c['medidos'] . ' de ' . $res['n'] . ' medidos, mínimo ' . $c['min'] . ' %)'];
        $pares[] = ['Vulnerabilidades (avisos)', "Críticos {$res['cve']['criticos']} · Importantes {$res['cve']['importantes']} · Moderados {$res['cve']['moderados']} · Bajos {$res['cve']['bajos']} ({$res['cve']['escaneados']} servidores escaneados)"];
        $pares[] = ['Software descubierto', "{$res['dsc']} de {$res['n']} servidores"];
        $pares[] = ['Qué incluye', 'La última medición válida de cada servidor (cumplimiento, CVE, software, healthcheck y cuentas). Nada se volvió a escanear para este reporte.'];
        $x->resumen('Resumen', $pares);

        $encE = []; foreach ($res['csd'] as $e => $_) $encE[$e] = ($est[$e]['nombre'] ?? "Estándar $e") . ' %';
        $enc = ['Servidor', 'Rol', 'IP de acceso', 'Sistema operativo', 'Ambiente', 'Producción', ...array_values($encE),
            'CVE críticos', 'CVE importantes', 'CVE moderados', 'CVE bajos', 'Requiere reinicio', 'Último escaneo CVE', 'Componentes de software', 'Healthcheck', 'Healthcheck CRIT', 'Healthcheck WARN',
            'Cuentas', 'Con root', 'Hallazgos críticos de sudo', 'SFIT'];
        $filas = [];
        foreach ($mi as $s) {
            $q = $m[$s['id']];
            $fila = [$s['hostname'], $s['rol'], $s['ip_acceso'], $s['so'], $s['ambiente'], $s['prod'] ? 'Sí' : 'No'];
            foreach ($encE as $e => $_) $fila[] = isset($q['csd'][$e]) ? (float) $q['csd'][$e]['pct'] : null;
            $c = $q['cve']; $sa = $q['sal']; $a = $q['acc'];
            array_push($fila, $c ? (int) $c['criticos'] : null, $c ? (int) $c['importantes'] : null, $c ? (int) $c['moderados'] : null, $c ? (int) $c['bajos'] : null,
                $c ? ((int) $c['reinicio'] ? 'Sí' : 'No') : null, $c ? substr($c['fecha'], 0, 16) : null, $q['dsc'] ? (int) $q['dsc']['componentes'] : null,
                $sa['peor'] ?? null, $sa ? (int) $sa['crit'] : null, $sa ? (int) $sa['warn'] : null,
                $a ? (int) $a['cuentas'] : null, $a ? (int) $a['root_total'] : null, $a ? (int) $a['criticos'] : null, $a['sfit_estado'] ?? null);
            $filas[] = $fila;
        }
        $tipos = ['IP de acceso' => 'texto']; foreach ($encE as $t) $tipos[$t] = 'num1';
        $x->hoja('Servidores', $enc, $filas, $tipos);

        $x->hoja('Vulnerabilidades', ['Aviso', 'Severidad', 'Título', 'CVSS máx.', 'CVEs', 'Servidores afectados', 'Cuántos', 'Paquetes', 'Fecha del aviso', 'Enlace'],
            array_map(fn($v) => [$v['aviso'], $v['severidad'], $v['titulo'], $v['cvss'] ?: null, implode(' ', array_keys($v['cves'])), implode(', ', $v['srv']), count($v['srv']),
                implode(', ', array_keys($v['paquetes'])), $v['fecha'], $v['url']], self::vulnerabilidades($m, $hosts)), ['CVSS máx.' => 'num1', 'Cuántos' => 'num']);

        foreach ($res['csd'] as $e => $_) {
            $nom = mb_substr('Falla ' . ($est[$e]['nombre'] ?? $e), 0, 31);
            $x->hoja($nom, ['Control', 'Sección', 'Título', 'Esperado', 'Servidores donde falla', 'Cuántos', 'Remediación'],
                array_map(fn($c) => [$c['control'], $c['seccion'], $c['titulo'], $c['esperado'], implode(', ', $c['srv']), count($c['srv']), $c['remediacion']], self::controlesFallidos($m, $e, $hosts)),
                ['Control' => 'texto', 'Cuántos' => 'num']);
        }

        $ten = [];
        foreach (self::tendencia($cuenta, $ids) as $e => $pts) foreach ($pts as [$d, $p, $n]) $ten[] = [$est[$e]['nombre'] ?? "Estándar $e", $d, $p, $n];
        $x->hoja('Tendencia', ['Estándar', 'Fecha', '% promedio del grupo', 'Servidores con medición'], $ten, ['% promedio del grupo' => 'num1', 'Servidores con medición' => 'num']);

        $x->hoja('Software', ['Categoría', 'Producto', 'Versión', 'Servidores', 'Cuántos', 'Estado', 'Puertos'],
            array_map(fn($p) => [$p['categoria'], $p['producto'], $p['version'], implode(', ', $p['srv']), count($p['srv']),
                implode(', ', array_map(fn($k, $n) => "$k ($n)", array_keys($p['estados']), $p['estados'])), implode(' ', array_keys($p['puertos']))], self::software($m, $hosts)),
            ['Versión' => 'texto', 'Cuántos' => 'num', 'Puertos' => 'texto']);
        return $x;
    }

    public static function nombreArchivo(array $g, string $ext = 'xlsx'): string
    {
        $n = preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $g['nombre'])));
        return 'shikata_grupo_' . trim($n, '_') . '_' . date('Ymd_Hi') . '.' . $ext;
    }

    /** Datos del PDF del grupo para bin/pdf_reporte.py (resumen, tendencia y las tablas principales; lo completo va en el Excel) */
    public static function datosPdf(int $cuenta, array $g): array
    {
        $mi = self::miembros($cuenta, (int) $g['id']);
        $ids = array_map(fn($s) => (int) $s['id'], $mi);
        $hosts = array_column($mi, 'hostname', 'id');
        $m = self::metricas($cuenta, $ids);
        $res = self::resumir($ids, $m);
        $est = array_column(Estandar::lista($cuenta), null, 'id');
        $col = fn($p) => $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 80 ? 'warning' : 'danger'));
        $sev = ['Critical' => ['Crítico', 'danger'], 'Important' => ['Importante', 'warning'], 'Moderate' => ['Moderado', 'info'], 'Low' => ['Bajo', 'secondary']];
        $nProd = count(array_filter($mi, fn($s) => $s['prod']));
        $r = ['titulo' => 'Grupo de aplicación · ' . $g['nombre'],
              'subtitulo' => count($mi) . ' servidor(es)' . ($g['responsable'] ? ' · responsable ' . $g['responsable'] : '') . ($g['criticidad'] ? ' · criticidad ' . $g['criticidad'] : ''),
              'resumen' => [['Servidores', count($mi), 'primary'], ['De producción', $nProd, $nProd ? 'danger' : 'secondary']], 'secciones' => []];
        foreach (array_slice($res['csd'], 0, 2, true) as $e => $c) $r['resumen'][] = [mb_strimwidth($est[$e]['nombre'] ?? "Estándar $e", 0, 26, '…'), $c['prom'] . ' %', $col($c['prom'])];
        array_push($r['resumen'], ['Avisos críticos (CVE)', $res['cve']['criticos'], $res['cve']['criticos'] ? 'danger' : 'success'],
            ['Avisos importantes (CVE)', $res['cve']['importantes'], $res['cve']['importantes'] ? 'warning' : 'success']);
        if ($res['sal']['crit'] && count($r['resumen']) < 6) $r['resumen'][] = ['Healthcheck CRIT', $res['sal']['crit'], 'danger'];
        $ten = self::tendencia($cuenta, $ids);
        $r['secciones'][] = ['titulo' => 'Tendencia del cumplimiento', 'nota' => 'En cada fecha en que se midió algún servidor del grupo: promedio de la última medición válida de cada servidor hasta ese día (12 meses). La línea verde punteada es la meta (90 %).',
            'linea' => ['meta' => 90, 'series' => array_map(fn($e, $p) => ['nombre' => $est[$e]['nombre'] ?? "Estándar $e", 'pts' => $p], array_keys($ten), $ten)]];
        $cols = [['Servidor', 16], ['Rol', 8], ['IP', 9], ['Sistema operativo', 16], ['Ambiente', 8]];
        foreach ($res['csd'] as $e => $_) $cols[] = [($est[$e]['nombre'] ?? "Estándar $e") . ' %', 9];
        array_push($cols, ['CVE crít. / imp.', 8], ['Healthcheck', 8], ['Con root', 6]);
        $r['secciones'][] = ['titulo' => 'Servidores', 'columnas' => $cols, 'filas' => array_map(function ($s) use ($m, $res, $col) {
            $q = $m[$s['id']];
            $f = [$s['hostname'] . ($s['prod'] ? ' (PROD)' : ''), (string) $s['rol'], (string) $s['ip_acceso'], (string) $s['so'], (string) $s['ambiente']];
            foreach ($res['csd'] as $e => $_) $f[] = isset($q['csd'][$e]) ? ['t' => $q['csd'][$e]['pct'] . ' %', 'c' => $col((float) $q['csd'][$e]['pct'])] : '—';
            $f[] = $q['cve'] ? "{$q['cve']['criticos']} / {$q['cve']['importantes']}" : '—';
            $f[] = $q['sal'] ? ['t' => (string) $q['sal']['peor'], 'c' => ['CRIT' => 'danger', 'WARN' => 'warning', 'OK' => 'success'][$q['sal']['peor']] ?? 'secondary'] : '—';
            $f[] = $q['acc'] ? (string) $q['acc']['root_total'] : '—';
            return $f;
        }, $mi)];
        $vul = array_slice(self::vulnerabilidades($m, $hosts), 0, 40);
        $r['secciones'][] = ['titulo' => 'Vulnerabilidades más graves', 'nota' => 'Hasta 40 avisos, del más grave al menos grave; la lista completa va en el reporte Excel.',
            'columnas' => [['Aviso', 9], ['Severidad', 7], ['Título', 30], ['CVSS', 4], ['Servidores', 28], ['#', 3]],
            'filas' => array_map(fn($v) => [$v['aviso'], ['t' => $sev[$v['severidad']][0] ?? $v['severidad'], 'c' => $sev[$v['severidad']][1] ?? 'secondary'], $v['titulo'], $v['cvss'] ?: '', implode(', ', $v['srv']), count($v['srv'])], $vul)];
        foreach (array_slice($res['csd'], 0, 2, true) as $e => $_) {
            $fal = array_slice(self::controlesFallidos($m, $e, $hosts), 0, 40);
            $r['secciones'][] = ['titulo' => 'Controles que fallan · ' . ($est[$e]['nombre'] ?? "Estándar $e"), 'nota' => 'Hasta 40, primero los que fallan en más servidores.',
                'columnas' => [['Control', 9], ['Título', 32], ['Esperado', 18], ['Servidores donde falla', 28], ['#', 3]],
                'filas' => array_map(fn($c) => [$c['control'], $c['titulo'], (string) $c['esperado'], implode(', ', $c['srv']), count($c['srv'])], $fal)];
        }
        return $r;
    }
}
