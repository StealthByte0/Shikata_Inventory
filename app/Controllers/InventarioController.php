<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Gcp, Marcas, Plataforma, Recoleccion, Trabajos};

class InventarioController extends Controller
{
    /** Columnas de la lista: VMware (lo que dice el vCenter) + SO (lo que dice el servidor) */
    private const SQL = "SELECT s.*, (SELECT group_concat(COALESCE(k.nombre, k.tipo), ', ') FROM cluster_nodos n JOIN clusters k ON k.id = n.cluster_id WHERE n.servidor_id = s.id) cluster_ha,
        (SELECT COALESCE(e.nombre, e.ip) FROM equipos_ip e WHERE e.servidor_id = s.id LIMIT 1) equipo_ip,
        v.nombre vm, v.power, v.dns_name, v.ip_primaria, v.datacenter, v.cluster, v.os_vmware, v.bios_uuid, v.desaparecida_en, v.marca
        FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id WHERE s.cuenta_id = ?";

    public function tablero(): void
    {
        $cta = Cuenta::actual();
        if (!$cta) { $this->render('tablero', ['titulo' => 'Tablero', 'cta' => null]); return; }
        $id = (int) $cta['id'];
        $k = fn($sql, $p = []) => (int) DB::val($sql, [$id, ...$p]);
        $linux = Recoleccion::candidatas($id);
        $ids = array_column($linux, 'id');
        $conSrv = $ids ? array_column(DB::all('SELECT DISTINCT vm_id FROM servidores WHERE cuenta_id = ? AND vm_id IS NOT NULL', [$id]), 'vm_id') : [];
        $this->render('tablero', ['titulo' => 'Tablero', 'cta' => $cta,
            'vms' => $k('SELECT COUNT(*) FROM vm_vmware WHERE cuenta_id = ? AND desaparecida_en IS NULL'),
            'encendidas' => $k("SELECT COUNT(*) FROM vm_vmware WHERE cuenta_id = ? AND desaparecida_en IS NULL AND power = 'poweredOn'"),
            'linux' => count($linux), 'pendientes' => count(array_diff($ids, $conSrv)),
            'servidores' => $k("SELECT COUNT(*) FROM servidores WHERE cuenta_id = ? AND estado = 'activo'"),
            'sinVm' => $k('SELECT COUNT(*) FROM servidores WHERE cuenta_id = ? AND vm_id IS NULL'),
            'vcenters' => DB::all('SELECT * FROM vcenters WHERE cuenta_id = ? ORDER BY nombre', [$id]),
            'creds' => $k('SELECT COUNT(*) FROM credenciales WHERE cuenta_id = ? AND activo = 1'),
            'so' => DB::all("SELECT COALESCE(NULLIF(so,''),'?') so, COUNT(*) n FROM servidores WHERE cuenta_id = ? GROUP BY 1 ORDER BY n DESC LIMIT 8", [$id]),
            'osvm' => DB::all("SELECT COALESCE(os_vmware,'?') so, COUNT(*) n FROM vm_vmware WHERE cuenta_id = ? AND desaparecida_en IS NULL GROUP BY 1 ORDER BY n DESC LIMIT 8", [$id]),
            'corridas' => DB::all('SELECT * FROM corridas WHERE cuenta_id = ? ORDER BY id DESC LIMIT 5', [$id]),
            'ultCambios' => DB::all('SELECT tipo, COUNT(*) n FROM cambios_vmware WHERE corrida_id = (SELECT MAX(corrida_id) FROM cambios_vmware WHERE cuenta_id = ?) GROUP BY tipo ORDER BY n DESC', [$id]),
            'ultBarrido' => DB::val("SELECT MAX(ultimo_barrido) FROM vcenters WHERE cuenta_id = ?", [$id]),
            'ansible' => Recoleccion::disponible(), 'graf' => \App\Services\Tablero::datos($id)]);
    }

