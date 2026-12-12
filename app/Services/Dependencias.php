<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Dependencias de aplicaciones: quién se comunica con quién, por qué puerto y con qué servicio.
 * SOLO LECTURA: en cada servidor se toman varias fotos de las conexiones TCP establecidas (ss) y de sus puertos en escucha.
 * Cada flujo se acumula entre corridas (primera vez, última vez, en cuántas fotos se vio): entre más corridas, más completo el mapa.
 * Luego se cruza: IP → servidor del inventario y puerto → servicio (lo que Software descubierto vio escuchando ahí, o un puerto conocido).
 */
class Dependencias
{
    /** Puertos conocidos: puerto => [servicio, ¿gestión/monitoreo?] (los de gestión se ocultan por omisión para ver la aplicación) */
    public const PUERTOS = [
        20 => ['FTP datos', false], 21 => ['FTP', false], 22 => ['SSH', true], 23 => ['Telnet', false], 25 => ['SMTP', false], 53 => ['DNS', true], 80 => ['HTTP', false],
        88 => ['Kerberos', true], 110 => ['POP3', false], 111 => ['RPC portmapper', false], 123 => ['NTP', true], 135 => ['RPC Windows', false], 139 => ['NetBIOS', false],
        143 => ['IMAP', false], 161 => ['SNMP', true], 389 => ['LDAP', true], 443 => ['HTTPS', false], 445 => ['SMB / CIFS', false], 465 => ['SMTPS', false], 514 => ['Syslog', true],
        587 => ['SMTP envío', false], 636 => ['LDAPS', true], 873 => ['rsync', false], 902 => ['VMware', true], 993 => ['IMAPS', false], 1099 => ['Java RMI', false],
        1128 => ['SAP Host Agent', true], 1129 => ['SAP Host Agent (SSL)', true], 1414 => ['IBM MQ', false], 1433 => ['SQL Server', false], 1521 => ['Oracle', false],
        1522 => ['Oracle', false], 1556 => ['NetBackup', true], 2049 => ['NFS', false], 2181 => ['ZooKeeper', false], 2375 => ['Docker', false], 2376 => ['Docker TLS', false],
        3268 => ['LDAP catálogo global', true], 3306 => ['MySQL / MariaDB', false], 3389 => ['RDP', true], 4505 => ['Salt', true], 4506 => ['Salt', true], 5044 => ['Logstash Beats', true],
        5432 => ['PostgreSQL', false], 5666 => ['NRPE (Nagios)', true], 5672 => ['AMQP / RabbitMQ', false], 5900 => ['VNC', true], 5985 => ['WinRM', true], 5986 => ['WinRM', true],
        6379 => ['Redis', false], 6443 => ['Kubernetes API', false], 6514 => ['Syslog TLS', true], 6556 => ['Checkmk', true], 7001 => ['WebLogic', false], 8000 => ['HTTP alterno', false],
        8008 => ['HTTP alterno', false], 8009 => ['AJP (Tomcat)', false], 8080 => ['HTTP alterno', false], 8081 => ['HTTP alterno', false], 8088 => ['HTTP alterno', false],
        8089 => ['Splunk gestión', true], 8125 => ['Datadog', true], 8126 => ['Datadog APM', true], 8140 => ['Puppet', true], 8443 => ['HTTPS alterno', false],
        8888 => ['HTTP alterno', false], 9000 => ['HTTP alterno', false], 9042 => ['Cassandra', false], 9080 => ['WebSphere HTTP', false], 9043 => ['WebSphere consola', false],
        9060 => ['WebSphere consola', false], 9092 => ['Kafka', false], 9100 => ['Node exporter', true], 9200 => ['Elasticsearch', false], 9300 => ['Elasticsearch nodos', false],
        9443 => ['HTTPS alterno', false], 9997 => ['Splunk reenvío', true], 10050 => ['Zabbix agente', true], 10051 => ['Zabbix servidor', true], 11211 => ['Memcached', false],
        27017 => ['MongoDB', false], 50000 => ['IBM Db2', false], 50001 => ['IBM Db2 (SSL)', false], 52311 => ['BigFix', true], 61616 => ['ActiveMQ', false],
    ];
    /** Procesos de agentes: lo que abren cuenta como gestión/monitoreo aunque el puerto no sea conocido */
    private const AGENTES = '/^(sshd?|besclient|splunkd|datadog|agent|trace-agent|process-agent|zabbix_agentd?|nrpe|snmpd|chronyd|ntpd|sssd.*|rsyslogd|auditd|qualys.*|falcon.*|tenable.*|nessus.*|cyberark.*|epm.*|nbdisco|bpcd|vnetd|tsm|dsmc.*|dsmcad|veeam.*|rhsmcertd|goferd|qpidd|osad|salt-minion|puppet|chef-client|node_exporter|telegraf|filebeat|metricbeat|fluentd?|td-agent|ccm.*|ds_agent|ir_agent|cbagentd|mfetp|mfeann|sentinel.*|taniumclient)$/i';

