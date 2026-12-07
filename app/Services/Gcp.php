<?php
namespace App\Services;

use App\Core\{Config, Database as DB, Secreto};

/**
 * Barrido de Google Cloud con Cloud Asset Inventory (gcloud asset search-all-resources): una sola consulta trae
 * todas las instancias del alcance (organización, carpeta o proyecto). Solo lectura: no entra a ninguna VM.
 */
class Gcp
{
    /** ambiente => [etiqueta, color] */
    public const AMBIENTES = ['PRD' => 'danger', 'PRD-DR' => 'danger', 'PCI' => 'danger', 'QAS' => 'warning', 'UAT' => 'warning', 'PRF' => 'info',
                              'DEV' => 'success', 'SBX' => 'secondary', 'POC' => 'secondary', 'INFRA' => 'primary', 'OTRO' => 'light'];

    public static function gcloud(): ?string
    {
        $g = (string) Config::get('gcloud');
        if ($g && is_executable($g)) return $g;
        $w = trim((string) shell_exec('command -v gcloud 2>/dev/null'));
        return $w !== '' ? $w : null;
    }

    public static function alcanceValido(string $a): bool
    {
        return (bool) preg_match('/^(organizations\/\d+|folders\/\d+|projects\/[a-z][a-z0-9-]{4,28}[a-z0-9])$/', $a);
    }

    /** Ambiente a partir del ID del proyecto (app-pr-prd-x, app-qa-qas-x, erp-prd-dr, data-prf-…) */
    public static function ambiente(string $proyecto): string
    {
        $t = array_flip(explode('-', strtolower($proyecto)));
        $hay = fn(string ...$k) => (bool) array_intersect_key($t, array_flip($k));
        return match (true) {
            $hay('dr', 'drp') => 'PRD-DR',
            $hay('pci', 'pc') => 'PCI',
            $hay('uat') => 'UAT',
            $hay('prf', 'perf') => 'PRF',
            $hay('prd', 'pr', 'prod') => 'PRD',
            $hay('qas', 'qa') => 'QAS',
            $hay('dev', 'de') => 'DEV',
            $hay('sbx', 'sandbox', 'gdsbx') => 'SBX',
            $hay('poc', 'infralab', 'lab') => 'POC',
            $hay('tb', 'evo', 'cmo', 'sec', 'net', 'audit', 'cicd', 'devops', 'auth0', 'monitoring') => 'INFRA',
            default => 'OTRO',
        };
    }

    /** Ambientes que se escanean si la conexión no dice otra cosa: PROD (PRD, PRD-DR, PCI) apagado hasta que se autorice */
    public const ESCANEAR_DEFECTO = ['QAS', 'UAT', 'PRF', 'DEV', 'SBX', 'POC', 'INFRA', 'OTRO'];
    public const PROD = ['PRD', 'PRD-DR', 'PCI'];
    /** ambiente GCP → entorno del inventario (solo si el servidor no tiene uno capturado) */
    public const ENTORNO = ['PRD' => 'Produccion', 'PRD-DR' => 'Produccion DRP', 'PCI' => 'Produccion', 'QAS' => 'Calidad', 'UAT' => 'Calidad', 'PRF' => 'Performance',
                            'DEV' => 'Desarrollo', 'SBX' => 'Sandbox', 'POC' => 'Sandbox', 'INFRA' => 'Infraestructura'];

    public static function ambientesEscaneo(array $c): array
    {
        $a = json_decode((string) ($c['escanear'] ?? ''), true);
        return is_array($a) ? $a : self::ESCANEAR_DEFECTO;
    }

    /** linux | windows | otro, según las licencias del disco de arranque */
    public static function familia(string $so): string
    {
        $s = strtolower($so);
        if (str_contains($s, 'windows')) return 'windows';
        if (preg_match('/rhel|centos|rocky|alma|debian|ubuntu|sles|suse|oracle-linux|ol-\d|fedora/', $s)) return 'linux';
        return 'otro';
    }

