<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Mapa de relaciones (grafo de puntos): cada cosa es un nodo y cada relación una línea.
 * Vistas: infraestructura (sitio → clúster vSphere → host ESX → servidor), clusters (Pacemaker/RAC → nodos → host ESX),
 * software (producto → servidores) y aplicativos (grupo de aplicación / aplicativo → servidores).
 * Solo lee lo que ya juntaron los otros menús; no se conecta a nada.
 */
class Mapa
{
    public const VISTAS = [
        'infra'     => ['Infraestructura', 'hdd-network', 'Sitio → clúster vSphere → host ESX → servidor. Ves qué servidores comparten host.'],
        'clusters'  => ['Clusters', 'diagram-3', 'Cluster (Pacemaker, RAC…) → sus nodos → el host ESX donde corre cada nodo. Si dos nodos caen en el mismo host, el cluster no protege contra la caída de ese host.'],
        'software'  => ['Software', 'boxes', 'Producto → servidores donde se descubrió (último escaneo de cada servidor, sin agentes).'],
        'aplicativo' => ['Aplicativos', 'grid-1x2', 'Grupo de aplicación o aplicativo capturado → sus servidores.'],
    ];

    /** Tipos de nodo: [nombre, color]. Colores categóricos en orden fijo de la paleta. */
    public const TIPOS = [
        'srv' => ['Servidor', 'var(--sg-1)'],
        'esx' => ['Host ESX', 'var(--sg-2)'],
        'clu' => ['Cluster', 'var(--sg-3)'],
        'sw'  => ['Software', 'var(--sg-4)'],
        'ubi' => ['Sitio / clúster vSphere', 'var(--sg-5)'],
        'app' => ['Aplicativo', 'var(--sg-5)'],
    ];

    private const AGENTES = ['Sin clasificar', 'Monitoreo', 'Seguridad', 'Gestión', 'Runtime'];

    public static function datos(int $c, string $vista, array $f = []): array
    {
        $srv = self::servidoresBase($c);
        $g = new class { public array $n = []; public array $l = [];
            public function nodo(string $id, string $t, string $l, array $x = []): string { $this->n[$id] ??= ['id' => $id, 't' => $t, 'l' => $l] + $x; return $id; }
            public function liga(string $a, string $b): void { if ($a !== $b) $this->l[$a < $b ? "$a|$b" : "$b|$a"] = [$a, $b]; } };
        $sitio = trim((string) ($f['sitio'] ?? ''));
        $usa = fn($s) => $sitio === '' || $s['sitio'] === $sitio;
        $addSrv = fn($s) => $g->nodo('s' . $s['id'], 'srv', $s['hostname'], ['h' => '/servidores/ver?id=' . $s['id'], 'sitio' => $s['sitio'], 'so' => $s['so'], 'prod' => $s['prod'], 'cve' => $s['cve'], 'sal' => $s['sal'], 'amb' => $s['amb']]);

        if ($vista === 'infra') {
            foreach ($srv as $s) {
                if (!$usa($s)) continue;
                $n = $addSrv($s);
                $u = $g->nodo('u:' . $s['sitio'], 'ubi', $s['sitio']);
                if ($s['esx']) {
                    $vc = $s['vcl'] ? $g->nodo('v:' . $s['sitio'] . '/' . $s['vcl'], 'ubi', $s['vcl'], ['d' => 'Clúster vSphere en ' . $s['sitio']]) : $u;
                    if ($vc !== $u) $g->liga($u, $vc);
                    $e = $g->nodo('e:' . $s['esx'], 'esx', self::corto($s['esx']), ['d' => $s['esx']]);
                    $g->liga($vc, $e); $g->liga($e, $n);
                } else $g->liga($u, $n);
            }
        } elseif ($vista === 'clusters') {
            foreach (DB::all('SELECT c.id, c.tipo, c.nombre, c.clave, c.estado, n.nodo, n.servidor_id FROM clusters c JOIN cluster_nodos n ON n.cluster_id = c.id WHERE c.cuenta_id = ?', [$c]) as $r) {
                $s = $srv[(int) $r['servidor_id']] ?? null;
                if ($s && !$usa($s)) continue;
                $k = $g->nodo('c' . $r['id'], 'clu', $r['nombre'] ?: $r['clave'], ['d' => ucfirst((string) $r['tipo']) . ' · ' . ($r['estado'] ?: 'sin estado'), 'h' => '/salud/clusters', 'est' => $r['estado']]);
                $n = $s ? $addSrv($s) : $g->nodo('n:' . $r['nodo'], 'srv', $r['nodo'], ['d' => 'Nodo que no está en el inventario']);
                $g->liga($k, $n);
                if ($s && $s['esx']) $g->liga($n, $g->nodo('e:' . $s['esx'], 'esx', self::corto($s['esx']), ['d' => $s['esx']]));
            }
        } elseif ($vista === 'software') {
            $ids = array_column(DB::all("SELECT MAX(id) id FROM dsc_escaneos WHERE cuenta_id = ? AND estado = 'ok' GROUP BY servidor_id", [$c]), 'id');
            if ($ids) {
                $cat = trim((string) ($f['cat'] ?? ''));
                $q = 'SELECT DISTINCT servidor_id, categoria, producto FROM dsc_componentes WHERE escaneo_id IN (' . implode(',', array_map('intval', $ids)) . ')';
                $p = [];
                if ($cat !== '') { $q .= ' AND categoria = ?'; $p[] = $cat; }
                else { $q .= ' AND categoria NOT IN (' . implode(',', array_fill(0, count(self::AGENTES), '?')) . ')'; $p = self::AGENTES; }
                foreach (DB::all($q, $p) as $r) {
                    $s = $srv[(int) $r['servidor_id']] ?? null;
                    if (!$s || !$usa($s)) continue;
                    $g->liga($g->nodo('p:' . $r['producto'], 'sw', $r['producto'], ['d' => $r['categoria'], 'h' => '/descubrimiento/componentes?producto=' . rawurlencode($r['producto'])]), $addSrv($s));
                }
            }
        } else {
            foreach (DB::all('SELECT g.id, g.nombre, g.criticidad, m.servidor_id FROM grupos_app g JOIN grupo_app_servidores m ON m.grupo_id = g.id WHERE g.cuenta_id = ?', [$c]) as $r) {
                $s = $srv[(int) $r['servidor_id']] ?? null;
                if (!$s || !$usa($s)) continue;
                $g->liga($g->nodo('g' . $r['id'], 'app', $r['nombre'], ['d' => 'Grupo de aplicación' . ($r['criticidad'] ? ' · criticidad ' . $r['criticidad'] : ''), 'h' => '/grupos/ver?id=' . $r['id']]), $addSrv($s));
            }
            foreach ($srv as $s) if ($s['aplic'] !== '' && $usa($s))
                $g->liga($g->nodo('a:' . mb_strtolower($s['aplic']), 'app', $s['aplic'], ['d' => 'Aplicativo capturado en el servidor']), $addSrv($s));
        }

        $deg = [];
        foreach ($g->l as [$a, $b]) { $deg[$a] = ($deg[$a] ?? 0) + 1; $deg[$b] = ($deg[$b] ?? 0) + 1; }
        $nodos = array_values(array_map(fn($n) => $n + ['k' => $deg[$n['id']] ?? 0], $g->n));
        return ['nodos' => $nodos, 'ligas' => array_values($g->l), 'sitios' => array_values(array_unique(array_column($srv, 'sitio'))),
                'cats' => $vista === 'software' ? self::categorias($c) : []];
    }

