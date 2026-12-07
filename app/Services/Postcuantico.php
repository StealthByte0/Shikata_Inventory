<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Preparación postcuántica del SSH de la flota (SOLO LECTURA, sin iniciar sesión).
 * bin/ssh_pq.py lee lo que cada sshd anuncia antes de pedir usuario (KEXINIT) y aquí se clasifica:
 *  - híbrido: ofrece ML-KEM-768 + X25519 o sntrup761 + X25519 (seguro hoy y contra «guardar hoy, descifrar mañana»)
 *  - clásico: solo curve25519 / ECDH / DH (lo que se capture hoy podría descifrarse con una computadora cuántica)
 * y además los algoritmos débiles que conviene apagar (SHA-1, CBC, MD5, DH de 1024 bits…).
 */
class Postcuantico
{
    /** Intercambios híbridos postcuánticos (clásico + postcuántico juntos: si uno falla, el otro protege) */
    public const HIBRIDOS = [
        'mlkem768x25519-sha256' => 'ML-KEM-768 + X25519 (estándar NIST FIPS 203)',
        'mlkem768nistp256-sha256' => 'ML-KEM-768 + ECDH P-256',
        'mlkem1024nistp384-sha384' => 'ML-KEM-1024 + ECDH P-384',
        'sntrup761x25519-sha512' => 'sntrup761 + X25519',
        'sntrup761x25519-sha512@openssh.com' => 'sntrup761 + X25519',
    ];

    public const NIVELES = [
        'hibrido' => ['Híbrido postcuántico', 'success', 'shield-check'],
        'clasico' => ['Solo clásico', 'warning', 'shield-exclamation'],
        'error'   => ['Sin respuesta', 'secondary', 'plug'],
    ];

    /** [tipo, patrón, por qué] de lo que se considera débil */
    private const DEBILES = [
        ['kex', '/^diffie-hellman-group1-sha1$/', 'DH de 1024 bits con SHA-1'],
        ['kex', '/^diffie-hellman-group(14|-exchange)-sha1$/', 'intercambio con SHA-1'],
        ['kex', '/^gss-.*sha1/', 'GSSAPI con SHA-1'],
        ['hostkey', '/^ssh-dss$/', 'DSA (1024 bits)'],
        ['hostkey', '/^ssh-rsa$/', 'firma RSA con SHA-1'],
        ['cifrado', '/-cbc(@|$)|^3des|^arcfour|^blowfish|^cast128/', 'cifrado en modo CBC u obsoleto'],
        ['mac', '/md5|ripemd|-96(@|$)|^hmac-sha1|^umac-64/', 'MAC débil (MD5, SHA-1 o de 64 bits)'],
    ];

    public const TIPOS_DEBIL = ['kex' => 'Intercambio', 'hostkey' => 'Llave de host', 'cifrado' => 'Cifrado', 'mac' => 'MAC'];

    // ------------------------------------------------------------------ clasificación

    /** Orden de preferencia del cliente SSH de Shikata (ssh -G): el primero que también ofrezca el servidor es el que se usa */
    public static function clienteKex(): array
    {
        static $l = null;
        if ($l !== null) return $l;
        exec('ssh -G shikata-pq.invalid 2>/dev/null', $o);
        foreach ($o as $x) if (str_starts_with($x, 'kexalgorithms ')) return $l = explode(',', trim(substr($x, 14)));
        return $l = [];
    }

    public static function version(?string $banner): ?string
    {
        return $banner && preg_match('/OpenSSH[_-]([\d.]+(p\d+)?)/i', $banner, $m) ? $m[1] : null;
    }

    public static function clasificar(array $r): array
    {
        $kex = $r['kex'] ?? [];
        $hib = array_values(array_filter($kex, fn($k) => isset(self::HIBRIDOS[$k])));
        $neg = null;
        foreach (self::clienteKex() as $k) if (in_array($k, $kex, true)) { $neg = $k; break; }
        $deb = [];
        foreach (['kex' => $kex, 'hostkey' => $r['hostkey'] ?? [], 'cifrado' => $r['cifrados'] ?? [], 'mac' => $r['macs'] ?? []] as $t => $l)
            foreach ($l as $a) foreach (self::DEBILES as [$tt, $re, $por]) if ($tt === $t && preg_match($re, $a)) { $deb[] = [$t, $a, $por]; break; }
        return ['nivel' => $hib ? 'hibrido' : 'clasico', 'hibridos' => $hib, 'negociado' => $neg, 'debiles' => $deb, 'version' => self::version($r['banner'] ?? null)];
    }