    /** Texto legible: rhel-8-sap → RHEL 8 for SAP; windows-server-2022-dc → Windows Server 2022 */
    public static function soLegible(?string $so): string
    {
        $p = [];
        foreach (preg_split('/\s+/', trim((string) $so)) as $l) {
            if ($l === '' || in_array($l, ['enable-vmx', 'enable-oslogin'], true)) continue;
            if (preg_match('/^rhel-(\d+)(?:-server)?(-sap)?/', $l, $m)) $p[] = "RHEL {$m[1]}" . (!empty($m[2]) ? ' for SAP' : '');
            elseif (preg_match('/^windows-server-(\d{4})/', $l, $m)) $p[] = "Windows Server {$m[1]}";
            elseif (preg_match('/^debian-(\d+)/', $l, $m)) $p[] = "Debian {$m[1]}";
            elseif (preg_match('/^ubuntu-(?:pro-)?(\d{2})(\d{2})/', $l, $m)) $p[] = "Ubuntu {$m[1]}.{$m[2]}";
            elseif (preg_match('/^(sles|centos|rocky-linux|almalinux)-(\d+)/', $l, $m)) $p[] = ucfirst($m[1]) . " {$m[2]}";
            else $p[] = $l;
        }
        return implode(' · ', array_unique($p));
    }

    /**
     * Corre la consulta. Con auth «gcloud» usa la sesión de gcloud del usuario del sistema que corre Shikata;
     * con «service_account» usa una configuración temporal aislada (no toca la sesión del usuario).
     * @return array{ok:bool, error:?string, instancias:array}
     */
    public static function consultar(array $c): array
    {
        $g = self::gcloud();
        if (!$g) return ['ok' => false, 'error' => 'gcloud no está instalado en el servidor de Shikata.', 'instancias' => []];
        // Identidad propia de la conexión (cuenta de Google con sesión en Shikata o service account), no la del gcloud del servidor
        [$env, $limpiar, $errId] = GcloudSesion::abrir($c);
        if ($errId) return ['ok' => false, 'error' => $errId, 'instancias' => []];
        try {
            [$rc, $out, $err] = self::correr([$g, 'asset', 'search-all-resources', '--scope=' . $c['alcance'],
                '--asset-types=compute.googleapis.com/Instance', '--read-mask=name,displayName,location,state,labels,versionedResources,parentFullResourceName,createTime',
                '--page-size=500', '--limit=50000', '--format=json'], $env, 900);
            if ($rc !== 0) return ['ok' => false, 'error' => self::explicar($err), 'instancias' => []];
            $d = json_decode($out, true);
            if (!is_array($d)) return ['ok' => false, 'error' => 'Respuesta inválida de gcloud: ' . self::recorta($out ?: $err), 'instancias' => []];
            $ins = array_map([self::class, 'normalizar'], $d);
            // Inventario del SO que reporta el agente OS Config (hostname, SO, kernel) en las VMs que lo tienen. Si falla, no se pisa lo anterior.
            [$scope, $val] = explode('/', $c['alcance'], 2);
            [$rc, $out, $err] = self::correr([$g, 'asset', 'list', '--' . rtrim($scope, 's') . '=' . $val, '--asset-types=compute.googleapis.com/Instance',
                '--content-type=os-inventory', '--format=json(name,osInventory.osInfo,osInventory.updateTime)'], $env, 900);
            $inv = $rc === 0 ? json_decode($out, true) : null;
            $aviso = null;
            if (is_array($inv)) {
                $m = []; foreach ($inv as $i) if (!empty($i['osInventory']['osInfo'])) $m[preg_replace('#^//compute\.googleapis\.com/#', '', (string) $i['name'])] = $i['osInventory'];
                foreach ($ins as &$x) { $o = $m[$x['_ruta']] ?? null;
                    $x += ['hostname_os' => $o['osInfo']['hostname'] ?? null, 'os_largo' => $o['osInfo']['longName'] ?? null, 'kernel' => $o['osInfo']['kernelRelease'] ?? null,
                           'os_inv_en' => isset($o['updateTime']) ? date('Y-m-d H:i:s', strtotime($o['updateTime'])) : null]; }
                unset($x);
            } else $aviso = 'No se pudo leer el inventario de SO (OS Config): ' . self::recorta($err ?: $out);
            foreach ($ins as &$x) unset($x['_ruta']); unset($x);
            return ['ok' => true, 'error' => null, 'instancias' => $ins, 'aviso' => $aviso];
        } finally {
            $limpiar();
        }
    }

