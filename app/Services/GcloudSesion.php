<?php
namespace App\Services;

use App\Core\Secreto;

/**
 * Identidad de Google de cada conexión GCP, independiente del gcloud del servidor:
 *  - «usuario»: cuenta de Google con sesión propia en storage/gcloud/conexion_N (CLOUDSDK_CONFIG). Se inicia desde la app:
 *      iniciar() arranca «gcloud auth login CUENTA --no-launch-browser» y devuelve la liga; codigo() le pasa el código de verificación.
 *  - «service_account»: la llave JSON (cifrada en la base) se activa en una configuración temporal que se borra al terminar.
 * Así cada instalación (y cada conexión) usa sus propias credenciales.
 */
class GcloudSesion
{
    public static function dir(array $c): string { return BASE_PATH . '/storage/gcloud/conexion_' . (int) $c['id']; }
    private static function dirLogin(array $c): string { return self::dir($c) . '/login'; }

    private static function base(array $c): array
    {
        $e = ['HOME' => getenv('HOME') ?: '/tmp', 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'CLOUDSDK_CORE_DISABLE_PROMPTS' => '1'];
        if ($ca = self::caConexion($c)) $e['CLOUDSDK_CORE_CUSTOM_CA_CERTS_FILE'] = $ca;
        return $e;
    }

    /**
     * Certificados que cargó la persona en la conexión (p. ej. la CA del proxy con inspección SSL) SUMADOS a los del sistema:
     * gcloud usa un solo archivo y reemplaza su almacén, así que se arma uno combinado en la carpeta de la conexión.
     */
    private static function caConexion(array $c): ?string
    {
        $base = self::ca();
        if (empty($c['ca_pem']) || empty($c['id'])) return $base;
        $d = self::dir($c); if (!is_dir($d)) { $old = umask(0077); @mkdir($d, 0700, true); umask($old); }
        $f = "$d/ca_bundle.pem";
        $txt = ($base ? (string) file_get_contents($base) . "\n" : '') . "# Cargados en Shikata\n" . $c['ca_pem'] . "\n";
        if (!is_file($f) || md5_file($f) !== md5($txt)) file_put_contents($f, $txt);
        return $f;
    }

