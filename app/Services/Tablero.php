<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Datos de las gráficas del tablero. Todo se calcula en vivo de la base: conforme se agregan servidores, mediciones,
 * barridos o aplicaciones de CIS, las gráficas crecen solas. Nada de datos fijos.
 */
class Tablero
{
    public static function datos(int $cuenta): array
    {
        return [
            'cumplimiento' => self::cumplimiento($cuenta),
            'evolucion' => self::evolucion($cuenta),
            'so' => self::so($cuenta),
            'sitios' => self::sitios($cuenta),
            'cambios' => self::cambios($cuenta),
            'actividad' => self::actividad($cuenta),
            'peores' => self::peores($cuenta),
            'oscap' => Oscap::resumen($cuenta),
            'cis' => self::cis($cuenta),
            'cve' => self::cve($cuenta),
            'acc' => self::accesos($cuenta),
            'parches' => self::antiguedad($cuenta, 'ultimo_parche'),
            'reinicios' => self::antiguedad($cuenta, 'ultimo_reinicio'),
            'ambientes' => self::ambientes($cuenta),
            'dsc' => self::descubrimiento($cuenta),
            'salud' => self::salud($cuenta),
            'clusters' => self::clusters($cuenta),
            'pqc' => self::postcuantico($cuenta),
            'vmware' => self::vmware($cuenta),
        ];
    }

