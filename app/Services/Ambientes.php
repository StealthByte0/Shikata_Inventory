<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Ambientes (Producción, Calidad, Performance, Desarrollo, Sandbox…) por cuenta.
 * El ambiente de un servidor sale de la regla más específica:
 *   1 ajuste manual del servidor → 2 patrón de nombre → 3 cluster → 4 datacenter → 5 vCenter
 *   → 6 proyecto GCP → 7 ambiente GCP (deducido del proyecto) → 8 «entorno» capturado → 9 sitio de producción de la cuenta.
 * «protegido» es lo que antes era «producción»: pide autorización en CVE, Accesos, Cumplimiento y CIS.
 */
class Ambientes
{
    public const DEFECTO = [
        ['PRD', 'Producción', 'danger', 1], ['QAS', 'Calidad (QAS)', 'warning', 0], ['PERF', 'Performance', 'info', 0],
        ['DEV', 'Desarrollo', 'success', 0], ['SBX', 'Sandbox', 'secondary', 0],
    ];
    public const COLORES = ['danger' => 'Rojo', 'warning' => 'Amarillo', 'info' => 'Azul claro', 'primary' => 'Azul', 'success' => 'Verde', 'secondary' => 'Gris', 'dark' => 'Negro'];
    /** ambiente detectado por GCP (del nombre del proyecto) → clave de ambiente por omisión */
    public const GCP_DEFECTO = ['PRD' => 'PRD', 'PRD-DR' => 'PRD', 'PCI' => 'PRD', 'QAS' => 'QAS', 'UAT' => 'QAS', 'PRF' => 'PERF', 'DEV' => 'DEV', 'SBX' => 'SBX', 'POC' => 'SBX'];
    public const ORIGENES = [
        'manual' => 'Ajuste manual del servidor', 'patron' => 'Patrón de nombre', 'cluster' => 'Cluster de VMware', 'datacenter' => 'Datacenter de VMware', 'vcenter' => 'vCenter',
        'gcp_proyecto' => 'Proyecto de GCP', 'gcp_ambiente' => 'Ambiente de GCP', 'entorno' => 'Campo «entorno» del inventario', 'sitio' => 'Sitio de producción de la cuenta', 'ninguno' => 'Sin regla',
    ];

    private static array $cache = [];

    /** Catálogo de la cuenta (se crea con los 5 de siempre la primera vez) */
    public static function catalogo(int $cuenta): array
    {
        if (!DB::val('SELECT COUNT(*) FROM ambientes WHERE cuenta_id = ?', [$cuenta]))
            foreach (self::DEFECTO as $i => [$k, $n, $c, $p]) DB::run('INSERT OR IGNORE INTO ambientes (cuenta_id, clave, nombre, color, protegido, orden) VALUES (?,?,?,?,?,?)', [$cuenta, $k, $n, $c, $p, $i]);
        return array_column(DB::all('SELECT * FROM ambientes WHERE cuenta_id = ? ORDER BY orden, nombre', [$cuenta]), null, 'clave');
    }

    /** Todo lo que hace falta para resolver (se arma una vez por cuenta y petición) */
    public static function contexto(int $cuenta, bool $fresco = false): array
    {
        if (!$fresco && isset(self::$cache[$cuenta])) return self::$cache[$cuenta];
        $cat = self::catalogo($cuenta);
        $r = ['cat' => $cat, 'patron' => [], 'cluster' => [], 'datacenter' => [], 'vcenter' => [], 'gcp_proyecto' => [], 'gcp_ambiente' => [], 'sitios' => Csd::sitiosProd($cuenta)];
        foreach (DB::all('SELECT * FROM ambiente_reglas WHERE cuenta_id = ? ORDER BY orden, id', [$cuenta]) as $g) {
            if (!isset($cat[$g['ambiente']])) continue;
            if ($g['tipo'] === 'patron') $r['patron'][] = $g;
            elseif (in_array($g['tipo'], ['cluster', 'datacenter'], true)) $r[$g['tipo']][$g['vcenter_id'] . '|' . mb_strtolower($g['valor'])] = $g['ambiente'];
            else $r[$g['tipo']][mb_strtolower($g['valor'])] = $g['ambiente'];
        }
        return self::$cache[$cuenta] = $r;
    }

    public static function olvidar(): void { self::$cache = []; }

    /** Clave de ambiente a partir de un texto libre («Produccion DRP», «Calidad», «dev»…) */
    public static function desdeTexto(string $t, array $cat): ?string
    {
        $n = Csd::normal($t);
        if ($n === '') return null;
        foreach ($cat as $k => $a) if ($n === Csd::normal($k) || $n === Csd::normal($a['nombre'])) return $k;
        $k = match (true) {
            (bool) preg_match('/^(prod|prd|pro$|produccion|pci)/', $n) => 'PRD',
            (bool) preg_match('/^(qa|qas|cal|uat|pre|stg|stag)/', $n) => 'QAS',
            (bool) preg_match('/^(perf|prf|rend)/', $n) => 'PERF',
            (bool) preg_match('/^(des|dev|test)/', $n) => 'DEV',
            (bool) preg_match('/^(sandbox|sbx|poc|lab)/', $n) => 'SBX',
            default => null,
        };
        return $k && isset($cat[$k]) ? $k : null;
    }