    /**
     * «Probar conexión»: revisa por pasos lo que necesita el barrido, sin cambiar nada ni gastar intentos de contraseña.
     * @return array<int, array{paso:string, ok:?bool, msg:string}>  ok null = se omitió
     */
    public static function probar(array $c): array
    {
        $r = []; $paso = function (string $p, ?bool $ok, string $m) use (&$r) { $r[] = ['paso' => $p, 'ok' => $ok, 'msg' => $m]; return $ok; };
        $g = self::gcloud();
        if (!$paso('gcloud en el servidor de Shikata', (bool) $g, $g ? trim((string) shell_exec('timeout 30 ' . escapeshellarg($g) . " version 2>/dev/null | head -1")) . " ($g)"
                   : 'No está instalado: instala Google Cloud SDK o ajusta «gcloud» en config/config.php.')) return $r;
        $e = GcloudSesion::estado($c);
        $quien = ($e['tipo'] === 'service_account' ? 'Service account ' : 'Cuenta de Google ') . ($e['cuenta'] ?: '(sin capturar)');
        if (!$paso('Identidad de Google', $e['valida'], $e['valida'] ? "$quien: sesión vigente." : "$quien: {$e['error']}")) return $r;
        [$env, $limpiar, $err] = GcloudSesion::abrir($c);
        try {
            [$rc, $out, $er] = self::correr([$g, 'asset', 'search-all-resources', '--scope=' . $c['alcance'], '--asset-types=compute.googleapis.com/Instance',
                '--read-mask=name', '--page-size=1', '--limit=1', '--format=json'], $env, 120);
            $ok = $rc === 0 && is_array(json_decode($out, true));
            if (!$paso("Listar VMs en {$c['alcance']} (Cloud Asset)", $ok, $ok ? 'Permiso correcto' . (json_decode($out, true) ? ': se ven instancias.' : ', pero el alcance no tiene VMs.') : self::explicar($er ?: $out))) return $r;
            if (empty($c['credencial_id'])) { $paso('Túnel IAP para el escaneo', null, 'La conexión no escanea (sin credencial del SO): solo trae la lista.'); return $r; }
            $amb = self::ambientesEscaneo($c);
            $ph = implode(',', array_fill(0, max(1, count($amb)), '?'));
            $v = $amb ? DB::one("SELECT nombre, proyecto, zona, ambiente FROM vm_gcp WHERE conexion_id = ? AND desaparecida_en IS NULL AND familia = 'linux' AND gke = 0 AND estado = 'RUNNING' AND marca IS NULL
                                 AND ambiente IN ($ph) ORDER BY (escaneo_res = 'ok') DESC, (escaneo_res = 'auth') DESC, random() LIMIT 1", [$c['id'], ...$amb]) : null;
            if (!$v) { $paso('Túnel IAP para el escaneo', null, 'No hay una Linux RUNNING en los ambientes habilitados (barre primero o revisa los ambientes).'); return $r; }
            // ssh sin métodos de autenticación: abre el túnel y lee qué acepta sshd, sin mandar contraseña (no cuenta para faillock)
            $proxy = GcloudSesion::prefijo($env) . escapeshellarg($g) . " compute start-iap-tunnel {$v['nombre']} 22 --listen-on-stdin --project {$v['proyecto']} --zone {$v['zona']} --verbosity=warning";
            exec('timeout 90 ssh -F /dev/null -o BatchMode=yes -o PreferredAuthentications=none -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o ConnectTimeout=60 -o '
                 . escapeshellarg("ProxyCommand=$proxy") . ' prueba@' . escapeshellarg($v['nombre']) . ' true 2>&1', $o);
            $t = implode(' ', $o); $donde = "{$v['nombre']} ({$v['proyecto']}, {$v['ambiente']})";
            if (preg_match('/Permission denied \(([^)]*)\)/', $t, $m))
                $paso('Túnel IAP para el escaneo', true, "$donde: el túnel abre y sshd contesta; acepta: {$m[1]}." . (str_contains($m[1], 'password') ? '' : ' Ojo: esa VM NO acepta contraseña.') . ' No se mandó contraseña.');
            elseif (preg_match('/4033|not authorized|IAP|permission/i', $t))
                $paso('Túnel IAP para el escaneo', false, "$donde: IAP no deja abrir el túnel (falta el rol IAP-secured Tunnel User o Compute Viewer). " . mb_substr(trim(preg_replace('/\s+/', ' ', $t)), 0, 200));
            else $paso('Túnel IAP para el escaneo', false, "$donde: el túnel no llegó al puerto 22 (¿falta la regla de firewall para IAP 35.235.240.0/20 o la VM no tiene sshd?). "
                       . mb_substr(trim(preg_replace('/\s+/', ' ', $t)), 0, 200));
            return $r;
        } finally { $limpiar(); }
    }

    private static function correr(array $cmd, array $env, int $timeout): array
    {
        $p = proc_open(['timeout', (string) $timeout, ...$cmd], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($p)) return [127, '', 'No se pudo ejecutar gcloud'];
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($p), (string) $out, (string) $err];
    }