    public function servidores(): void
    {
        $id = Cuenta::id();
        $q = trim((string) $this->input('q', ''));
        $sql = self::SQL; $p = [$id];
        if ($q !== '') {
            $sql .= " AND (s.hostname LIKE ? OR s.fqdn LIKE ? OR s.ips LIKE ? OR s.uuid LIKE ? OR s.aplicativo LIKE ? OR v.nombre LIKE ? OR v.ips LIKE ? OR s.so LIKE ? OR s.responsable LIKE ?)";
            array_push($p, ...array_fill(0, 9, "%$q%"));
        }
        $filas = DB::all("$sql ORDER BY COALESCE(v.nombre, s.hostname)", $p);
        // Los clasificados como appliance/template salen de la lista: viven en sus pestañas
        $filas = array_values(array_filter($filas, fn($f) => empty($f['marca'])));
        // Plataforma (VMware / Físico / GCP…) y sitio efectivo; filtros por ambos con su conteo
        // Datos de GCP de los servidores escaneados por IAP (la instancia vigente gana a una que ya no existe)
        $gcp = [];
        foreach (DB::all('SELECT g.*, c.nombre conexion FROM vm_gcp g JOIN gcp_conexiones c ON c.id = g.conexion_id WHERE g.cuenta_id = ? AND g.servidor_id IS NOT NULL
                          ORDER BY g.desaparecida_en IS NULL, g.visto_en', [$id]) as $g) $gcp[(int) $g['servidor_id']] = $g;
        foreach ($filas as &$f) {
            $f['gcp'] = $gcp[(int) $f['id']] ?? null;
            $f['plataforma'] = $f['gcp'] ? 'GCP' : Plataforma::de($f['vm_id'] ? (int) $f['vm_id'] : null, $f['fabricante'], $f['modelo']);
            $f['sitio_ef'] = Plataforma::sitio($f['datacenter'], $f['sitio'], $f['plataforma']);
        }
        unset($f);
        // Apagadas (según VMware o GCP) se esconden por defecto; los físicos nunca. «Apagada desde» = último cambio a apagada/suspendida
        $desdeV = array_column(DB::all("SELECT vm_id, MAX(fecha) f FROM cambios_vmware WHERE cuenta_id = ? AND tipo IN ('apagada','suspendida') GROUP BY vm_id", [$id]), 'f', 'vm_id');
        $desdeG = array_column(DB::all("SELECT vm_id, MAX(fecha) f FROM cambios_gcp WHERE cuenta_id = ? AND tipo IN ('apagada','suspendida') GROUP BY vm_id", [$id]), 'f', 'vm_id');
        foreach ($filas as &$f) {
            if ($f['gcp']) { $f['apagada'] = !$f['gcp']['desaparecida_en'] && in_array($f['gcp']['estado'], ['TERMINATED', 'STOPPED', 'SUSPENDED'], true); $f['apagada_desde'] = $desdeG[$f['gcp']['id']] ?? null; }
            else { $f['apagada'] = $f['vm_id'] && $f['vm'] && !$f['desaparecida_en'] && $f['power'] !== 'poweredOn'; $f['apagada_desde'] = $desdeV[$f['vm_id']] ?? null; }
        }
        unset($f);
        $fEst = $this->input('estado') === 'apagadas' ? 'apagadas' : '';
        $todas = $filas;
        $filas = array_values(array_filter($filas, fn($f) => $fEst === 'apagadas' ? $f['apagada'] : !$f['apagada']));
        $fSitio = (string) $this->input('sitio', ''); $fPlat = (string) $this->input('plataforma', '');
        $enFiltro = fn($f) => ($fSitio === '' || ($f['sitio_ef'] ?? 'Sin sitio') === $fSitio) && ($fPlat === '' || $f['plataforma'] === $fPlat);
        $porEstado = ['encendidas' => count(array_filter($todas, fn($f) => !$f['apagada'] && $enFiltro($f))), 'apagadas' => count(array_filter($todas, fn($f) => $f['apagada'] && $enFiltro($f)))];
        $porSitio = array_count_values(array_map(fn($f) => $f['sitio_ef'] ?? 'Sin sitio', array_filter($filas, fn($f) => $fPlat === '' || $f['plataforma'] === $fPlat)));
        $porPlat = array_count_values(array_column(array_filter($filas, fn($f) => $fSitio === '' || ($f['sitio_ef'] ?? 'Sin sitio') === $fSitio), 'plataforma'));
        ksort($porSitio);
        $filas = array_values(array_filter($filas, fn($f) => ($fSitio === '' || ($f['sitio_ef'] ?? 'Sin sitio') === $fSitio) && ($fPlat === '' || $f['plataforma'] === $fPlat)));
        if ($this->input('exportar') && $this->input('exportar') !== 'clusters' && $fPlat === 'GCP') {
            $gb = fn($mb) => $mb ? round($mb / 1024, 1) . ' GB' : '';
            $this->csv('shikata_servidores_gcp_' . date('Ymd_His') . '.csv', ['Servidor', 'Estado GCP', 'Último parche', 'Nombre de proyecto', 'Nombre de maquina', 'Nombre de maquina interna',
                'Sistema operativo', 'Entorno', 'IPs (interfaces y alias)', 'Version De Kernel', 'Memoria RAM', 'Memoria Swap', 'uuid', 'Zona', 'Tipo de máquina', 'Último escaneo'],
                array_map(fn($s) => [$s['hostname'], $s['gcp']['estado'] ?? '', substr((string) $s['ultimo_parche'], 0, 10), $s['gcp']['proyecto'] ?? '', $s['gcp']['nombre'] ?? '', $s['fqdn'],
                    $s['so'], $s['entorno'] ?: ($s['gcp']['ambiente'] ?? ''), $s['gcp'] ? Gcp::ipsTexto($s['gcp']['nics'], $s['gcp']['ip_primaria']) : $s['ip_acceso'], $s['kernel'],
                    $gb($s['ram_mb']), $s['swap_mb'] !== null ? $gb((int) $s['swap_mb']) ?: '0 GB' : '', $s['uuid'], $s['gcp']['zona'] ?? '', $s['gcp']['tipo_maquina'] ?? '', $s['ultima_recoleccion']], $filas));
        }
        if ($this->input('exportar') && $this->input('exportar') !== 'clusters') {
            $this->csv('shikata_servidores_' . date('Ymd_His') . '.csv',
                ['UUID', 'Plataforma', 'Sitio', 'Fabricante', 'Modelo', 'Serie', 'Cluster HA', 'Servidor (VMware)', 'Power', 'DNS Name', 'Primary IP', 'Datacenter', 'Cluster', 'OS según VMware', 'Hostname', 'FQDN', 'IPs SO', 'SO', 'Kernel', 'CPU', 'RAM MB', 'Swap MB',
                 'Último reinicio', 'Último parche', 'Python', 'SELinux', 'Zona horaria', 'Entorno', 'Aplicativo', 'Responsable', 'Estado', 'Última recolección', 'Notas'],
                array_map(fn($s) => [$s['uuid'], $s['plataforma'], $s['sitio_ef'], $s['fabricante'], $s['modelo'], $s['serie'], $s['cluster_ha'], $s['vm'], $s['power'], $s['dns_name'], $s['ip_primaria'], $s['datacenter'], $s['cluster'], $s['os_vmware'], $s['hostname'], $s['fqdn'],
                    implode(' ', json_decode((string) $s['ips'], true) ?: []), $s['so'], $s['kernel'], $s['cpu'], $s['ram_mb'], $s['swap_mb'], $s['ultimo_reinicio'], $s['ultimo_parche'],
                    $s['python'], $s['selinux'], $s['zona_horaria'], $s['entorno'], $s['aplicativo'], $s['responsable'], $s['estado'], $s['ultima_recoleccion'], $s['notas']], $filas));
        }
        $clusters = DB::all("SELECT * FROM clusters WHERE cuenta_id = ? ORDER BY nombre COLLATE NOCASE, estado = 'aislado', tipo", [$id]);
        $nodos = [];
        foreach (DB::all('SELECT n.*, s.hostname, s.ip_acceso, s.so, v.power, v.datacenter sitio, v.nombre vm FROM cluster_nodos n JOIN clusters k ON k.id = n.cluster_id
                LEFT JOIN servidores s ON s.id = n.servidor_id LEFT JOIN vm_vmware v ON v.id = s.vm_id WHERE k.cuenta_id = ? ORDER BY n.nodo', [$id]) as $n) $nodos[$n['cluster_id']][] = $n;
        if ($this->input('exportar') === 'clusters') {
            $tipos = \App\Services\Clusters::TIPOS; $filasCsv = [];
            foreach ($clusters as $c) {
                $vips = implode(' ', array_map(fn($v) => $v['ip'] . ' (' . $v['nombre'] . ')', json_decode((string) $c['vips'], true) ?: []));
                foreach ($nodos[$c['id']] ?? [] as $n)
                    $filasCsv[] = [$n['hostname'] ?: $n['nodo'], $n['vm'], $c['nombre'], $n['sitio'], $tipos[$c['tipo']][0] ?? $c['tipo'], $n['funcion'], $n['ip'], $n['estado_nodo'], $n['vips'], $vips, $n['servicios'],
                        $c['estado'], implode('; ', json_decode((string) $c['alertas'], true) ?: [])];
            }
            $this->csv('shikata_clusters_' . date('Ymd_His') . '.csv', ['Servidor', 'VM', 'Cluster', 'Sitio', 'Tipo de cluster', 'Función', 'IP del nodo', 'Estado en el cluster',
                'VIPs en este nodo', 'VIPs del cluster', 'Servicios', 'Estado del cluster', 'Alertas del cluster'], $filasCsv);
        }
        $this->render('servidores/index', ['titulo' => 'Servidores', 'filas' => $filas, 'q' => $q, 'fSitio' => $fSitio, 'fPlat' => $fPlat, 'fEst' => $fEst, 'porEstado' => $porEstado, 'porSitio' => $porSitio, 'porPlat' => $porPlat, 'clusters' => $clusters, 'nodos' => $nodos,
            'vista' => in_array($this->input('vista'), ['clusters', 'appliances', 'templates'], true) ? $this->input('vista') : 'servidores',
            'marcadas' => array_map(fn($c) => Marcas::listar($id, $c), array_combine(array_keys(Marcas::CLASES), array_keys(Marcas::CLASES))),
            'sinDatoCluster' => (int) DB::val('SELECT COUNT(*) FROM servidores WHERE cuenta_id = ? AND cluster_info IS NULL AND ultima_recoleccion IS NOT NULL', [$id])]);
    }

    /** Sugerencias para el centro de comando (Ctrl+K): hasta 8 servidores de la cuenta actual. Solo lectura. */
    public function sugerir(): void
    {
        $q = trim((string) $this->input('q', ''));
        if (mb_strlen($q) < 2) $this->json([]);
        $l = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $filas = DB::all("SELECT id, hostname, ip_acceso, sitio, ambiente, aplicativo, so, estado FROM servidores
            WHERE cuenta_id = ?1 AND (hostname LIKE ?2 ESCAPE '\\' OR ip_acceso LIKE ?2 ESCAPE '\\' OR ips LIKE ?2 ESCAPE '\\' OR fqdn LIKE ?2 ESCAPE '\\' OR aplicativo LIKE ?2 ESCAPE '\\' OR uuid LIKE ?2 ESCAPE '\\')
            ORDER BY (estado = 'activo') DESC, (hostname LIKE ?3) DESC, hostname LIMIT 8", [Cuenta::id(), $l, $q . '%']);
        $this->json(array_map(fn($f) => ['id' => (int) $f['id'], 'h' => $f['hostname'], 'ip' => $f['ip_acceso'], 'si' => $f['sitio'], 'am' => $f['ambiente'],
            'ap' => $f['aplicativo'], 'so' => $f['so'], 'ac' => $f['estado'] === 'activo'], $filas));
    }

    public function ver(): void
    {
        $id = Cuenta::id();
        $s = DB::one(self::SQL . ' AND s.id = ?', [$id, $this->id()]);
        if (!$s) { flash('No existe en esta cuenta.', 'error'); $this->redirect('/servidores'); }
        $vm = $s['vm_id'] ? DB::one('SELECT v.*, c.nombre vcenter FROM vm_vmware v JOIN vcenters c ON c.id = v.vcenter_id WHERE v.id = ?', [$s['vm_id']]) : null;
        $this->render('servidores/ver', ['titulo' => $s['hostname'] ?: $s['vm'] ?: $s['uuid'], 's' => $s, 'vm' => $vm,
            'historial' => $s['vm_id'] ? DB::all('SELECT * FROM cambios_vmware WHERE vm_id = ? ORDER BY fecha DESC LIMIT 50', [$s['vm_id']]) : [],
            'cred' => $s['credencial_id'] ? DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ?', [$s['credencial_id']]) : null,
            'intentos' => $s['vm_id'] ? DB::all('SELECT i.*, c.nombre cred FROM intentos i LEFT JOIN credenciales c ON c.id = i.credencial_id WHERE i.vm_id = ? ORDER BY i.id DESC LIMIT 20', [$s['vm_id']]) : []]);
    }

    public function editar(): void
    {
        $id = Cuenta::id();
        $s = DB::one(self::SQL . ' AND s.id = ?', [$id, $this->id()]);
        if (!$s) $this->redirect('/servidores');
        $this->render('servidores/editar', ['titulo' => 'Editar ' . ($s['hostname'] ?: $s['vm']), 's' => $s, 'manual' => json_decode((string) $s['manual'], true) ?: []]);
    }

    /** Campos editables. Los del SO que se editan quedan "fijados" y la recolección ya no los pisa. */
    public const EDITABLES = ['hostname' => 'Hostname', 'fqdn' => 'FQDN', 'so' => 'Sistema operativo', 'so_version' => 'Versión', 'kernel' => 'Kernel',
        'cpu' => 'CPU', 'ram_mb' => 'RAM (MB)', 'swap_mb' => 'Swap (MB)', 'python' => 'Python', 'selinux' => 'SELinux', 'zona_horaria' => 'Zona horaria',
        'fabricante' => 'Fabricante', 'modelo' => 'Modelo', 'serie' => 'Serie',
        'entorno' => 'Entorno', 'sitio' => 'Sitio', 'aplicativo' => 'Aplicativo', 'responsable' => 'Responsable', 'estado' => 'Estado', 'notas' => 'Notas'];
    private const PROPIOS = ['entorno', 'sitio', 'aplicativo', 'responsable', 'estado', 'notas'];

    public function guardar(): void
    {
        $id = Cuenta::id();
        $s = DB::one('SELECT * FROM servidores WHERE id = ? AND cuenta_id = ?', [$this->id(), $id]);
        if (!$s) $this->redirect('/servidores');
        $manual = json_decode((string) $s['manual'], true) ?: [];
        $d = []; $cambios = [];
        foreach (self::EDITABLES as $k => $_) {
            if (!array_key_exists($k, $_POST)) continue;
            $v = trim((string) $_POST[$k]); $v = $v === '' ? null : mb_substr($v, 0, $k === 'notas' ? 4000 : 200);
            if (in_array($k, ['cpu', 'ram_mb', 'swap_mb'], true) && $v !== null) $v = (int) $v;
            if ((string) $v !== (string) $s[$k]) { $d[$k] = $v; $cambios[] = $k; if (!in_array($k, self::PROPIOS, true)) $manual[] = $k; }
        }
        foreach ((array) ($_POST['liberar'] ?? []) as $k) $manual = array_diff($manual, [$k]);
        $d['manual'] = json_encode(array_values(array_unique($manual)));
        $d['actualizado_en'] = date('Y-m-d H:i:s');
        DB::update('servidores', (int) $s['id'], $d);
        Auth::evento('editar_servidor', ($s['hostname'] ?: $s['uuid']) . ': ' . implode(', ', $cambios));
        flash($cambios ? 'Guardado (' . implode(', ', $cambios) . ').' : 'Sin cambios.');
        $this->redirect('/servidores/ver', ['id' => $s['id']]);
    }

    public function vmware(): void
    {
        $id = Cuenta::id();
        $q = trim((string) $this->input('q', '')); $f = (string) $this->input('f', '');
        $ultima = (int) DB::val('SELECT MAX(corrida_id) FROM cambios_vmware WHERE cuenta_id = ?', [$id]);
        $sql = "SELECT v.*, c.nombre vcenter, s.id srv_id, s.hostname srv_host,
                (SELECT group_concat(k.tipo || '|' || COALESCE(k.antes,'') || '|' || COALESCE(k.despues,''), char(10)) FROM cambios_vmware k WHERE k.vm_id = v.id AND k.corrida_id = $ultima) cambios
                FROM vm_vmware v JOIN vcenters c ON c.id = v.vcenter_id
                LEFT JOIN servidores s ON s.vm_id = v.id WHERE v.cuenta_id = ? AND " . ($f === 'desaparecidas' ? 'v.desaparecida_en IS NOT NULL' : 'v.desaparecida_en IS NULL');
        $p = [$id];
        if ($q !== '') { $sql .= ' AND (v.nombre LIKE ? OR v.dns_name LIKE ? OR v.ips LIKE ? OR v.os_vmware LIKE ? OR v.bios_uuid LIKE ?)'; array_push($p, ...array_fill(0, 5, "%$q%")); }
        if ($f === 'linux') $sql .= " AND (v.os_vmware LIKE '%Linux%' OR v.os_vmware LIKE '%Red Hat%' OR v.os_config LIKE '%Linux%')";
        if ($f === 'pendientes') $sql .= " AND s.id IS NULL AND v.power = 'poweredOn'";
        if ($f === 'apagadas') $sql .= " AND v.power <> 'poweredOn'";
        if ($f === 'cambios') $sql .= " AND EXISTS (SELECT 1 FROM cambios_vmware k WHERE k.vm_id = v.id AND k.corrida_id = $ultima)";
        $filas = DB::all("$sql ORDER BY v.nombre", $p);
        if ($this->input('exportar'))
            $this->csv('shikata_vmware_' . date('Ymd_His') . '.csv', ['Servidor', 'Power', 'VM', 'Powerstate', 'DNS Name', 'Primary IP Address', 'Todas las IPs', 'Datacenter', 'Cluster', 'OS according to VMware', 'BIOS UUID', 'vCenter', 'Cambios del último barrido'],
                array_map(fn($v) => [$v['srv_host'] ?? '', $v['power'] === 'poweredOn' ? 'On' : 'Off', $v['nombre'], $v['power'], $v['dns_name'], $v['ip_primaria'], implode(' ', json_decode((string) $v['ips'], true) ?: []), $v['datacenter'], $v['cluster'], $v['os_vmware'], $v['bios_uuid'], $v['vcenter'],
                    implode('; ', array_map(fn($l) => \App\Services\Barrido::TIPOS[strtok($l, '|')][0] ?? $l, array_filter(explode("\n", (string) $v['cambios']))))], $filas));
        $this->render('vmware/index', ['titulo' => 'VMs en VMware', 'filas' => $filas, 'q' => $q, 'f' => $f,
            'nCambios' => $ultima ? (int) DB::val('SELECT COUNT(DISTINCT vm_id) FROM cambios_vmware WHERE corrida_id = ?', [$ultima]) : 0,
            'nFuera' => (int) DB::val('SELECT COUNT(*) FROM vm_vmware WHERE cuenta_id = ? AND desaparecida_en IS NOT NULL', [$id])]);
    }

    /** Historial de cambios detectados por los barridos de VMware */
    public function cambios(): void
    {
        $id = Cuenta::id();
        $tipo = (string) $this->input('tipo', ''); $q = trim((string) $this->input('q', ''));
        $origen = in_array($this->input('origen'), ['vmware', 'gcp'], true) ? $this->input('origen') : '';
        // VMware y GCP en una sola lista; «último barrido» = la última corrida de cada origen
        $uV = (int) DB::val('SELECT MAX(corrida_id) FROM cambios_vmware WHERE cuenta_id = ?', [$id]);
        $uG = (int) DB::val('SELECT MAX(corrida_id) FROM cambios_gcp WHERE cuenta_id = ?', [$id]);
        $periodo = (string) $this->input('periodo', ($uV || $uG) ? 'ultimo' : '7');
        $base = "(SELECT 'vmware' origen, k.id, k.cuenta_id, k.corrida_id, k.vm_id, k.vm_nombre, NULL proyecto, k.tipo, k.antes, k.despues, k.fecha, k.usuario_vc, v.desaparecida_en, s.id srv_id, s.hostname, v.datacenter, vc.nombre vcenter
                    FROM cambios_vmware k LEFT JOIN vm_vmware v ON v.id = k.vm_id LEFT JOIN vcenters vc ON vc.id = k.vcenter_id LEFT JOIN servidores s ON s.vm_id = k.vm_id
                  UNION ALL
                  SELECT 'gcp', k.id, k.cuenta_id, k.corrida_id, k.vm_id, k.vm_nombre, k.proyecto, k.tipo, k.antes, k.despues, k.fecha, NULL, g.desaparecida_en, s.id, s.hostname, NULL, NULL
                    FROM cambios_gcp k LEFT JOIN vm_gcp g ON g.id = k.vm_id LEFT JOIN servidores s ON s.id = g.servidor_id) c";
        $w = 'c.cuenta_id = ?'; $p = [$id];
        if ($periodo === 'ultimo' && ($uV || $uG)) { $w .= " AND ((c.origen = 'vmware' AND c.corrida_id = ?) OR (c.origen = 'gcp' AND c.corrida_id = ?))"; array_push($p, $uV, $uG); }
        elseif (ctype_digit($periodo)) { $w .= " AND c.fecha >= datetime('now','localtime', ?)"; $p[] = "-$periodo days"; }
        $porOrigen = array_column(DB::all("SELECT c.origen, COUNT(*) n FROM $base WHERE $w GROUP BY c.origen", $p), 'n', 'origen');
        if ($origen !== '') { $w .= ' AND c.origen = ?'; $p[] = $origen; }
        $resumen = DB::all("SELECT c.tipo, COUNT(*) n FROM $base WHERE $w GROUP BY c.tipo ORDER BY n DESC", $p);
        if ($tipo !== '') { $w .= ' AND c.tipo = ?'; $p[] = $tipo; }
        if ($q !== '') { $w .= ' AND (c.vm_nombre LIKE ? OR c.antes LIKE ? OR c.despues LIKE ? OR c.proyecto LIKE ? OR c.usuario_vc LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
        $filas = DB::all("SELECT c.* FROM $base WHERE $w ORDER BY c.fecha DESC, c.tipo, c.vm_nombre LIMIT 3000", $p);
        if ($this->input('exportar'))
            $this->csv('shikata_cambios_' . date('Ymd_His') . '.csv', ['Fecha', 'Origen', 'Datacenter', 'VM', 'Proyecto GCP', 'Cambio', 'Antes', 'Después', 'Quién (vCenter)', 'Servidor'],
                array_map(fn($f) => [$f['fecha'], $f['origen'] === 'gcp' ? 'GCP' : 'VMware', $f['datacenter'] ?: $f['vcenter'], $f['vm_nombre'], $f['proyecto'], \App\Services\Barrido::TIPOS[$f['tipo']][0] ?? $f['tipo'], $f['antes'], $f['despues'], $f['usuario_vc'], $f['hostname']], $filas));
        $this->render('vmware/cambios', ['titulo' => 'Cambios en VMware y GCP', 'filas' => $filas, 'resumen' => $resumen, 'tipo' => $tipo, 'q' => $q, 'periodo' => $periodo,
            'origen' => $origen, 'porOrigen' => $porOrigen, 'avisos' => self::avisosVigilancia($id)]);
    }

    /** Lo que debilita la detección de cambios: vCenters con permisos de más, sin eventos, sin barrido programado, sin alertas */
    private static function avisosVigilancia(int $id): array
    {
        $a = [];
        foreach (DB::all('SELECT nombre, permisos_extra, permisos_en, eventos_error FROM vcenters WHERE cuenta_id = ? AND activo = 1', [$id]) as $v) {
            $x = json_decode((string) $v['permisos_extra'], true) ?: [];
            // (el texto va como HTML: todo lo que viene de la base se escapa)
            if ($x) $a[] = ['warning', 'person-exclamation', 'La cuenta con la que se barre «' . e($v['nombre']) . '» tiene ' . count($x) . ' privilegios que no son de solo lectura (p. ej. '
                . e(implode(', ', array_slice($x, 0, 3))) . '). Lo recomendable es una cuenta de servicio con el rol «Read-only» del vCenter.'];
            if ($v['eventos_error']) $a[] = ['warning', 'journal-x', 'No se pudieron leer los eventos de «' . e($v['nombre']) . '» (no se sabrá quién hizo cada cambio): ' . e($v['eventos_error'])];
        }
        if (!DB::val("SELECT 1 FROM programaciones WHERE cuenta_id = ? AND activo = 1 AND tipo IN ('barrido', 'completo') LIMIT 1", [$id]))
            $a[] = ['info', 'calendar-x', 'No hay un barrido programado: los cambios solo se detectan cuando alguien barre a mano. <a href="/programaciones">Programaciones</a> → «Barrido de cambios (VMware + GCP)».'];
        if (!DB::val('SELECT 1 FROM alertas_canales WHERE cuenta_id = ? AND activo = 1 LIMIT 1', [$id]))
            $a[] = ['info', 'bell-slash', 'Nadie recibe aviso de los cambios: solo se ven en esta página. ' . (\App\Core\Auth::puede('admin') ? '<a href="/admin/alertas">Configura una alerta</a> (Teams o correo).' : 'Un administrador puede configurar alertas.')];
        return $a;
    }

    /** Eventos del vCenter (quién hizo qué), leídos en cada barrido */
    public function eventos(): void
    {
        $id = Cuenta::id();
        $q = trim((string) $this->input('q', '')); $tipo = (string) $this->input('tipo', ''); $dias = (int) $this->input('dias', 7) ?: 7;
        $w = 'e.cuenta_id = ? AND e.fecha >= datetime(\'now\',\'localtime\', ?)'; $p = [$id, "-$dias days"];
        $resumen = DB::all("SELECT e.tipo, COUNT(*) n FROM eventos_vmware e WHERE $w GROUP BY e.tipo ORDER BY n DESC", $p);
        $usuarios = DB::all("SELECT COALESCE(e.usuario, '(vCenter)') u, COUNT(*) n FROM eventos_vmware e WHERE $w GROUP BY u ORDER BY n DESC LIMIT 12", $p);
        if ($tipo !== '') { $w .= ' AND e.tipo = ?'; $p[] = $tipo; }
        if ($q !== '') { $w .= ' AND (e.vm_nombre LIKE ? OR e.usuario LIKE ? OR e.mensaje LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
        $filas = DB::all("SELECT e.*, vc.nombre vcenter, s.id srv_id, s.hostname FROM eventos_vmware e LEFT JOIN vcenters vc ON vc.id = e.vcenter_id
                          LEFT JOIN servidores s ON s.vm_id = e.vm_id WHERE $w ORDER BY e.fecha DESC, e.id DESC LIMIT 3000", $p);
        if ($this->input('exportar'))
            $this->csv('shikata_eventos_vcenter_' . date('Ymd_His') . '.csv', ['Fecha', 'vCenter', 'VM', 'Evento', 'Usuario', 'Mensaje'],
                array_map(fn($f) => [$f['fecha'], $f['vcenter'], $f['vm_nombre'], \App\Services\Barrido::EVENTOS[$f['tipo']] ?? $f['tipo'], $f['usuario'], $f['mensaje']], $filas));
        $this->render('vmware/eventos', ['titulo' => 'Eventos del vCenter', 'filas' => $filas, 'resumen' => $resumen, 'usuarios' => $usuarios, 'q' => $q, 'tipo' => $tipo, 'dias' => $dias]);
    }

    public function ayuda(): void
    {
        $this->render('ayuda', ['titulo' => 'Manual de uso']);
    }

    public function sinAcceso(): void
    {
        $id = Cuenta::id();
        $vms = Recoleccion::candidatas($id);
        $con = array_flip(array_column(DB::all('SELECT vm_id FROM servidores WHERE cuenta_id = ? AND vm_id IS NOT NULL', [$id]), 'vm_id'));
        $filas = [];
        foreach ($vms as $v) {
            if (isset($con[$v['id']])) continue;
            $v['intentos'] = DB::all('SELECT i.ip, i.resultado, i.detalle, i.fecha, c.nombre cred FROM intentos i LEFT JOIN credenciales c ON c.id = i.credencial_id
                WHERE i.vm_id = ? AND i.corrida_id = (SELECT MAX(corrida_id) FROM intentos WHERE vm_id = ?) ORDER BY i.id', [$v['id'], $v['id']]);
            $filas[] = $v;
        }
        $this->render('vmware/sin_acceso', ['titulo' => 'Sin acceso', 'filas' => $filas,
            'marcadas' => Marcas::conteo($id),
            'creds' => DB::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id])]);
    }

    /** Clasifica VMs (appliance / template): salen de «Sin acceso» y ninguna recolección las vuelve a intentar */
    public function marcar(): void
    {
        $clase = (string) $this->input('clase');
        if (!Marcas::valida($clase)) { flash('Clasificación no válida.', 'error'); $this->redirect('/sin-acceso'); }
        $vms = (array) ($_POST['vms'] ?? []);
        if (!$vms) { flash('Marca al menos una VM.', 'error'); $this->redirect('/sin-acceso'); }
        $n = Marcas::marcar(Cuenta::id(), $clase, $vms, mb_substr(trim((string) $this->input('marca_tipo', '')), 0, 60), mb_substr(trim((string) $this->input('marca_nota', '')), 0, 300));
        $plural = Marcas::CLASES[$clase][1];
        if ($this->input('volver') === 'servidores') {
            flash(count($n) . " servidor(es) enviados a $plural: salen de la lista de Servidores y ya no se recolectan, miden ni escanean. Se regresan desde esta pestaña.");
            $this->redirect('/servidores', ['vista' => $clase . 's']);
        }
        flash(count($n) . " VM(s) enviadas a $plural. Ya no aparecen en «Sin acceso» y la recolección no las intentará.");
        $this->redirect('/sin-acceso');
    }

    /** Quita la clasificación: la VM regresa a «Sin acceso» y a la recolección */
    public function quitarMarca(): void
    {
        $r = Marcas::quitar(Cuenta::id(), $this->id());
        if (!$r) { flash('Esa VM no está clasificada en esta cuenta.', 'error'); $this->redirect('/servidores'); }
        [$nombre, $clase] = $r;
        $conSrv = DB::val('SELECT 1 FROM servidores WHERE vm_id = ? LIMIT 1', [$this->id()]);
        flash("$nombre ya no es " . strtolower(Marcas::CLASES[$clase][0]) . ': ' . ($conSrv ? 'regresa a la lista de Servidores' : 'vuelve a «Sin acceso»') . ' y la próxima recolección la intentará.');
        $this->redirect('/servidores', ['vista' => $clase . 's']);
    }

    /** Progreso de las corridas en curso de la cuenta (para las barras de la lista y del encabezado) */
    public function enCurso(): void
    {
        $id = Cuenta::id();
        Trabajos::limpiarHuerfanas();
        $out = [];
        foreach (DB::all("SELECT * FROM corridas WHERE cuenta_id = ? AND (estado IN ('en_cola','corriendo') OR fin >= datetime('now','localtime','-15 seconds')) ORDER BY id", [$id]) as $c)
            $out[] = ['id' => (int) $c['id'], 'tipo' => $c['tipo'], 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'prog' => \App\Services\Progreso::leer($c)];
        $this->json($out);
    }

    public function corridas(): void
    {
        $id = Cuenta::id();
        Trabajos::limpiarHuerfanas();
        $this->render('corridas/index', ['titulo' => 'Barridos y recolección',
            'filas' => DB::all('SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? ORDER BY c.id DESC LIMIT 100', [$id]),
            'vcenters' => DB::all('SELECT id, nombre FROM vcenters WHERE cuenta_id = ? AND activo = 1 ORDER BY nombre', [$id]),
            'creds' => DB::all('SELECT id, nombre, usuario FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, id', [$id]),
            'alcances' => self::alcancesRecoleccion($id),
            'ansible' => Recoleccion::disponible()]);
    }

    /** Opciones de «Qué recolectar» del paso 2: VMs Linux candidatas por vCenter › datacenter y cuántos equipos por IP hay */
    private static function alcancesRecoleccion(int $cuenta): array
    {
        $vc = array_column(DB::all('SELECT id, nombre FROM vcenters WHERE cuenta_id = ?', [$cuenta]), 'nombre', 'id');
        $dcs = [];
        foreach (Recoleccion::candidatas($cuenta) as $v) {
            $k = (int) $v['vcenter_id'] . '|' . (string) $v['datacenter'];
            $dcs[$k] ??= ['valor' => 'dc:' . $k, 'vcenter' => $vc[$v['vcenter_id']] ?? '?', 'datacenter' => (string) $v['datacenter'] ?: '(sin datacenter)', 'n' => 0];
            $dcs[$k]['n']++;
        }
        uasort($dcs, fn($a, $b) => [$a['vcenter'], $a['datacenter']] <=> [$b['vcenter'], $b['datacenter']]);
        return ['dcs' => array_values($dcs), 'vms' => array_sum(array_column($dcs, 'n')), 'equipos' => (int) DB::val('SELECT COUNT(*) FROM equipos_ip WHERE cuenta_id = ?', [$cuenta])];
    }

    public function lanzar(): void
    {
        $id = Cuenta::id();
        $tipo = (string) $this->input('tipo');
        if (!in_array($tipo, ['vmware', 'recoleccion', 'completo', 'equipos', 'gcp'], true)) $this->redirect('/corridas');
        $p = [];
        if ($vc = (int) $this->input('vcenter_id')) $p['vcenter_id'] = $vc;
        if ($g = (int) $this->input('gcp_id')) $p['gcp_id'] = $g;
        if ($tipo === 'gcp' && $this->input('reintentar')) $p['reintentar'] = 1;
        if ($tipo === 'gcp' && $this->input('sin_escaneo')) $p['sin_escaneo'] = 1;
        if ($tipo === 'gcp' && ($gv = array_filter(array_map('intval', (array) ($_POST['gcp_vms'] ?? []))))) {
            $p['gcp_vms'] = array_values($gv);
            $p['gcp_id'] = (int) DB::val('SELECT conexion_id FROM vm_gcp WHERE id = ? AND cuenta_id = ?', [$p['gcp_vms'][0], $id]);
            if (!$p['gcp_id']) $this->redirect('/gcp');
            if ($cr = (int) DB::val('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ?', [(int) $this->input('credencial_id'), $id])) $p['credencial_id'] = $cr;
        }
        if ($vms = array_filter(array_map('intval', (array) ($_POST['vms'] ?? [])))) $p['vms'] = array_values($vms);
        // «Reintentar las marcadas» con un usuario elegido (si no, prueba todas las credenciales en orden de prioridad)
        if ($tipo === 'recoleccion' && !empty($p['vms']) && ($cr = (int) $this->input('credencial_id'))) {
            if (!DB::val('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cr, $id])) { flash('Esa credencial no existe o está inactiva.', 'error'); $this->redirect('/sin-acceso'); }
            $p['credencial_id'] = $cr;
        }
        // Paso 2 y «Todo»: el usuario elige con qué credencial escanear (o, explícitamente, todas por prioridad)
        if (in_array($tipo, ['recoleccion', 'completo'], true) && empty($p['vms'])) {
            $sel = (string) $this->input('credencial_id');
            if ($sel !== 'todas') {
                $cr = (int) $sel;
                if (!$cr || !DB::val('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cr, $id])) { flash('Elige con qué usuario escanear.', 'error'); $this->redirect('/corridas'); }
                $p['credencial_id'] = $cr;
            }
        }
        // Paso 2 y «Todo»: qué recolectar (todo · solo VMware · un datacenter de un vCenter · solo equipos por IP)
        if (in_array($tipo, ['recoleccion', 'completo'], true) && empty($p['vms'])) {
            $al = (string) $this->input('alcance');
            if (in_array($al, ['vmware', 'equipos'], true)) $p['solo'] = $al;
            elseif (preg_match('/^dc:(\d+)\|(.*)$/s', $al, $m)) {
                if (!DB::val('SELECT id FROM vcenters WHERE id = ? AND cuenta_id = ?', [(int) $m[1], $id])) { flash('Ese vCenter no es de esta cuenta.', 'error'); $this->redirect('/corridas'); }
                $p['dc'] = ['vcenter_id' => (int) $m[1], 'datacenter' => $m[2]];
            }
        }
        if ($eqs =array_filter(array_map('intval', (array) ($_POST['equipos'] ?? [])))) $p['equipos'] = array_values($eqs);
        if ($tipo === 'equipos' && empty($p['equipos'])) { flash('Marca al menos un equipo.', 'error'); $this->redirect('/equipos'); }
        try { $c = Trabajos::lanzar($id, $tipo, $p); flash("Corrida #$c lanzada."); $this->redirect('/corridas/ver', ['id' => $c]); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); $this->redirect('/corridas'); }
    }

    /** Cancela cualquier corrida en cola o en curso (recolección, CSD, CIS, CVE, accesos, salud…) y regresa a donde estaba */
    public function cancelar(): void
    {
        $id = (int) $this->input('id');
        $volver = (string) $this->input('volver');
        if (!preg_match('~^/[A-Za-z0-9/_\-]*(\?[A-Za-z0-9=&_\-]*)?$~', $volver) || str_starts_with($volver, '//')) $volver = '';
        try { flash(Trabajos::cancelar(Cuenta::id(), $id)); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); }
        if ($volver) { header('Location: ' . $volver); exit; }
        $this->redirect('/corridas/ver', ['id' => $id]);
    }

    public function corrida(): void
    {
        $id = Cuenta::id();
        Trabajos::limpiarHuerfanas();
        $c = DB::one('SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ?', [$this->id(), $id]);
        if (!$c) $this->redirect('/corridas');
        $f = BASE_PATH . "/storage/corridas/{$c['id']}.log";
        $log = is_file($f) ? log_humano((string) file_get_contents($f)) : '';
        $prog = \App\Services\Progreso::leer($c);
        if ($this->input('json')) $this->json(['estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'log' => $log, 'prog' => $prog]);
        $cambios = DB::all('SELECT k.*, s.id srv_id FROM cambios_vmware k LEFT JOIN servidores s ON s.vm_id = k.vm_id WHERE k.corrida_id = ? ORDER BY k.tipo, k.vm_nombre LIMIT 2000', [$c['id']]);
        $this->render('corridas/ver', ['titulo' => "Corrida #{$c['id']}", 'c' => $c, 'log' => $log, 'prog' => $prog, 'cambios' => $cambios]);
    }
}