    /** Qué hacer con un servidor, en palabras */
    public static function recomendacion(array $e): string
    {
        if ($e['estado'] !== 'ok') return 'Revisa que el puerto SSH responda desde el bastión.';
        $v = (string) $e['version']; $deb = json_decode((string) $e['debiles'], true) ?: [];
        $t = [];
        if ($e['nivel'] === 'clasico') {
            if ($v !== '' && version_compare(preg_replace('/p\d+$/', '', $v), '9.0', '<'))
                $t[] = "OpenSSH $v no soporta intercambio postcuántico: hace falta una versión del sistema operativo que traiga OpenSSH 9.9 o superior (ML-KEM).";
            else $t[] = "OpenSSH $v sí lo soporta pero está apagado por configuración: agrega mlkem768x25519-sha256 (y sntrup761x25519-sha512) al inicio de KexAlgorithms o en la política criptográfica del sistema.";
        } elseif (!in_array($e['negociado'], ['mlkem768x25519-sha256', 'mlkem768nistp256-sha256', 'mlkem1024nistp384-sha384'], true)) {
            $t[] = 'Ya es híbrido. Cuando se pueda, prefiere ML-KEM (estándar NIST) sobre sntrup761.';
        }
        if ($deb) $t[] = 'Quita ' . count($deb) . ' algoritmo(s) débil(es) de sshd_config o de la política criptográfica: ' . implode(', ', array_unique(array_column($deb, 1))) . '.';
        return $t ? implode(' ', $t) : 'Bien: intercambio híbrido postcuántico y sin algoritmos débiles.';
    }

    // ------------------------------------------------------------------ datos

    /** Servidores que se pueden revisar (cualquiera con IP; GCP llega por IAP y por ahora queda fuera) */
    public static function candidatos(int $cuenta): array
    {
        $r = [];
        foreach (Descubrimiento::escaneables($cuenta) as $s) {
            $s['motivo_pq'] = !$s['ip_acceso'] ? 'sin IP' : ($s['g_id'] ? 'GCP (por IAP): aún no' : null);
            $r[] = $s;
        }
        return $r;
    }

    public static function ultimos(int $cuenta): array
    {
        return array_column(DB::all('SELECT e.* FROM pqc_escaneos e WHERE e.cuenta_id = ? AND e.id = (SELECT MAX(id) FROM pqc_escaneos x WHERE x.servidor_id = e.servidor_id AND x.cuenta_id = e.cuenta_id)', [$cuenta]), null, 'servidor_id');
    }

    private static function guardar(int $cuenta, ?int $corrida, array $s, array $r): array
    {
        $d = ['cuenta_id' => $cuenta, 'servidor_id' => (int) $s['id'], 'corrida_id' => $corrida, 'host' => $s['hostname'] ?: $s['vm'], 'ip' => $s['ip_acceso']];
        if (empty($r['ok'])) $d += ['estado' => 'error', 'error' => mb_substr((string) ($r['error'] ?? 'sin respuesta'), 0, 500), 'banner' => $r['banner'] ?? null, 'nivel' => 'error'];
        else {
            $c = self::clasificar($r);
            $d += ['estado' => 'ok', 'banner' => $r['banner'], 'version' => $c['version'], 'nivel' => $c['nivel'], 'negociado' => $c['negociado'],
                   'kex' => json_encode($r['kex']), 'hostkey' => json_encode($r['hostkey']), 'cifrados' => json_encode($r['cifrados']), 'macs' => json_encode($r['macs']),
                   'debiles' => json_encode($c['debiles'], JSON_UNESCAPED_UNICODE)];
        }
        DB::insert('pqc_escaneos', $d);
        // se guardan los últimos 20 de cada servidor
        DB::run('DELETE FROM pqc_escaneos WHERE servidor_id = ? AND cuenta_id = ? AND id NOT IN (SELECT id FROM pqc_escaneos WHERE servidor_id = ? AND cuenta_id = ? ORDER BY id DESC LIMIT 20)', [$s['id'], $cuenta, $s['id'], $cuenta]);
        return $d;
    }

