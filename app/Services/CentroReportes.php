<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Centro de reportes: un reporte por módulo (inventario, cumplimiento, vulnerabilidades, cuentas, healthcheck, software,
 * postcuántico, grupos, cambios, CIS y actividad) y un reporte general que los junta. Cada módulo se arma una sola vez
 * en una estructura neutra (tarjetas, gráficas, hallazgos y tablas tipadas) y de ahí salen el Excel y el PDF.
 *
 * Todo sale de la última medición o escaneo válido de cada servidor que ya está en Shikata: no entra a los servidores.
 * El filtro (plataforma, sitio, ambiente, producción, grupo) limita los servidores de todos los módulos a la vez.
 */
class CentroReportes
{
    /** clave => [título, ícono bootstrap, color, descripción] (el orden es el del reporte general) */
    public const MODULOS = [
        'inventario' => ['Inventario de servidores', 'server', 'primary', 'Plataforma, sitio, ambiente, sistema operativo, recursos, parches y reinicios de cada servidor.'],
        'cumplimiento' => ['Cumplimiento CSD / CIS', 'shield-check', 'success', 'Porcentaje por estándar, tramos, evolución, controles que más fallan y exclusiones vigentes.'],
        'vulnerabilidades' => ['Vulnerabilidades (CVE)', 'bug', 'danger', 'Avisos de seguridad por severidad, servidores más expuestos y los que requieren reinicio.'],
        'accesos' => ['Cuentas y sudo', 'person-lock', 'serio', 'Cuentas que llegan a root, vigencia de contraseñas y lineamientos de sudo (SFIT).'],
        'salud' => ['Healthcheck', 'heart-pulse', 'info', 'Revisiones críticas y advertencias de cada servidor, las que más se repiten y el tiempo encendido.'],
        'software' => ['Software descubierto', 'radar', 'primary', 'Aplicaciones, bases de datos, middleware y agentes por servidor, con sus versiones.'],
        'postcuantico' => ['Preparación postcuántica', 'shield-lock', 'dark', 'SSH híbrido postcuántico contra solo clásico, versiones de OpenSSH y algoritmos débiles.'],
        'grupos' => ['Grupos de aplicación', 'grid-1x2', 'warning', 'Cada aplicativo como un todo: servidores, cumplimiento y vulnerabilidades del grupo.'],
        'cambios' => ['Cambios VMware / GCP', 'activity', 'secondary', 'Máquinas nuevas, desaparecidas, apagadas y cambios de recursos de los últimos 90 días.'],
        'cis' => ['Aplicación de CIS', 'tools', 'success', 'Simulaciones y aplicaciones del endurecimiento CIS, con el antes y el después.'],
        'actividad' => ['Actividad de Shikata', 'clock-history', 'secondary', 'Corridas de los últimos 90 días por tipo y estado, y quién las lanzó.'],
    ];
    /** Color de la pestaña del Excel por módulo */
    private const TAB = ['primary' => '2563EB', 'success' => '198754', 'danger' => 'DC3545', 'serio' => 'EA580C', 'info' => '0D96B4', 'dark' => '343A40', 'warning' => 'E69600', 'secondary' => '6C757D'];
    /** Filas máximas por tabla en el PDF ejecutivo (el completo y el Excel llevan todo) */
    public const TOPE_EJECUTIVO = 25;

    private static array $srv = [];
    private static array $ids = [];

    // ================================================================== filtros

    /** Opciones de los filtros para la pantalla: plataformas, sitios por plataforma, ambientes y grupos */
    public static function opciones(int $cuenta): array
    {
        $map = Alcance::mapa($cuenta);
        $act = array_flip(array_map('intval', array_column(DB::all("SELECT id FROM servidores WHERE cuenta_id = ? AND estado = 'activo'", [$cuenta]), 'id')));
        $o = ['plat' => [], 'sitio' => [], 'amb' => []];
        foreach ($map as $id => $m) {
            if (!isset($act[$id])) continue;
            $o['plat'][$m['p']] = ($o['plat'][$m['p']] ?? 0) + 1;
            $o['sitio'][$m['p']][$m['s']] = ($o['sitio'][$m['p']][$m['s']] ?? 0) + 1;
            $o['amb'][$m['a']] = ($o['amb'][$m['a']] ?? 0) + 1;
        }
        arsort($o['plat']); arsort($o['amb']); foreach ($o['sitio'] as &$s) ksort($s); unset($s);
        $o['grupos'] = DB::all('SELECT g.id, g.nombre, COUNT(m.servidor_id) n FROM grupos_app g LEFT JOIN grupo_app_servidores m ON m.grupo_id = g.id WHERE g.cuenta_id = ? GROUP BY g.id ORDER BY g.nombre COLLATE NOCASE', [$cuenta]);
        $o['total'] = count($act);
        return $o;
    }

    /** Normaliza el filtro que llega de la pantalla */
    public static function filtro(array $in): array
    {
        return ['plat' => trim((string) ($in['plat'] ?? '')), 'sitio' => trim((string) ($in['sitio'] ?? '')), 'amb' => trim((string) ($in['amb'] ?? '')),
                'prod' => in_array($in['prod'] ?? '', ['si', 'no'], true) ? $in['prod'] : '', 'grupo' => (int) ($in['grupo'] ?? 0)];
    }

    /** Texto legible del filtro («Todos los servidores» si no hay) */
    public static function describir(int $cuenta, array $f): string
    {
        $p = [];
        if ($f['plat']) $p[] = $f['plat'] . ($f['sitio'] ? ' · ' . $f['sitio'] : '');
        elseif ($f['sitio']) $p[] = $f['sitio'];
        if ($f['amb']) $p[] = 'ambiente ' . $f['amb'];
        if ($f['prod'] === 'si') $p[] = 'solo producción'; elseif ($f['prod'] === 'no') $p[] = 'sin producción';
        if ($f['grupo']) $p[] = 'grupo ' . (DB::val('SELECT nombre FROM grupos_app WHERE id = ? AND cuenta_id = ?', [$f['grupo'], $cuenta]) ?? '#' . $f['grupo']);
        return $p ? implode(' · ', $p) : 'Todos los servidores';
    }

