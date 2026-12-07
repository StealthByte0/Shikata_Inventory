<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database as DB;

/**
 * Clasificación manual de VMs de GCP que NO se escanean (no administradas, appliances).
 * La marca vive en vm_gcp.marca: el barrido de Cloud Asset no la toca (actualiza solo los datos de Google)
 * y el escaneo por IAP, la prueba de conexión y el Reporte Linux las excluyen.
 */
class MarcasGcp
{
    /** clase => [singular, plural, ícono, color bootstrap, sugerencias de tipo, explicación] */
    public const CLASES = [
        'no_administrada' => ['No administrada', 'No administradas', 'slash-circle', 'secondary',
            ['Otro equipo / área', 'Proveedor externo', 'Laboratorio / pruebas', 'Workstation / Vertex AI', 'Bastión de otro equipo', 'Por dar de baja', 'Sin dueño identificado'],
            'VMs que no administra este equipo: no se escanean ni cuentan como pendientes'],
        'appliance' => ['Appliance GCP', 'Appliances GCP', 'hdd-rack', 'warning',
            ['Firewall (Palo Alto / Fortinet / Check Point)', 'Balanceador / proxy', 'Envoy / Apigee', 'Escáner (Tenable / Qualys)', 'Imagen de Marketplace', 'NetApp / almacenamiento', 'Appliance de monitoreo', 'Appliance de seguridad'],
            'Imágenes cerradas del fabricante: no tienen acceso SSH con las credenciales de la cuenta'],
    ];

    public static function valida(string $clase): bool { return isset(self::CLASES[$clase]); }

    /** Marca VMs de la cuenta. Devuelve los nombres marcados. */
    public static function marcar(int $cuenta, string $clase, array $vms, string $tipo, string $nota): array
    {
        $u = Auth::usuario(); $nombres = [];
        foreach (array_unique(array_filter(array_map('intval', $vms))) as $vm) {
            $v = DB::one('SELECT id, nombre FROM vm_gcp WHERE id = ? AND cuenta_id = ?', [$vm, $cuenta]);
            if (!$v) continue;
            DB::update('vm_gcp', (int) $v['id'], ['marca' => $clase, 'marca_tipo' => $tipo ?: null, 'marca_nota' => $nota ?: null,
                'marca_por' => $u['usuario'] ?? null, 'marca_en' => date('Y-m-d H:i:s')]);
            $nombres[] = $v['nombre'];
        }
        if ($nombres) Auth::evento("gcp_{$clase}_marcada", count($nombres) . ' VM(s) GCP' . ($tipo ? " tipo $tipo" : '') . ': ' . implode(', ', array_slice($nombres, 0, 20)));
        return $nombres;
    }

    /** Quita la marca (la VM vuelve a escanearse). Devuelve los nombres. */
    public static function quitar(int $cuenta, array $vms): array
    {
        $nombres = [];
        foreach (array_unique(array_filter(array_map('intval', $vms))) as $vm) {
            $v = DB::one('SELECT id, nombre, marca FROM vm_gcp WHERE id = ? AND cuenta_id = ? AND marca IS NOT NULL', [$vm, $cuenta]);
            if (!$v) continue;
            DB::update('vm_gcp', (int) $v['id'], ['marca' => null, 'marca_tipo' => null, 'marca_nota' => null, 'marca_por' => null, 'marca_en' => null]);
            $nombres[] = $v['nombre'];
        }
        if ($nombres) Auth::evento('gcp_marca_quitada', count($nombres) . ' VM(s) GCP: ' . implode(', ', array_slice($nombres, 0, 20)));
        return $nombres;
    }
}