    /** Comando que lleva a host:puerto por el bastión (mismo camino que Ansible), con una sola conexión al bastión para todos */
    private static function via(?array $b): ?array
    {
        if (!$b) return null;
        $mux = ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', '-o', 'ControlMaster=auto', '-o', 'ControlPath=' . Conexion::tmp() . '/pq-%C', '-o', 'ControlPersist=120'];
        if ($b['modo'] === 'alias') return array_merge(['ssh'], $mux, ['-W', '%h:%p', $b['alias']]);
        if ($b['auth'] !== 'llave' || !empty($b['passphrase'])) throw new \RuntimeException('Bastión manual con contraseña o passphrase: usa un bastión con llave sin passphrase o un alias.');
        return array_merge(['ssh', '-F', '/dev/null', '-i', $b['llave_path'], '-o', 'IdentitiesOnly=yes', '-o', 'StrictHostKeyChecking=accept-new',
            '-o', 'UserKnownHostsFile=' . BASE_PATH . '/storage/known_hosts', '-p', (string) $b['puerto']], $mux, ['-W', '%h:%p', $b['usuario'] . '@' . $b['host']]);
    }

    /** Corrida tipo «pqc» (desde Trabajos / Programaciones) */
    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $todos = array_column(self::candidatos($cuenta), null, 'id');
        $sel = []; $salt = [];
        foreach (array_unique(array_map('intval', $par['servidores'] ?? [])) as $id) {
            $s = $todos[$id] ?? null; if (!$s) continue;
            if ($s['motivo_pq']) { $salt[] = "{$s['hostname']}: {$s['motivo_pq']}"; continue; }
            if ($s['prod'] && empty($par['prod'])) { $salt[] = "{$s['hostname']}: producción sin autorización"; continue; }
            $sel[$id] = $s;
        }
        $log('Preparación postcuántica de ' . count($sel) . ' servidor(es) · solo lectura: no inicia sesión, solo lee lo que el SSH anuncia antes de pedir usuario');
        foreach ($salt as $x) $log("  · se salta $x");
        if (!$sel) return 'Postcuántico: ningún servidor para revisar';
        // Camino: el bastión de la credencial que entra a cada servidor (o el elegido, o directo)
        $cx = new Conexion();
        $credB = array_column(DB::all('SELECT id, bastion_id FROM credenciales WHERE cuenta_id = ?', [$cuenta]), 'bastion_id', 'id');
        $defB = (int) DB::val('SELECT id FROM bastiones WHERE cuenta_id = ? ORDER BY id LIMIT 1', [$cuenta]) ?: null;
        $modo = $par['camino'] ?? 'auto';
        $vias = []; $hosts = [];
        foreach ($sel as $id => $s) {
            $bid = $modo === 'directo' ? null : ($modo === 'auto' ? ((int) ($credB[$s['credencial_id']] ?? 0) ?: ($s['credencial_id'] ? null : $defB)) : (int) $modo);
            if ($bid && !array_key_exists($bid, $vias)) $vias[$bid] = self::via($cx->bastion($bid));
            $hosts[] = ['id' => $id, 'ip' => $s['ip_acceso'], 'puerto' => 22, 'via' => $bid ? $vias[$bid] : null];
        }
        $prog = BASE_PATH . "/storage/corridas/$corrida.prog";
        Progreso::escribir($corrida, ['tipo' => 'pqc', 'fase' => 'Leyendo el SSH de cada servidor…', 'total' => count($hosts)]);
        $p = proc_open([Conexion::python(), BASE_PATH . '/bin/ssh_pq.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => getenv('PATH'), 'HOME' => getenv('HOME') ?: '/tmp']);
        if (!is_resource($p)) throw new \RuntimeException('No se pudo ejecutar bin/ssh_pq.py');
        fwrite($pipes[0], json_encode(['hosts' => $hosts, 'hilos' => (int) ($par['hilos'] ?? 10), 'timeout' => 15])); fclose($pipes[0]);
        $n = ['hibrido' => 0, 'clasico' => 0, 'error' => 0]; $deb = 0;
        while (($l = fgets($pipes[1])) !== false) {
            $r = json_decode($l, true); if (!$r || !isset($sel[$r['id']])) continue;
            $d = self::guardar($cuenta, $corrida ?: null, $sel[$r['id']], $r);
            $n[$d['nivel']]++; $nd = $d['estado'] === 'ok' ? count(json_decode($d['debiles'], true)) : 0; if ($nd) $deb++;
            $log($d['estado'] !== 'ok' ? "  ✖ {$d['host']}: {$d['error']}"
                : ($d['nivel'] === 'hibrido' ? '  ✔' : '  ⚠') . " {$d['host']}: OpenSSH {$d['version']} · " . self::NIVELES[$d['nivel']][0] . ($d['negociado'] ? " (usa {$d['negociado']})" : '') . ($nd ? " · $nd débil(es)" : ''));
        }
        $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        if (trim($err) !== '') $log('  stderr: ' . mb_substr(trim($err), 0, 500));
        if (!empty($par['programacion_id']) && array_filter($sel, fn($s) => $s['prod'])) Auth::log(null, 'programador', 'pqc_produccion', 'Revisión postcuántica (solo lectura, sin sesión) en ' . count(array_filter($sel, fn($s) => $s['prod'])) . " servidor(es) de producción, corrida #$corrida");
        return sprintf('Postcuántico: %d de %d servidor(es) · %d híbridos · %d solo clásicos · %d con algoritmos débiles · %d sin respuesta',
            $n['hibrido'] + $n['clasico'], count($hosts), $n['hibrido'], $n['clasico'], $deb, $n['error']);
    }

    // ------------------------------------------------------------------ reporte

    public static function reporte(int $cuenta): array
    {
        $ult = self::ultimos($cuenta);
        $map = Descubrimiento::mapa($cuenta);
        $cand = array_column(self::candidatos($cuenta), null, 'id');
        $n = ['hibrido' => 0, 'clasico' => 0, 'error' => 0]; $conDeb = 0;
        $col = ['hibrido' => 'success', 'clasico' => 'warning', 'error' => 'dark'];
        $fil = []; $deb = [];
        foreach ($ult as $sid => $e) {
            $n[$e['nivel']]++;
            $m = $map[$sid] ?? ['sitio' => '', 'prod' => false];
            $h = $e['host'] . ($m['prod'] ? ' (PROD)' : '');
            $d = json_decode((string) $e['debiles'], true) ?: []; if ($d) $conDeb++;
            $fil[] = [$h, $m['sitio'], (string) ($cand[$sid]['so_version'] ?? ''), $e['version'] ? 'OpenSSH ' . $e['version'] : '', ['t' => self::NIVELES[$e['nivel']][0], 'c' => $col[$e['nivel']]],
                      $e['estado'] === 'ok' ? (string) $e['negociado'] : (string) $e['error'], (string) count($d), self::recomendacion($e)];
            foreach ($d as [$t, $a, $por]) $deb[] = [$h, $m['sitio'], self::TIPOS_DEBIL[$t] ?? $t, $a, $por];
        }
        $orden = [self::NIVELES['clasico'][0] => 0, self::NIVELES['error'][0] => 1, self::NIVELES['hibrido'][0] => 2];   // primero lo que hay que atender
        usort($fil, fn($a, $b) => [$orden[$a[4]['t']], $a[0]] <=> [$orden[$b[4]['t']], $b[0]]);
        $f = array_column($ult, 'fecha');
        return ['titulo' => 'Preparación postcuántica del SSH',
            'subtitulo' => count($ult) . ' servidor(es) · ' . ($f ? substr(min($f), 0, 16) . ' al ' . substr(max($f), 0, 16) : '—') . ' · solo lectura, sin iniciar sesión',
            'resumen' => [['Servidores', (string) count($ult), 'primary'], ['Híbrido postcuántico', (string) $n['hibrido'], 'success'], ['Solo clásico', (string) $n['clasico'], 'warning'],
                          ['Con algoritmos débiles', (string) $conDeb, 'danger'], ['Sin respuesta', (string) $n['error'], 'secondary']],
            'secciones' => [
                ['titulo' => 'Por servidor', 'nota' => 'Híbrido = el SSH ofrece ML-KEM o sntrup761 junto con X25519: protege la sesión aunque mañana exista una computadora cuántica. «Intercambio que usa Shikata» es el que negocia su cliente SSH con ese servidor.',
                 'columnas' => [['Servidor', 14], ['Sitio', 9], ['SO', 6], ['SSH', 10], ['Nivel', 11], ['Intercambio que usa Shikata / error', 18], ['Débiles', 6], ['Qué hacer', 40]], 'filas' => $fil],
                ['titulo' => 'Algoritmos débiles anunciados', 'nota' => 'Conviene quitarlos de sshd_config o de la política criptográfica del sistema.',
                 'columnas' => [['Servidor', 16], ['Sitio', 10], ['Tipo', 12], ['Algoritmo', 26], ['Por qué', 30]], 'filas' => $deb],
            ]];
    }
}