    /** Última medición ok por servidor y estándar → tramos ≥90 / 75–90 / <75 y promedio */
    private static function cumplimiento(int $c): array
    {
        $r = [];
        foreach (DB::all("SELECT e.id, e.nombre, m.pct FROM csd_mediciones m JOIN estandares e ON e.id = m.estandar_id
                JOIN (SELECT servidor_id, estandar_id, MAX(id) id FROM csd_mediciones WHERE cuenta_id = ? AND estado = 'ok' GROUP BY servidor_id, estandar_id) u ON u.id = m.id
                ORDER BY e.motor DESC, e.nombre", [$c]) as $x) {
            $e = &$r[$x['id']]; $e ??= ['nombre' => $x['nombre'], 'alto' => 0, 'medio' => 0, 'bajo' => 0, 'suma' => 0, 'n' => 0];
            $p = (float) $x['pct']; $e['n']++; $e['suma'] += $p; $e[$p >= 90 ? 'alto' : ($p >= 75 ? 'medio' : 'bajo')]++;
            unset($e);
        }
        foreach ($r as &$e) $e['prom'] = round($e['suma'] / $e['n'], 1);
        return array_values($r);
    }

    /** Promedio diario de las mediciones ok de los 3 estándares con más mediciones (últimos 120 días) */
    private static function evolucion(int $c): array
    {
        $top = DB::all("SELECT e.id, e.nombre FROM csd_mediciones m JOIN estandares e ON e.id = m.estandar_id WHERE m.cuenta_id = ? AND m.estado = 'ok'
                        GROUP BY e.id ORDER BY COUNT(*) DESC LIMIT 3", [$c]);
        $s = [];
        foreach ($top as $t) $s[] = ['nombre' => $t['nombre'], 'pts' => array_map(fn($x) => [$x['d'], round((float) $x['p'], 1), (int) $x['n']],
            DB::all("SELECT substr(fecha,1,10) d, AVG(pct) p, COUNT(*) n FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? AND estado = 'ok'
                     AND fecha >= date('now','localtime','-120 days') GROUP BY d ORDER BY d", [$c, $t['id']]))];
        return $s;
    }

    private static function so(int $c): array
    {
        $r = [];
        foreach (DB::all("SELECT so, so_version, COUNT(*) n FROM servidores WHERE cuenta_id = ? AND estado = 'activo' GROUP BY so, so_version", [$c]) as $x) {
            $k = preg_match('/red hat|rhel/i', (string) $x['so']) && preg_match('/^(\d+)/', (string) $x['so_version'], $m) ? 'RHEL ' . $m[1]
               : (trim((string) $x['so']) !== '' ? trim(preg_replace('/\s+release.*$/i', '', (string) $x['so'])) : 'Sin dato');
            $r[$k] = ($r[$k] ?? 0) + (int) $x['n'];
        }
        arsort($r);
        return array_map(fn($k, $v) => ['label' => $k, 'value' => $v], array_keys($r), $r);
    }

    private static function sitios(int $c): array
    {
        Csd::usar(DB::one("SELECT * FROM estandares WHERE clave = 'cis-l1'"));
        $sp = Csd::sitiosProd($c); $r = [];
        foreach (Csd::medibles($c) as $s) {
            $k = Csd::sitioClave($s);
            $r[$k] ??= ['label' => Csd::sitioNombre($k, $s), 'value' => 0, 'prod' => $k !== 'gcp' && $k !== 'fisicos' && in_array(Csd::normal($s['sitio_ef']), $sp, true)];
            $r[$k]['value']++;
        }
        usort($r, fn($a, $b) => $b['value'] <=> $a['value']);
        return $r;
    }

    /** Cambios de VMware y GCP por semana (últimas 12), agrupados en 5 familias */
    private static function cambios(int $c): array
    {
        $fam = ['alta' => ['Nuevas', ['nueva', 'reaparecio']], 'baja' => ['Borradas', ['desaparecio']], 'power' => ['Apagadas / encendidas', ['apagada', 'encendida', 'suspendida']],
                'recursos' => ['CPU / RAM / máquina', ['cpu', 'ram', 'maquina']], 'otros' => ['Nombre, IP, SO y otros', []]];
        $de = []; foreach ($fam as $k => [, $ts]) foreach ($ts as $t) $de[$t] = $k;
        $semanas = []; for ($i = 11; $i >= 0; $i--) $semanas[date('o-\SW', strtotime("-$i week"))] = date('d/m', strtotime('monday this week', strtotime("-$i week")));
        $val = array_fill_keys(array_keys($fam), array_fill_keys(array_keys($semanas), 0));
        foreach (DB::all("SELECT substr(fecha,1,10) d, tipo, COUNT(*) n FROM (SELECT fecha, tipo FROM cambios_vmware WHERE cuenta_id = ? UNION ALL SELECT fecha, tipo FROM cambios_gcp WHERE cuenta_id = ?)
                          WHERE fecha >= date('now','localtime','-84 days') GROUP BY d, tipo", [$c, $c]) as $x) {
            $w = date('o-\SW', strtotime($x['d'])); if (!isset($semanas[$w])) continue;
            $val[$de[$x['tipo']] ?? 'otros'][$w] += (int) $x['n'];
        }
        return ['x' => array_values($semanas), 'series' => array_map(fn($k) => ['nombre' => $fam[$k][0], 'vals' => array_values($val[$k])], array_keys($fam))];
    }

    /** Corridas por día (últimos 30) y tipo: lo que hace la app */
    private static function actividad(int $c): array
    {
        $tipos = ['recoleccion' => 'Recolección SO', 'vmware' => 'Barrido VMware', 'gcp' => 'Barrido GCP', 'csd' => 'Mediciones', 'cis' => 'Aplicar CIS'];
        $dias = []; for ($i = 29; $i >= 0; $i--) $dias[date('Y-m-d', strtotime("-$i day"))] = date('d/m', strtotime("-$i day"));
        $val = array_fill_keys(array_keys($tipos), array_fill_keys(array_keys($dias), 0));
        foreach (DB::all("SELECT substr(inicio,1,10) d, tipo, COUNT(*) n FROM corridas WHERE cuenta_id = ? AND inicio >= date('now','localtime','-30 days') GROUP BY d, tipo", [$c]) as $x) {
            $t = in_array($x['tipo'], ['completo', 'barrido'], true) ? 'vmware' : $x['tipo'];
            if (isset($val[$t][$x['d']])) $val[$t][$x['d']] += (int) $x['n'];
        }
        return ['x' => array_values($dias), 'series' => array_map(fn($k) => ['nombre' => $tipos[$k], 'vals' => array_values($val[$k])], array_keys($tipos))];
    }

    /** Los 10 servidores con el % más bajo en el estándar escogido en Cumplimiento */
    private static function peores(int $c): array
    {
        $e = Estandar::actual($c);
        // nombre actual del servidor (el de la medición puede ser viejo); el de la medición solo si ya no existe
        $rows = DB::all("SELECT m.servidor_id id, COALESCE(NULLIF(s.hostname, ''), m.host) label, m.pct value FROM csd_mediciones m
                JOIN (SELECT servidor_id, MAX(id) id FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? AND estado = 'ok' GROUP BY servidor_id) u ON u.id = m.id
                LEFT JOIN servidores s ON s.id = m.servidor_id
                ORDER BY m.pct, label LIMIT 10", [$c, $e['id']]);
        return ['estandar' => $e['nombre'], 'rows' => array_map(fn($r) => ['label' => $r['label'], 'value' => (float) $r['value'], 'href' => '/csd/servidor?id=' . $r['id']], $rows)];
    }

    /** Último escaneo de CVE por servidor: cada uno por su aviso más grave + los avisos que más servidores tienen */
    private static function cve(int $c): array
    {
        $ult = array_filter(Cve::ultimos($c), fn($e) => $e['estado'] === 'ok');
        $r = ['escaneados' => count($ult), 'crit' => 0, 'imp' => 0, 'mod' => 0, 'limpio' => 0, 'reinicio' => 0, 'top' => []];
        foreach ($ult as $e) { $r[$e['criticos'] ? 'crit' : ($e['importantes'] ? 'imp' : ($e['moderados'] || $e['bajos'] ? 'mod' : 'limpio'))]++; $r['reinicio'] += $e['reinicio'] ? 1 : 0; }
        if ($ult) $r['top'] = DB::all('SELECT aviso, severidad, titulo, COUNT(*) n FROM cve_hallazgos WHERE escaneo_id IN (' . implode(',', array_map('intval', array_column($ult, 'id'))) . ")
                AND severidad IN ('Critical','Important') GROUP BY aviso ORDER BY CASE severidad WHEN 'Critical' THEN 0 ELSE 1 END, n DESC, aviso DESC LIMIT 6");
        return $r;
    }

    private static function accesos(int $c): array
    {
        $ult = array_filter(\App\Services\Accesos::ultimos($c), fn($e) => $e['estado'] === 'ok');
        $sf = array_count_values(array_map(fn($e) => $e['sfit_estado'] ?: 'no_corrido', $ult));
        $top = [];
        if ($ult) $top = DB::all("SELECT c.usuario, COUNT(DISTINCT e.servidor_id) n, MIN(CASE c.severidad WHEN 'CRITICO' THEN 0 WHEN 'ALTO' THEN 1 WHEN 'MEDIO' THEN 2 WHEN 'REVISAR' THEN 3 ELSE 4 END) peor
                FROM acc_cuentas c JOIN acc_escaneos e ON e.id = c.escaneo_id WHERE e.id IN (" . implode(',', array_map('intval', array_column($ult, 'id'))) . ")
                AND c.usuario <> 'root' AND c.nivel IN ('TOTAL','UID0') GROUP BY c.usuario ORDER BY peor, n DESC, c.usuario LIMIT 8");
        return ['revisados' => count($ult), 'cumple' => $sf['cumple'] ?? 0, 'warnings' => $sf['warnings'] ?? 0, 'no_cumple' => $sf['no_cumple'] ?? 0,
            'sin' => ($sf['error'] ?? 0) + ($sf['no_corrido'] ?? 0), 'vencidas' => array_sum(array_column($ult, 'vencidas')), 'por_vencer' => array_sum(array_column($ult, 'por_vencer')),
            'criticos' => array_sum(array_column($ult, 'criticos')), 'top' => $top];
    }

    private static function cis(int $c): array
    {
        $a = DB::one("SELECT SUM(modo = 'simular') sims, SUM(modo = 'aplicar' AND estado <> 'error') apl, COUNT(DISTINCT CASE WHEN modo = 'aplicar' AND estado <> 'error' THEN servidor_id END) srv
                      FROM cis_aplicaciones WHERE cuenta_id = ?", [$c]);
        $reglas = 0; foreach (DB::all("SELECT corregidas FROM cis_aplicaciones WHERE cuenta_id = ? AND modo = 'aplicar'", [$c]) as $x) $reglas += count(json_decode((string) $x['corregidas'], true) ?: []);
        return ['sims' => (int) $a['sims'], 'apl' => (int) $a['apl'], 'srv' => (int) $a['srv'], 'reglas' => $reglas];
    }
    /** Servidores activos por días desde una fecha (último parche o último reinicio): ≤30 / 31–90 / 91–180 / >180 / sin dato */
    private static function antiguedad(int $c, string $col): array
    {
        $col = in_array($col, ['ultimo_parche', 'ultimo_reinicio'], true) ? $col : 'ultimo_parche';
        $r = ['d30' => 0, 'd90' => 0, 'd180' => 0, 'viejo' => 0, 'sin' => 0, 'total' => 0];
        foreach (DB::all("SELECT CAST(julianday('now','localtime') - julianday($col) AS INTEGER) d FROM servidores WHERE cuenta_id = ? AND estado = 'activo'", [$c]) as $x) {
            $d = $x['d']; $r['total']++;
            $r[$d === null || $d < 0 ? 'sin' : ($d <= 30 ? 'd30' : ($d <= 90 ? 'd90' : ($d <= 180 ? 'd180' : 'viejo')))]++;
        }
        return $r;
    }

    /** Servidores activos por ambiente (Producción, Desarrollo…; los nombres los define cada cuenta) */
    private static function ambientes(int $c): array
    {
        $nom = array_column(DB::all('SELECT clave, nombre FROM ambientes WHERE cuenta_id = ? ORDER BY orden, nombre', [$c]), 'nombre', 'clave');
        $r = [];
        foreach (DB::all("SELECT COALESCE(NULLIF(ambiente,''),'') a, COUNT(*) n FROM servidores WHERE cuenta_id = ? AND estado = 'activo' GROUP BY a ORDER BY n DESC", [$c]) as $x)
            $r[] = ['label' => $x['a'] === '' ? 'Sin ambiente' : ($nom[$x['a']] ?? $x['a']), 'value' => (int) $x['n'], 'sin' => $x['a'] === ''];
        return $r;
    }

    /** Software descubierto (último escaneo ok de cada servidor): servidores por categoría y los productos en más servidores.
     *  Se dejan fuera agentes que están en casi todos (monitoreo, seguridad, gestión) y lo no clasificado. */
    private static function descubrimiento(int $c): array
    {
        $ids = DB::all("SELECT MAX(id) id FROM dsc_escaneos WHERE cuenta_id = ? AND estado = 'ok' GROUP BY servidor_id", [$c]);
        $r = ['escaneados' => count($ids), 'cat' => [], 'prod' => []];
        if (!$ids) return $r;
        $in = implode(',', array_map(fn($x) => (int) $x['id'], $ids));
        $fuera = "('Sin clasificar','Monitoreo','Seguridad','Gestión','Runtime')";
        $r['cat'] = DB::all("SELECT categoria label, COUNT(DISTINCT servidor_id) value FROM dsc_componentes WHERE escaneo_id IN ($in) AND categoria NOT IN $fuera
                             GROUP BY categoria ORDER BY value DESC, categoria LIMIT 10");
        $r['prod'] = DB::all("SELECT producto label, categoria, COUNT(DISTINCT servidor_id) value FROM dsc_componentes WHERE escaneo_id IN ($in) AND categoria NOT IN $fuera
                              GROUP BY producto ORDER BY value DESC, producto LIMIT 10");
        return $r;
    }

    /** Healthcheck: último escaneo general de cada servidor por su peor resultado */
    private static function salud(int $c): array
    {
        $r = ['CRIT' => 0, 'WARN' => 0, 'OK' => 0, 'ERROR' => 0];
        foreach (Salud::ultimos($c) as $e) { $k = $e['estado'] !== 'ok' ? 'ERROR' : (in_array($e['peor'], ['CRIT', 'WARN'], true) ? $e['peor'] : 'OK'); $r[$k]++; }
        return $r;
    }

    /** Clusters (Pacemaker, RAC…) por estado */
    private static function clusters(int $c): array
    {
        $r = [];
        foreach (DB::all('SELECT estado, COUNT(*) n FROM clusters WHERE cuenta_id = ? GROUP BY estado', [$c]) as $x) $r[(string) $x['estado']] = (int) $x['n'];
        return $r;
    }

    /** Preparación postcuántica de SSH: último escaneo de cada servidor por nivel */
    private static function postcuantico(int $c): array
    {
        $r = ['hibrido' => 0, 'clasico' => 0, 'error' => 0, 'debiles' => 0];
        foreach (Postcuantico::ultimos($c) as $e) {
            $r[isset($r[$e['nivel']]) && $e['estado'] === 'ok' ? $e['nivel'] : 'error']++;
            if ($e['estado'] === 'ok' && json_decode((string) $e['debiles'], true)) $r['debiles']++;
        }
        return $r;
    }

    /** VMware: VMs vigentes por datacenter (encendidas / apagadas) y capacidad asignada */
    private static function vmware(int $c): array
    {
        $dc = []; $k = ['vms' => 0, 'on' => 0, 'vcpu' => 0, 'ram_gb' => 0, 'sin_tools' => 0, 'templates' => 0];
        foreach (DB::all("SELECT COALESCE(NULLIF(datacenter,''),'Sin datacenter') dc, power, es_template, tools, cpu, ram_mb FROM vm_vmware WHERE cuenta_id = ? AND desaparecida_en IS NULL", [$c]) as $v) {
            if ($v['es_template']) { $k['templates']++; continue; }
            $on = $v['power'] === 'poweredOn';
            $dc[$v['dc']] ??= ['on' => 0, 'off' => 0];
            $dc[$v['dc']][$on ? 'on' : 'off']++;
            $k['vms']++;
            if ($on) { $k['on']++; $k['vcpu'] += (int) $v['cpu']; $k['ram_gb'] += (int) $v['ram_mb'] / 1024; if ($v['tools'] !== 'guestToolsRunning') $k['sin_tools']++; }
        }
        uasort($dc, fn($a, $b) => ($b['on'] + $b['off']) <=> ($a['on'] + $a['off']));
        $dc = array_slice($dc, 0, 12, true);
        $k['ram_gb'] = (int) round($k['ram_gb']);
        return ['x' => array_keys($dc), 'series' => [['nombre' => 'Encendidas', 'vals' => array_column($dc, 'on')], ['nombre' => 'Apagadas', 'vals' => array_column($dc, 'off')]], 'kpi' => $k];
    }
}