    private static function recorta(string $t): string { return mb_substr(trim(preg_replace('/\s+/', ' ', $t)), 0, 400); }

    private static function explicar(string $err): string
    {
        if (preg_match('/Reauthentication failed|reauth|cannot prompt|refresh.*token|invalid_grant/i', $err))
            return 'La sesión de Google de esta conexión venció. Vuelve a iniciarla con el botón «Iniciar sesión» de la conexión (o usa una service account) y barre otra vez.';
        if (preg_match('/You do not currently have an active account|No credentialed accounts|gcloud auth login/i', $err)) return 'La conexión todavía no tiene sesión de Google: usa el botón «Iniciar sesión» de la conexión.';
        if (preg_match('/SSLCertVerification|CERTIFICATE_VERIFY_FAILED|SSLError|self.signed certificate/i', $err))
            return 'La red no deja validar el certificado de Google (probablemente un proxy con inspección SSL). Carga el certificado de la red (.crt/.pem de tu proxy) en la conexión → «Certificado de la red» y vuelve a barrer.';
        if (preg_match('/PERMISSION_DENIED|403/i', $err)) return 'Sin permiso para buscar recursos en ese alcance (se necesita cloudasset.assets.searchAllResources, p. ej. el rol Cloud Asset Viewer). ' . self::recorta($err);
        if (preg_match('/SERVICE_DISABLED|has not been used|is disabled/i', $err)) return 'La API de Cloud Asset no está habilitada para el proyecto de facturación de la consulta. ' . self::recorta($err);
        return 'gcloud falló: ' . self::recorta($err);
    }

    /** Columnas del reporte Linux GCP (mismo orden que el Excel de operación) */
    public const REPORTE = ['Servidor', 'Estado GCP', 'Último parche', 'Nombre de proyecto', 'Nombre de maquina', 'Nombre de maquina interna', 'Sistema operativo',
                            'Entorno', 'IP interna', 'Version De Kernel', 'Memoria RAM', 'Memoria Swap', 'uuid', 'IP alias', 'IP interna.1', 'IP alias.1', 'IP alias.2'];
    public const PENDIENTE = 'Pendiente de escaneo';

