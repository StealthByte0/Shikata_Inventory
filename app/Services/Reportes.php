<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Reportes Excel de inventario (VMware y GCP), cada uno en dos alcances:
 *  - ssh:    solo los servidores en los que ya entró un usuario SSH (datos reales del sistema operativo)
 *  - global: todas las máquinas vigentes, con su estado de inventario (conectada, rechazada, sin red, clasificada…) y por qué
 * Reglas de coherencia: una fila por máquina (GCP sin duplicados entre conexiones), RAM/Swap en GB como número,
 * fechas AAAA-MM-DD HH:MM, celdas vacías (nunca «—» ni «pendiente»), IPs y uuid como texto.
 */
class Reportes
{
    public const TIPOS = [
        'vmware-ssh'    => ['VMware', 'Servidores VMware conectados por SSH', 'Solo VMs en las que ya entró un usuario SSH: datos reales del sistema operativo.'],
        'vmware-global' => ['VMware', 'Inventario global VMware', 'Todas las VMs vigentes de los vCenter, con su estado de inventario y el motivo.'],
        'gcp-ssh'       => ['GCP', 'Linux GCP conectadas por SSH', 'Solo VMs de GCP en las que ya entró un usuario SSH por IAP: datos reales del sistema operativo.'],
        'gcp-global'    => ['GCP', 'Inventario global GCP', 'Todas las VMs vigentes de GCP (sin nodos GKE), con su estado de inventario y el motivo.'],
    ];

    private static function gb($mb): ?float { return $mb === null || $mb === '' ? null : round((int) $mb / 1024, 1); }
    private static function f($d): ?string { return $d ? substr((string) $d, 0, 16) : null; }
    private static function ips($json): string { return implode(' ', json_decode((string) $json, true) ?: []); }