    /** Función de cada servidor (para colorearlo), según lo que Software descubierto vio corriendo; el orden es la prioridad.
     *  Cada regla: [nombre, categorías, productos que deben aparecer (vacío = cualquiera de la categoría)] */
    public const ROLES = [
        'abap' => ['SAP ABAP', ['SAP'], ['SAP NetWeaver AS ABAP', 'SAP NetWeaver AS ABAP (central)', 'SAP ABAP Central Services (ASCS)', 'SAP Enqueue Replication (ERS)']],
        'java' => ['SAP Java', ['SAP'], ['SAP NetWeaver AS Java', 'SAP Java Central Services (SCS)']],
        'bd'   => ['Base de datos', ['Base de datos'], []],
        'web'  => ['Web y aplicaciones', ['Servidor de aplicaciones', 'Servidor web', 'Aplicación Java', 'Aplicación Node.js', 'Aplicación Python', 'Mensajería', 'Integración', 'Planificador de tareas', 'Contenedores y virtualización'], []],
        'arch' => ['Archivos (NFS / SMB)', ['Servicio de archivos'], []],
        'otro' => ['Otro o sin descubrir', [], []],
    ];
    /** Puertos que, si un servidor los atiende, lo marcan como de archivos aunque no tenga descubrimiento */
    private const PUERTOS_ARCHIVOS = [2049, 445, 139, 111, 20048];

    /** servidor_id => clave de ROLES */
    public static function roles(int $cuenta): array
    {
        $cats = []; $prods = [];
        foreach (DB::all("SELECT DISTINCT servidor_id, categoria, producto FROM dsc_componentes WHERE escaneo_id IN (" . Descubrimiento::idsUltimos($cuenta) . ") AND estado LIKE 'corriendo%'") as $r) {
            $cats[(int) $r['servidor_id']][$r['categoria']] = 1; $prods[(int) $r['servidor_id']][$r['producto']] = 1;
        }
        $r = [];
        foreach ($cats as $sid => $c) foreach (self::ROLES as $k => [, $lista, $pr]) {
            if (!$lista) { $r[$sid] = $k; break; }
            if (array_intersect_key($c, array_flip($lista)) && (!$pr || array_intersect_key($prods[$sid], array_flip($pr)))) { $r[$sid] = $k; break; }
        }
        return $r;
    }

    public const MUESTRAS = [3 => '3 fotos (≈1 min)', 6 => '6 fotos (≈3 min)', 12 => '12 fotos (≈6 min)', 20 => '20 fotos (≈10 min)'];

    /** Nombre del servicio de un puerto: el producto que Software descubierto vio escuchando ahí, un puerto conocido o «puerto N» */
    public static function servicio(int $p, ?array $prods = null): array
    {
        [$base, $gest] = self::conocido($p);
        if ($prods && isset($prods[$p])) {
            // El producto que escucha ahí manda; la función del puerto se agrega si dice algo más (p. ej. «SAP NetWeaver AS ABAP · gateway 00»)
            $rol = preg_replace(['/^SAP /', '/\(instancia (\d+)\)/'], ['', '$1'], $base);
            return [$prods[$p] . (str_starts_with($base, 'SAP ') && $base !== $prods[$p] && !isset(self::PUERTOS[$p]) ? ' · ' . $rol : ''), $gest];
        }
        return [$base, $gest];
    }

    private static function conocido(int $p): array
    {
        if (isset(self::PUERTOS[$p])) return self::PUERTOS[$p];
        if ($p >= 3200 && $p <= 3299) return ['SAP dispatcher (instancia ' . substr((string) $p, 2) . ')', false];
        if ($p >= 3300 && $p <= 3399) return ['SAP gateway (instancia ' . substr((string) $p, 2) . ')', false];
        if ($p >= 3600 && $p <= 3699) return ['SAP message server', false];
        if ($p >= 8100 && $p <= 8199 || $p >= 44300 && $p <= 44399) return ['SAP ICM HTTP(S)', false];
        if ($p >= 50000 && $p <= 59999 && $p % 100 === 13) return ['SAP start service', true];
        if ($p >= 30000 && $p <= 39999 && in_array($p % 100, [13, 15, 41, 44], true)) return ['SAP HANA', false];
        return ['puerto ' . $p, false];
    }