    /**
     * Una fila del reporte. Lo del SO (parche, swap, uuid) llega con el escaneo; mientras tanto se usa lo que da GCP
     * (hostname configurado o del agente OS Config, SO por licencia, RAM por tipo de máquina).
     * IP interna = interfaz 0, IP interna.1 = interfaz 1; IP alias / .1 / .2 = alias en orden (interfaz 0 y luego las demás; si hay más de 3, el resto va en .2).
     */
    public static function filaReporte(array $v): array
    {
        $nics = json_decode((string) $v['nics'], true) ?: [];
        $alias = array_merge(...array_map(fn($n) => $n['alias'] ?? [], $nics ?: [[]]));
        // Lo escaneado por IAP (servidores) manda; si no hay escaneo, lo que dice GCP (agente OS Config u hostname configurado)
        $s = fn($k) => isset($v[$k]) && $v[$k] !== '' ? $v[$k] : null;
        $fqdn = $s('s_fqdn') && str_contains($s('s_fqdn'), '.') ? $s('s_fqdn')
              : ($v['hostname_os'] && str_contains($v['hostname_os'], '.') ? $v['hostname_os'] : ($v['hostname'] ?: ($v['hostname_os'] ?: $s('s_hostname'))));
        $h = $s('s_hostname') ?: ($v['hostname_os'] ?: $v['hostname']);
        $corto = $h ? explode('.', $h)[0] : null;
        $gb = fn(?int $mb) => $mb ? rtrim(rtrim(number_format($mb / 1024, 1, '.', ''), '0'), '.') . ' GB' : null;
        $p = self::PENDIENTE;   // dato que solo da el SO: llega con el escaneo
        return array_combine(self::REPORTE, [
            $corto ?? $p, $v['estado'], $s('s_parche') ? substr($s('s_parche'), 0, 10) : $p, $v['proyecto'], $v['nombre'], $fqdn ?? $p,
            $s('s_so') ?: ($v['os_largo'] ?: (self::soLegible($v['so']) ?: $p)), $v['ambiente'],
            $nics[0]['ip'] ?? $v['ip_primaria'] ?? '', $s('s_kernel') ?: ($v['kernel'] ?? $p), $gb($s('s_ram') ? (int) $s('s_ram') : ($v['ram_mb'] ? (int) $v['ram_mb'] : null)) ?? $p,
            $s('s_swap') !== null ? $gb((int) $s('s_swap')) ?? '0 GB' : $p, $s('s_uuid') ?: $p,
            $alias[0] ?? '', $nics[1]['ip'] ?? '', $alias[1] ?? '', count($alias) > 2 ? implode(' ', array_slice($alias, 2)) : '']);
    }

    /** Interfaces de la VM con sus alias: [['nic' => 0, 'ip' => …, 'red' => …, 'alias' => [...]], …] */
    public static function interfaces(?string $nics, ?string $ipPrimaria = null): array
    {
        $n = json_decode((string) $nics, true) ?: [];
        if (!$n && $ipPrimaria) $n = [['ip' => $ipPrimaria, 'alias' => []]];
        return array_map(fn($x, $i) => ['nic' => $i, 'ip' => $x['ip'] ?? null, 'red' => $x['red'] ?? null, 'alias' => $x['alias'] ?? []], $n, array_keys($n));
    }

    /** Celda de IPs que crece sola: una línea por interfaz y, debajo, sus alias */
    public static function ipsHtml(?string $nics, ?string $ipPrimaria = null): string
    {
        $h = '';
        foreach (self::interfaces($nics, $ipPrimaria) as $x) {
            $h .= '<div class="text-nowrap"><span class="text-body-secondary small" title="' . e((string) $x['red']) . '">nic' . $x['nic'] . '</span> <code>' . e((string) $x['ip']) . '</code>';
            foreach ($x['alias'] as $a) $h .= '<div class="ps-4 small"><span class="text-body-secondary">alias</span> <code class="text-info">' . e($a) . '</code></div>';
            $h .= '</div>';
        }
        return $h;
    }

    /** Lo mismo en texto (CSV y búsqueda): «nic0 192.0.2.15 (alias 192.0.2.89); nic1 …» */
    public static function ipsTexto(?string $nics, ?string $ipPrimaria = null): string
    {
        return implode('; ', array_map(fn($x) => "nic{$x['nic']} {$x['ip']}" . ($x['alias'] ? ' (alias ' . implode(', ', $x['alias']) . ')' : ''), self::interfaces($nics, $ipPrimaria)));
    }

    /** GB por vCPU de los tipos predefinidos: familia => [standard, highmem, highcpu] */
    private const GB_VCPU = ['e2' => [4, 8, 1], 'n2' => [4, 8, 1], 'n2d' => [4, 8, 1], 'n4' => [4, 8, 2], 'n4d' => [4, 8, 2], 'c2' => [4, 8, 2], 'c2d' => [4, 8, 2],
                             'c3' => [4, 8, 2], 'c3d' => [4, 8, 2], 'c4' => [3.75, 7.75, 2], 'c4d' => [3.875, 7.875, 1.875], 'n1' => [3.75, 6.5, 0.9], 't2d' => [4, 4, 4], 'g2' => [4, 4, 4]];
    private const COMPARTIDAS = ['f1-micro' => [1, 614], 'g1-small' => [1, 1741], 'e2-micro' => [2, 1024], 'e2-small' => [2, 2048], 'e2-medium' => [2, 4096]];

