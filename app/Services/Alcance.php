<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Alcance de cada servidor para la barra «Alcance» de los módulos que lanzan escaneos o playbooks:
 * en qué corre (VMware / Físico / GCP / Otra virtual), en qué datacenter o sitio, qué vCenter o proyecto y su ambiente.
 * Solo dice dónde está cada servidor; la selección y las validaciones (producción, credencial) siguen siendo de cada módulo.
 */
class Alcance
{
    /** id => ['p' => plataforma, 's' => datacenter/sitio/ambiente GCP, 'v' => vCenter o proyecto, 'a' => ambiente, 'pr' => 0|1] */
    public static function mapa(int $cuenta): array
    {
        $ctx = Ambientes::contexto($cuenta);
        $cat = $ctx['cat'];
        $r = [];
        foreach (DB::all("SELECT s.id, s.hostname, s.vm_id, s.fabricante, s.modelo, s.sitio, s.entorno, s.ambiente, s.ambiente_por, s.ambiente_en,
                    v.datacenter, v.cluster, v.vcenter_id, vc.nombre vcenter_nombre,
                    g.id g_id, g.proyecto g_proyecto, g.ambiente g_ambiente
                    FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id LEFT JOIN vcenters vc ON vc.id = v.vcenter_id
                    LEFT JOIN vm_gcp g ON g.servidor_id = s.id AND g.desaparecida_en IS NULL
                    WHERE s.cuenta_id = ?", [$cuenta]) as $s) {
            $p = $s['g_id'] ? 'GCP' : Plataforma::de($s['vm_id'] ? (int) $s['vm_id'] : null, $s['fabricante'], $s['modelo']);
            $s['sitio_ef'] = Plataforma::sitio($s['datacenter'], $s['sitio'], $p);
            $amb = Ambientes::resolver($s, $ctx);
            $r[(int) $s['id']] = [
                'p'  => $p,
                's'  => match ($p) { 'GCP' => (string) ($s['g_ambiente'] ?: 'Sin ambiente'), default => (string) ($s['sitio_ef'] ?: 'Sin sitio') },
                'v'  => (string) ($p === 'GCP' ? $s['g_proyecto'] : ($s['vcenter_nombre'] ?? '')),
                'a'  => $amb['clave'] ? (string) ($cat[$amb['clave']]['nombre'] ?? $amb['clave']) : 'Sin ambiente',
                'pr' => $amb['protegido'] ? 1 : 0,
            ];
        }
        return $r;
    }
}