    /** Carga los servidores del filtro (id => datos) para que los módulos los usen */
    private static function cargar(int $cuenta, array $f): void
    {
        $map = Alcance::mapa($cuenta);
        $miembros = $f['grupo'] ? array_flip(array_map('intval', array_column(DB::all('SELECT servidor_id FROM grupo_app_servidores WHERE grupo_id = ?', [$f['grupo']]), 'servidor_id'))) : null;
        self::$srv = [];
        foreach (DB::all("SELECT id, uuid, uuid_fuente, vm_id, credencial_id, hostname, fqdn, ip_acceso, ips, so, so_version, kernel, arquitectura, cpu, ram_mb, swap_mb, ultimo_reinicio, ultimo_parche,
                          python, selinux, zona_horaria, fabricante, modelo, serie, entorno, aplicativo, responsable, notas, ultima_recoleccion, ultimo_error, conexion FROM servidores WHERE cuenta_id = ? AND estado = 'activo' ORDER BY hostname COLLATE NOCASE", [$cuenta]) as $s) {
            $id = (int) $s['id']; $m = $map[$id] ?? ['p' => 'Sin dato', 's' => 'Sin sitio', 'v' => '', 'a' => 'Sin ambiente', 'pr' => 0];
            if ($f['plat'] && $m['p'] !== $f['plat']) continue;
            if ($f['sitio'] && $m['s'] !== $f['sitio']) continue;
            if ($f['amb'] && $m['a'] !== $f['amb']) continue;
            if ($f['prod'] === 'si' && !$m['pr']) continue;
            if ($f['prod'] === 'no' && $m['pr']) continue;
            if ($miembros !== null && !isset($miembros[$id])) continue;
            self::$srv[$id] = $s + ['plat' => $m['p'], 'sitio' => $m['s'], 'vc' => $m['v'], 'amb' => $m['a'], 'prod' => (bool) $m['pr']];
        }
        self::$ids = array_keys(self::$srv);
    }

    private static function host(int $id, string $alt = ''): string
    {
        $s = self::$srv[$id] ?? null;
        return $s ? ($s['hostname'] ?: $alt) . ($s['prod'] ? ' (PROD)' : '') : $alt;
    }
    /** Columnas de la ficha completa de cada servidor (4º elemento 'x' = solo en el Excel) */
    private const COLS_FICHA = [
        ['Servidor (hostname)', 13], ['VM (VMware / GCP)', 13], ['IP de acceso', 10, 'texto'], ['Plataforma', 7], ['Sitio', 8], ['vCenter / proyecto', 9, null, 'x'], ['Ambiente', 8], ['Prod.', 6],
        ['SO', 7], ['Sistema operativo', 20, null, 'x'], ['Kernel', 15, null, 'x'], ['vCPU', 5, 'num'], ['RAM (GB)', 6, 'num1'], ['Swap (GB)', 6, 'num1', 'x'],
        ['Último parche', 9], ['Días', 5, 'num'], ['Último reinicio', 9], ['Días ', 5, 'num'], ['SELinux', 7, null, 'x'], ['Aplicativo', 11], ['Responsable', 9, null, 'x'],
        // VMware / GCP
        ['Powerstate / estado', 9, null, 'x'], ['DNS Name (VMware) / hostname (GCP)', 14, null, 'x'], ['IP primaria (plataforma)', 11, 'texto', 'x'], ['Todas las IPs (plataforma)', 18, 'texto', 'x'],
        ['Datacenter / zona', 10, null, 'x'], ['Cluster / tipo de máquina', 12, null, 'x'], ['Host ESXi', 16, null, 'x'], ['SO según VMware / GCP', 18, null, 'x'], ['vCPU (plataforma)', 6, 'num', 'x'], ['RAM plataforma (GB)', 7, 'num1', 'x'],
        ['BIOS UUID / Instance ID', 22, 'texto', 'x'], ['VMware Tools', 10, null, 'x'], ['Visto en el último barrido', 11, null, 'x'], ['Ya no está en la plataforma desde', 11, null, 'x'],
        // sistema operativo
        ['FQDN', 18, null, 'x'], ['IPs del SO', 18, 'texto', 'x'], ['Credencial que entró', 12, null, 'x'], ['Arquitectura', 7, null, 'x'], ['Python', 6, 'texto', 'x'], ['Zona horaria', 12, null, 'x'],
        ['Fabricante / modelo', 18, null, 'x'], ['Serie', 20, 'texto', 'x'], ['UUID', 22, 'texto', 'x'], ['UUID leído de', 8, null, 'x'], ['Última recolección', 11, null, 'x'], ['Último error', 20, null, 'x'],
        // cuenta y conexión
        ['Entorno', 8, null, 'x'], ['Notas', 20, null, 'x'], ['Último intento', 11, null, 'x'], ['IP del último intento', 10, 'texto', 'x'], ['Credencial del último intento', 12, null, 'x'], ['Resultado', 7, null, 'x'],
        // cambios detectados en VMware / GCP para esta máquina (todo el historial, del más reciente al más viejo)
        ['Cambios', 7, 'num'], ['Último cambio', 11, null, 'x'], ['Detalle de cambios (VMware / GCP)', 60, null, 'x'],
    ];
    /** Cuántos cambios se listan en la celda de detalle (el resto se resume) */
    private const TOPE_CAMBIOS = 40;

    /** Una fila por servidor con toda su ficha: VMware o GCP, sistema operativo, datos de la cuenta y el último intento de conexión */
    private static function fichas(int $cuenta, array $s): array
    {
        $ips = fn($j) => implode(' ', json_decode((string) $j, true) ?: []);
        $fh = fn($f) => $f ? substr($f, 0, 16) : null;
        $vmIds = array_values(array_filter(array_map(fn($x) => (int) $x['vm_id'], $s)));
        $vm = $vmIds ? array_column(DB::all('SELECT v.*, c.nombre vcenter FROM vm_vmware v JOIN vcenters c ON c.id = v.vcenter_id WHERE v.id IN (' . implode(',', $vmIds) . ')'), null, 'id') : [];
        $gcp = [];
        foreach (DB::all('SELECT * FROM vm_gcp WHERE cuenta_id = ? AND servidor_id IS NOT NULL ORDER BY desaparecida_en IS NULL, id', [$cuenta]) as $g) $gcp[(int) $g['servidor_id']] = $g;   // la vigente gana
        $cred = array_column(DB::all('SELECT id, nombre FROM credenciales'), 'nombre', 'id');   // solo el nombre: nunca el usuario
        $int = $vmIds ? array_column(DB::all('SELECT i.vm_id, i.fecha, i.ip, i.credencial_id, i.resultado FROM intentos i JOIN (SELECT vm_id, MAX(id) m FROM intentos WHERE vm_id IN (' . implode(',', $vmIds) . ') GROUP BY vm_id) u ON u.m = i.id'), null, 'vm_id') : [];
        // cambios por máquina: VMware por vm_id, GCP por la vm_gcp ligada al servidor
        $cv = []; $cg = [];
        if ($vmIds) foreach (DB::all('SELECT vm_id, tipo, antes, despues, fecha, usuario_vc FROM cambios_vmware WHERE vm_id IN (' . implode(',', $vmIds) . ') ORDER BY fecha DESC, id DESC') as $c) $cv[(int) $c['vm_id']][] = $c;
        $gIds = array_values(array_filter(array_map(fn($g) => (int) $g['id'], $gcp)));
        if ($gIds) foreach (DB::all('SELECT vm_id, tipo, antes, despues, fecha FROM cambios_gcp WHERE vm_id IN (' . implode(',', $gIds) . ') ORDER BY fecha DESC, id DESC') as $c) $cg[(int) $c['vm_id']][] = $c;
        $txtCambio = function (array $c): string {
            $t = substr((string) $c['fecha'], 0, 16) . ' ' . (Barrido::TIPOS[$c['tipo']][0] ?? $c['tipo']);
            $ad = trim(($c['antes'] ?? '') !== '' ? $c['antes'] : '') . (($c['despues'] ?? '') !== '' ? ' → ' . $c['despues'] : '');
            if (trim($ad, ' →') !== '') $t .= ': ' . trim($ad);
            if (!empty($c['usuario_vc'])) $t .= ' (' . $c['usuario_vc'] . ')';
            return $t;
        };
        $res = ['ok' => self::b('Entró', 'success'), 'auth' => self::b('Credencial rechazada', 'danger'), 'red' => self::b('Sin red', 'secondary')];
        $filas = [];
        foreach ($s as $id => $x) {
            $v = $x['vm_id'] ? ($vm[(int) $x['vm_id']] ?? null) : null; $g = $gcp[$id] ?? null; $i = $x['vm_id'] ? ($int[(int) $x['vm_id']] ?? null) : null;
            $p = $v ? [$v['nombre'], $v['power'], $v['dns_name'], $v['ip_primaria'], $ips($v['ips']), $v['datacenter'], $v['cluster'], $v['host_esx'], $v['os_vmware'], $v['cpu'] ? (int) $v['cpu'] : null,
                       $v['ram_mb'] ? round($v['ram_mb'] / 1024, 1) : null, $v['bios_uuid'], $v['tools'], $fh($v['visto_en']), $fh($v['desaparecida_en'])]
               : ($g ? [$g['nombre'], $g['estado'], $g['hostname_os'] ?: $g['hostname'], $g['ip_primaria'], $ips($g['ips']), $g['zona'], $g['tipo_maquina'], null, $g['os_largo'] ?: $g['so'], $g['cpu'] ? (int) $g['cpu'] : null,
                       $g['ram_mb'] ? round($g['ram_mb'] / 1024, 1) : null, $g['instance_id'], null, $fh($g['visto_en']), $fh($g['desaparecida_en'])]
               : array_fill(0, 15, null));
            $filas[] = array_merge(
                [$x['hostname'], $p[0], $x['ip_acceso'], $x['plat'], $x['sitio'], $x['vc'], $x['amb'], $x['prod'] ? self::b('PROD', 'danger') : '', self::soCorto($x), trim((string) $x['so']), $x['kernel'],
                 $x['cpu'] ? (int) $x['cpu'] : null, $x['ram_mb'] ? round($x['ram_mb'] / 1024, 1) : null, $x['swap_mb'] !== null ? round($x['swap_mb'] / 1024, 1) : null,
                 $x['ultimo_parche'] ? substr($x['ultimo_parche'], 0, 10) : null, self::dias($x['ultimo_parche']), $x['ultimo_reinicio'] ? substr($x['ultimo_reinicio'], 0, 10) : null, self::dias($x['ultimo_reinicio']),
                 $x['selinux'], $x['aplicativo'], $x['responsable']],
                array_slice($p, 1),
                [$x['fqdn'], $ips($x['ips']), $x['credencial_id'] ? ($cred[(int) $x['credencial_id']] ?? null) : null, $x['arquitectura'], $x['python'], $x['zona_horaria'],
                 trim($x['fabricante'] . ' ' . $x['modelo']) ?: null, $x['serie'], $x['uuid'], $x['uuid_fuente'] === 'so' ? 'SO' : ($x['uuid_fuente'] ? 'VMware' : null), $fh($x['ultima_recoleccion']), $x['ultimo_error'],
                 $x['entorno'], $x['notas'], $i ? $fh($i['fecha']) : null, $i['ip'] ?? null, $i && $i['credencial_id'] ? ($cred[(int) $i['credencial_id']] ?? null) : null, $i ? ($res[$i['resultado']] ?? $i['resultado']) : null],
                self::celdaCambios($v ? ($cv[(int) $v['id']] ?? []) : ($g ? ($cg[(int) $g['id']] ?? []) : []), $txtCambio));
        }
        return $filas;
    }

    /** [n, último, detalle] de los cambios de una máquina */
    private static function celdaCambios(array $cs, callable $txt): array
    {
        if (!$cs) return [0, null, null];
        $l = array_map($txt, array_slice($cs, 0, self::TOPE_CAMBIOS));
        if (count($cs) > self::TOPE_CAMBIOS) $l[] = '… y ' . (count($cs) - self::TOPE_CAMBIOS) . ' más (ver Cambios VMware/GCP)';
        return [count($cs), substr((string) $cs[0]['fecha'], 0, 16), implode(' | ', $l)];
    }

    private static function soCorto(array $x): string
    {
        if (preg_match('/red hat|rhel/i', (string) $x['so'])) return 'RHEL ' . ($x['so_version'] ?: '?');
        return trim(preg_replace('/\s+release\s+/i', ' ', preg_replace('/\s*\(.*\)$/', '', (string) $x['so']))) ?: '—';
    }
    private static function in(): string { return self::$ids ? implode(',', self::$ids) : '0'; }
    private static function b(string $t, string $c): array { return ['t' => $t, 'c' => $c]; }
    private static function colPct(?float $p): string { return $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 75 ? 'warning' : 'danger')); }
    private static function n($v): string { return number_format((float) $v, 0, '.', ','); }
    private static function dias(?string $f): ?int { return $f ? (int) floor((time() - strtotime($f)) / 86400) : null; }
    private static function pctDe(int $a, int $b): string { return $b ? round(100 * $a / $b) . ' %' : '—'; }

    // ================================================================== armado

    /**
     * Arma los módulos pedidos para el filtro. Devuelve [clave => módulo]; cada módulo:
     * titulo, icono, color, descripcion, vacio (sin datos), kpis [[etiqueta, valor, color, sub]], graficas, hallazgos [[texto, color]],
     * secciones [['titulo', 'nota', 'columnas' => [[nombre, ancho, tipo]], 'filas']]
     */
    public static function armar(int $cuenta, array $f, array $modulos): array
    {
        self::cargar($cuenta, $f);
        $r = [];
        foreach ($modulos as $k) {
            if (!isset(self::MODULOS[$k])) continue;
            [$t, $i, $c, $d] = self::MODULOS[$k];
            $m = self::{'m' . ucfirst($k)}($cuenta);
            $r[$k] = ['clave' => $k, 'titulo' => $t, 'icono' => $i, 'color' => $c, 'descripcion' => $d] + $m + ['kpis' => [], 'graficas' => [], 'hallazgos' => [], 'secciones' => [], 'vacio' => false];
        }
        return $r;
    }

    public static function nServidores(): int { return count(self::$ids); }

    // ------------------------------------------------------------------ 1. inventario
    private static function mInventario(int $cuenta): array
    {
        $s = self::$srv; $n = count($s);
        if (!$n) return ['vacio' => true];
        $plat = array_count_values(array_column($s, 'plat')); arsort($plat);
        $so = []; foreach ($s as $x) { $k = preg_match('/red hat|rhel/i', (string) $x['so']) && preg_match('/^(\d+)/', (string) $x['so_version'], $mm) ? 'RHEL ' . $mm[1] : (trim(preg_replace('/\s+release.*$/i', '', (string) $x['so'])) ?: 'Sin dato'); $so[$k] = ($so[$k] ?? 0) + 1; }
        arsort($so);
        $sitios = []; foreach ($s as $x) { $k = $x['sitio']; $sitios[$k] ??= [0, 0]; $sitios[$k][$x['prod'] ? 0 : 1]++; }
        uasort($sitios, fn($a, $b) => array_sum($b) <=> array_sum($a));
        $tramo = fn(?int $d) => $d === null ? 'Sin dato' : ($d <= 90 ? '≤ 90 días' : ($d <= 180 ? '91–180' : ($d <= 365 ? '181–365' : '> 1 año')));
        $orden = ['≤ 90 días', '91–180', '181–365', '> 1 año', 'Sin dato'];
        $par = array_fill_keys($orden, 0); $rei = array_fill_keys($orden, 0);
        foreach ($s as $x) { $par[$tramo(self::dias($x['ultimo_parche']))]++; $rei[$tramo(self::dias($x['ultimo_reinicio']))]++; }
        $prod = count(array_filter($s, fn($x) => $x['prod']));
        $viejo = count(array_filter($s, fn($x) => ($d = self::dias($x['ultimo_parche'])) !== null && $d > 180));
        $sinRe = count(array_filter($s, fn($x) => ($d = self::dias($x['ultimo_reinicio'])) !== null && $d > 365));
        $eol = array_sum(array_intersect_key($so, array_flip(['RHEL 5', 'RHEL 6', 'RHEL 7'])));
        $cpu = array_sum(array_map(fn($x) => (int) $x['cpu'], $s)); $ram = round(array_sum(array_map(fn($x) => (int) $x['ram_mb'], $s)) / 1024);
        $h = [];
        if ($eol) $h[] = [self::n($eol) . " servidor(es) con RHEL 7 o anterior (" . self::pctDe($eol, $n) . " del total): fuera de soporte estándar de Red Hat; planear migración o soporte extendido.", 'danger'];
        if ($viejo) $h[] = [self::n($viejo) . ' servidor(es) sin parches en más de 180 días' . (($vp = count(array_filter($s, fn($x) => $x['prod'] && ($d = self::dias($x['ultimo_parche'])) !== null && $d > 180))) ? ", $vp de ellos de producción." : '.'), 'warning'];
        if ($sinRe) $h[] = [self::n($sinRe) . ' servidor(es) llevan más de un año sin reiniciar: el kernel que corre puede no ser el que se parchó.', 'warning'];
        $h[] = ["Plataformas: " . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($plat), $plat)) . ". $prod de producción (" . self::pctDe($prod, $n) . ').', 'info'];
        $filas = self::fichas($cuenta, $s);
        $porSitio = []; foreach ($s as $x) { $k = $x['plat'] . '|' . $x['sitio']; $porSitio[$k] ??= [$x['plat'], $x['sitio'], 0, 0, 0, 0, 0]; $porSitio[$k][2]++; if ($x['prod']) $porSitio[$k][3]++; $porSitio[$k][4] += (int) $x['cpu']; $porSitio[$k][5] += round((int) $x['ram_mb'] / 1024); if (($d = self::dias($x['ultimo_parche'])) !== null && $d > 180) $porSitio[$k][6]++; }
        usort($porSitio, fn($a, $b) => $b[2] <=> $a[2]);
        return [
            'kpis' => [['Servidores', self::n($n), 'primary', count($plat) . ' plataforma(s)'], ['De producción', self::n($prod), $prod ? 'danger' : 'secondary', self::pctDe($prod, $n) . ' del total'],
                ['vCPU / RAM', self::n($cpu) . ' / ' . self::n($ram) . ' GB', 'info', 'suma de los servidores'], ['RHEL 7 o anterior', self::n($eol), $eol ? 'danger' : 'success', 'fuera de soporte estándar'],
                ['Sin parches > 180 días', self::n($viejo), $viejo ? 'warning' : 'success', 'por fecha del último paquete'], ['Sin reiniciar > 1 año', self::n($sinRe), $sinRe ? 'warning' : 'success', 'por uptime']],
            'graficas' => [
                ['tipo' => 'dona', 'titulo' => 'Por plataforma', 'items' => array_map(fn($k, $v) => [$k, $v], array_keys($plat), $plat), 'centro' => [self::n($n), 'servidores']],
                ['tipo' => 'barras', 'titulo' => 'Sistema operativo', 'items' => array_map(fn($k, $v) => [$k, $v, str_starts_with($k, 'RHEL ') && (int) substr($k, 5) <= 7 ? 'danger' : 'primary'], array_keys(array_slice($so, 0, 9)), array_slice($so, 0, 9)), 'un_color' => false],
                ['tipo' => 'columnas', 'titulo' => 'Por sitio', 'sub' => 'producción y no producción', 'x' => array_keys(array_slice($sitios, 0, 10)),
                 'series' => [['nombre' => 'Producción', 'vals' => array_column(array_slice($sitios, 0, 10), 0), 'color' => 'danger'], ['nombre' => 'Otros', 'vals' => array_column(array_slice($sitios, 0, 10), 1), 'color' => 'primary']]],
                ['tipo' => 'barras', 'titulo' => 'Antigüedad del último parche', 'items' => array_map(fn($k) => [$k, $par[$k], ['≤ 90 días' => 'success', '91–180' => 'info', '181–365' => 'warning', '> 1 año' => 'danger', 'Sin dato' => 'secondary'][$k]], $orden), 'un_color' => false],
                ['tipo' => 'barras', 'titulo' => 'Tiempo desde el último reinicio', 'items' => array_map(fn($k) => [$k, $rei[$k], ['≤ 90 días' => 'success', '91–180' => 'info', '181–365' => 'warning', '> 1 año' => 'danger', 'Sin dato' => 'secondary'][$k]], $orden), 'un_color' => false],
            ],
            'hallazgos' => $h,
            'secciones' => [
                ['titulo' => 'Resumen por plataforma y sitio', 'nota' => 'Servidores, producción, recursos y cuántos llevan más de 180 días sin parches.',
                 'columnas' => [['Plataforma', 12], ['Sitio / datacenter', 22], ['Servidores', 9, 'barra'], ['Producción', 9, 'num'], ['vCPU', 8, 'num'], ['RAM (GB)', 9, 'num'], ['Sin parches > 180 d', 11, 'num']], 'filas' => $porSitio],
                ['titulo' => 'Detalle de servidores', 'nota' => 'Una fila por servidor activo del alcance.',
                 'columnas' => self::COLS_FICHA, 'filas' => $filas],
            ]];
    }

    // ------------------------------------------------------------------ 2. cumplimiento
    private static function mCumplimiento(int $cuenta): array
    {
        $est = array_column(DB::all('SELECT id, nombre, motor FROM estandares'), null, 'id');
        $ult = DB::all("SELECT m.id, m.servidor_id, m.estandar_id, m.pct, m.pass, m.fail, m.evaluables, m.excluidos, m.na, m.fecha FROM csd_mediciones m
                        JOIN (SELECT servidor_id, estandar_id, MAX(id) id FROM csd_mediciones WHERE cuenta_id = ? AND estado = 'ok' AND servidor_id IN (" . self::in() . ") GROUP BY servidor_id, estandar_id) u ON u.id = m.id", [$cuenta]);
        if (!$ult) return ['vacio' => true, 'kpis' => [['Servidores medidos', '0', 'secondary', 'mide en Cumplimiento']], 'hallazgos' => [['Todavía no hay mediciones de cumplimiento en este alcance.', 'secondary']]];
        $porEst = []; foreach ($ult as $m) $porEst[(int) $m['estandar_id']][] = $m;
        uasort($porEst, fn($a, $b) => count($b) <=> count($a));
        $kpis = []; $graf = []; $h = []; $filas = [];
        $principal = array_key_first($porEst);
        foreach ($porEst as $e => $ms) {
            $nom = $est[$e]['nombre'] ?? "Estándar $e"; $p = array_map(fn($m) => (float) $m['pct'], $ms); $prom = round(array_sum($p) / count($p), 1);
            $alto = count(array_filter($p, fn($x) => $x >= 90)); $bajo = count(array_filter($p, fn($x) => $x < 75));
            $kpis[] = [$nom, $prom . ' %', self::colPct($prom), count($ms) . " medidos · $alto ≥ 90 % · $bajo < 75 %"];
            if (count($kpis) === 1) {
                $graf[] = ['tipo' => 'medidor', 'titulo' => $nom, 'sub' => 'promedio de la última medición de cada servidor', 'valor' => $prom, 'meta' => 90, 'pie' => count($ms) . ' servidor(es) · meta 90 %'];
                $graf[] = ['tipo' => 'dona', 'titulo' => 'Tramos · ' . $nom, 'items' => [['≥ 90 %', $alto, 'success'], ['75–90 %', count($ms) - $alto - $bajo, 'warning'], ['< 75 %', $bajo, 'danger']], 'centro' => [count($ms), 'medidos']];
            }
            if ($bajo) $h[] = ["$nom: $bajo servidor(es) por debajo de 75 %" . (($bp = count(array_filter($ms, fn($m) => $m['pct'] < 75 && (self::$srv[$m['servidor_id']]['prod'] ?? false)))) ? ", $bp de producción" : '') . '.', 'danger'];
            $h[] = ["$nom: promedio $prom % en " . count($ms) . " servidor(es); $alto (" . self::pctDe($alto, count($ms)) . ') ya están en la meta de 90 %.', $prom >= 90 ? 'success' : 'warning'];
            foreach ($ms as $m) {
                $x = self::$srv[$m['servidor_id']];
                $filas[] = [$x['hostname'], $x['plat'], $x['sitio'], $x['amb'], $x['prod'] ? self::b('PROD', 'danger') : '', $nom, (float) $m['pct'], (int) $m['pass'], (int) $m['fail'], (int) $m['evaluables'], (int) $m['excluidos'], substr($m['fecha'], 0, 16)];
            }
        }
        $sinMedir = count(self::$ids) - count(array_unique(array_column($ult, 'servidor_id')));
        array_splice($kpis, min(3, count($kpis)), 0, [['Sin medir', self::n($sinMedir), $sinMedir ? 'warning' : 'success', 'servidores activos del alcance']]);
        // promedio por sitio del estándar principal
        $ps = []; foreach ($porEst[$principal] as $m) { $k = self::$srv[$m['servidor_id']]['sitio']; $ps[$k][] = (float) $m['pct']; }
        $ps = array_map(fn($v) => round(array_sum($v) / count($v), 1), $ps); arsort($ps);
        $graf[] = ['tipo' => 'barras', 'titulo' => 'Promedio por sitio', 'sub' => $est[$principal]['nombre'] ?? '', 'items' => array_map(fn($k, $v) => [$k, $v, self::colPct($v)], array_keys($ps), $ps), 'sufijo' => ' %', 'max' => 100, 'meta' => 90, 'un_color' => false];
        // evolución (promedio de la última medición de cada servidor hasta cada fecha)
        $ten = GruposApp::tendencia($cuenta, self::$ids, 180);
        $graf[] = ['tipo' => 'linea', 'titulo' => 'Evolución del cumplimiento', 'sub' => '180 días · última medición de cada servidor hasta cada fecha', 'meta' => 90, 'ancho' => true,
                   'series' => array_values(array_map(fn($e, $p) => ['nombre' => $est[$e]['nombre'] ?? "Estándar $e", 'pts' => $p], array_keys(array_slice($ten, 0, 4, true)), array_slice($ten, 0, 4, true)))];
        // controles que más fallan (todos los estándares)
        $ctl = DB::all("SELECT m.estandar_id, r.control_id, MAX(r.titulo) titulo, MAX(r.seccion) seccion, MAX(COALESCE(NULLIF(r.acordado, ''), r.esperado)) esperado, MAX(r.remediacion) remediacion,
                        COUNT(DISTINCT m.servidor_id) n, GROUP_CONCAT(DISTINCT m.servidor_id) sids FROM csd_resultados r JOIN csd_mediciones m ON m.id = r.medicion_id
                        WHERE r.medicion_id IN (" . implode(',', array_map('intval', array_column($ult, 'id'))) . ") AND r.estado IN ('FAIL', 'REVISAR')
                        GROUP BY m.estandar_id, r.control_id ORDER BY n DESC, r.control_id");
        $top = array_slice(array_values(array_filter($ctl, fn($c) => (int) $c['estandar_id'] === $principal)), 0, 10);
        $graf[] = ['tipo' => 'barras', 'titulo' => 'Controles que más fallan', 'sub' => ($est[$principal]['nombre'] ?? '') . ' · servidores donde falla', 'items' => array_map(fn($c) => [mb_strimwidth($c['control_id'] . ' ' . $c['titulo'], 0, 30, '…'), (int) $c['n'], 'danger'], $top)];
        if ($top) $h[] = ['El control que más falla es «' . $top[0]['control_id'] . ' ' . mb_strimwidth((string) $top[0]['titulo'], 0, 90, '…') . '» en ' . $top[0]['n'] . ' servidor(es): corregirlo en bloque es la palanca más grande.', 'warning'];
        $exc = DB::all("SELECT x.*, COALESCE(s.hostname, x.hostname) host, e.nombre estandar FROM csd_exclusiones x LEFT JOIN servidores s ON s.id = x.servidor_id LEFT JOIN estandares e ON e.id = x.estandar_id
                        WHERE x.cuenta_id = ? AND (x.vigencia IS NULL OR x.vigencia = '' OR x.vigencia >= date('now', 'localtime'))
                        AND (x.servidor_id IS NULL OR x.servidor_id IN (" . self::in() . ")) ORDER BY x.control", [$cuenta]);
        usort($filas, fn($a, $b) => [$a[5], $a[6]] <=> [$b[5], $b[6]]);
        return ['kpis' => array_slice($kpis, 0, 6), 'graficas' => $graf, 'hallazgos' => array_slice($h, 0, 6),
            'secciones' => [
                ['titulo' => 'Por servidor', 'nota' => 'Última medición válida de cada servidor y estándar, del % más bajo al más alto. % = cumple ÷ (evaluables − excluidos − N/A).',
                 'columnas' => [['Servidor', 14], ['Plataforma', 8], ['Sitio', 11], ['Ambiente', 9], ['Prod.', 5], ['Estándar', 16], ['%', 7, 'pct'], ['Cumple', 6, 'num'], ['No cumple', 7, 'num'], ['Evaluables', 7, 'num'], ['Excluidos', 7, 'num'], ['Fecha', 10]], 'filas' => $filas],
                ['titulo' => 'Controles que fallan', 'nota' => 'En cuántos servidores falla cada control (incluye «Revisar»), del que más al que menos.',
                 'columnas' => [['Estándar', 11], ['Control', 9, 'texto'], ['Sección', 12, null, 'x'], ['Título', 26], ['Esperado', 20], ['Servidores', 7, 'barra'], ['Dónde falla', 24], ['Remediación', 30]],
                 'filas' => array_map(fn($c) => [$est[$c['estandar_id']]['nombre'] ?? '', $c['control_id'], $c['seccion'], $c['titulo'], $c['esperado'], (int) $c['n'],
                     implode(', ', array_map(fn($i) => self::$srv[(int) $i]['hostname'] ?? $i, array_slice(array_unique(explode(',', (string) $c['sids'])), 0, 40))), mb_strimwidth((string) $c['remediacion'], 0, 400, '…')], $ctl)],
                ['titulo' => 'Exclusiones vigentes', 'nota' => 'Controles que no cuentan en el % por acuerdo, con su motivo, aprobación y vigencia.',
                 'columnas' => [['Estándar', 12], ['Control', 10, 'texto'], ['Aplica a', 14], ['Motivo', 34], ['WO / ticket', 10], ['Aprobó', 10], ['Vence', 8]],
                 'filas' => array_map(fn($x) => [(string) $x['estandar'], $x['control'], $x['servidor_id'] ? (string) $x['host'] : 'Toda la flota', (string) $x['motivo'], (string) $x['wo'], (string) $x['aprobado_por'], ($x['vigencia'] ?? '') ?: 'Sin vencimiento'], $exc)],
            ]];
    }

    // ------------------------------------------------------------------ 3. vulnerabilidades
    private static function mVulnerabilidades(int $cuenta): array
    {
        $ult = array_filter(Cve::ultimos($cuenta), fn($e) => isset(self::$srv[$e['servidor_id']]));
        $ok = array_filter($ult, fn($e) => $e['estado'] === 'ok');
        if (!$ok) return ['vacio' => true, 'kpis' => [['Servidores escaneados', '0', 'secondary', 'escanea en Vulnerabilidades']], 'hallazgos' => [['Todavía no hay escaneos de vulnerabilidades en este alcance.', 'secondary']]];
        $sum = fn($k) => array_sum(array_map(fn($e) => (int) $e[$k], $ok));
        $rein = count(array_filter($ok, fn($e) => (int) $e['reinicio']));
        $conCrit = count(array_filter($ok, fn($e) => (int) $e['criticos'] > 0));
        // fila por fila (sin fetchAll): con miles de hallazgos y su JSON, cargar todo de golpe pasaba de 200 MB
        $st = DB::pdo()->prepare('SELECT h.aviso, h.severidad, h.titulo, h.fecha_aviso, h.cvss_max, h.paquetes, h.cves, e.servidor_id FROM cve_hallazgos h JOIN cve_escaneos e ON e.id = h.escaneo_id WHERE h.escaneo_id IN (' . (implode(',', array_map('intval', array_column($ok, 'id'))) ?: '0') . ')');
        $st->execute();
        $av = []; $cves = [];
        while ($x = $st->fetch(\PDO::FETCH_ASSOC)) {
            $a = &$av[$x['aviso']]; $a ??= ['aviso' => $x['aviso'], 'sev' => $x['severidad'], 'titulo' => $x['titulo'], 'cvss' => 0.0, 'srv' => [], 'pkg' => [], 'fecha' => $x['fecha_aviso'], 'cves' => []];
            $a['cvss'] = max($a['cvss'], (float) $x['cvss_max']); $a['srv'][(int) $x['servidor_id']] = 1;
            if (count($a['pkg']) < 15) foreach (json_decode((string) $x['paquetes'], true) ?: [] as $p) $a['pkg'][$p[0]] = 1;
            foreach (json_decode((string) $x['cves'], true) ?: [] as $c) { if (count($a['cves']) < 20) $a['cves'][$c[0]] = 1; $cves[$c[0]] = 1; }
            unset($a);
        }
        $st->closeCursor(); unset($st);
        $rank = ['Critical' => 0, 'Important' => 1, 'Moderate' => 2, 'Low' => 3];
        uasort($av, fn($a, $b) => [$rank[$a['sev']] ?? 9, -count($a['srv']), -$a['cvss']] <=> [$rank[$b['sev']] ?? 9, -count($b['srv']), -$b['cvss']]);
        $sev = ['Critical' => ['Crítico', 'danger'], 'Important' => ['Importante', 'serio'], 'Moderate' => ['Moderado', 'warning'], 'Low' => ['Bajo', 'secondary']];
        $topSrv = $ok; uasort($topSrv, fn($a, $b) => [(int) $b['criticos'], (int) $b['importantes']] <=> [(int) $a['criticos'], (int) $a['importantes']]);
        $h = [];
        if ($conCrit) $h[] = ["$conCrit servidor(es) con al menos un aviso crítico" . (($cp = count(array_filter($ok, fn($e) => (int) $e['criticos'] > 0 && self::$srv[$e['servidor_id']]['prod']))) ? ", $cp de producción." : '.'), 'danger'];
        if ($rein) $h[] = ["$rein servidor(es) ya tienen el paquete corregido pero siguen corriendo el kernel viejo: basta reiniciar.", 'warning'];
        if ($av) { $p = reset($av); $h[] = ['El aviso más extendido es ' . $p['aviso'] . ' (' . ($sev[$p['sev']][0] ?? $p['sev']) . ', ' . count($p['srv']) . ' servidor(es)): ' . mb_strimwidth((string) $p['titulo'], 0, 110, '…'), 'warning']; }
        $h[] = [count($ok) . ' de ' . count(self::$ids) . ' servidores escaneados; ' . self::n(count($cves)) . ' CVE distintos en ' . self::n(count($av)) . ' avisos.', 'info'];
        return [
            'kpis' => [['Servidores escaneados', self::n(count($ok)), 'primary', 'de ' . count(self::$ids) . ' del alcance'], ['Avisos críticos', self::n($sum('criticos')), $sum('criticos') ? 'danger' : 'success', "$conCrit servidor(es) afectados"],
                ['Avisos importantes', self::n($sum('importantes')), $sum('importantes') ? 'serio' : 'success', 'suma por servidor'], ['CVE distintos', self::n(count($cves)), 'info', self::n(count($av)) . ' avisos'],
                ['Requieren reinicio', self::n($rein), $rein ? 'warning' : 'success', 'kernel corregido sin cargar'], ['CVSS máximo', ($m = max(array_map(fn($e) => (float) $e['cvss_max'], $ok))) ? number_format($m, 1) : '—', $m >= 9 ? 'danger' : ($m >= 7 ? 'warning' : 'secondary'), 'el más alto visto']],
            'graficas' => [
                ['tipo' => 'dona', 'titulo' => 'Avisos por severidad', 'sub' => 'suma por servidor', 'items' => [['Crítico', $sum('criticos'), 'danger'], ['Importante', $sum('importantes'), 'serio'], ['Moderado', $sum('moderados'), 'warning'], ['Bajo', $sum('bajos'), 'secondary']]],
                ['tipo' => 'barras', 'titulo' => 'Servidores más expuestos', 'sub' => 'avisos críticos', 'items' => array_map(fn($e) => [self::$srv[$e['servidor_id']]['hostname'], (int) $e['criticos'], 'danger'], array_slice(array_filter($topSrv, fn($e) => $e['criticos'] > 0), 0, 10))],
                ['tipo' => 'barras', 'titulo' => 'Avisos más extendidos', 'sub' => 'en cuántos servidores', 'items' => array_map(fn($a) => [$a['aviso'], count($a['srv']), $sev[$a['sev']][1] ?? 'secondary'], array_slice(array_values($av), 0, 10)), 'un_color' => false],
            ],
            'hallazgos' => $h,
            'secciones' => [
                ['titulo' => 'Por servidor', 'nota' => 'Último escaneo de cada servidor, del más expuesto al menos.',
                 'columnas' => [['Servidor', 14], ['Sitio', 10], ['Sistema', 10], ['Paquetes', 7, 'num'], ['Críticos', 7, 'barra'], ['Importantes', 7, 'num'], ['Moderados', 7, 'num'], ['Bajos', 6, 'num'], ['CVE', 6, 'num'], ['CVSS máx.', 6, 'num1'], ['Reinicio', 6], ['Kernel que corre', 16], ['Escaneo', 10]],
                 'filas' => array_values(array_map(fn($e) => [self::host($e['servidor_id']), self::$srv[$e['servidor_id']]['sitio'], (string) $e['fuente'], (int) $e['paquetes'], (int) $e['criticos'], (int) $e['importantes'], (int) $e['moderados'], (int) $e['bajos'], (int) $e['cves'],
                     $e['cvss_max'] !== null ? (float) $e['cvss_max'] : null, (int) $e['reinicio'] ? self::b('Sí', 'warning') : 'No', (string) $e['kernel_corre'], substr($e['fecha'], 0, 16)], $topSrv))],
                ['titulo' => 'Avisos de seguridad', 'nota' => 'Un renglón por aviso: severidad, CVE, servidores afectados y paquetes a actualizar.',
                 'columnas' => [['Aviso', 10, 'texto'], ['Severidad', 7], ['Título', 28], ['CVSS', 5, 'num1'], ['Servidores', 7, 'barra'], ['Dónde', 26], ['Paquetes', 18], ['CVE', 18], ['Fecha', 8]],
                 'filas' => array_values(array_map(fn($a) => [$a['aviso'], self::b($sev[$a['sev']][0] ?? (string) $a['sev'], $sev[$a['sev']][1] ?? 'secondary'), $a['titulo'], $a['cvss'] ?: null, count($a['srv']),
                     implode(', ', array_map(fn($i) => self::$srv[$i]['hostname'], array_keys($a['srv']))), implode(', ', array_slice(array_keys($a['pkg']), 0, 15)), implode(' ', array_slice(array_keys($a['cves']), 0, 20)), substr((string) $a['fecha'], 0, 10)], $av))],
            ]];
    }

    // ------------------------------------------------------------------ 4. cuentas y sudo
    private static function mAccesos(int $cuenta): array
    {
        $ult = array_filter(Accesos::ultimos($cuenta), fn($e) => isset(self::$srv[$e['servidor_id']]));
        $ok = array_filter($ult, fn($e) => $e['estado'] === 'ok');
        if (!$ok) return ['vacio' => true, 'kpis' => [['Servidores revisados', '0', 'secondary', 'audita en Cuentas y sudo']], 'hallazgos' => [['Todavía no hay auditorías de cuentas en este alcance.', 'secondary']]];
        $ctas = DB::all('SELECT c.*, e.servidor_id FROM acc_cuentas c JOIN acc_escaneos e ON e.id = c.escaneo_id WHERE c.escaneo_id IN (' . implode(',', array_map('intval', array_column($ok, 'id'))) . ')');
        $niv = Accesos::NIVELES;
        $priv = array_values(array_filter($ctas, fn($c) => in_array($c['nivel'], ['TOTAL', 'UID0', 'PARCIAL_REVISAR'], true)));
        $vig = array_values(array_filter($ctas, fn($c) => in_array($c['vigencia'], ['vencida', 'por_vencer', 'debe_cambiar'], true)));
        $porNivel = array_count_values(array_map(fn($c) => (string) $c['nivel'], $ctas)); arsort($porNivel);
        $sfit = array_count_values(array_map(fn($e) => (string) ($e['sfit_estado'] ?: 'no_corrido'), $ok));
        $sevC = ['CRITICO' => 'danger', 'ALTO' => 'serio', 'MEDIO' => 'warning', 'REVISAR' => 'primary', 'OK' => 'success', 'BAJO' => 'secondary'];
        $nomNivel = fn($k) => is_array($niv[$k] ?? null) ? ($niv[$k][0] ?? $k) : ($niv[$k] ?? ($k ?: 'Sin dato'));
        $crit = count(array_filter($ctas, fn($c) => $c['severidad'] === 'CRITICO')); $alto = count(array_filter($ctas, fn($c) => $c['severidad'] === 'ALTO'));
        $nop = count(array_filter($priv, fn($c) => (int) $c['nopasswd']));
        $h = [];
        if ($crit) $h[] = ["$crit cuenta(s) con hallazgo crítico (llegan a root sin que su rol lo justifique).", 'danger'];
        if ($nop) $h[] = ["$nop cuenta(s) privilegiadas usan NOPASSWD: escalan a root sin contraseña.", 'warning'];
        if ($vig) $h[] = [count($vig) . ' cuenta(s) con la contraseña o la cuenta vencida, por vencer o con cambio obligatorio.', 'warning'];
        if ($nc = ($sfit['no_cumple'] ?? 0)) $h[] = ["$nc servidor(es) no cumplen los lineamientos de sudo (SFIT).", 'danger'];
        $h[] = [count($priv) . ' cuenta(s) privilegiadas en ' . count($ok) . ' servidor(es) revisados (' . round(count($priv) / max(1, count($ok)), 1) . ' por servidor).', 'info'];
        $sfitN = ['cumple' => ['Cumple', 'success'], 'warnings' => ['Con advertencias', 'warning'], 'no_cumple' => ['No cumple', 'danger'], 'error' => ['Error', 'dark'], 'no_corrido' => ['No corrido', 'secondary']];
        return [
            'kpis' => [['Servidores revisados', self::n(count($ok)), 'primary', 'de ' . count(self::$ids) . ' del alcance'], ['Cuentas', self::n(count($ctas)), 'info', 'locales y de directorio'], ['Llegan a root', self::n(count($priv)), count($priv) ? 'serio' : 'success', "$nop con NOPASSWD"],
                ['Hallazgos críticos', self::n($crit), $crit ? 'danger' : 'success', "$alto altos"], ['Vigencias', self::n(count($vig)), count($vig) ? 'warning' : 'success', 'vencidas, por vencer o a cambiar'], ['SFIT cumple', self::pctDe($sfit['cumple'] ?? 0, count($ok)), ($sfit['no_cumple'] ?? 0) ? 'danger' : 'success', ($sfit['cumple'] ?? 0) . ' servidor(es)']],
            'graficas' => [
                ['tipo' => 'dona', 'titulo' => 'Cuentas por nivel de acceso', 'items' => array_map(fn($k, $v) => [$nomNivel($k), $v, ['TOTAL' => 'danger', 'UID0' => 'dark', 'PARCIAL_REVISAR' => 'serio', 'PARCIAL' => 'warning', 'NINGUNO' => 'success'][$k] ?? 'secondary'], array_keys($porNivel), $porNivel)],
                ['tipo' => 'barras', 'titulo' => 'Lineamientos de sudo (SFIT)', 'items' => array_map(fn($k) => [$sfitN[$k][0], $sfit[$k] ?? 0, $sfitN[$k][1]], array_keys($sfitN)), 'un_color' => false],
                ['tipo' => 'barras', 'titulo' => 'Servidores con más cuentas a root', 'items' => array_map(fn($e) => [self::$srv[$e['servidor_id']]['hostname'], (int) $e['root_total'], 'serio'], array_slice(array_values(array_filter((function () use ($ok) { $o = $ok; uasort($o, fn($a, $b) => (int) $b['root_total'] <=> (int) $a['root_total']); return $o; })(), fn($e) => $e['root_total'] > 0)), 0, 10))],
            ],
            'hallazgos' => $h,
            'secciones' => [
                ['titulo' => 'Cuentas privilegiadas', 'nota' => 'Cuentas que llegan a root o pueden escalar, contra el rol esperado.',
                 'columnas' => [['Servidor', 13], ['Usuario', 10], ['Nivel', 12], ['NOPASSWD', 6], ['Contraseña', 8], ['Rol esperado', 10], ['Plantilla', 12], ['Severidad', 7], ['Hallazgo', 30]],
                 'filas' => array_map(fn($c) => [self::host((int) $c['servidor_id']), $c['usuario'], $nomNivel($c['nivel']), (int) $c['nopasswd'] ? self::b('Sí', 'warning') : 'No', $c['contrasena'], (string) $c['rol_esperado'], (string) $c['plantilla'],
                     $c['severidad'] ? self::b($c['severidad'], $sevC[$c['severidad']] ?? 'secondary') : '', (string) $c['hallazgo']], $priv)],
                ['titulo' => 'Vigencia de cuentas', 'nota' => 'Contraseñas y cuentas vencidas, por vencer o con cambio obligatorio.',
                 'columnas' => [['Servidor', 14], ['Usuario', 12], ['Vigencia', 10], ['Vence la contraseña', 10], ['Días', 6, 'num'], ['Vence la cuenta', 10], ['Último acceso', 12], ['Origen', 8]],
                 'filas' => array_map(fn($c) => [self::host((int) $c['servidor_id']), $c['usuario'], self::b(['vencida' => 'Vencida', 'por_vencer' => 'Por vencer', 'debe_cambiar' => 'Debe cambiar'][$c['vigencia']] ?? $c['vigencia'], $c['vigencia'] === 'vencida' ? 'danger' : 'warning'),
                     (string) $c['pass_vence'], $c['dias_pass'] !== null ? (int) $c['dias_pass'] : null, (string) $c['cuenta_vence'], (string) $c['ultimo_login'], (string) $c['origen']], $vig)],
                ['titulo' => 'Sudo por servidor', 'nota' => 'Resumen del escaneo de cada servidor y su veredicto SFIT.',
                 'columnas' => [['Servidor', 14], ['Sitio', 10], ['Cuentas', 6, 'num'], ['A root', 6, 'barra'], ['Críticos', 6, 'num'], ['Altos', 6, 'num'], ['Vencidas', 6, 'num'], ['Por vencer', 6, 'num'], ['SFIT', 9], ['Errores', 6, 'num'], ['Advertencias', 7, 'num'], ['Escaneo', 10]],
                 'filas' => array_values(array_map(fn($e) => [self::host($e['servidor_id']), self::$srv[$e['servidor_id']]['sitio'], (int) $e['cuentas'], (int) $e['root_total'], (int) $e['criticos'], (int) $e['altos'], (int) $e['vencidas'], (int) $e['por_vencer'],
                     self::b($sfitN[$e['sfit_estado'] ?: 'no_corrido'][0] ?? (string) $e['sfit_estado'], $sfitN[$e['sfit_estado'] ?: 'no_corrido'][1] ?? 'secondary'), $e['sfit_error'] !== null ? (int) $e['sfit_error'] : null, $e['sfit_warning'] !== null ? (int) $e['sfit_warning'] : null, substr($e['fecha'], 0, 16)], $ok))],
            ]];
    }

    // ------------------------------------------------------------------ 5. healthcheck
    private static function mSalud(int $cuenta): array
    {
        $ult = array_filter(Salud::ultimos($cuenta), fn($e) => isset(self::$srv[$e['servidor_id']]));
        if (!$ult) return ['vacio' => true, 'kpis' => [['Servidores revisados', '0', 'secondary', 'corre el Healthcheck']], 'hallazgos' => [['Todavía no hay healthcheck en este alcance.', 'secondary']]];
        $ok = array_filter($ult, fn($e) => $e['estado'] !== 'error');
        $res = $ok ? DB::all("SELECT r.*, e.servidor_id sid FROM sal_resultados r JOIN sal_escaneos e ON e.id = r.escaneo_id WHERE r.escaneo_id IN (" . implode(',', array_map('intval', array_column($ok, 'id'))) . ") AND r.estado IN ('CRIT', 'WARN')") : [];
        $peor = ['CRIT' => 0, 'WARN' => 0, 'OK' => 0, 'Sin respuesta' => 0];
        foreach ($ult as $e) $peor[$e['estado'] === 'error' ? 'Sin respuesta' : ($e['peor'] ?: 'OK')] = ($peor[$e['estado'] === 'error' ? 'Sin respuesta' : ($e['peor'] ?: 'OK')] ?? 0) + 1;
        $porRev = []; foreach ($res as $x) { $k = $x['revision']; $porRev[$k] ??= [0, 0]; $porRev[$k][$x['estado'] === 'CRIT' ? 0 : 1]++; }
        uasort($porRev, fn($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $up = ['< 30 días' => 0, '30–90' => 0, '91–365' => 0, '> 1 año' => 0];
        foreach ($ok as $e) { $d = (int) $e['uptime'] / 86400; $up[$d < 30 ? '< 30 días' : ($d <= 90 ? '30–90' : ($d <= 365 ? '91–365' : '> 1 año'))]++; }
        $h = [];
        if ($peor['CRIT']) $h[] = [$peor['CRIT'] . ' servidor(es) con al menos una revisión crítica' . (($cp = count(array_filter($ult, fn($e) => $e['peor'] === 'CRIT' && self::$srv[$e['servidor_id']]['prod']))) ? ", $cp de producción." : '.'), 'danger'];
        if ($porRev) { $k = array_key_first($porRev); $h[] = ["La revisión que más se repite es «{$k}»: " . ($porRev[$k][0] + $porRev[$k][1]) . ' servidor(es).', 'warning']; }
        if ($peor['Sin respuesta']) $h[] = [$peor['Sin respuesta'] . ' servidor(es) no respondieron al último healthcheck.', 'secondary'];
        $h[] = [count($ult) . ' de ' . count(self::$ids) . ' servidores revisados; ' . $peor['OK'] . ' sin hallazgos.', 'info'];
        $col = ['CRIT' => 'danger', 'WARN' => 'warning', 'OK' => 'success'];
        $orden = $ult; uasort($orden, fn($a, $b) => [(int) $b['crit'], (int) $b['warn']] <=> [(int) $a['crit'], (int) $a['warn']]);
        return [
            'kpis' => [['Servidores revisados', self::n(count($ult)), 'primary', 'de ' . count(self::$ids) . ' del alcance'], ['Con críticos', self::n($peor['CRIT']), $peor['CRIT'] ? 'danger' : 'success', array_sum(array_column($ok, 'crit')) . ' revisiones CRIT'],
                ['Con advertencias', self::n($peor['WARN']), $peor['WARN'] ? 'warning' : 'success', array_sum(array_column($ok, 'warn')) . ' revisiones WARN'], ['Sin hallazgos', self::n($peor['OK']), 'success', self::pctDe($peor['OK'], count($ult))],
                ['Sin respuesta', self::n($peor['Sin respuesta']), $peor['Sin respuesta'] ? 'secondary' : 'success', 'conexión'], ['Encendidos > 1 año', self::n($up['> 1 año']), $up['> 1 año'] ? 'warning' : 'success', 'por uptime']],
            'graficas' => [
                ['tipo' => 'dona', 'titulo' => 'Estado de cada servidor', 'sub' => 'su peor revisión', 'items' => [['Crítico', $peor['CRIT'], 'danger'], ['Advertencia', $peor['WARN'], 'warning'], ['Bien', $peor['OK'], 'success'], ['Sin respuesta', $peor['Sin respuesta'], 'dark']]],
                ['tipo' => 'barras', 'titulo' => 'Revisiones que más fallan', 'sub' => 'servidores con CRIT o WARN', 'items' => array_map(fn($k, $v) => [$k, $v[0] + $v[1], $v[0] ? 'danger' : 'warning'], array_keys(array_slice($porRev, 0, 10, true)), array_slice($porRev, 0, 10, true)), 'un_color' => false],
                ['tipo' => 'barras', 'titulo' => 'Tiempo encendido', 'items' => array_map(fn($k, $v) => [$k, $v, ['< 30 días' => 'success', '30–90' => 'info', '91–365' => 'warning', '> 1 año' => 'danger'][$k]], array_keys($up), $up), 'un_color' => false],
            ],
            'hallazgos' => $h,
            'secciones' => [
                ['titulo' => 'Hallazgos', 'nota' => 'Revisiones críticas y advertencias del último healthcheck de cada servidor.',
                 'columnas' => [['Servidor', 14], ['Sitio', 10], ['Grupo', 9], ['Revisión', 18], ['Estado', 7], ['Valor', 12], ['Detalle', 34]],
                 'filas' => array_map(fn($x) => [self::host((int) $x['sid']), self::$srv[(int) $x['sid']]['sitio'], (string) $x['grupo'], $x['revision'], self::b($x['estado'] === 'CRIT' ? 'Crítico' : 'Advertencia', $col[$x['estado']]), (string) $x['valor'], (string) $x['detalle']],
                     (function () use ($res) { usort($res, fn($a, $b) => [$a['estado'] !== 'CRIT', self::$srv[(int) $a['sid']]['hostname']] <=> [$b['estado'] !== 'CRIT', self::$srv[(int) $b['sid']]['hostname']]); return $res; })())],
                ['titulo' => 'Por servidor', 'nota' => 'Resumen del último healthcheck.',
                 'columnas' => [['Servidor', 14], ['Sitio', 10], ['Estado', 8], ['CRIT', 5, 'barra'], ['WARN', 5, 'num'], ['Encendido (días)', 7, 'num'], ['Kernel', 16], ['Error', 24], ['Fecha', 10]],
                 'filas' => array_values(array_map(fn($e) => [self::host($e['servidor_id']), self::$srv[$e['servidor_id']]['sitio'], $e['estado'] === 'error' ? self::b('Sin respuesta', 'dark') : self::b(['CRIT' => 'Crítico', 'WARN' => 'Advertencia'][$e['peor']] ?? 'Bien', $col[$e['peor']] ?? 'success'),
                     (int) $e['crit'], (int) $e['warn'], $e['uptime'] ? intdiv((int) $e['uptime'], 86400) : null, (string) $e['kernel'], (string) $e['error'], substr($e['fecha'], 0, 16)], $orden))],
            ]];
    }

    // ------------------------------------------------------------------ 6. software
    private static function mSoftware(int $cuenta): array
    {
        $rows = array_values(array_filter(Descubrimiento::flota($cuenta, ['sin_otros' => 1]), fn($r) => isset(self::$srv[(int) $r['servidor_id']])));
        if (!$rows) return ['vacio' => true, 'kpis' => [['Servidores', '0', 'secondary', 'corre el descubrimiento']], 'hallazgos' => [['Todavía no hay software descubierto en este alcance.', 'secondary']]];
        $prods = Descubrimiento::porProducto($rows);
        $cat = []; foreach ($prods as $p) { $cat[$p['categoria']] ??= []; $cat[$p['categoria']] += $p['srv']; }
        $cat = array_map('count', $cat); arsort($cat);
        $topP = $prods; uasort($topP, fn($a, $b) => count($b['srv']) <=> count($a['srv']));
        $est = array_count_values(array_map(fn($r) => strtok((string) $r['estado'], ' ') ?: 'sin dato', $rows));
        $srvCon = count(array_unique(array_column($rows, 'servidor_id')));
        $multiV = array_filter($prods, fn($p) => count($p['versiones']) >= 3);
        $h = [["$srvCon servidor(es) con software identificado: " . count($prods) . ' productos distintos y ' . self::n(count($rows)) . ' instancias.', 'info']];
        if ($multiV) { uasort($multiV, fn($a, $b) => count($b['versiones']) <=> count($a['versiones'])); $p = reset($multiV); $h[] = [count($multiV) . ' producto(s) conviven en 3 o más versiones; el más disperso es ' . $p['producto'] . ' con ' . count($p['versiones']) . ' versiones.', 'warning']; }
        if (($det = ($est['detenido'] ?? 0))) $h[] = ["$det instancia(s) instaladas pero detenidas: revisar si siguen en uso.", 'secondary'];
        $estN = ['corriendo' => ['Corriendo', 'success'], 'detenido' => ['Detenido', 'warning'], 'instalado' => ['Instalado', 'info']];
        return [
            'kpis' => [['Servidores con software', self::n($srvCon), 'primary', 'de ' . count(self::$ids) . ' del alcance'], ['Productos distintos', self::n(count($prods)), 'info', count($cat) . ' categorías'], ['Instancias', self::n(count($rows)), 'secondary', 'procesos y paquetes'],
                ['Corriendo', self::n($est['corriendo'] ?? 0), 'success', self::pctDe($est['corriendo'] ?? 0, count($rows))], ['Productos en ≥ 3 versiones', self::n(count($multiV)), $multiV ? 'warning' : 'success', 'dispersión de versiones']],
            'graficas' => [
                ['tipo' => 'barras', 'titulo' => 'Servidores por categoría', 'items' => array_map(fn($k, $v) => [$k, $v], array_keys(array_slice($cat, 0, 10)), array_slice($cat, 0, 10))],
                ['tipo' => 'barras', 'titulo' => 'Productos más comunes', 'sub' => 'en cuántos servidores', 'items' => array_map(fn($p) => [$p['producto'], count($p['srv'])], array_slice(array_values($topP), 0, 10)), 'un_color' => true],
                ['tipo' => 'dona', 'titulo' => 'Estado de las instancias', 'items' => array_map(fn($k, $v) => [$estN[$k][0] ?? $k, $v, $estN[$k][1] ?? 'secondary'], array_keys($est), $est)],
            ],
            'hallazgos' => $h,
            'secciones' => [
                ['titulo' => 'Por producto', 'nota' => 'Cuántos servidores tienen cada producto y en qué versiones.',
                 'columnas' => [['Categoría', 12], ['Producto', 18], ['Servidores', 7, 'barra'], ['Instancias', 7, 'num'], ['Corriendo', 7, 'num'], ['Detenido / instalado', 8, 'num'], ['Versiones', 34]],
                 'filas' => array_values(array_map(fn($p) => [$p['categoria'], $p['producto'], count($p['srv']), $p['instancias'], $p['corriendo'], $p['detenido'] + $p['instalado'],
                     implode(', ', array_map(fn($v, $n) => "$v ($n)", array_keys(array_slice($p['versiones'], 0, 10, true)), array_slice($p['versiones'], 0, 10, true)))], $prods))],
                ['titulo' => 'Detalle por servidor', 'nota' => 'Una fila por instancia encontrada.',
                 'columnas' => [['Servidor', 13], ['Sitio', 9], ['Categoría', 11], ['Producto', 16], ['Versión', 9, 'texto'], ['Instancia', 12], ['Usuario', 8], ['Ruta', 20], ['Puertos', 9, 'texto'], ['Estado', 8]],
                 'filas' => array_map(fn($r) => [self::host((int) $r['servidor_id'], (string) $r['host']), self::$srv[(int) $r['servidor_id']]['sitio'], $r['categoria'], $r['producto'], (string) $r['version'], (string) $r['instancia'], (string) $r['usuario'], (string) $r['ruta'], (string) $r['puertos'],
                     self::b($estN[strtok((string) $r['estado'], ' ')][0] ?? (string) $r['estado'], $estN[strtok((string) $r['estado'], ' ')][1] ?? 'secondary')], $rows)],
            ]];
    }

    // ------------------------------------------------------------------ 7. postcuántico
    private static function mPostcuantico(int $cuenta): array
    {
        $ult = array_filter(Postcuantico::ultimos($cuenta), fn($e) => isset(self::$srv[(int) $e['servidor_id']]));
        if (!$ult) return ['vacio' => true, 'kpis' => [['Servidores revisados', '0', 'secondary', 'revisa en Postcuántico']], 'hallazgos' => [['Todavía no hay revisiones postcuánticas en este alcance.', 'secondary']]];
        $n = ['hibrido' => 0, 'clasico' => 0, 'error' => 0]; $ver = []; $deb = []; $conDeb = 0; $fil = []; $debF = [];
        foreach ($ult as $sid => $e) {
            $nivel = $e['estado'] === 'ok' ? ($e['nivel'] ?: 'clasico') : 'error'; $n[$nivel]++;
            if ($e['version']) { $v = 'OpenSSH ' . preg_replace('/^(\d+\.\d+).*/', '$1', $e['version']); $ver[$v] = ($ver[$v] ?? 0) + 1; }
            $d = json_decode((string) $e['debiles'], true) ?: []; if ($d) $conDeb++;
            foreach ($d as $x) { $deb[$x[1]] = ($deb[$x[1]] ?? 0) + 1; $debF[] = [self::host((int) $sid), self::$srv[(int) $sid]['sitio'], Postcuantico::TIPOS_DEBIL[$x[0]] ?? $x[0], $x[1], (string) ($x[2] ?? '')]; }
            $fil[] = [self::host((int) $sid), self::$srv[(int) $sid]['sitio'], $e['version'] ? 'OpenSSH ' . $e['version'] : '', self::b(['hibrido' => 'Híbrido', 'clasico' => 'Solo clásico', 'error' => 'Sin respuesta'][$nivel], ['hibrido' => 'success', 'clasico' => 'warning', 'error' => 'dark'][$nivel]),
                $e['estado'] === 'ok' ? (string) $e['negociado'] : (string) $e['error'], count($d), Postcuantico::recomendacion($e)];
        }
        arsort($ver); arsort($deb);
        usort($fil, fn($a, $b) => [$a[3]['t'] === 'Híbrido', $a[0]] <=> [$b[3]['t'] === 'Híbrido', $b[0]]);
        $tot = count($ult);
        $h = [[$n['hibrido'] . " de $tot servidor(es) (" . self::pctDe($n['hibrido'], $tot) . ') ya ofrecen intercambio híbrido postcuántico.', $n['hibrido'] >= $tot / 2 ? 'success' : 'warning']];
        if ($n['clasico']) $h[] = [$n['clasico'] . ' servidor(es) solo con criptografía clásica: actualizar a OpenSSH 9.0+ (RHEL 9.x/10) habilita sntrup761 o ML-KEM.', 'warning'];
        if ($conDeb) $h[] = ["$conDeb servidor(es) anuncian algoritmos débiles; el más común es " . array_key_first($deb) . '.', 'danger'];
        return [
            'kpis' => [['Servidores revisados', self::n($tot), 'primary', 'de ' . count(self::$ids) . ' del alcance'], ['Híbrido postcuántico', self::n($n['hibrido']), 'success', self::pctDe($n['hibrido'], $tot)], ['Solo clásico', self::n($n['clasico']), $n['clasico'] ? 'warning' : 'success', self::pctDe($n['clasico'], $tot)],
                ['Con algoritmos débiles', self::n($conDeb), $conDeb ? 'danger' : 'success', count($deb) . ' algoritmos distintos'], ['Sin respuesta', self::n($n['error']), $n['error'] ? 'secondary' : 'success', 'puerto o red']],
            'graficas' => [
                ['tipo' => 'dona', 'titulo' => 'Nivel del SSH', 'items' => [['Híbrido', $n['hibrido'], 'success'], ['Solo clásico', $n['clasico'], 'warning'], ['Sin respuesta', $n['error'], 'dark']], 'centro' => [self::pctDe($n['hibrido'], $tot), 'híbrido']],
                ['tipo' => 'barras', 'titulo' => 'Versiones de OpenSSH', 'items' => array_map(fn($k, $v) => [$k, $v], array_keys(array_slice($ver, 0, 10)), array_slice($ver, 0, 10))],
                ['tipo' => 'barras', 'titulo' => 'Algoritmos débiles más anunciados', 'items' => array_map(fn($k, $v) => [$k, $v, 'danger'], array_keys(array_slice($deb, 0, 10)), array_slice($deb, 0, 10))],
            ],
            'hallazgos' => $h,
            'secciones' => [
                ['titulo' => 'Por servidor', 'nota' => 'Primero los que hay que atender. Híbrido = ofrece ML-KEM o sntrup761 junto con X25519.',
                 'columnas' => [['Servidor', 14], ['Sitio', 9], ['SSH', 11], ['Nivel', 9], ['Intercambio / error', 18], ['Débiles', 6, 'num'], ['Qué hacer', 40]], 'filas' => $fil],
                ['titulo' => 'Algoritmos débiles anunciados', 'nota' => 'Conviene quitarlos de sshd_config o de la política criptográfica del sistema.',
                 'columnas' => [['Servidor', 16], ['Sitio', 10], ['Tipo', 12], ['Algoritmo', 26], ['Por qué', 30]], 'filas' => $debF],
            ]];
    }

    // ------------------------------------------------------------------ 8. grupos de aplicación
    private static function mGrupos(int $cuenta): array
    {
        $gs = GruposApp::lista($cuenta);
        if (!$gs) return ['vacio' => true, 'kpis' => [['Grupos', '0', 'secondary', 'crea grupos de aplicación']], 'hallazgos' => [['Todavía no hay grupos de aplicación.', 'secondary']]];
        $est = array_column(DB::all('SELECT id, nombre FROM estandares'), 'nombre', 'id');
        $fil = []; $graf = []; $h = [];
        foreach ($gs as $g) {
            $ids = array_values(array_filter(array_map(fn($s) => (int) $s['id'], GruposApp::miembros($cuenta, (int) $g['id'])), fn($i) => isset(self::$srv[$i])));
            if (!$ids) continue;
            $m = GruposApp::metricas($cuenta, $ids); $r = GruposApp::resumir($ids, $m);
            $e0 = array_key_first($r['csd']); $c = $e0 ? $r['csd'][$e0] : null;
            $fil[] = [$g['nombre'], $g['criticidad'] ? self::b($g['criticidad'], GruposApp::CRITICIDAD[$g['criticidad']] ?? 'secondary') : '', (string) $g['responsable'], count($ids), count(array_filter($ids, fn($i) => self::$srv[$i]['prod'])),
                $e0 ? ($est[$e0] ?? '') : '', $c ? $c['prom'] : null, $c ? $c['min'] : null, $c ? $c['medidos'] : null, $r['cve']['criticos'], $r['cve']['importantes'], $r['sal']['crit'], $r['acc']['criticos']];
            if ($c && $c['prom'] < 75) $h[] = ["El grupo «{$g['nombre']}» está en {$c['prom']} % de cumplimiento (mínimo {$c['min']} %).", 'danger'];
            if ($r['cve']['criticos']) $h[] = ["El grupo «{$g['nombre']}» suma {$r['cve']['criticos']} aviso(s) crítico(s) de vulnerabilidades.", 'danger'];
        }
        if (!$fil) return ['vacio' => true, 'kpis' => [['Grupos', '0', 'secondary', 'ninguno con servidores del alcance']], 'hallazgos' => [['Ningún grupo tiene servidores dentro del alcance elegido.', 'secondary']]];
        usort($fil, fn($a, $b) => [$a[6] === null, $a[6]] <=> [$b[6] === null, $b[6]]);
        $con = array_filter($fil, fn($f) => $f[6] !== null);
        $h[] = [count($fil) . ' grupo(s) con servidores en el alcance; ' . count($con) . ' con medición de cumplimiento.', 'info'];
        return [
            'kpis' => [['Grupos', self::n(count($fil)), 'primary', 'con servidores del alcance'], ['Servidores en grupos', self::n(array_sum(array_column($fil, 3))), 'info', 'un servidor puede estar en varios'],
                ['Promedio de los grupos', $con ? round(array_sum(array_column($con, 6)) / count($con), 1) . ' %' : '—', self::colPct($con ? array_sum(array_column($con, 6)) / count($con) : null), 'cumplimiento'], ['Grupos < 75 %', self::n(count(array_filter($con, fn($f) => $f[6] < 75))), count(array_filter($con, fn($f) => $f[6] < 75)) ? 'danger' : 'success', 'cumplimiento bajo'],
                ['Avisos críticos', self::n(array_sum(array_column($fil, 9))), array_sum(array_column($fil, 9)) ? 'danger' : 'success', 'suma de los grupos']],
            'graficas' => [['tipo' => 'barras', 'titulo' => 'Cumplimiento por grupo', 'sub' => 'promedio del estándar principal de cada grupo', 'ancho' => true, 'items' => array_map(fn($f) => [$f[0], $f[6], self::colPct($f[6])], array_slice(array_values($con), 0, 12)), 'sufijo' => ' %', 'max' => 100, 'meta' => 90, 'un_color' => false]],
            'hallazgos' => array_slice($h, 0, 6),
            'secciones' => [['titulo' => 'Grupos de aplicación', 'nota' => 'Indicadores de cada grupo con los servidores que caen en el alcance.',
                'columnas' => [['Grupo', 16], ['Criticidad', 7], ['Responsable', 12], ['Servidores', 7, 'barra'], ['Producción', 7, 'num'], ['Estándar', 12], ['% promedio', 7, 'pct'], ['% mínimo', 7, 'pct'], ['Medidos', 6, 'num'], ['CVE críticos', 7, 'num'], ['CVE importantes', 7, 'num'], ['Healthcheck CRIT', 7, 'num'], ['Sudo críticos', 7, 'num']], 'filas' => $fil]]];
    }

    // ------------------------------------------------------------------ 9. cambios
    private static function mCambios(int $cuenta): array
    {
        $vm = DB::all("SELECT c.fecha, c.tipo, c.vm_nombre nombre, c.antes, c.despues, c.usuario_vc usuario, v.nombre vcenter, 'VMware' plat FROM cambios_vmware c LEFT JOIN vcenters v ON v.id = c.vcenter_id
                       WHERE c.cuenta_id = ? AND c.fecha >= datetime('now', 'localtime', '-90 days')", [$cuenta]);
        $gc = DB::all("SELECT fecha, tipo, vm_nombre nombre, antes, despues, NULL usuario, proyecto vcenter, 'GCP' plat FROM cambios_gcp WHERE cuenta_id = ? AND fecha >= datetime('now', 'localtime', '-90 days')", [$cuenta]);
        $all = array_merge($vm, $gc); usort($all, fn($a, $b) => strcmp($b['fecha'], $a['fecha']));
        if (!$all) return ['vacio' => true, 'kpis' => [['Cambios (90 días)', '0', 'secondary', 'sin cambios detectados']], 'hallazgos' => [['No hubo cambios en VMware ni GCP en los últimos 90 días.', 'secondary']]];
        $nom = ['nueva' => 'Nueva', 'desaparecio' => 'Desapareció', 'reaparecio' => 'Reapareció', 'apagada' => 'Se apagó', 'encendida' => 'Se encendió', 'suspendida' => 'Suspendida', 'renombrada' => 'Cambió de nombre',
                'ip' => 'Cambió IP', 'dns' => 'Cambió DNS', 'os' => 'Cambió SO', 'cpu' => 'Cambió vCPU', 'ram' => 'Cambió RAM', 'ubicacion' => 'Cambió de ubicación', 'plantilla' => 'Plantilla'];
        $col = ['nueva' => 'success', 'desaparecio' => 'danger', 'apagada' => 'warning', 'encendida' => 'info', 'cpu' => 'primary', 'ram' => 'primary'];
        $tipo = array_count_values(array_column($all, 'tipo')); arsort($tipo);
        $sem = []; foreach ($all as $c) { $k = date('o-\SW', strtotime($c['fecha'])); $sem[$k] = ($sem[$k] ?? 0) + 1; } ksort($sem);
        $usr = []; foreach ($all as $c) if ($c['usuario']) $usr[$c['usuario']] = ($usr[$c['usuario']] ?? 0) + 1; arsort($usr);
        $h = [[count($all) . ' cambio(s) en 90 días: ' . implode(', ', array_map(fn($k, $v) => ($nom[$k] ?? $k) . " $v", array_keys(array_slice($tipo, 0, 5)), array_slice($tipo, 0, 5))) . '.', 'info']];
        if ($d = ($tipo['desaparecio'] ?? 0)) $h[] = ["$d máquina(s) desaparecieron del inventario: confirmar que fue un decomiso autorizado.", 'danger'];
        if ($a = ($tipo['apagada'] ?? 0)) $h[] = ["$a máquina(s) se apagaron.", 'warning'];
        return [
            'kpis' => [['Cambios (90 días)', self::n(count($all)), 'primary', count($vm) . ' VMware · ' . count($gc) . ' GCP'], ['Nuevas', self::n($tipo['nueva'] ?? 0), 'success', 'altas'], ['Desaparecidas', self::n($tipo['desaparecio'] ?? 0), ($tipo['desaparecio'] ?? 0) ? 'danger' : 'success', 'bajas'],
                ['Apagadas', self::n($tipo['apagada'] ?? 0), ($tipo['apagada'] ?? 0) ? 'warning' : 'success', 'power off'], ['Recursos', self::n(($tipo['cpu'] ?? 0) + ($tipo['ram'] ?? 0)), 'info', 'vCPU o RAM']],
            'graficas' => [
                ['tipo' => 'columnas', 'titulo' => 'Cambios por semana', 'x' => array_map(fn($k) => substr($k, 5), array_keys($sem)), 'series' => [['nombre' => 'Cambios', 'vals' => array_values($sem), 'color' => 'primary']]],
                ['tipo' => 'dona', 'titulo' => 'Por tipo', 'items' => array_map(fn($k, $v) => [$nom[$k] ?? $k, $v, $col[$k] ?? null], array_keys(array_slice($tipo, 0, 8)), array_slice($tipo, 0, 8))],
                ['tipo' => 'barras', 'titulo' => 'Quién hizo los cambios', 'sub' => 'usuario del vCenter', 'items' => array_map(fn($k, $v) => [$k, $v], array_keys(array_slice($usr, 0, 10)), array_slice($usr, 0, 10)), 'vacio' => 'Sin usuario registrado'],
            ],
            'hallazgos' => $h,
            'secciones' => [['titulo' => 'Detalle de cambios', 'nota' => 'Del más reciente al más antiguo.',
                'columnas' => [['Fecha', 10], ['Plataforma', 7], ['vCenter / proyecto', 11], ['Máquina', 16], ['Cambio', 11], ['Antes', 18], ['Después', 18], ['Usuario', 12]],
                'filas' => array_map(fn($c) => [substr($c['fecha'], 0, 16), $c['plat'], (string) $c['vcenter'], (string) $c['nombre'], self::b($nom[$c['tipo']] ?? $c['tipo'], $col[$c['tipo']] ?? 'secondary'), (string) $c['antes'], (string) $c['despues'], (string) $c['usuario']], $all)]]];
    }

    // ------------------------------------------------------------------ 10. aplicación de CIS
    private static function mCis(int $cuenta): array
    {
        $ap = DB::all('SELECT * FROM cis_aplicaciones WHERE cuenta_id = ? AND servidor_id IN (' . self::in() . ') ORDER BY id DESC', [$cuenta]);
        if (!$ap) return ['vacio' => true, 'kpis' => [['Aplicaciones', '0', 'secondary', 'sin simulaciones ni aplicaciones']], 'hallazgos' => [['Todavía no se ha simulado ni aplicado CIS en este alcance.', 'secondary']]];
        $apl = array_filter($ap, fn($a) => $a['modo'] === 'aplicar' && $a['estado'] === 'ok');
        $mej = array_filter(array_map(fn($a) => $a['pct_despues'] !== null && $a['pct_antes'] !== null ? (float) $a['pct_despues'] - (float) $a['pct_antes'] : null, $apl), fn($x) => $x !== null);
        $cnt = fn($j) => count(json_decode((string) $j, true) ?: []);
        return [
            'kpis' => [['Corridas', self::n(count($ap)), 'primary', count(array_unique(array_column($ap, 'servidor_id'))) . ' servidor(es)'], ['Simulaciones', self::n(count(array_filter($ap, fn($a) => $a['modo'] === 'simular'))), 'info', 'sin cambios'],
                ['Aplicadas', self::n(count($apl)), 'success', 'con éxito'], ['Mejora promedio', $mej ? '+' . round(array_sum($mej) / count($mej), 1) . ' pts' : '—', 'success', 'del % antes al después'], ['Restauradas / error', self::n(count(array_filter($ap, fn($a) => $a['estado'] !== 'ok'))), 'warning', 'revisar']],
            'graficas' => [['tipo' => 'barras', 'titulo' => 'Antes y después por servidor', 'sub' => '% después de aplicar', 'ancho' => true, 'sufijo' => ' %', 'max' => 100, 'meta' => 90, 'un_color' => false,
                'items' => array_map(fn($a) => [(self::$srv[$a['servidor_id']]['hostname'] ?? $a['host']) . ' (' . round((float) $a['pct_antes']) . '→)', (float) $a['pct_despues'], self::colPct((float) $a['pct_despues'])], array_slice(array_values(array_filter($apl, fn($a) => $a['pct_despues'] !== null)), 0, 12))]],
            'hallazgos' => $mej ? [['Las aplicaciones de CIS subieron en promedio ' . round(array_sum($mej) / count($mej), 1) . ' puntos el cumplimiento de los servidores aplicados.', 'success']] : [],
            'secciones' => [['titulo' => 'Simulaciones y aplicaciones', 'nota' => 'Cada corrida de Aplicar CIS, con lo que corrigió y el % antes y después.',
                'columnas' => [['Fecha', 10], ['Servidor', 14], ['Perfil', 14], ['Modo', 7], ['Estado', 7], ['Por corregir', 7, 'num'], ['Corregidas', 7, 'num'], ['Fallidas', 6, 'num'], ['% antes', 6, 'pct'], ['% después', 6, 'pct'], ['CRQ', 9], ['Error', 18]],
                'filas' => array_map(fn($a) => [substr($a['fecha'], 0, 16), self::host((int) $a['servidor_id'], (string) $a['host']), (string) ($a['perfil_nombre'] ?: $a['perfil']), $a['modo'] === 'aplicar' ? self::b('Aplicar', 'danger') : self::b('Simular', 'info'),
                    self::b($a['estado'], $a['estado'] === 'ok' ? 'success' : 'warning'), $cnt($a['por_corregir']), $cnt($a['corregidas']), $cnt($a['fallidas']), $a['pct_antes'] !== null ? (float) $a['pct_antes'] : null, $a['pct_despues'] !== null ? (float) $a['pct_despues'] : null, (string) $a['crq'], (string) $a['error']], $ap)]]];
    }

    // ------------------------------------------------------------------ 11. actividad
    private static function mActividad(int $cuenta): array
    {
        $c = DB::all("SELECT c.id, c.tipo, c.estado, c.inicio, c.fin, c.resumen, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id
                      WHERE c.cuenta_id = ? AND c.inicio >= datetime('now', 'localtime', '-90 days') ORDER BY c.id DESC", [$cuenta]);
        if (!$c) return ['vacio' => true, 'kpis' => [['Corridas (90 días)', '0', 'secondary', '']], 'hallazgos' => []];
        $nom = ['barrido' => 'Barrido VMware', 'vmware' => 'VMware', 'recoleccion' => 'Recolección', 'completo' => 'Todo', 'csd' => 'Cumplimiento', 'cve' => 'Vulnerabilidades', 'acc' => 'Cuentas y sudo', 'sal' => 'Healthcheck',
                'dsc' => 'Descubrimiento', 'dep' => 'Dependencias', 'pqc' => 'Postcuántico', 'cis' => 'Aplicar CIS', 'gcp' => 'GCP', 'equipos' => 'Equipos por IP'];
        $t = []; foreach ($c as $x) { $k = $nom[$x['tipo']] ?? $x['tipo']; $t[$k] ??= ['ok' => 0, 'mal' => 0]; $t[$k][$x['estado'] === 'terminada' ? 'ok' : 'mal']++; }
        uasort($t, fn($a, $b) => array_sum($b) <=> array_sum($a));
        $fall = count(array_filter($c, fn($x) => in_array($x['estado'], ['fallida', 'cancelada'], true)));
        $usr = array_count_values(array_map(fn($x) => $x['usuario'] ?: 'programación', $c)); arsort($usr);
        $dur = array_filter(array_map(fn($x) => $x['fin'] ? strtotime($x['fin']) - strtotime($x['inicio']) : null, $c));
        $est = ['terminada' => 'success', 'fallida' => 'danger', 'cancelada' => 'warning', 'corriendo' => 'info', 'en_cola' => 'secondary'];
        return [
            'kpis' => [['Corridas (90 días)', self::n(count($c)), 'primary', count($t) . ' tipos'], ['Terminadas', self::n(count($c) - $fall), 'success', self::pctDe(count($c) - $fall, count($c))], ['Fallidas o canceladas', self::n($fall), $fall ? 'warning' : 'success', 'revisar bitácora'],
                ['Duración media', $dur ? gmdate('H:i:s', (int) (array_sum($dur) / count($dur))) : '—', 'info', 'por corrida'], ['Usuarios', self::n(count($usr)), 'secondary', 'que lanzaron corridas']],
            'graficas' => [['tipo' => 'columnas', 'titulo' => 'Corridas por tipo', 'x' => array_keys(array_slice($t, 0, 10)), 'series' => [['nombre' => 'Terminadas', 'vals' => array_column(array_slice($t, 0, 10), 'ok'), 'color' => 'success'], ['nombre' => 'Fallidas / canceladas', 'vals' => array_column(array_slice($t, 0, 10), 'mal'), 'color' => 'danger']]],
                ['tipo' => 'dona', 'titulo' => 'Quién las lanzó', 'items' => array_map(fn($k, $v) => [$k, $v], array_keys(array_slice($usr, 0, 7)), array_slice($usr, 0, 7))]],
            'secciones' => [['titulo' => 'Corridas', 'nota' => 'Últimos 90 días, de la más reciente a la más antigua.',
                'columnas' => [['#', 5, 'num'], ['Tipo', 11], ['Estado', 8], ['Inicio', 10], ['Fin', 10], ['Usuario', 9], ['Resumen', 45]],
                'filas' => array_map(fn($x) => [(int) $x['id'], $nom[$x['tipo']] ?? $x['tipo'], self::b($x['estado'], $est[$x['estado']] ?? 'secondary'), substr($x['inicio'], 0, 16), substr((string) $x['fin'], 0, 16), $x['usuario'] ?: 'programación', (string) $x['resumen']], $c)]]];
    }

    // ================================================================== salidas

    /** Excel: portada, índice, resumen ejecutivo y las tablas de cada módulo con pestañas de color */
    public static function excel(int $cuenta, array $mods, array $f, bool $general): Xlsx
    {
        $cta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        $tit = $general ? 'Reporte general' : reset($mods)['titulo'];
        $x = new Xlsx("$tit · $cta");
        $x->portada('Portada', "Shikata · $tit", $cta . ' · ' . self::describir($cuenta, $f), [
            'Alcance: ' . self::describir($cuenta, $f) . ' (' . self::nServidores() . ' servidores activos)',
            'Módulos: ' . implode(', ', array_column($mods, 'titulo')),
            'Fuente: la última medición o escaneo válido de cada servidor en Shikata (este reporte no vuelve a escanear).',
            'Generado: ' . date('Y-m-d H:i')], self::kpisPortada($mods));
        $idx = []; $hojas = [];
        $nh = function (string $mod, string $sec) use ($general) { return mb_substr($general ? $mod . ' · ' . $sec : $sec, 0, 31); };
        $corto = ['Inventario de servidores' => 'Inventario', 'Cumplimiento CSD / CIS' => 'Cumplimiento', 'Vulnerabilidades (CVE)' => 'CVE', 'Cuentas y sudo' => 'Cuentas', 'Software descubierto' => 'Software',
                  'Preparación postcuántica' => 'Postcuántico', 'Grupos de aplicación' => 'Grupos', 'Cambios VMware / GCP' => 'Cambios', 'Aplicación de CIS' => 'CIS', 'Actividad de Shikata' => 'Actividad', 'Healthcheck' => 'Healthcheck'];
        // resumen ejecutivo: indicadores y hallazgos de todos los módulos
        $res = [];
        foreach ($mods as $m) {
            foreach ($m['kpis'] as $k) $res[] = [$m['titulo'], $k[0], self::b((string) $k[1], $k[2] ?? 'secondary'), $k[3] ?? ''];
            foreach ($m['hallazgos'] as $h) $res[] = [$m['titulo'], 'Hallazgo', self::b(['danger' => 'Atender', 'warning' => 'Revisar', 'serio' => 'Revisar', 'success' => 'Bien'][$h[1] ?? ''] ?? 'Nota', $h[1] ?? 'secondary'), $h[0]];
        }
        $idx[] = ['Resumen ejecutivo', 'Indicadores y hallazgos clave de cada módulo', count($res)];
        foreach ($mods as $m) foreach ($m['secciones'] as $s) {
            $n = $nh($corto[$m['titulo']] ?? $m['titulo'], $s['titulo']);
            $idx[] = [$n, $m['titulo'] . ' — ' . ($s['nota'] ?? ''), count($s['filas'])];
            $hojas[] = [$n, $m, $s];
        }
        $x->indice('Índice', $idx);
        $x->hoja('Resumen ejecutivo', ['Módulo', 'Indicador', 'Valor', 'Detalle'], $res, [], ['tab' => 'C81E2D']);
        foreach ($hojas as [$n, $m, $s]) {
            $enc = []; $tipos = [];
            foreach ($s['columnas'] as $c) { $nom = trim($c[0]); while (in_array($nom, $enc, true)) $nom .= ' '; $enc[] = $nom; if (!empty($c[2])) $tipos[$nom] = $c[2]; }
            $x->hoja($n, $enc, $s['filas'], $tipos, ['tab' => self::TAB[$m['color']] ?? '6C757D']);
        }
        return $x;
    }

    /** Tarjetas de la portada: el indicador principal de cada módulo con datos */
    private static function kpisPortada(array $mods): array
    {
        $k = [];
        foreach ($mods as $m) if (!$m['vacio'] && $m['kpis']) {
            $p = $m['kpis'][$m['clave'] === 'inventario' ? 0 : 1] ?? $m['kpis'][0];
            if ($m['clave'] === 'cumplimiento') $p = $m['kpis'][0];
            $k[] = [$m['titulo'] . ' · ' . $p[0], $p[1], $p[2] ?? 'secondary', $p[3] ?? ''];
        }
        return $k;
    }

    /** Datos para bin/pdf_reporte.py: portada, índice, resumen ejecutivo y un capítulo por módulo */
    public static function datosPdf(int $cuenta, array $mods, array $f, bool $general, bool $completo): array
    {
        $cta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        $tit = $general ? 'Reporte general de infraestructura y seguridad' : reset($mods)['titulo'];
        $pdfSec = function (array $s) use ($completo) {
            $tope = $completo ? null : self::TOPE_EJECUTIVO;
            $filas = $tope ? array_slice($s['filas'], 0, $tope) : $s['filas'];
            $tipos = array_map(fn($c) => $c[2] ?? null, $s['columnas']);
            $solo = array_map(fn($c) => ($c[3] ?? '') === 'x', $s['columnas']);
            $out = [];
            foreach ($filas as $fl) {
                $r = [];
                foreach (array_values($fl) as $i => $v) {
                    if (!empty($solo[$i])) continue;
                    $t = $tipos[$i] ?? null;
                    if (is_array($v)) $r[] = $v;
                    elseif ($v === null || $v === '') $r[] = '—';
                    elseif ($t === 'pct') $r[] = ['t' => number_format((float) $v, 1) . ' %', 'c' => self::colPct((float) $v)];
                    elseif ($t === 'num1') $r[] = number_format((float) $v, 1);
                    elseif (in_array($t, ['num', 'barra'], true) && is_numeric($v)) $r[] = self::n($v);
                    else { $lim = $completo ? 600 : 170; $r[] = mb_strlen((string) $v) > $lim ? mb_substr((string) $v, 0, $lim - 1) . '…' : (string) $v; }
                }
                $out[] = $r;
            }
            $nota = (string) ($s['nota'] ?? '');
            if ($tope && count($s['filas']) > $tope) $nota .= ($nota ? ' ' : '') . 'Se muestran ' . $tope . ' de ' . self::n(count($s['filas'])) . '; la lista completa va en el Excel o en el PDF completo.';
            if ($nx = count(array_filter($solo))) $nota .= ($nota ? ' ' : '') . 'El Excel trae ' . count($s['columnas']) . ' columnas por fila; aquí van ' . (count($s['columnas']) - $nx) . '.';
            return ['titulo' => $s['titulo'], 'nota' => $nota, 'columnas' => array_values(array_map(fn($c) => [trim($c[0]), $c[1]], array_filter($s['columnas'], fn($c) => ($c[3] ?? '') !== 'x'))), 'filas' => $out];
        };
        $capitulos = [];
        foreach ($mods as $m) if (!($general && $m['vacio'])) $capitulos[] = ['titulo' => $m['titulo'], 'descripcion' => $m['descripcion'], 'color' => $m['color'], 'kpis' => $m['kpis'], 'graficas' => $m['vacio'] ? [] : $m['graficas'],
            'hallazgos' => $m['hallazgos'], 'secciones' => array_map($pdfSec, $m['secciones'])];
        $d = ['titulo' => $tit, 'subtitulo' => self::describir($cuenta, $f) . ' · ' . self::nServidores() . ' servidores' . ($completo ? ' · completo' : ' · ejecutivo'),
              'portada' => ['titulo' => $tit, 'subtitulo' => $cta, 'kpis' => array_slice(self::kpisPortada($mods), 0, 6),
                  'lineas' => ['Alcance: ' . self::describir($cuenta, $f) . ' · ' . self::nServidores() . ' servidores activos', 'Módulos: ' . implode(' · ', array_column($mods, 'titulo')),
                               'Versión: ' . ($completo ? 'completa (todas las filas de cada tabla)' : 'ejecutiva (hasta ' . self::TOPE_EJECUTIVO . ' filas por tabla; lo completo va en el Excel)'),
                               'Fuente: la última medición o escaneo válido de cada servidor en Shikata · solo lectura']],
              'indice' => count($mods) > 1, 'modulos' => $capitulos];
        if ($general) {
            // resumen ejecutivo: semáforo por módulo y los hallazgos que hay que atender primero
            $sem = []; $top = [];
            foreach ($mods as $m) {
                $p = $m['kpis'][$m['clave'] === 'cumplimiento' || $m['clave'] === 'inventario' ? 0 : 1] ?? ($m['kpis'][0] ?? ['—', '—', 'secondary']);
                $sem[] = [$m['titulo'], $m['vacio'] ? self::b('Sin datos', 'secondary') : self::b((string) $p[1], $p[2] ?? 'secondary'), $p[0], $p[3] ?? '',
                          (string) count(array_filter($m['hallazgos'], fn($h) => in_array($h[1] ?? '', ['danger'], true))), (string) count(array_filter($m['hallazgos'], fn($h) => in_array($h[1] ?? '', ['warning', 'serio'], true)))];
                foreach ($m['hallazgos'] as $h) if (in_array($h[1] ?? '', ['danger', 'warning', 'serio'], true)) $top[] = [$m['titulo'] . ': ' . $h[0], $h[1]];
            }
            usort($top, fn($a, $b) => ($a[1] === 'danger' ? 0 : 1) <=> ($b[1] === 'danger' ? 0 : 1));
            $d['resumen_titulo'] = 'Resumen ejecutivo';
            $d['resumen'] = [];
            foreach ($mods as $m) if (!$m['vacio'] && $m['kpis']) {
                $p = $m['kpis'][in_array($m['clave'], ['cumplimiento', 'inventario'], true) ? 0 : 1] ?? $m['kpis'][0];
                $d['resumen'][] = [$p[0], $p[1], $p[2] ?? 'secondary', $m['titulo']];
            }
            $d['hallazgos'] = array_slice($top, 0, 12);
            $g = [];
            if (isset($mods['cumplimiento']) && !$mods['cumplimiento']['vacio']) $g[] = $mods['cumplimiento']['graficas'][0];
            if (isset($mods['inventario']) && !$mods['inventario']['vacio']) $g[] = $mods['inventario']['graficas'][0];
            if (isset($mods['vulnerabilidades']) && !$mods['vulnerabilidades']['vacio']) $g[] = $mods['vulnerabilidades']['graficas'][0];
            elseif (isset($mods['salud']) && !$mods['salud']['vacio']) $g[] = $mods['salud']['graficas'][0];
            $d['graficas'] = $g;
            $d['secciones'] = [['titulo' => 'Semáforo por módulo', 'nota' => 'El indicador principal de cada módulo y cuántos hallazgos hay que atender (rojo) o revisar (ámbar).',
                'columnas' => [['Módulo', 18], ['Valor', 10], ['Indicador', 18], ['Detalle', 26], ['Atender', 7], ['Revisar', 7]], 'filas' => $sem]];
            $d['indice_paginas'] = 1;
        }
        return $d;
    }

    /** Genera el PDF (ruta temporal) con el generador común */
    public static function pdf(array $d, string $cuentaNombre): string
    {
        return Accesos::pdf($d, $cuentaNombre);
    }

    public static function nombreArchivo(int $cuenta, string $que, string $ext): string
    {
        $slug = fn($t) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $t))), '_');
        return 'shikata_' . $slug((string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta])) . '_' . $slug($que) . '_' . date('Ymd_Hi') . ".$ext";
    }
}