    /** Último intento de recolección por VM de VMware: vm_id => [resultado, detalle, fecha, credencial] */
    private static function ultimosIntentos(int $cuenta): array
    {
        $r = [];
        foreach (DB::all('SELECT i.vm_id, i.resultado, i.detalle, i.fecha, c.nombre cred FROM intentos i LEFT JOIN credenciales c ON c.id = i.credencial_id
                          WHERE i.cuenta_id = ? AND i.vm_id IS NOT NULL ORDER BY i.id', [$cuenta]) as $i) $r[$i['vm_id']] = $i;
        return $r;
    }

    public static function generar(string $tipo, int $cuenta): Xlsx
    {
        $cta = DB::one('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta])['nombre'] ?? '';
        [$plat, $titulo, $desc] = self::TIPOS[$tipo];
        $x = new Xlsx("$titulo · $cta");
        $base = [['Cuenta', $cta], ['Reporte', $titulo], ['Qué incluye', $desc], ['Generado', date('Y-m-d H:i')]];
        return match ($tipo) {
            'vmware-ssh' => self::vmwareSsh($x, $cuenta, $base),
            'vmware-global' => self::vmwareGlobal($x, $cuenta, $base),
            'gcp-ssh' => self::gcpSsh($x, $cuenta, $base),
            'gcp-global' => self::gcpGlobal($x, $cuenta, $base),
        };
    }

    public static function nombreArchivo(string $tipo, int $cuenta): string
    {
        $cta = preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]) ?? '')));
        return 'shikata_' . trim($cta, '_') . '_' . str_replace('-', '_', $tipo) . '_' . date('Ymd_Hi') . '.xlsx';
    }

    private static function conteo(array $filas, int $col): array
    {
        $c = array_count_values(array_map(fn($f) => (string) ($f[$col] ?: 'Sin dato'), $filas)); arsort($c);
        return array_map(fn($k, $n) => [$k, $n], array_keys($c), $c);
    }

    // ---------------------------------------------------------------- VMware

    private const SSH_ENC = ['Servidor', 'FQDN', 'Sitio', 'Entorno', 'Aplicativo', 'Responsable', 'Sistema operativo', 'Kernel', 'Arquitectura', 'vCPU', 'Memoria RAM (GB)', 'Memoria Swap (GB)',
        'IP de acceso', 'IPs del SO', 'Último reinicio', 'Último parche', 'Python', 'SELinux', 'Zona horaria', 'UUID'];

    private static function datosSo(array $s): array
    {
        return [$s['hostname'], $s['fqdn'], $s['sitio_ef'] ?? $s['sitio'], $s['entorno'], $s['aplicativo'], $s['responsable'], $s['so'], $s['kernel'], $s['arquitectura'], $s['cpu'],
            self::gb($s['ram_mb']), self::gb($s['swap_mb']), $s['ip_acceso'], self::ips($s['ips']), self::f($s['ultimo_reinicio']), self::f($s['ultimo_parche']),
            $s['python'], $s['selinux'], $s['zona_horaria'], $s['uuid']];
    }

    private const TIPOS_SSH = ['vCPU' => 'num', 'Memoria RAM (GB)' => 'num1', 'Memoria Swap (GB)' => 'num1', 'IP de acceso' => 'texto', 'IPs del SO' => 'texto', 'UUID' => 'texto',
        'BIOS UUID' => 'texto', 'IP primaria' => 'texto', 'IPs (VMware)' => 'texto', 'Python' => 'texto', 'Servidor' => 'texto'];

    private static function vmwareSsh(Xlsx $x, int $cuenta, array $base): Xlsx
    {
        $rows = DB::all("SELECT s.*, v.nombre vm, v.power, v.datacenter, v.cluster, v.host_esx, v.os_vmware, v.bios_uuid, c.nombre vcenter, cr.nombre cred
            FROM servidores s JOIN vm_vmware v ON v.id = s.vm_id JOIN vcenters c ON c.id = v.vcenter_id LEFT JOIN credenciales cr ON cr.id = s.credencial_id
            WHERE s.cuenta_id = ? AND s.ultima_recoleccion IS NOT NULL AND v.desaparecida_en IS NULL ORDER BY s.hostname COLLATE NOCASE", [$cuenta]);
        $filas = [];
        foreach ($rows as $s) {
            $s['sitio_ef'] = Plataforma::sitio($s['datacenter'], $s['sitio'], 'VMware');
            $filas[] = [...self::datosSo($s), $s['vm'], $s['power'] === 'poweredOn' ? 'Encendida' : 'Apagada', $s['vcenter'], $s['datacenter'], $s['cluster'], $s['host_esx'],
                $s['os_vmware'], $s['bios_uuid'], $s['cred'], self::f($s['ultima_recoleccion'])];
        }
        $enc = [...self::SSH_ENC, 'VM (VMware)', 'Power', 'vCenter', 'Datacenter', 'Cluster', 'Host ESXi', 'SO según VMware', 'BIOS UUID', 'Credencial que entró', 'Última recolección'];
        $x->resumen('Resumen', [...$base, ['Servidores', count($filas)]], ['Sitio', 'Servidores'], self::conteo($filas, 2));
        $x->hoja('Por sistema operativo', ['Sistema operativo', 'Servidores'], self::conteo($filas, 6), ['Servidores' => 'num']);
        return $x->hoja('Servidores', $enc, $filas, self::TIPOS_SSH);
    }

    private static function vmwareGlobal(Xlsx $x, int $cuenta, array $base): Xlsx
    {
        $vms = DB::all("SELECT v.*, c.nombre vcenter FROM vm_vmware v JOIN vcenters c ON c.id = v.vcenter_id WHERE v.cuenta_id = ? AND v.desaparecida_en IS NULL ORDER BY v.nombre COLLATE NOCASE", [$cuenta]);
        $srv = []; foreach (DB::all('SELECT * FROM servidores WHERE cuenta_id = ? AND vm_id IS NOT NULL', [$cuenta]) as $s) $srv[$s['vm_id']] = $s;
        $int = self::ultimosIntentos($cuenta); $filas = [];
        foreach ($vms as $v) {
            $s = $srv[$v['id']] ?? null; $i = $int[$v['id']] ?? null; $det = ''; $fi = null;
            $linux = preg_match(Recoleccion::LINUX, $v['os_vmware'] . ' ' . $v['os_config']);
            if ($v['es_template']) $est = 'Template de VMware';
            elseif ($v['marca']) { $est = (Marcas::CLASES[$v['marca']][0] ?? $v['marca']) . ' (clasificada)'; $det = trim(($v['marca_tipo'] ?? '') . ($v['marca_nota'] ? ' · ' . $v['marca_nota'] : '')); $fi = $v['marca_en']; }
            elseif ($s && $s['ultima_recoleccion']) { $est = 'Conectada por SSH'; $fi = $s['ultima_recoleccion']; }
            elseif ($v['power'] !== 'poweredOn') $est = 'Apagada';
            elseif (!$linux) $est = 'No Linux (fuera de alcance)';
            elseif (!json_decode((string) $v['ips'], true)) $est = 'Sin IP en VMware Tools';
            elseif ($i) { $est = ['auth' => 'Credencial rechazada', 'red' => 'Sin conexión de red'][$i['resultado']] ?? 'Error al recolectar'; $det = ($i['cred'] ? "«{$i['cred']}»: " : '') . $i['detalle']; $fi = $i['fecha']; }
            else $est = 'Sin intentar';
            $filas[] = [$v['nombre'], $est, mb_substr((string) $det, 0, 500), self::f($fi), $v['power'] === 'poweredOn' ? 'Encendida' : 'Apagada', $v['vcenter'], $v['datacenter'], $v['cluster'], $v['host_esx'],
                $v['dns_name'], $v['ip_primaria'], self::ips($v['ips']), $v['os_vmware'], $v['cpu'], self::gb($v['ram_mb']), $v['bios_uuid'],
                $s['hostname'] ?? null, $s['so'] ?? null, $s['kernel'] ?? null, self::f($s['ultimo_parche'] ?? null), $s['entorno'] ?? null, $s['aplicativo'] ?? null];
        }
        $enc = ['VM', 'Estado de inventario', 'Detalle', 'Fecha', 'Power', 'vCenter', 'Datacenter', 'Cluster', 'Host ESXi', 'DNS Name', 'IP primaria', 'IPs (VMware)', 'SO según VMware', 'vCPU', 'Memoria RAM (GB)', 'BIOS UUID',
            'Servidor (SO)', 'Sistema operativo (SO)', 'Kernel', 'Último parche', 'Entorno', 'Aplicativo'];
        $x->resumen('Resumen', [...$base, ['VMs vigentes', count($filas)], ['Conectadas por SSH', count(array_filter($filas, fn($f) => $f[1] === 'Conectada por SSH'))]],
            ['Estado de inventario', 'VMs'], self::conteo($filas, 1));
        return $x->hoja('VMs', $enc, $filas, self::TIPOS_SSH);
    }

    // ---------------------------------------------------------------- GCP

    /** VMs de GCP vigentes, sin nodos GKE, una por instancia (si dos conexiones se traslapan gana la vista más reciente) */
    private static function vmsGcp(int $cuenta): array
    {
        $uno = [];
        foreach (DB::all('SELECT g.*, c.nombre conexion, s.hostname s_hostname, s.fqdn s_fqdn, s.so s_so, s.kernel s_kernel, s.ram_mb s_ram, s.swap_mb s_swap, s.uuid s_uuid, s.cpu s_cpu,
                    s.ultimo_parche s_parche, s.ultimo_reinicio s_reinicio, s.ultima_recoleccion s_recoleccion, s.ip_acceso s_ip, s.entorno s_entorno, s.aplicativo s_aplicativo, s.responsable s_responsable,
                    s.python s_python, s.selinux s_selinux, s.zona_horaria s_tz, s.arquitectura s_arq, cr.nombre s_cred
                    FROM vm_gcp g JOIN gcp_conexiones c ON c.id = g.conexion_id LEFT JOIN servidores s ON s.id = g.servidor_id LEFT JOIN credenciales cr ON cr.id = s.credencial_id
                    WHERE g.cuenta_id = ? AND g.desaparecida_en IS NULL AND g.gke = 0 ORDER BY g.proyecto, g.nombre', [$cuenta]) as $v)
            if (!isset($uno[$v['instance_id']]) || $v['visto_en'] > $uno[$v['instance_id']]['visto_en']) $uno[$v['instance_id']] = $v;
        return array_values($uno);
    }

    private static function aliasGcp(array $v): array
    {
        $n = Gcp::interfaces($v['nics'], $v['ip_primaria']);
        return [$n[0]['ip'] ?? $v['ip_primaria'], $n[1]['ip'] ?? null, implode(' ', array_merge(...array_map(fn($x) => $x['alias'], $n ?: [['alias' => []]]))), Gcp::ipsTexto($v['nics'], $v['ip_primaria'])];
    }

    private static function gcpSsh(Xlsx $x, int $cuenta, array $base): Xlsx
    {
        $filas = [];
        foreach (self::vmsGcp($cuenta) as $v) {
            if (!$v['s_recoleccion'] || $v['familia'] !== 'linux') continue;
            [$ip0, $ip1, $alias, $todas] = self::aliasGcp($v);
            $fqdn = $v['s_fqdn'] && str_contains($v['s_fqdn'], '.') ? $v['s_fqdn'] : ($v['hostname'] ?: $v['s_fqdn']);
            $filas[] = [explode('.', (string) $v['s_hostname'])[0], $v['estado'] === 'RUNNING' ? 'Running' : ucfirst(strtolower($v['estado'])), self::f($v['s_parche']), $v['proyecto'], $v['nombre'], $fqdn,
                $v['s_so'], $v['s_entorno'] ?: (Gcp::ENTORNO[$v['ambiente']] ?? $v['ambiente']), $ip0, $v['s_kernel'], self::gb($v['s_ram']), self::gb($v['s_swap']), $v['s_uuid'],
                $ip1, $alias, $todas, $v['ambiente'], $v['zona'], $v['tipo_maquina'], $v['s_cpu'], $v['s_arq'], self::f($v['s_reinicio']), $v['s_python'], $v['s_selinux'], $v['s_tz'],
                $v['s_aplicativo'], $v['s_responsable'], $v['s_cred'], self::f($v['s_recoleccion'])];
        }
        $enc = ['Servidor', 'Estado GCP', 'Último parche', 'Nombre de proyecto', 'Nombre de maquina', 'Nombre de maquina interna', 'Sistema operativo', 'Entorno', 'IP interna', 'Version De Kernel',
            'Memoria RAM (GB)', 'Memoria Swap (GB)', 'uuid', 'IP interna.1', 'IPs alias', 'IPs (interfaces y alias)', 'Ambiente', 'Zona', 'Tipo de máquina', 'vCPU', 'Arquitectura', 'Último reinicio',
            'Python', 'SELinux', 'Zona horaria', 'Aplicativo', 'Responsable', 'Credencial que entró', 'Última recolección'];
        $x->resumen('Resumen', [...$base, ['Servidores', count($filas)]], ['Ambiente', 'Servidores'], self::conteo($filas, 16));
        $x->hoja('Por sistema operativo', ['Sistema operativo', 'Servidores'], self::conteo($filas, 6), ['Servidores' => 'num']);
        return $x->hoja('Servidores', $enc, $filas, ['Memoria RAM (GB)' => 'num1', 'Memoria Swap (GB)' => 'num1', 'vCPU' => 'num', 'IP interna' => 'texto', 'IP interna.1' => 'texto',
            'IPs alias' => 'texto', 'IPs (interfaces y alias)' => 'texto', 'uuid' => 'texto', 'Python' => 'texto', 'Servidor' => 'texto']);
    }

    private static function gcpGlobal(Xlsx $x, int $cuenta, array $base): Xlsx
    {
        $todas = self::vmsGcp($cuenta);
        $con = DB::all('SELECT * FROM gcp_conexiones WHERE cuenta_id = ?', [$cuenta]);
        $amb = []; foreach ($con as $c) $amb[$c['id']] = Gcp::ambientesEscaneo($c);
        $credCon = array_column($con, 'credencial_id', 'id');
        $filas = [];
        foreach ($todas as $v) {
            $det = ''; $fi = $v['escaneo_en'];
            if ($v['marca']) { $est = (MarcasGcp::CLASES[$v['marca']][0] ?? $v['marca']) . ' (clasificada)'; $det = trim(($v['marca_tipo'] ?? '') . ($v['marca_nota'] ? ' · ' . $v['marca_nota'] : '')); $fi = $v['marca_en']; }
            elseif ($v['s_recoleccion']) { $est = 'Conectada por SSH'; $fi = $v['s_recoleccion']; }
            elseif ($v['familia'] !== 'linux') { $est = $v['familia'] === 'windows' ? 'Windows (fuera de alcance)' : 'Otro SO: COS, imagen propia… (fuera de alcance)'; $fi = null; }
            elseif ($v['estado'] !== 'RUNNING') { $est = 'Apagada'; $fi = null; }
            elseif ($v['escaneo_res']) { $est = ['auth' => 'Credencial rechazada', 'red' => 'Sin conexión IAP'][$v['escaneo_res']] ?? 'Error al escanear'; $det = $v['escaneo_detalle']; }
            elseif (empty($credCon[$v['conexion_id']])) { $est = 'Sin escanear (la conexión no tiene credencial SSH)'; $fi = null; }
            elseif (!in_array($v['ambiente'], $amb[$v['conexion_id']] ?? [], true)) { $est = 'Sin escanear (ambiente no habilitado)'; $fi = null; }
            else { $est = 'Sin escanear todavía'; $fi = null; }
            [$ip0, $ip1, $alias, $ips] = self::aliasGcp($v);
            $so = $v['s_so'] ?: ($v['os_largo'] ?: Gcp::soLegible($v['so']));
            [$vcpu, $ram] = $v['s_cpu'] ? [$v['s_cpu'], $v['s_ram']] : [$v['cpu'], $v['ram_mb']];
            $filas[] = [$v['nombre'], $est, mb_substr((string) $det, 0, 500), self::f($fi), $v['proyecto'], $v['ambiente'], $v['zona'], $v['estado'] === 'RUNNING' ? 'Running' : ucfirst(strtolower($v['estado'])),
                $v['familia'] === 'linux' ? 'Linux' : ucfirst((string) $v['familia']), $so, $v['s_kernel'] ?: $v['kernel'], $v['tipo_maquina'], $vcpu, self::gb($ram),
                $v['s_hostname'] ?: ($v['hostname_os'] ?: $v['hostname']), $ip0, $ip1, $alias, $ips, $v['ip_publica'], self::f($v['s_parche']), $v['s_uuid'],
                implode('; ', array_map(fn($k, $x) => $x !== '' ? "$k=$x" : $k, array_keys($l = array_filter(json_decode((string) $v['labels'], true) ?: [], fn($k) => !str_starts_with($k, 'goog-'), ARRAY_FILTER_USE_KEY)), $l)),
                self::f($v['creada_en']), self::f($v['visto_en']), $v['conexion'], (string) $v['instance_id']];
        }
        $enc = ['Instancia', 'Estado de inventario', 'Detalle', 'Fecha', 'Proyecto', 'Ambiente', 'Zona', 'Estado GCP', 'Familia', 'Sistema operativo', 'Kernel', 'Tipo de máquina', 'vCPU', 'Memoria RAM (GB)',
            'Hostname', 'IP interna', 'IP interna.1', 'IPs alias', 'IPs (interfaces y alias)', 'IP pública', 'Último parche', 'uuid', 'Etiquetas', 'Creada', 'Visto en GCP', 'Conexión', 'Instance ID'];
        $nGke = (int) DB::val('SELECT COUNT(DISTINCT instance_id) FROM vm_gcp WHERE cuenta_id = ? AND gke = 1 AND desaparecida_en IS NULL', [$cuenta]);
        $x->resumen('Resumen', [...$base, ['VMs vigentes (sin GKE)', count($filas)], ['Conectadas por SSH', count(array_filter($filas, fn($f) => $f[1] === 'Conectada por SSH'))],
            ['Nodos GKE (no incluidos)', $nGke]], ['Estado de inventario', 'VMs'], self::conteo($filas, 1));
        $x->hoja('Por ambiente', ['Ambiente', 'VMs'], self::conteo($filas, 5), ['VMs' => 'num']);
        return $x->hoja('VMs', $enc, $filas, ['vCPU' => 'num', 'Memoria RAM (GB)' => 'num1', 'IP interna' => 'texto', 'IP interna.1' => 'texto', 'IPs alias' => 'texto',
            'IPs (interfaces y alias)' => 'texto', 'IP pública' => 'texto', 'uuid' => 'texto', 'Instance ID' => 'texto']);
    }
}