    /**
     * Valida y normaliza certificados (PEM con uno o varios, o un .cer/.crt binario DER).
     * @return array{0: ?string, 1: array<int,string>, 2: ?string}  [PEM normalizado, descripción de cada uno, error]
     */
    public static function leerCertificados(string $txt): array
    {
        if (!str_contains($txt, '-----BEGIN CERTIFICATE-----'))   // DER binario → PEM
            $txt = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($txt), 64, "\n") . "-----END CERTIFICATE-----\n";
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $txt, $m);
        if (!$m[0]) return [null, [], 'No encontré ningún certificado (se espera .crt, .pem o .cer).'];
        $pem = []; $desc = [];
        foreach ($m[0] as $i => $c) {
            $x = @openssl_x509_parse($c);
            if (!$x) return [null, [], 'El certificado #' . ($i + 1) . ' no es válido.'];
            $pem[] = $c;
            $desc[] = ($x['subject']['CN'] ?? $x['name']) . ' · vence ' . date('Y-m-d', $x['validTo_time_t']) . ($x['validTo_time_t'] < time() ? ' (VENCIDO)' : '');
        }
        return [implode("\n", $pem), $desc, null];
    }

    /** Descripción de los certificados ya cargados en la conexión */
    public static function describir(?string $pem): array { return $pem ? self::leerCertificados($pem)[1] : []; }

    /** Almacén de CAs para gcloud: el de config (gcloud_ca) o el del sistema, que incluye la CA de un proxy con inspección SSL si está instalada */
    public static function ca(): ?string
    {
        $c = \App\Core\Config::get('gcloud_ca');
        if ($c === '') return null;
        foreach ($c ? [$c] : ['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem'] as $f) if (is_readable($f)) return $f;
        return null;
    }

    /**
     * Entorno para correr gcloud con la identidad de la conexión.
     * @return array{0: array, 1: callable, 2: ?string}  [env, limpiar(), error]
     */
    public static function abrir(array $c): array
    {
        $env = self::base($c); $nada = fn() => null;
        if (($c['auth'] ?? '') === 'service_account') {
            $json = Secreto::descifrar($c['llave_sa'] ?? null);
            if (!$json) return [$env, $nada, 'La conexión es por service account pero no tiene la llave JSON cargada.'];
            $tmp = BASE_PATH . '/storage/gcloud/tmp_' . bin2hex(random_bytes(6)); $old = umask(0077); @mkdir($tmp, 0700, true);
            file_put_contents("$tmp/sa.json", $json); umask($old);
            $env['CLOUDSDK_CONFIG'] = "$tmp/cfg";
            $limpiar = fn() => exec('rm -rf ' . escapeshellarg($tmp));
            exec('timeout 60 ' . self::prefijo($env) . escapeshellarg((string) Gcp::gcloud()) . ' auth activate-service-account --key-file '
                 . escapeshellarg("$tmp/sa.json") . ' --quiet 2>&1', $o, $rc);
            @unlink("$tmp/sa.json");
            if ($rc !== 0) { $limpiar(); return [$env, $nada, 'No se pudo activar la service account: ' . mb_substr(trim(implode(' ', $o)), 0, 300)]; }
            return [$env, $limpiar, null];
        }
        $d = self::dir($c); if (!is_dir($d)) { $old = umask(0077); @mkdir($d, 0700, true); umask($old); }
        $env['CLOUDSDK_CONFIG'] = $d;
        if (empty($c['cuenta_google'])) return [$env, $nada, 'La conexión no tiene cuenta de Google: captúrala en la conexión e inicia sesión.'];
        return [$env, $nada, null];
    }

    /** Prefijo de shell con la identidad (para el ProxyCommand de ssh) */
    public static function prefijo(array $env): string
    {
        return 'env CLOUDSDK_CONFIG=' . escapeshellarg($env['CLOUDSDK_CONFIG']) . ' CLOUDSDK_CORE_DISABLE_PROMPTS=1 '
             . (isset($env['CLOUDSDK_CORE_CUSTOM_CA_CERTS_FILE']) ? 'CLOUDSDK_CORE_CUSTOM_CA_CERTS_FILE=' . escapeshellarg($env['CLOUDSDK_CORE_CUSTOM_CA_CERTS_FILE']) . ' ' : '');
    }

    private static function cacheF(array $c): string { return BASE_PATH . '/storage/cache/gses_' . (int) $c['id'] . '.json'; }
    /** Olvida el estado guardado (al iniciar sesión, cambiar o borrar la conexión) */
    public static function olvidar(array $c): void { @unlink(self::cacheF($c)); }

    /**
     * Estado para pintar en pantalla: reusa el último resultado (5 min si la sesión sirve, 1 min si falló)
     * para no correr gcloud en cada página; sin red gcloud tarda hasta su límite en contestar.
     */
    public static function estadoRapido(array $c): array
    {
        $f = self::cacheF($c);
        if (is_file($f) && ($r = json_decode((string) file_get_contents($f), true)) && time() - filemtime($f) < ($r['valida'] ? 300 : 60)) return $r;
        return self::estado($c);
    }

    /** ¿La identidad sirve? (print-access-token falla si la sesión venció o Google pide reautenticar). Siempre consulta; guarda el resultado. */
    public static function estado(array $c): array
    {
        $r = self::consultarEstado($c);
        if (!empty($c['id'])) { @mkdir(dirname(self::cacheF($c)), 0700, true); @file_put_contents(self::cacheF($c), json_encode($r)); @chmod(self::cacheF($c), 0600); }
        return $r;
    }

    private static function consultarEstado(array $c): array
    {
        $sa = ($c['auth'] ?? '') === 'service_account';
        $r = ['id' => (int) $c['id'], 'nombre' => $c['nombre'], 'tipo' => $sa ? 'service_account' : 'usuario', 'cuenta' => null, 'valida' => false, 'error' => null, 'gcloud' => (bool) Gcp::gcloud()];
        if (!$r['gcloud']) return ['error' => 'No está instalado gcloud en el servidor de Shikata.'] + $r;
        if ($sa) { $k = json_decode((string) Secreto::descifrar($c['llave_sa'] ?? null), true); $r['cuenta'] = $k['client_email'] ?? null; }
        else $r['cuenta'] = $c['cuenta_google'] ?: null;
        [$env, $limpiar, $err] = self::abrir($c);
        if ($err) return ['error' => $err] + $r;
        try {
            exec(self::prefijo($env) . 'timeout 15 ' . escapeshellarg((string) Gcp::gcloud()) . ' auth print-access-token --verbosity=error 2>&1', $o, $rc);
            if ($rc === 0) return ['valida' => true] + $r;
            $t = trim(preg_replace('/\s+/', ' ', implode(' ', $o)));
            $r['error'] = preg_match('/SSLCertVerification|CERTIFICATE_VERIFY_FAILED|SSLError/i', $t) ? 'La red no deja validar el certificado de Google: carga el certificado de tu proxy en la conexión.'
                        : (preg_match('/Reauthentication|reauth|refresh|invalid_grant/i', $t) ? 'La sesión venció: vuelve a iniciar sesión.'
                        : (preg_match('/do not currently have an active account|No credentialed accounts/i', $t) ? 'Todavía no se ha iniciado sesión.' : mb_substr($t, 0, 300)));
            return $r;
        } finally { $limpiar(); }
    }

    private static function pid(array $c): ?int { $f = self::dirLogin($c) . '/pid'; return is_file($f) ? (int) file_get_contents($f) : null; }
    private static function vivo(array $c): bool { $p = self::pid($c); return $p && posix_kill($p, 0) && !is_file(self::dirLogin($c) . '/rc'); }

    public static function cancelar(array $c): void
    {
        if (($p = self::pid($c)) && posix_kill($p, 0)) posix_kill(-$p, SIGTERM);   // al grupo: sh + timeout + gcloud
        $d = self::dirLogin($c);
        foreach (glob("$d/*") ?: [] as $f) @unlink($f);
        @rmdir($d);
    }

    /** @return array{ok:bool, url?:string, msg?:string} */
    public static function iniciar(array $c): array
    {
        if (($c['auth'] ?? '') === 'service_account') return ['ok' => false, 'msg' => 'Esta conexión usa service account: no necesita iniciar sesión.'];
        $cuenta = (string) ($c['cuenta_google'] ?? '');
        if (!filter_var($cuenta, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'msg' => 'Captura primero la cuenta de Google de la conexión y guárdala.'];
        if (!($g = Gcp::gcloud())) return ['ok' => false, 'msg' => 'No está instalado gcloud en el servidor de Shikata.'];
        self::cancelar($c);
        [$env] = self::abrir($c);
        $d = self::dirLogin($c); $old = umask(0077); @mkdir($d, 0700, true); umask($old);
        if (!posix_mkfifo("$d/in", 0600)) return ['ok' => false, 'msg' => 'No se pudo preparar la entrada para gcloud.'];
        // 3<> abre el FIFO en lectura+escritura: gcloud arranca sin esperar a que alguien escriba. 10 min para terminar.
        $sh = 'exec 3<>' . escapeshellarg("$d/in") . '; ' . self::prefijo($env) . 'timeout 600 ' . escapeshellarg($g) . ' auth login ' . escapeshellarg($cuenta)
            . ' --no-launch-browser --force <&3 >' . escapeshellarg("$d/out") . ' 2>&1; echo $? >' . escapeshellarg("$d/rc");
        $pid = (int) trim((string) shell_exec('setsid sh -c ' . escapeshellarg($sh) . ' </dev/null >/dev/null 2>&1 & echo $!'));
        file_put_contents("$d/pid", (string) $pid);
        for ($i = 0; $i < 40; $i++) {   // hasta ~20 s para que gcloud imprima la liga
            usleep(500000);
            $out = (string) @file_get_contents("$d/out");
            if (preg_match('#https://accounts\.google\.com/\S+#', $out, $m)) return ['ok' => true, 'url' => $m[0], 'cuenta' => $cuenta];
            if (is_file("$d/rc")) break;
        }
        $out = (string) @file_get_contents("$d/out");
        self::cancelar($c);
        return ['ok' => false, 'msg' => 'gcloud no dio la liga de inicio de sesión: ' . mb_substr(trim(preg_replace('/\s+/', ' ', $out)), 0, 300)];
    }

    /** @return array{ok:bool, cuenta?:string, msg:string} */
    public static function codigo(array $c, string $codigo): array
    {
        $codigo = trim($codigo);
        if (!preg_match('#^[A-Za-z0-9/_.\-]{10,300}$#', $codigo)) return ['ok' => false, 'msg' => 'Eso no parece el código que da Google (cópialo completo).'];
        if (!self::vivo($c)) { self::cancelar($c); return ['ok' => false, 'msg' => 'El inicio de sesión ya no está en curso (pasaron más de 10 minutos o se canceló). Vuelve a empezar.']; }
        $d = self::dirLogin($c);
        $f = @fopen("$d/in", 'w');
        if (!$f) return ['ok' => false, 'msg' => 'No se pudo entregar el código a gcloud.'];
        fwrite($f, $codigo . "\n"); fclose($f);
        for ($i = 0; $i < 90 && !is_file("$d/rc"); $i++) usleep(500000);   // hasta ~45 s
        $out = (string) @file_get_contents("$d/out"); $rc = is_file("$d/rc") ? (int) trim((string) file_get_contents("$d/rc")) : null;
        self::cancelar($c);
        if ($rc === 0 && preg_match('/logged in as \[([^\]]+)\]/', $out, $m)) {
            if (strcasecmp($m[1], (string) $c['cuenta_google']) !== 0) {   // entró con otra cuenta: no se queda
                [$env] = self::abrir($c);
                exec(self::prefijo($env) . 'timeout 30 ' . escapeshellarg((string) Gcp::gcloud()) . ' auth revoke ' . escapeshellarg($m[1]) . ' --quiet >/dev/null 2>&1');
                return ['ok' => false, 'msg' => "Iniciaste sesión como {$m[1]}, pero la conexión es de {$c['cuenta_google']}. Se descartó; vuelve a intentar con esa cuenta (o cambia la cuenta de la conexión)."];
            }
            self::olvidar($c);
            return ['ok' => true, 'cuenta' => $m[1], 'msg' => "Sesión iniciada como {$m[1]}."];
        }
        $err = trim(preg_replace(['/\s+/', '/^.*?verification code provided in your browser:\s*/', '/ERROR: \(gcloud[^)]*\)\s*/'], [' ', '', ''], preg_replace('#https://\S+#', '', $out)));
        if (str_contains($err, 'invalid_grant')) $err = 'el código no es válido o ya se usó (cópialo completo, sin espacios, y úsalo una sola vez).';
        return ['ok' => false, 'msg' => $rc === null ? 'gcloud no terminó a tiempo.' : 'Google no aceptó el código: ' . mb_substr($err, 0, 300)];
    }

    /** Al borrar la conexión: su sesión guardada también se va */
    public static function borrar(array $c): void { self::olvidar($c); self::cancelar($c); exec('rm -rf ' . escapeshellarg(self::dir($c))); }
}