    /** [vCPU, RAM MB] del tipo de máquina (custom: n2-custom-4-20480, custom-2-12288-ext, e2-custom-medium-5632) o [null, null] */
    public static function recursos(?string $tipo): array
    {
        $t = strtolower((string) $tipo);
        if (isset(self::COMPARTIDAS[$t])) return self::COMPARTIDAS[$t];
        if (preg_match('/^(?:[a-z0-9]+-)?custom-(\d+|micro|small|medium)-(\d+)(?:-ext)?$/', $t, $m)) return [ctype_digit($m[1]) ? (int) $m[1] : 2, (int) $m[2]];
        if (preg_match('/^([a-z0-9]+)-(standard|highmem|highcpu)-(\d+)$/', $t, $m) && isset(self::GB_VCPU[$m[1]])) {
            $gb = self::GB_VCPU[$m[1]][['standard' => 0, 'highmem' => 1, 'highcpu' => 2][$m[2]]];
            return [(int) $m[3], (int) round($m[3] * $gb * 1024)];
        }
        return [null, null];
    }

    /** De un recurso de Cloud Asset a una fila de vm_gcp */
    public static function normalizar(array $x): array
    {
        $r = $x['versionedResources'][0]['resource'] ?? [];
        $labels = $x['labels'] ?? $r['labels'] ?? [];
        $nics = $r['networkInterfaces'] ?? [];
        $ips = array_values(array_filter(array_map(fn($n) => $n['networkIP'] ?? null, $nics)));
        // Cada interfaz con su IP y sus IPs alias (aliasIpRanges, normalmente /32)
        $detalle = array_map(fn($n) => ['ip' => $n['networkIP'] ?? null, 'red' => basename((string) ($n['subnetwork'] ?? '')),
            'alias' => array_values(array_map(fn($a) => preg_replace('#/32$#', '', (string) $a['ipCidrRange']), $n['aliasIpRanges'] ?? []))], $nics);
        [$cpu, $ram] = self::recursos(basename((string) ($r['machineType'] ?? '')));
        $pub = null; foreach ($nics as $n) foreach ($n['accessConfigs'] ?? [] as $a) if (!empty($a['natIP'])) { $pub = $a['natIP']; break 2; }
        $so = ''; foreach ($r['disks'] ?? [] as $dk) if (!empty($dk['boot'])) $so = implode(' ', array_map(fn($l) => basename($l), $dk['licenses'] ?? []));
        $proyecto = basename((string) ($x['parentFullResourceName'] ?? ''));
        if ($proyecto === '' && preg_match('#projects/([^/]+)/#', (string) $x['name'], $m)) $proyecto = $m[1];
        return [
            'instance_id' => (string) ($r['id'] ?? $x['name']), 'nombre' => $x['displayName'] ?? basename((string) $x['name']),
            'proyecto' => $proyecto, 'zona' => $x['location'] ?? basename((string) ($r['zone'] ?? '')), 'estado' => $x['state'] ?? ($r['status'] ?? null),
            'tipo_maquina' => basename((string) ($r['machineType'] ?? '')) ?: null,
            'ip_primaria' => $ips[0] ?? null, 'ips' => json_encode($ips), 'ip_publica' => $pub,
            'so' => $so ?: null, 'familia' => self::familia($so), 'gke' => isset($labels['goog-gke-node']) || isset($labels['goog-k8s-cluster-name']) ? 1 : 0,
            'ambiente' => self::ambiente($proyecto), 'labels' => $labels ? json_encode($labels, JSON_UNESCAPED_UNICODE) : null,
            'creada_en' => isset($r['creationTimestamp']) ? date('Y-m-d H:i:s', strtotime($r['creationTimestamp'])) : null,
            'nics' => json_encode($detalle), 'hostname' => $r['hostname'] ?? null, 'cpu' => $cpu, 'ram_mb' => $ram,
            '_ruta' => preg_replace('#^//compute\.googleapis\.com/#', '', (string) $x['name']),
        ];
    }