    /** Salida del playbook → ['uid', 'escucha' => [puerto => 1], 'muestras' => n, 'con' => [[local, remota, proceso, muestra], …], 'fin', 'error'] */
    public static function parsear(string $t): array
    {
        $r = ['uid' => null, 'escucha' => [], 'muestras' => 0, 'con' => [], 'fin' => str_contains($t, '##FIN'), 'error' => null];
        $sec = ''; $m = -1;
        foreach (preg_split('/\r?\n/', $t) as $l) {
            $l = trim($l); if ($l === '') continue;
            if (str_starts_with($l, "H\t")) { $x = explode("\t", $l, 3); if ($x[1] === 'error') $r['error'] = $x[2] ?? 'error'; elseif ($x[1] === 'uid') $r['uid'] = (int) ($x[2] ?? -1); continue; }
            if ($l === '##LISTEN') { $sec = 'L'; continue; }
            if (preg_match('/^##M (\d+)/', $l, $x)) { $sec = 'M'; $m = (int) $x[1]; $r['muestras']++; continue; }
            if ($l === '##FIN') break;
            if ($sec === 'L') { [, $p] = self::dir($l); if ($p) $r['escucha'][$p] = 1; }
            elseif ($sec === 'M') {
                $x = preg_split('/\s+/', $l);
                if (count($x) < 2) continue;
                $r['con'][] = [self::dir($x[0]), self::dir($x[1]), $x[2] ?? '', $m];
            }
        }
        ksort($r['escucha'], SORT_NUMERIC);
        return $r;
    }

    /** «ip:puerto» de ss (IPv4, [IPv6], ::ffff:IPv4, %interfaz, *) → [ip, puerto] */
    public static function dir(string $a): array
    {
        if (!preg_match('/^(.*):(\d+|\*)$/', $a, $m)) return ['', 0];
        $ip = trim($m[1], '[]');
        $ip = preg_replace('/%.*$/', '', $ip);
        if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $ip = substr($ip, 7);
        return [$ip === '*' ? '' : $ip, $m[2] === '*' ? 0 : (int) $m[2]];
    }

    private static function local(string $ip): bool { return $ip === '' || str_starts_with($ip, '127.') || $ip === '::1' || $ip === '0.0.0.0' || $ip === '::'; }