    /** Servidores activos con sitio efectivo, host ESX, peor CVE y healthcheck */
    public static function servidoresBase(int $c): array
    {
        $cve = Cve::ultimos($c); $sal = Salud::ultimos($c); $sp = array_map([Csd::class, 'normal'], Csd::sitiosProd($c)); $r = [];
        foreach (DB::all("SELECT s.id, s.hostname, s.sitio, s.so, s.so_version, s.fabricante, s.modelo, s.vm_id, s.entorno, s.ambiente, s.aplicativo, v.datacenter, v.cluster vcl, v.host_esx
                          FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id WHERE s.cuenta_id = ? AND s.estado = 'activo'", [$c]) as $s) {
            $pl = Plataforma::de($s['vm_id'] ? (int) $s['vm_id'] : null, $s['fabricante'], $s['modelo']);
            $st = Plataforma::sitio($s['datacenter'], $s['sitio'], $pl) ?? ($pl === 'Físico' ? 'Físicos' : 'Sin sitio');
            $e = $cve[$s['id']] ?? null; $h = $sal[$s['id']] ?? null;
            $r[(int) $s['id']] = ['id' => (int) $s['id'], 'hostname' => $s['hostname'], 'sitio' => $st, 'so' => trim(preg_replace('/\s*\(.*\)$/', '', (string) $s['so'])),
                'esx' => (string) $s['host_esx'], 'vcl' => (string) $s['vcl'], 'aplic' => trim((string) $s['aplicativo']), 'amb' => (string) $s['ambiente'],
                'prod' => in_array(Csd::normal($st), $sp, true) || stripos((string) $s['entorno'], 'prod') !== false,
                'cve' => !$e || $e['estado'] !== 'ok' ? null : ($e['criticos'] ? 'crit' : ($e['importantes'] ? 'imp' : ($e['moderados'] || $e['bajos'] ? 'mod' : 'ok'))),
                'sal' => !$h ? null : ($h['estado'] !== 'ok' ? 'ERROR' : (in_array($h['peor'], ['CRIT', 'WARN'], true) ? $h['peor'] : 'OK'))];
        }
        return $r;
    }

    private static function categorias(int $c): array
    {
        return array_column(DB::all("SELECT DISTINCT d.categoria FROM dsc_componentes d JOIN dsc_escaneos e ON e.id = d.escaneo_id WHERE e.cuenta_id = ? AND e.estado = 'ok' ORDER BY 1", [$c]), 'categoria');
    }

    /** Nombre corto de un host ESX (sin dominio; las IP se dejan completas) */
    private static function corto(string $h): string { return filter_var($h, FILTER_VALIDATE_IP) ? $h : strtok($h, '.'); }
}