    /** Barre una conexión y guarda. Devuelve resumen de texto. */
    public static function ejecutar(array $c, callable $log, ?int $corrida = null): string
    {
        $log("Consultando Cloud Asset Inventory en {$c['alcance']} ({$c['nombre']})…");
        $r = self::consultar($c);
        $ahora = date('Y-m-d H:i:s');
        if (!$r['ok']) {
            DB::update('gcp_conexiones', (int) $c['id'], ['ultimo_estado' => 'error', 'ultimo_error' => $r['error'], 'ultimo_barrido' => $ahora]);
            throw new \RuntimeException($r['error']);
        }
        // Igual que VMware: cada diferencia contra el barrido anterior queda en cambios_gcp (página Cambios)
        $cambios = [];
        $anota = function (?int $vmId, string $nombre, ?string $proy, string $tipo, $antes = null, $despues = null) use (&$cambios, $c, $corrida, $ahora) {
            $cambios[] = ['cuenta_id' => $c['cuenta_id'], 'conexion_id' => $c['id'], 'corrida_id' => $corrida, 'vm_id' => $vmId, 'vm_nombre' => $nombre,
                          'proyecto' => $proy, 'tipo' => $tipo, 'antes' => $antes === null ? null : (string) $antes, 'despues' => $despues === null ? null : (string) $despues, 'fecha' => $ahora];
        };
        $primera = false;
        DB::transaccion(function () use ($r, $c, $ahora, $anota, &$cambios, &$primera) {
            $primera = !DB::val('SELECT 1 FROM vm_gcp WHERE conexion_id = ? LIMIT 1', [$c['id']]);
            $vistos = [];
            foreach ($r['instancias'] as $d) {
                $a = DB::one('SELECT * FROM vm_gcp WHERE conexion_id = ? AND instance_id = ?', [$c['id'], $d['instance_id']]);
                $d += ['visto_en' => $ahora, 'desaparecida_en' => null];
                if ($a) {
                    DB::update('vm_gcp', (int) $a['id'], $d); $vistos[(int) $a['id']] = 1;
                    // Los nodos de GKE los crea y borra el autoescalado: no se anotan (serían puro ruido)
                    if (empty($d['gke'])) self::comparar($a, $d, (int) $a['id'], $anota);
                } else {
                    $nid = DB::insert('vm_gcp', $d + ['cuenta_id' => $c['cuenta_id'], 'conexion_id' => $c['id']]); $vistos[$nid] = 1;
                    if (!$primera && empty($d['gke'])) $anota($nid, (string) $d['nombre'], $d['proyecto'], 'nueva', null,
                        trim(($d['ip_primaria'] ?? '') . ' · ' . ($d['tipo_maquina'] ?? '') . ' · ' . ($d['proyecto'] ?? '') . ' · ' . ($d['estado'] ?? ''), ' ·'));
                }
            }
            foreach (DB::all('SELECT id, nombre, proyecto, estado, gke FROM vm_gcp WHERE conexion_id = ? AND desaparecida_en IS NULL', [$c['id']]) as $v)
                if (!isset($vistos[$v['id']])) {
                    DB::update('vm_gcp', (int) $v['id'], ['desaparecida_en' => $ahora]);
                    if (!(int) $v['gke']) $anota((int) $v['id'], (string) $v['nombre'], $v['proyecto'], 'desaparecio', $v['estado'], null);
                }
            foreach ($cambios as $k) DB::insert('cambios_gcp', $k);
            DB::update('gcp_conexiones', (int) $c['id'], ['ultimo_estado' => 'ok', 'ultimo_error' => null, 'ultimo_barrido' => $ahora, 'ultimo_total' => count($r['instancias'])]);
        });
        $ins = $r['instancias'];
        $lin = array_filter($ins, fn($i) => !$i['gke'] && $i['familia'] === 'linux');
        $txt = count($ins) . ' instancias (' . count(array_filter($ins, fn($i) => $i['gke'])) . ' nodos GKE, ' . count($lin) . ' Linux, '
             . count(array_filter($ins, fn($i) => !$i['gke'] && $i['familia'] === 'windows')) . ' Windows) en '
             . count(array_unique(array_column($ins, 'proyecto'))) . ' proyectos';
        if (!empty($r['aviso'])) $log('⚠ ' . $r['aviso']);
        $nInv = count(array_filter($ins, fn($i) => !empty($i['os_largo'])));
        $txt .= "; $nInv con inventario de SO (agente OS Config)";
        $log("✔ $txt");
        if ($primera) $log('  · primer barrido de esta conexión: queda como base, los cambios se marcan desde el siguiente');
        foreach (array_count_values(array_column($cambios, 'tipo')) as $t => $v) $log('  · ' . (Barrido::TIPOS[$t][0] ?? $t) . ": $v");
        $cnt = array_count_values(array_column($cambios, 'tipo'));
        return "{$c['nombre']}: $txt; " . ($primera ? 'primer barrido (sin comparación)'
            : ($cambios ? count($cambios) . ' cambios: ' . implode(', ', array_map(fn($t, $v) => mb_strtolower(Barrido::TIPOS[$t][0] ?? $t) . " $v", array_keys($cnt), $cnt)) : 'sin cambios'));
    }

