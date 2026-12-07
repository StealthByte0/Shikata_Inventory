<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database as DB;

/**
 * Clasificación manual de VMs que NO se deben recolectar (appliances, VMs que son templates…).
 * La marca vive en vm_vmware.marca y se respeta en cada barrido y recolección (ver Recoleccion::candidatas).
 */
class Marcas
{
    /** clase => [singular, plural, ícono, color bootstrap, sugerencias de tipo, explicación] */
    public const CLASES = [
        'appliance' => ['Appliance', 'Appliances', 'hdd-rack', 'warning',
            ['F5 BIG-IP', 'Citrix NetScaler', 'Veeam proxy/repositorio', 'vCenter (VCSA)', 'vRealize / Aria', 'SRM', 'NSX', 'Infoblox', 'Palo Alto', 'Fortinet', 'Cisco', 'Data Domain', 'Avamar', 'Rubrik', 'Nutanix CVM', 'Nessus / escáner', 'Appliance de monitoreo', 'Appliance de seguridad'],
            'Equipos cerrados del fabricante: no tienen acceso SSH con las credenciales de la cuenta'],
        'template' => ['Template', 'Templates', 'layers', 'info',
            ['Golden image RHEL 7', 'Golden image RHEL 8', 'Golden image RHEL 9', 'Golden image RHEL 10', 'Plantilla de despliegue', 'Clon base', 'Clon de respaldo', 'Template de aplicación'],
            'VMs que sirven como plantilla o clon base: no se inventarían como servidores'],
    ];

    public static function valida(string $clase): bool { return isset(self::CLASES[$clase]); }

    /** Marca VMs de la cuenta. Devuelve los nombres marcados. */
    public static function marcar(int $cuenta, string $clase, array $vms, string $tipo, string $nota): array
    {
        $u = Auth::usuario();
        $nombres = [];
        foreach (array_unique(array_filter(array_map('intval', $vms))) as $vm) {
            $v = DB::one('SELECT id, nombre FROM vm_vmware WHERE id = ? AND cuenta_id = ?', [$vm, $cuenta]);
            if (!$v) continue;
            DB::update('vm_vmware', (int) $v['id'], ['marca' => $clase, 'marca_tipo' => $tipo ?: null, 'marca_nota' => $nota ?: null,
                'marca_por' => $u['usuario'] ?? null, 'marca_en' => date('Y-m-d H:i:s')]);
            $nombres[] = $v['nombre'];
        }
        if ($nombres) Auth::evento("{$clase}_marcada", count($nombres) . ' VM(s)' . ($tipo ? " tipo $tipo" : '') . ': ' . implode(', ', array_slice($nombres, 0, 20)));
        return $nombres;
    }

    /** Quita la marca (la VM regresa a la recolección). Devuelve [nombre, clase] o null. */
    public static function quitar(int $cuenta, int $vm): ?array
    {
        $v = DB::one('SELECT id, nombre, marca FROM vm_vmware WHERE id = ? AND cuenta_id = ? AND marca IS NOT NULL', [$vm, $cuenta]);
        if (!$v) return null;
        DB::update('vm_vmware', (int) $v['id'], ['marca' => null, 'marca_tipo' => null, 'marca_nota' => null, 'marca_por' => null, 'marca_en' => null]);
        Auth::evento("{$v['marca']}_quitada", $v['nombre']);
        return [$v['nombre'], $v['marca']];
    }

    /** VMs de una clase. En «template» se suman las plantillas reales de VMware (solo consulta, no se pueden regresar). */
    public static function listar(int $cuenta, string $clase): array
    {
        $extra = $clase === 'template' ? ' OR (v.es_template = 1 AND v.desaparecida_en IS NULL)' : '';
        return DB::all("SELECT v.*, c.nombre vcenter FROM vm_vmware v JOIN vcenters c ON c.id = v.vcenter_id
            WHERE v.cuenta_id = ? AND (v.marca = ?$extra)
            ORDER BY v.desaparecida_en IS NOT NULL, v.marca IS NULL, v.marca_tipo COLLATE NOCASE, v.nombre COLLATE NOCASE", [$cuenta, $clase]);
    }

    /** Cuántas VMs vigentes hay marcadas por clase (para el aviso de «Sin acceso») */
    public static function conteo(int $cuenta): array
    {
        $r = array_fill_keys(array_keys(self::CLASES), 0);
        foreach (DB::all('SELECT marca, COUNT(*) n FROM vm_vmware WHERE cuenta_id = ? AND marca IS NOT NULL AND desaparecida_en IS NULL GROUP BY marca', [$cuenta]) as $f)
            $r[$f['marca']] = (int) $f['n'];
        return $r;
    }
}