    public static function guardar(int $cuenta, ?int $corrida, array $s, ?string $crudo, ?string $error = null): int
    {
        $d = ['cuenta_id' => $cuenta, 'servidor_id' => $s['id'], 'corrida_id' => $corrida, 'host' => $s['hostname']];
        $p = $crudo !== null ? self::parsear($crudo) : null;
        if (!$p || !$p['fin'] || $p['error'] || !$p['muestras'])
            return DB::insert('dep_escaneos', $d + ['estado' => 'error', 'error' => mb_substr((string) ($p['error'] ?? $error ?? 'La salida vino incompleta'), 0, 1000)]);
        // Cada flujo una vez por foto: [dir|puerto_local|ip|puerto_remoto] => [veces, proceso]
        $f = [];
        foreach ($p['con'] as [[$li, $lp], [$ri, $rp], $proc, $m]) {
            if (!$lp || !$rp || self::local($ri) || $ri === $li) continue;
            $k = isset($p['escucha'][$lp]) ? "in|$lp|$ri|0" : "out|0|$ri|$rp";
            $f[$k]['m'][$m] = 1;
            if ($proc !== '') $f[$k]['p'] = $proc;
        }
        $ahora = date('Y-m-d H:i:s');
        return DB::transaccion(function () use ($d, $p, $f, $cuenta, $s, $ahora) {
            $nuevos = 0; $conProc = 0;
            $sel = DB::pdo()->prepare('SELECT id FROM dep_flujos WHERE cuenta_id = ? AND servidor_id = ? AND dir = ? AND puerto_local = ? AND ip_remota = ? AND puerto_remoto = ?');
            $ins = DB::pdo()->prepare('INSERT INTO dep_flujos (cuenta_id, servidor_id, dir, puerto_local, ip_remota, puerto_remoto, proceso, vistas, primera, ultima) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $upd = DB::pdo()->prepare('UPDATE dep_flujos SET vistas = vistas + ?, ultima = ?, proceso = COALESCE(?, proceso) WHERE id = ?');
            foreach ($f as $k => $v) {
                [$dir, $lp, $ri, $rp] = explode('|', $k);
                $n = count($v['m']); $proc = $v['p'] ?? null; if ($proc) $conProc++;
                $sel->execute([$cuenta, $s['id'], $dir, (int) $lp, $ri, (int) $rp]);
                if ($id = $sel->fetchColumn()) $upd->execute([$n, $ahora, $proc, $id]);
                else { $ins->execute([$cuenta, $s['id'], $dir, (int) $lp, $ri, (int) $rp, $proc, $n, $ahora, $ahora]); $nuevos++; }
            }
            return DB::insert('dep_escaneos', $d + ['estado' => 'ok', 'muestras' => $p['muestras'], 'flujos' => count($f), 'nuevos' => $nuevos, 'con_proceso' => $conProc,
                'escucha' => implode(',', array_keys($p['escucha']))]);
        });
    }

    /** Se olvidan los flujos que no se han vuelto a ver en 90 días y los escaneos viejos (se quedan 20 por servidor) */
    public static function podar(int $cuenta): void
    {
        DB::run("DELETE FROM dep_flujos WHERE cuenta_id = ? AND ultima < datetime('now','localtime','-90 days')", [$cuenta]);
        DB::run('DELETE FROM dep_escaneos WHERE id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM dep_escaneos WHERE cuenta_id = ?) WHERE n > 20)', [$cuenta]);
    }

    public static function ultimos(int $cuenta): array
    {
        return array_column(DB::all('SELECT e.* FROM dep_escaneos e JOIN (SELECT servidor_id, MAX(id) id FROM dep_escaneos WHERE cuenta_id = ? GROUP BY servidor_id) u ON u.id = e.id', [$cuenta]), null, 'servidor_id');
    }

    /** Fotos tomadas por servidor (todas las corridas): para decir «se vio en X de Y fotos» */
    public static function fotos(int $cuenta): array
    {
        return array_map('intval', array_column(DB::all("SELECT servidor_id, SUM(muestras) n FROM dep_escaneos WHERE cuenta_id = ? AND estado = 'ok' GROUP BY servidor_id", [$cuenta]), 'n', 'servidor_id'));
    }

    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        $muestras = max(2, min(30, (int) ($par['muestras'] ?? 6))); $pausa = 30;
        $todos = array_column(Descubrimiento::escaneables($cuenta), null, 'id');
        $sel = []; $saltados = [];
        foreach (array_unique(array_map('intval', $par['servidores'] ?? [])) as $id) {
            $s = $todos[$id] ?? null; if (!$s) continue;
            if ($s['motivo']) { $saltados[] = "{$s['hostname']}: {$s['motivo']}"; continue; }
            if ($s['prod'] && empty($par['prod'])) { $saltados[] = "{$s['hostname']}: producción sin autorización"; continue; }
            if (!$cred && $s['sin_cred']) { $saltados[] = "{$s['hostname']}: ninguna credencial ha entrado; escoge una"; continue; }
            $sel[$id] = $s;
        }
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'Dependencias: ningún servidor' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');
        $log('Dependencias en ' . count($sel) . " servidor(es): $muestras fotos de las conexiones, una cada {$pausa} s · solo lectura, no deja nada" . (!empty($par['sudo']) ? ' · con sudo si la credencial lo tiene (para ver el proceso)' : ''));
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_dep"; @mkdir("$dir/rep", 0700, true);
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $dir) {
            if ($fase === 'Revisando controles…') $fase = 'Tomando fotos de las conexiones…';
            Progreso::escribir($corrida, ['tipo' => 'dep', 'fase' => $fase, 'tareas' => 4, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $ok = 0; $tf = 0; $tn = 0;
        try {
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/dependencias/site.yml', BASE_PATH . '/ansible/dependencias', $dir,
                json_encode(['report_dir' => "$dir/rep", 'dep_muestras' => $muestras, 'dep_pausa' => $pausa, 'dep_sudo' => !empty($par['sudo'])]) . "\n", $log, $escribir, false);
            $escribir('Guardando…');
            foreach ($sel as $id => $s) {
                $f = "$dir/rep/s$id.txt";
                $crudo = is_file($f) ? (string) file_get_contents($f) : null;
                // Un servidor que no se pudo guardar no tumba la corrida: se anota y se sigue con los demás
                try { $eid = DB::reintentar(fn() => self::guardar($cuenta, $corrida, $s, $crudo, $crudo === null ? ($fallos[$id] ?? 'No se trajo la lectura (revisa el log de Ansible)') : null)); }
                catch (\Throwable $t) { $log("  ✖ {$s['hostname']}: no se pudo guardar: " . $t->getMessage()); continue; }
                $e = DB::one('SELECT * FROM dep_escaneos WHERE id = ?', [$eid]);
                if ($e['estado'] !== 'ok') { $log("  ✖ {$s['hostname']}: " . mb_substr((string) $e['error'], 0, 300)); continue; }
                $ok++; $tf += $e['flujos']; $tn += $e['nuevos'];
                $log("  ✔ {$s['hostname']}: {$e['flujos']} flujos en {$e['muestras']} fotos ({$e['nuevos']} nuevos)" . ($e['con_proceso'] < $e['flujos'] ? ' · ' . ($e['flujos'] - $e['con_proceso']) . ' sin proceso visible (sin sudo)' : ''));
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        try { DB::reintentar(fn() => self::podar($cuenta)); } catch (\Throwable $t) { $log('⚠ No se pudo podar el historial (se hace en la siguiente corrida): ' . $t->getMessage()); }
        if (array_filter($sel, fn($s) => $s['prod'])) Auth::evento('dep_produccion', 'Dependencias (solo lectura) en ' . count(array_filter($sel, fn($s) => $s['prod'])) . " servidor(es) de producción, corrida #$corrida");
        return "Dependencias: $ok de " . count($sel) . " servidor(es) · $tf flujos ($tn nuevos)" . (count($sel) - $ok ? ', ' . (count($sel) - $ok) . ' con error' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    /* ======================= Cruce y grafo ======================= */

    /** IP → servidor (ip_acceso, ips del SO y de VMware) */
    public static function indiceIps(int $cuenta): array
    {
        $r = [];
        foreach (DB::all("SELECT s.id, s.ip_acceso, s.ips, v.ips vips FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id WHERE s.cuenta_id = ? AND s.estado = 'activo'", [$cuenta]) as $s) {
            foreach ([$s['ip_acceso'], ...(json_decode((string) $s['ips'], true) ?: []), ...(json_decode((string) $s['vips'], true) ?: [])] as $ip)
                if ($ip && !self::local($ip)) $r[$ip] ??= (int) $s['id'];
        }
        return $r;
    }

    /** servidor_id => [puerto => producto] según el último Software descubierto */
    public static function productosPorPuerto(int $cuenta): array
    {
        $r = [];
        foreach (DB::all("SELECT servidor_id, producto, puertos FROM dsc_componentes WHERE escaneo_id IN (" . Descubrimiento::idsUltimos($cuenta) . ") AND COALESCE(puertos,'') <> ''") as $c)
            foreach (explode(',', $c['puertos']) as $p) if ((int) $p) $r[(int) $c['servidor_id']][(int) $p] ??= $c['producto'];
        return $r;
    }

    /**
     * Flujos unidos: el mismo flujo visto desde el cliente (out) y desde el servidor (in) cuenta una vez.
     * Cada flujo: origen (servidor o IP), destino (servidor o IP), puerto, servicio, proceso del cliente, fotos, primera/última, gestión, visto_desde.
     */
    public static function flujos(int $cuenta): array
    {
        $ips = self::indiceIps($cuenta); $pp = self::productosPorPuerto($cuenta);
        $srv = array_column(DB::all("SELECT id, hostname, ip_acceso FROM servidores WHERE cuenta_id = ? AND estado = 'activo'", [$cuenta]), null, 'id');
        $ipDe = []; foreach ($srv as $s) $ipDe[$s['id']] = $s['ip_acceso'];
        $r = [];
        foreach (DB::all('SELECT * FROM dep_flujos WHERE cuenta_id = ?', [$cuenta]) as $f) {
            $yo = (int) $f['servidor_id']; if (!isset($srv[$yo])) continue;
            $otro = $ips[$f['ip_remota']] ?? null;
            if ($f['dir'] === 'out') { $o = "s$yo"; $d = $otro ? "s$otro" : 'ip:' . $f['ip_remota']; $puerto = (int) $f['puerto_remoto']; $dst = $otro; $procCli = $f['proceso']; $procSrv = null; }
            else { $o = $otro ? "s$otro" : 'ip:' . $f['ip_remota']; $d = "s$yo"; $puerto = (int) $f['puerto_local']; $dst = $yo; $procCli = null; $procSrv = $f['proceso']; }
            if ($o === $d) continue;
            $k = "$o>$d:$puerto";
            $x = &$r[$k];
            $x ??= ['o' => $o, 'd' => $d, 'puerto' => $puerto, 'vistas' => 0, 'primera' => $f['primera'], 'ultima' => $f['ultima'], 'proc_cli' => null, 'proc_srv' => null, 'desde' => []];
            $x['vistas'] = max($x['vistas'], (int) $f['vistas']);
            $x['primera'] = min($x['primera'], $f['primera']); $x['ultima'] = max($x['ultima'], $f['ultima']);
            $x['proc_cli'] = $x['proc_cli'] ?: $procCli; $x['proc_srv'] = $x['proc_srv'] ?: $procSrv;
            $x['desde'][$f['dir'] === 'out' ? 'origen' : 'destino'] = 1;
            [$x['servicio'], $gest] = self::servicio($puerto, $dst ? ($pp[$dst] ?? null) : null);
            $x['gestion'] = $gest || ($x['proc_cli'] && preg_match(self::AGENTES, $x['proc_cli'])) || ($x['proc_srv'] && preg_match(self::AGENTES, $x['proc_srv']));
            unset($x);
        }
        $nom = fn($n) => str_starts_with($n, 's') ? ($srv[(int) substr($n, 1)]['hostname'] ?? $n) : substr($n, 3);
        foreach ($r as &$x) { $x['o_nombre'] = $nom($x['o']); $x['d_nombre'] = $nom($x['d']); $x['desde'] = array_keys($x['desde']); } unset($x);
        usort($r, fn($a, $b) => [$a['o_nombre'], $a['d_nombre'], $a['puerto']] <=> [$b['o_nombre'], $b['d_nombre'], $b['puerto']]);
        return $r;
    }

    /** Red /24 (o /64) de una IP externa: para no llenar el mapa de clientes sueltos */
    public static function red(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $o = explode('.', $ip); return "$o[0].$o[1].$o[2].0/24"; }
        return implode(':', array_slice(explode(':', $ip), 0, 4)) . '::/64';
    }

    /**
     * Grafo para el mapa (mismo formato que Mapa::datos, con ligas dirigidas y su detalle).
     * Filtros: gestion (incluir SSH, monitoreo, agentes…), srv (solo lo que toca a ese servidor, a 1 o 2 saltos), sitio, min (fotos mínimas).
     */
    public static function grafo(int $cuenta, array $f = []): array
    {
        $flujos = array_filter(self::flujos($cuenta), fn($x) => (!empty($f['gestion']) || !$x['gestion']) && $x['vistas'] >= max(1, (int) ($f['min'] ?? 1)));
        $info = []; foreach (Mapa::servidoresBase($cuenta) as $s) $info['s' . $s['id']] = $s;
        $roles = self::roles($cuenta);
        $sitio = trim((string) ($f['sitio'] ?? ''));
        if ($sitio !== '') $flujos = array_filter($flujos, fn($x) => ($info[$x['o']]['sitio'] ?? '') === $sitio || ($info[$x['d']]['sitio'] ?? '') === $sitio);
        // Externos agrupados por red
        $ext = fn($n) => str_starts_with($n, 'ip:') ? 'red:' . self::red(substr($n, 3)) : $n;
        if (!empty($f['srv'])) {
            $c = ['s' . (int) $f['srv'] => 1];
            for ($i = 0; $i < max(1, min(3, (int) ($f['saltos'] ?? 1))); $i++) {
                $n = $c;
                foreach ($flujos as $x) { if (isset($c[$x['o']]) && str_starts_with($x['o'], 's')) $n[$x['d']] = 1; if (isset($c[$x['d']]) && str_starts_with($x['d'], 's')) $n[$x['o']] = 1; }
                $c = $n;
            }
            $flujos = array_filter($flujos, fn($x) => isset($c[$x['o']]) && isset($c[$x['d']]));
        }
        $nodos = []; $ligas = [];
        $nodo = function (string $id) use (&$nodos, $info, $roles) {
            if (isset($nodos[$id])) return;
            if (isset($info[$id])) { $s = $info[$id]; $nodos[$id] = ['id' => $id, 't' => 'srv', 'c' => $roles[$s['id']] ?? 'otro', 'l' => $s['hostname'], 'h' => '/dependencias/servidor?id=' . $s['id'], 'sitio' => $s['sitio'], 'so' => $s['so'], 'prod' => $s['prod'], 'cve' => $s['cve'], 'sal' => $s['sal']]; }
            else $nodos[$id] = ['id' => $id, 't' => 'ext', 'l' => substr($id, 4), 'd' => 'Fuera del inventario (red)', 'ips' => []];
        };
        foreach ($flujos as $x) {
            $o = $ext($x['o']); $d = $ext($x['d']); if ($o === $d) continue;
            $nodo($o); $nodo($d);
            if (!isset($info[$o])) $nodos[$o]['ips'][substr($x['o'], 3)] = 1;
            if (!isset($info[$d])) $nodos[$d]['ips'][substr($x['d'], 3)] = 1;
            $k = "$o>$d";
            $ligas[$k] ??= [$o, $d, ['p' => [], 'v' => 0]];
            $ligas[$k][2]['p'][$x['puerto']] = $x['servicio'] . ' · ' . $x['puerto'] . ($x['proc_cli'] ? ' · ' . $x['proc_cli'] : '');
            $ligas[$k][2]['v'] = max($ligas[$k][2]['v'], $x['vistas']);
        }
        foreach ($flujos as $x) if (in_array((int) $x['puerto'], self::PUERTOS_ARCHIVOS, true)) { $d = $x['d']; if (isset($nodos[$d]) && ($nodos[$d]['c'] ?? '') === 'otro') $nodos[$d]['c'] = 'arch'; }
        foreach ($nodos as &$n) if ($n['t'] === 'ext') { $n['d'] = count($n['ips']) . ' IP fuera del inventario: ' . implode(', ', array_slice(array_keys($n['ips']), 0, 8)) . (count($n['ips']) > 8 ? '…' : ''); unset($n['ips']); } unset($n);
        $deg = []; foreach ($ligas as [$a, $b]) { $deg[$a] = ($deg[$a] ?? 0) + 1; $deg[$b] = ($deg[$b] ?? 0) + 1; }
        foreach ($ligas as &$l) $l[2]['p'] = array_values($l[2]['p']); unset($l);
        return ['nodos' => array_values(array_map(fn($n) => $n + ['k' => $deg[$n['id']] ?? 0], $nodos)), 'ligas' => array_values($ligas), 'flujos' => count($flujos), 'fl' => array_values($flujos)];
    }

    /** Nombre y color (variable CSS) de cada función; lo de fuera del inventario va en gris */
    public const TIPOS = ['abap' => ['SAP ABAP', 'var(--sg-1)'], 'java' => ['SAP Java', 'var(--sg-2)'], 'bd' => ['Base de datos', 'var(--sg-3)'], 'web' => ['Web y aplicaciones', 'var(--sg-4)'],
        'arch' => ['Archivos (NFS / SMB)', 'var(--sg-5)'], 'otro' => ['Otro o sin descubrir', 'var(--sg-tinta2)'], 'srv' => ['Servidor', 'var(--sg-1)'], 'ext' => ['Fuera del inventario', 'var(--sg-neutro)']];

    /** Función de cada punto de los flujos (sNNN o ip:…): la de Software descubierto; si atiende NFS/SMB y no se sabe, «archivos» */
    public static function funciones(int $cuenta, array $flujos): array
    {
        $roles = self::roles($cuenta); $r = [];
        foreach ($flujos as $x) foreach (['o', 'd'] as $k) $r[$x[$k]] ??= str_starts_with($x[$k], 's') ? ($roles[(int) substr($x[$k], 1)] ?? 'otro') : 'ext';
        foreach ($flujos as $x) if (in_array((int) $x['puerto'], self::PUERTOS_ARCHIVOS, true) && $r[$x['d']] === 'otro') $r[$x['d']] = 'arch';
        return $r;
    }

    /** Servicio sin el detalle de instancia: «SAP NetWeaver AS ABAP · gateway 00» → «SAP gateway»; para agrupar en la cadena de consumo */
    public static function servicioCorto(string $s): string
    {
        if (preg_match('/·\s*(gateway|dispatcher|message server|ICM HTTPS?|ICM HTTP|sapstartsrv HTTPS?|sapstartsrv)/i', $s, $m)) return 'SAP ' . strtolower($m[1]);
        if (preg_match('/^SAP (gateway|dispatcher)/i', $s, $m)) return 'SAP ' . strtolower($m[1]);
        return trim(preg_replace('/\s*\((instancia|instance)[^)]*\)|\s+\d{2}$/i', '', $s));
    }

    /**
     * Resumen para el encabezado del mapa: mosaicos, cadena de consumo (función del cliente → servicio → servidor que lo atiende)
     * y los rankings de servicios y servidores de los que más se depende. $fl = flujos ya filtrados (grafo()['fl']).
     */
    public static function panorama(int $cuenta, array $fl): array
    {
        $fn = self::funciones($cuenta, $fl);
        $info = []; foreach (Mapa::servidoresBase($cuenta) as $x) $info['s' . $x['id']] = $x;
        $nom = []; foreach ($fl as $x) { $nom[$x['o']] = $x['o_nombre']; $nom[$x['d']] = $x['d_nombre']; }
        $consSrv = []; $consServ = []; $prov = []; $ext = []; $redes = []; $cruces = []; $nuevas = array_fill(0, 30, 0);
        $hoy = strtotime('today');
        foreach ($fl as $x) {
            $sv = self::servicioCorto($x['servicio']);
            $consSrv[$x['d']][$x['o']] = 1; $consServ[$sv][$x['o']] = 1; $prov[$sv][$x['d']] = 1;
            foreach (['o', 'd'] as $k) if (!str_starts_with($x[$k], 's')) { $ip = substr($x[$k], 3); $ext[$ip] = 1; $redes[self::red($ip)] = 1; }
            $po = $info[$x['o']]['prod'] ?? null; $pd = $info[$x['d']]['prod'] ?? null;
            if ($po !== null && $pd !== null && (bool) $po !== (bool) $pd) $cruces[] = $x;
            $dias = (int) floor(($hoy - strtotime(substr($x['primera'], 0, 10))) / 86400);
            if ($dias >= 0 && $dias < 30) $nuevas[29 - $dias]++;
        }
        $top = function (array $m, int $n) { uasort($m, fn($a, $b) => count($b) <=> count($a)); return array_slice($m, 0, $n, true); };
        $srvTop = $top($consSrv, 10); $servTop = $top($consServ, 10);
        $conExt = count(array_filter($fl, fn($x) => !str_starts_with($x['o'], 's') || !str_starts_with($x['d'], 's')));

        // Cadena de consumo: 3 columnas; servicios y servidores fuera del top se juntan en «Otros»
        $SV = array_keys($top($consServ, 7)); $DS = array_keys($top($consSrv, 9));
        $nodos = []; $ligas = [];
        $nodo = function (string $id, string $l, int $col, string $c, ?string $h = null) use (&$nodos) { $nodos[$id] ??= ['id' => $id, 'l' => $l, 'col' => $col, 'c' => $c] + ($h ? ['h' => $h] : []); };
        $liga = function (string $a, string $b) use (&$ligas) { $k = "$a>$b"; $ligas[$k] ??= ['s' => $a, 't' => $b, 'v' => 0]; $ligas[$k]['v']++; };
        foreach ($fl as $x) {
            $f = $fn[$x['o']]; $sv = self::servicioCorto($x['servicio']);
            $a = "f:$f"; $nodo($a, self::TIPOS[$f][0], 0, self::TIPOS[$f][1]);
            $b = in_array($sv, $SV, true) ? "v:$sv" : 'v:_'; $nodo($b, $b === 'v:_' ? 'Otros servicios' : $sv, 1, 'var(--sg-tinta2)');
            if (in_array($x['d'], $DS, true)) { $fd = $fn[$x['d']]; $c = "d:{$x['d']}"; $nodo($c, $nom[$x['d']], 2, self::TIPOS[$fd][1], str_starts_with($x['d'], 's') ? '/dependencias/servidor?id=' . (int) substr($x['d'], 1) : null); }
            else { $c = 'd:_'; $nodo($c, 'Otros destinos', 2, 'var(--sg-neutro)'); }
            $liga($a, $b); $liga($b, $c);
        }
        $masDep = array_key_first($srvTop);
        return [
            'nuevas' => $nuevas, 'servicios' => count(array_filter(array_keys($consServ), fn($k) => !str_starts_with($k, 'puerto '))), 'sinNombre' => count(array_filter(array_keys($consServ), fn($k) => str_starts_with($k, 'puerto '))), 'ext' => count($ext), 'redes' => count($redes), 'conExt' => $conExt, 'cruces' => $cruces,
            'masDep' => $masDep ? ['id' => $masDep, 'l' => $nom[$masDep], 'n' => count($srvTop[$masDep])] : null,
            'servTop' => array_map(fn($k, $v) => ['label' => $k, 'value' => count($v), 'nota' => count($prov[$k]) . ' servidor(es) lo atienden'], array_keys($servTop), $servTop),
            'srvTop' => array_map(fn($k, $v) => ['label' => $nom[$k], 'value' => count($v), 'c' => $fn[$k], 'h' => str_starts_with($k, 's') ? '/dependencias/servidor?id=' . (int) substr($k, 1) : null], array_keys($srvTop), $srvTop),
            'cadena' => ['nodos' => array_values($nodos), 'ligas' => array_values($ligas)],
        ];
    }

    /** Moño de impacto de un servidor: quién lo consume → por qué servicio entra → él → por qué servicio sale → de quién depende */
    public static function mono(int $cuenta, int $sid, array $imp, string $host): array
    {
        $fn = self::funciones($cuenta, array_merge($imp['dependen'], $imp['depende']));
        $yo = "s$sid"; $nodos = [$yo => ['id' => $yo, 'l' => $host, 'col' => 2, 'c' => 'var(--sg-tinta)']]; $ligas = [];
        $liga = function (string $a, string $b) use (&$ligas) { $k = "$a>$b"; $ligas[$k] ??= ['s' => $a, 't' => $b, 'v' => 0]; $ligas[$k]['v']++; };
        $agrupa = function (array $ls, string $lado, int $max) { $c = []; foreach ($ls as $x) $c[$x[$lado]] = ($c[$x[$lado]] ?? 0) + 1; arsort($c); return array_slice(array_keys($c), 0, $max); };
        $punto = function (array $x, string $lado, int $col, array $top) use (&$nodos, $fn) {
            $id = $x[$lado];
            if (!in_array($id, $top, true)) { $k = $col === 0 ? 'o:_' : 'd:_'; $nodos[$k] ??= ['id' => $k, 'l' => $col === 0 ? 'Otros orígenes' : 'Otros destinos', 'col' => $col, 'c' => 'var(--sg-neutro)']; return $k; }
            $nodos[$id] ??= ['id' => $id, 'l' => $x[$lado . '_nombre'], 'col' => $col, 'c' => self::TIPOS[$fn[$id] ?? 'ext'][1]] + (str_starts_with($id, 's') ? ['h' => '/dependencias/servidor?id=' . (int) substr($id, 1)] : []);
            return $id;
        };
        $tO = $agrupa($imp['dependen'], 'o', 12); $tD = $agrupa($imp['depende'], 'd', 12);
        foreach ($imp['dependen'] as $x) { $sv = 'e:' . self::servicioCorto($x['servicio']); $nodos[$sv] ??= ['id' => $sv, 'l' => substr($sv, 2) . ' · ' . $x['puerto'], 'col' => 1, 'c' => 'var(--sg-tinta2)']; $liga($punto($x, 'o', 0, $tO), $sv); $liga($sv, $yo); }
        foreach ($imp['depende'] as $x) { $sv = 's:' . self::servicioCorto($x['servicio']); $nodos[$sv] ??= ['id' => $sv, 'l' => substr($sv, 2), 'col' => 3, 'c' => 'var(--sg-tinta2)']; $liga($yo, $sv); $liga($sv, $punto($x, 'd', 4, $tD)); }
        return ['nodos' => array_values($nodos), 'ligas' => array_values($ligas)];
    }

    /** Impacto de un servidor: de qué depende (sale) y quién depende de él (entra), por servicio */
    public static function impacto(int $cuenta, int $sid, bool $gestion = false): array
    {
        $r = ['depende' => [], 'dependen' => []];
        foreach (self::flujos($cuenta) as $x) {
            if (!$gestion && $x['gestion']) continue;
            if ($x['o'] === "s$sid") $r['depende'][] = $x;
            if ($x['d'] === "s$sid") $r['dependen'][] = $x;
        }
        return $r;
    }
}