    /** Compara la fila anterior ($a) con la nueva ($d) y anota cada diferencia, como Barrido::comparar en VMware */
    private static function comparar(array $a, array $d, int $id, callable $anota): void
    {
        $nom = (string) $d['nombre']; $pr = $d['proyecto'] ?? null;
        $ap = fn(string $t, $x = null, $y = null) => $anota($id, $nom, $pr, $t, $x, $y);
        if ($a['desaparecida_en']) $ap('reaparecio', fecha($a['desaparecida_en'], true));
        if ($a['nombre'] !== $d['nombre']) $ap('renombrada', $a['nombre'], $d['nombre']);
        if ($a['estado'] !== $d['estado']) {
            // Estados de paso (STAGING, STOPPING, PROVISIONING, REPAIRING…) no se anotan
            $t = ['RUNNING' => 'encendida', 'TERMINATED' => 'apagada', 'STOPPED' => 'apagada', 'SUSPENDED' => 'suspendida'][$d['estado']] ?? null;
            if ($t) $ap($t, $a['estado'], $d['estado']);
        }
        $ipsA = json_decode((string) $a['ips'], true) ?: []; $ipsD = json_decode((string) $d['ips'], true) ?: [];
        sort($ipsA); sort($ipsD);
        if ($ipsA && $ipsD && $ipsA !== $ipsD) $ap('ip', implode(' ', $ipsA), implode(' ', $ipsD));
        if (($a['ip_publica'] ?? null) !== ($d['ip_publica'] ?? null)) $ap('ip', 'pública ' . ($a['ip_publica'] ?: 'ninguna'), 'pública ' . ($d['ip_publica'] ?: 'ninguna'));
        if ($a['tipo_maquina'] && $d['tipo_maquina'] && $a['tipo_maquina'] !== $d['tipo_maquina']) {
            $txt = fn($tm, $cpu, $ram) => $tm . ($cpu ? " ($cpu vCPU" . ($ram ? ' · ' . round($ram / 1024, 1) . ' GB' : '') . ')' : '');
            $ap('maquina', $txt($a['tipo_maquina'], $a['cpu'], $a['ram_mb']), $txt($d['tipo_maquina'], $d['cpu'] ?? null, $d['ram_mb'] ?? null));
        }
        if ($a['hostname'] && !empty($d['hostname']) && strcasecmp($a['hostname'], $d['hostname']) !== 0) $ap('dns', $a['hostname'], $d['hostname']);
        if ($a['so'] && !empty($d['so']) && $a['so'] !== $d['so']) $ap('os', $a['so'], $d['so']);
        if ($a['proyecto'] !== $d['proyecto'] || $a['zona'] !== $d['zona']) $ap('ubicacion', trim($a['proyecto'] . ' / ' . $a['zona'], ' /'), trim($d['proyecto'] . ' / ' . $d['zona'], ' /'));
    }
}