    /**
     * Ambiente de un servidor. $s necesita: ambiente (manual), hostname, vcenter_id, datacenter, cluster, g_id, g_proyecto, g_ambiente, entorno, sitio_ef.
     * Devuelve ['clave' => ?string, 'origen' => string, 'detalle' => string, 'protegido' => bool]
     */
    public static function resolver(array $s, array $ctx): array
    {
        $cat = $ctx['cat'];
        $ok = fn($k, $o, $d) => ['clave' => $k, 'origen' => $o, 'detalle' => $d, 'protegido' => !empty($cat[$k]['protegido'])];
        if (($m = $s['ambiente'] ?? null) && isset($cat[$m])) return $ok($m, 'manual', trim(($s['ambiente_por'] ?? '') . ' ' . ($s['ambiente_en'] ?? '')));
        $host = (string) ($s['hostname'] ?? '');
        foreach ($ctx['patron'] as $p) if ($host !== '' && @preg_match('~' . str_replace('~', '\~', $p['valor']) . '~i', $host)) return $ok($p['ambiente'], 'patron', $p['valor']);
        if (!empty($s['vcenter_id']) && empty($s['g_id'])) {
            $vc = (int) $s['vcenter_id'];
            if (($c = trim((string) ($s['cluster'] ?? ''))) !== '' && isset($ctx['cluster']["$vc|" . mb_strtolower($c)])) return $ok($ctx['cluster']["$vc|" . mb_strtolower($c)], 'cluster', $c);
            if (($d = trim((string) ($s['datacenter'] ?? ''))) !== '' && isset($ctx['datacenter']["$vc|" . mb_strtolower($d)])) return $ok($ctx['datacenter']["$vc|" . mb_strtolower($d)], 'datacenter', $d);
            if (isset($ctx['vcenter'][(string) $vc])) return $ok($ctx['vcenter'][(string) $vc], 'vcenter', (string) ($s['vcenter_nombre'] ?? $vc));
        }
        if (!empty($s['g_id'])) {
            if (($p = mb_strtolower((string) $s['g_proyecto'])) !== '' && isset($ctx['gcp_proyecto'][$p])) return $ok($ctx['gcp_proyecto'][$p], 'gcp_proyecto', (string) $s['g_proyecto']);
            $ga = (string) ($s['g_ambiente'] ?? '');
            $k = $ctx['gcp_ambiente'][mb_strtolower($ga)] ?? (self::GCP_DEFECTO[$ga] ?? null);
            if ($k && isset($cat[$k])) return $ok($k, 'gcp_ambiente', $ga);
        }
        if ($k = self::desdeTexto((string) ($s['entorno'] ?? ''), $cat)) return $ok($k, 'entorno', (string) $s['entorno']);
        $sit = Csd::normal((string) ($s['sitio_ef'] ?? ($s['sitio'] ?? '')));
        if ($sit !== '' && in_array($sit, $ctx['sitios'], true)) {
            $k = array_key_first(array_filter($cat, fn($a) => $a['protegido'])) ?? null;
            return ['clave' => $k, 'origen' => 'sitio', 'detalle' => (string) ($s['sitio_ef'] ?? $s['sitio']), 'protegido' => true];
        }
        return ['clave' => null, 'origen' => 'ninguno', 'detalle' => '', 'protegido' => false];
    }

    /** Todos los servidores de la cuenta con su ambiente resuelto (para la pantalla y para comparar antes/después) */
    public static function servidores(int $cuenta, bool $fresco = false): array
    {
        $ctx = self::contexto($cuenta, $fresco);
        $r = [];
        foreach (DB::all("SELECT s.id, s.hostname, s.ip_acceso, s.entorno, s.sitio, s.ambiente, s.ambiente_por, s.ambiente_en, s.aplicativo, s.so, s.ultima_recoleccion,
                    v.vcenter_id, v.datacenter, v.cluster, vc.nombre vcenter_nombre, g.id g_id, g.proyecto g_proyecto, g.ambiente g_ambiente
                    FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id LEFT JOIN vcenters vc ON vc.id = v.vcenter_id
                    LEFT JOIN vm_gcp g ON g.servidor_id = s.id AND g.desaparecida_en IS NULL
                    WHERE s.cuenta_id = ? AND COALESCE(s.estado, 'activo') = 'activo' ORDER BY s.hostname COLLATE NOCASE", [$cuenta]) as $s) {
            $s['sitio_ef'] = Plataforma::sitio($s['datacenter'], $s['sitio'], $s['g_id'] ? 'GCP' : 'VMware');
            $r[$s['id']] = $s + ['amb' => self::resolver($s, $ctx)];
        }
        return $r;
    }

    /** Diferencia entre dos fotos de servidores(): cuántos cambiaron y cuáles ganaron o perdieron protección */
    public static function diferencia(array $antes, array $despues): array
    {
        $d = ['cambian' => 0, 'pierden' => [], 'ganan' => []];
        foreach ($despues as $id => $s) {
            $a = $antes[$id]['amb'] ?? null; if (!$a) continue;
            if ($a['clave'] !== $s['amb']['clave']) $d['cambian']++;
            if ($a['protegido'] && !$s['amb']['protegido']) $d['pierden'][] = $s['hostname'];
            if (!$a['protegido'] && $s['amb']['protegido']) $d['ganan'][] = $s['hostname'];
        }
        return $d;
    }
}
