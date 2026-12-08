<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database as DB;
use App\Core\Secreto;

/**
 * Inicio de sesión único (SSO) con OpenID Connect: flujo «authorization code» con PKCE (S256), state y nonce.
 * Sirve con cualquier proveedor OIDC (Microsoft Entra ID, Okta, Google Workspace, Keycloak, Authentik…).
 * Sin librerías externas: el id_token (JWT) se valida con OpenSSL (RS256/384/512, ES256/384) contra el JWKS del proveedor.
 * Viene DESHABILITADO: el administrador lo configura en Administración → Inicio de sesión único y lo enciende.
 * El login local siempre sigue disponible (cuenta de emergencia si el proveedor se cae).
 */
class Sso
{
    public const DEFECTO = [
        'habilitado' => 0, 'nombre_boton' => 'Entrar con SSO', 'emisor' => '', 'client_id' => '', 'client_secret' => null,
        'scopes' => 'openid profile email', 'claim_usuario' => 'preferred_username', 'claim_nombre' => 'name', 'claim_correo' => 'email',
        'claim_grupos' => 'groups', 'grupos_admin' => '', 'grupos_operador' => '', 'grupos_consulta' => '', 'rol_defecto' => '',
        'crear_usuarios' => 1, 'cuentas' => '[]', 'dominios' => '', 'url_base' => '', 'proxy' => '', 'ca_pem' => '',
    ];
    private const ALGS = ['RS256' => [OPENSSL_ALGO_SHA256, 'RSA'], 'RS384' => [OPENSSL_ALGO_SHA384, 'RSA'], 'RS512' => [OPENSSL_ALGO_SHA512, 'RSA'],
                          'ES256' => [OPENSSL_ALGO_SHA256, 'EC', 32], 'ES384' => [OPENSSL_ALGO_SHA384, 'EC', 48]];
    private const DESFASE = 120;          // segundos de tolerancia entre relojes
    private const VIDA_INTENTO = 600;     // el usuario tiene 10 min para volver del proveedor
    private const CACHE_SEG = 3600;
    /** Usuario que intentó entrar (para la bitácora cuando se le rechaza) */
    public static ?string $intento = null;

    // ------------------------------------------------------------------ configuración

    public static function config(): array
    {
        $r = DB::one('SELECT * FROM sso_config WHERE id = 1');
        return array_merge(self::DEFECTO, $r ?: []);
    }

    /** ¿Se muestra el botón y se aceptan regresos del proveedor? */
    public static function habilitado(?array $c = null): bool
    {
        $c ??= self::config();
        return (int) $c['habilitado'] === 1 && $c['emisor'] !== '' && $c['client_id'] !== '' && $c['url_base'] !== '';
    }

    public static function redirectUri(array $c): string { return rtrim((string) $c['url_base'], '/') . '/sso/regreso'; }

    /** http solo se acepta contra la propia máquina (pruebas con un proveedor local) */
    public static function urlValida(string $u): bool
    {
        $p = parse_url($u);
        if (!$p || empty($p['host'])) return false;
        $local = in_array(strtolower($p['host']), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        return ($p['scheme'] ?? '') === 'https' || (($p['scheme'] ?? '') === 'http' && $local);
    }

    public static function lista(string $s): array { return array_values(array_filter(array_map('trim', preg_split('/[,\n;]+/', $s) ?: []), 'strlen')); }

    // ------------------------------------------------------------------ descubrimiento y llaves

    /** /.well-known/openid-configuration (en caché 1 h) */
    public static function descubrir(array $c, bool $fresco = false): array
    {
        $url = rtrim($c['emisor'], '/') . '/.well-known/openid-configuration';
        $d = self::cache('desc_' . sha1($url), $fresco, fn() => self::json(self::http($c, $url)));
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $k)
            if (empty($d[$k]) || !is_string($d[$k])) throw new \RuntimeException("El proveedor no publica «{$k}» en su configuración OIDC.");
        if (rtrim($d['issuer'], '/') !== rtrim($c['emisor'], '/')) throw new \RuntimeException("El emisor publicado ({$d['issuer']}) no coincide con el configurado.");
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'] as $k)
            if (!empty($d[$k]) && !self::urlValida($d[$k])) throw new \RuntimeException("«{$k}» del proveedor no es https.");
        return $d;
    }

    private static function jwks(array $c, array $d, bool $fresco = false): array
    {
        $j = self::cache('jwks_' . sha1($d['jwks_uri']), $fresco, fn() => self::json(self::http($c, $d['jwks_uri'])));
        if (empty($j['keys']) || !is_array($j['keys'])) throw new \RuntimeException('El proveedor no publica llaves (JWKS vacío).');
        return $j['keys'];
    }

    private static function cache(string $clave, bool $fresco, callable $traer): array
    {
        $dir = BASE_PATH . '/storage/sso'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $f = "$dir/$clave.json";
        if (!$fresco && is_file($f) && time() - filemtime($f) < self::CACHE_SEG && is_array($v = json_decode((string) file_get_contents($f), true))) return $v;
        $v = $traer(); file_put_contents($f, json_encode($v)); return $v;
    }

    /** Prueba de la configuración para la pantalla de administración: no inicia sesión */
    public static function probar(array $c): array
    {
        $d = self::descubrir($c, true); $k = self::jwks($c, $d, true);
        $tiene = fn($campo, $v) => in_array($v, (array) ($d[$campo] ?? []), true);
        return ['issuer' => $d['issuer'], 'llaves' => count($k), 'algs' => implode(', ', (array) ($d['id_token_signing_alg_values_supported'] ?? ['?'])),
                'pkce' => !isset($d['code_challenge_methods_supported']) || $tiene('code_challenge_methods_supported', 'S256'),
                'userinfo' => !empty($d['userinfo_endpoint'])];
    }

    // ------------------------------------------------------------------ flujo

    /** Arma la URL del proveedor y guarda state/nonce/verificador en la sesión */
    public static function urlInicio(): string
    {
        $c = self::config();
        if (!self::habilitado($c)) throw new \RuntimeException('El inicio de sesión único no está habilitado.');
        $d = self::descubrir($c);
        $v = self::b64(random_bytes(32));
        $_SESSION['sso'] = ['state' => self::b64(random_bytes(24)), 'nonce' => self::b64(random_bytes(24)), 'verif' => $v, 't' => time()];
        return $d['authorization_endpoint'] . (str_contains($d['authorization_endpoint'], '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => self::redirectUri($c),
            'scope' => $c['scopes'] ?: 'openid', 'state' => $_SESSION['sso']['state'], 'nonce' => $_SESSION['sso']['nonce'],
            'code_challenge' => self::b64(hash('sha256', $v, true)), 'code_challenge_method' => 'S256'], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Regreso del proveedor: valida todo y devuelve el usuario de Shikata (creado o actualizado).
     * @throws \RuntimeException con un mensaje que se puede mostrar
     */
    public static function regreso(array $q): array
    {
        $c = self::config();
        if (!self::habilitado($c)) throw new \RuntimeException('El inicio de sesión único no está habilitado.');
        $s = $_SESSION['sso'] ?? null; unset($_SESSION['sso']);   // un solo uso
        if (!empty($q['error'])) throw new \RuntimeException('El proveedor rechazó el acceso: ' . mb_substr((string) ($q['error_description'] ?? $q['error']), 0, 200));
        if (!$s || !is_string($q['state'] ?? null) || !hash_equals($s['state'], $q['state'])) throw new \RuntimeException('La respuesta no corresponde a este navegador (state). Vuelve a intentarlo.');
        if (time() - (int) $s['t'] > self::VIDA_INTENTO) throw new \RuntimeException('Pasó demasiado tiempo. Vuelve a intentarlo.');
        if (!is_string($q['code'] ?? null) || $q['code'] === '') throw new \RuntimeException('El proveedor no devolvió el código de autorización.');
        $d = self::descubrir($c);
        $tok = self::canjear($c, $d, $q['code'], $s['verif']);
        $claims = self::validarIdToken((string) ($tok['id_token'] ?? ''), $c, $d, $s['nonce']);
        // Si el id_token no trae el usuario o los grupos, se piden a userinfo (con el mismo sub)
        $falta = !self::claim($claims, $c['claim_usuario']) || ($c['claim_grupos'] !== '' && self::claim($claims, $c['claim_grupos']) === null);
        if ($falta && !empty($d['userinfo_endpoint']) && !empty($tok['access_token'])) {
            $ui = self::json(self::http($c, $d['userinfo_endpoint'], null, ['Authorization: Bearer ' . $tok['access_token']]));
            if (($ui['sub'] ?? null) === $claims['sub']) $claims += $ui;
        }
        return self::usuario($claims, $c);
    }

    private static function canjear(array $c, array $d, string $code, string $verif): array
    {
        $campos = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri($c), 'code_verifier' => $verif];
        $secreto = $c['client_secret'] ? (string) Secreto::descifrar($c['client_secret']) : '';
        $metodos = (array) ($d['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic']);
        $h = [];
        if ($secreto !== '' && in_array('client_secret_basic', $metodos, true)) $h[] = 'Authorization: Basic ' . base64_encode(rawurlencode($c['client_id']) . ':' . rawurlencode($secreto));
        else { $campos['client_id'] = $c['client_id']; if ($secreto !== '') $campos['client_secret'] = $secreto; }
        $t = self::json(self::http($c, $d['token_endpoint'], $campos, $h, true));
        if (!empty($t['error'])) throw new \RuntimeException('El proveedor no entregó el token: ' . mb_substr((string) ($t['error_description'] ?? $t['error']), 0, 200));
        return $t;
    }

    /** Valida firma, emisor, audiencia, vigencia y nonce del id_token. Devuelve los claims. */
    public static function validarIdToken(string $jwt, array $c, array $d, string $nonce): array
    {
        $p = explode('.', $jwt);
        if (count($p) !== 3) throw new \RuntimeException('El proveedor no devolvió un id_token válido.');
        $h = json_decode(self::deB64($p[0]), true); $cl = json_decode(self::deB64($p[1]), true); $firma = self::deB64($p[2]);
        if (!is_array($h) || !is_array($cl)) throw new \RuntimeException('id_token ilegible.');
        $alg = (string) ($h['alg'] ?? '');
        if (!isset(self::ALGS[$alg])) throw new \RuntimeException("Algoritmo de firma no aceptado: «{$alg}».");   // nunca «none» ni HS*
        [$hash, $kty] = self::ALGS[$alg];
        $buscar = function (bool $fresco) use ($c, $d, $h, $kty, $alg) {
            $ks = array_values(array_filter(self::jwks($c, $d, $fresco), fn($k) => ($k['kty'] ?? '') === $kty && ($k['use'] ?? 'sig') === 'sig' && (!isset($k['alg']) || $k['alg'] === $alg)));
            if (isset($h['kid'])) $ks = array_values(array_filter($ks, fn($k) => ($k['kid'] ?? null) === $h['kid']));
            return count($ks) === 1 || (count($ks) > 1 && isset($h['kid'])) ? $ks[0] : null;
        };
        $jwk = $buscar(false) ?? $buscar(true);   // si no está, el proveedor pudo rotar llaves: se baja de nuevo una vez
        if (!$jwk) throw new \RuntimeException('No se encontró la llave con la que el proveedor firmó el token.');
        if ($kty === 'EC') {
            if (strlen($firma) !== 2 * self::ALGS[$alg][2]) throw new \RuntimeException('Firma ECDSA con tamaño inválido.');
            $firma = self::ecdsaDer($firma);
        }
        if (openssl_verify("$p[0].$p[1]", $firma, self::jwkPem($jwk), $hash) !== 1) throw new \RuntimeException('La firma del token no es válida.');
        $ahora = time();
        if (($cl['iss'] ?? null) !== $d['issuer']) throw new \RuntimeException('El token viene de otro emisor.');
        $aud = (array) ($cl['aud'] ?? []);
        if (!in_array($c['client_id'], $aud, true)) throw new \RuntimeException('El token no es para esta aplicación (aud).');
        if (count($aud) > 1 && ($cl['azp'] ?? null) !== $c['client_id']) throw new \RuntimeException('El token no es para esta aplicación (azp).');
        if (!is_numeric($cl['exp'] ?? null) || $cl['exp'] < $ahora - self::DESFASE) throw new \RuntimeException('El token ya venció.');
        if (isset($cl['nbf']) && $cl['nbf'] > $ahora + self::DESFASE) throw new \RuntimeException('El token todavía no es válido (nbf).');
        if (isset($cl['iat']) && $cl['iat'] > $ahora + self::DESFASE) throw new \RuntimeException('El token tiene fecha futura (iat).');
        if (!is_string($cl['nonce'] ?? null) || !hash_equals($nonce, $cl['nonce'])) throw new \RuntimeException('El token no corresponde a este intento (nonce).');
        if (!is_string($cl['sub'] ?? null) || $cl['sub'] === '') throw new \RuntimeException('El token no trae «sub».');
        return $cl;
    }

    // ------------------------------------------------------------------ usuario y rol

    /** Rol según los grupos del proveedor; null = no tiene acceso */
    public static function rol(array $claims, array $c): ?string
    {
        $g = self::claim($claims, $c['claim_grupos']);
        $g = array_map('strval', is_array($g) ? $g : ($g === null || $g === '' ? [] : preg_split('/[\s,]+/', (string) $g)));
        foreach (['admin' => 'grupos_admin', 'operador' => 'grupos_operador', 'consulta' => 'grupos_consulta'] as $rol => $campo)
            if (array_intersect(self::lista($c[$campo]), $g)) return $rol;
        return isset(Auth::ROLES[$c['rol_defecto']]) ? $c['rol_defecto'] : null;
    }

    private static function usuario(array $cl, array $c): array
    {
        $sub = $cl['iss'] . '|' . $cl['sub'];
        $usuario = mb_strtolower(trim((string) (self::claim($cl, $c['claim_usuario']) ?: self::claim($cl, 'email') ?: '')));
        $usuario = mb_substr(preg_replace('/[^\p{L}\p{N}@._-]+/u', '', $usuario), 0, 80);
        self::$intento = $usuario !== '' ? $usuario : null;
        $correo = (string) (self::claim($cl, $c['claim_correo']) ?? '');
        $correo = filter_var($correo, FILTER_VALIDATE_EMAIL) ? $correo : null;
        $nombre = mb_substr(trim((string) (self::claim($cl, $c['claim_nombre']) ?: $usuario)), 0, 120);
        if ($dom = self::lista(mb_strtolower($c['dominios']))) {
            $d = mb_strtolower((string) substr(strrchr((string) ($correo ?? $usuario), '@') ?: '', 1));
            if (!in_array($d, $dom, true)) throw new \RuntimeException('Tu dominio de correo no tiene acceso a Shikata.');
        }
        $rol = self::rol($cl, $c);
        $u = DB::one("SELECT * FROM app_usuarios WHERE origen = 'sso' AND sso_sub = ?", [$sub]);
        if (!$rol) { throw new \RuntimeException('Tu usuario no pertenece a ningún grupo con acceso a Shikata.'); }
        if (!$u) {
            if ($usuario === '') throw new \RuntimeException("El proveedor no envió el nombre de usuario (claim «{$c['claim_usuario']}»).");
            if (!(int) $c['crear_usuarios']) { throw new \RuntimeException('No estás dado de alta en Shikata. Pídeselo a un administrador.'); }
            // Nunca se toma una cuenta local con el mismo nombre: eso permitiría entrar como otro usuario
            if (DB::val('SELECT 1 FROM app_usuarios WHERE usuario = ?', [$usuario])) {
                throw new \RuntimeException('Ya existe un usuario local con tu nombre. Un administrador debe renombrarlo o borrarlo.');
            }
            $id = DB::insert('app_usuarios', ['usuario' => $usuario, 'nombre' => $nombre, 'correo' => $correo, 'rol' => $rol, 'origen' => 'sso', 'sso_sub' => $sub,
                'pass_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);   // contraseña que nadie conoce: no entra por el login local
            foreach (array_map('intval', (array) json_decode((string) $c['cuentas'], true)) as $cta)
                DB::run('INSERT OR IGNORE INTO usuario_cuenta (usuario_id, cuenta_id) SELECT ?, id FROM cuentas WHERE id = ?', [$id, $cta]);
            Auth::log($id, $usuario, 'sso_alta', "rol $rol");
            return DB::one('SELECT * FROM app_usuarios WHERE id = ?', [$id]);
        }
        if (!(int) $u['activo']) { throw new \RuntimeException('Tu usuario está desactivado en Shikata.'); }
        if ($u['rol'] !== $rol) Auth::log((int) $u['id'], $u['usuario'], 'sso_rol', "{$u['rol']} → $rol (grupos del proveedor)");
        DB::run("UPDATE app_usuarios SET nombre = ?, correo = COALESCE(?, correo), rol = ?, actualizado_en = datetime('now','localtime') WHERE id = ?", [$nombre, $correo, $rol, $u['id']]);
        return DB::one('SELECT * FROM app_usuarios WHERE id = ?', [$u['id']]);
    }

    /** Claim con ruta de puntos (p. ej. «realm_access.roles» en Keycloak) */
    private static function claim(array $cl, string $ruta): mixed
    {
        if ($ruta === '') return null;
        $v = $cl;
        foreach (explode('.', $ruta) as $k) { if (!is_array($v) || !array_key_exists($k, $v)) return null; $v = $v[$k]; }
        return $v;
    }

    // ------------------------------------------------------------------ HTTP y criptografía

    private static function http(array $c, string $url, ?array $post = null, array $headers = [], bool $permitirError = false): string
    {
        if (!self::urlValida($url)) throw new \RuntimeException('Solo se aceptan direcciones https del proveedor.');
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers)]);
        if ($post !== null) curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post, '', '&')]);
        if ($c['proxy'] !== '') curl_setopt($h, CURLOPT_PROXY, $c['proxy']);
        if (is_file($ca = BASE_PATH . '/storage/sso/ca.pem')) curl_setopt($h, CURLOPT_CAINFO, $ca);
        $out = curl_exec($h); $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE); $err = curl_error($h); curl_close($h);
        if ($out === false) throw new \RuntimeException('No se pudo conectar con el proveedor: ' . $err);
        if (($code < 200 || $code >= 300) && !($permitirError && $code === 400)) throw new \RuntimeException("El proveedor respondió HTTP $code.");
        return (string) $out;
    }

    private static function json(string $s): array
    {
        $j = json_decode($s, true);
        if (!is_array($j)) throw new \RuntimeException('El proveedor no respondió JSON.');
        return $j;
    }

    public static function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function deB64(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }

    /** JWK (RSA n/e o EC x/y) → llave pública PEM (SubjectPublicKeyInfo) */
    public static function jwkPem(array $k): string
    {
        $len = fn(int $n) => $n < 128 ? chr($n) : (($b = ltrim(pack('N', $n), "\0")) !== '' ? chr(0x80 | strlen($b)) . $b : '');
        $tlv = fn(int $t, string $v) => chr($t) . $len(strlen($v)) . $v;
        $int = fn(string $v) => $tlv(0x02, (ord(($v = ltrim($v, "\0") ?: "\0")[0]) & 0x80) ? "\0$v" : $v);
        if (($k['kty'] ?? '') === 'RSA') {
            $alg = $tlv(0x30, hex2bin('06092a864886f70d010101') . "\x05\x00");
            $llave = $tlv(0x30, $int(self::deB64((string) ($k['n'] ?? ''))) . $int(self::deB64((string) ($k['e'] ?? ''))));
        } elseif (($k['kty'] ?? '') === 'EC') {
            $curva = ['P-256' => ['06082a8648ce3d030107', 32], 'P-384' => ['06052b81040022', 48]][$k['crv'] ?? ''] ?? null;
            if (!$curva) throw new \RuntimeException('Curva EC no soportada.');
            $x = self::deB64((string) ($k['x'] ?? '')); $y = self::deB64((string) ($k['y'] ?? ''));
            if (strlen($x) !== $curva[1] || strlen($y) !== $curva[1]) throw new \RuntimeException('Llave EC inválida.');
            $alg = $tlv(0x30, hex2bin('06072a8648ce3d0201') . hex2bin($curva[0]));
            $llave = "\x04$x$y";
        } else throw new \RuntimeException('Tipo de llave no soportado.');
        $der = $tlv(0x30, $alg . $tlv(0x03, "\0" . $llave));
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Firma ECDSA del JWT (r‖s crudos) → DER, que es lo que pide OpenSSL */
    private static function ecdsaDer(string $raw): string
    {
        $n = intdiv(strlen($raw), 2);
        $int = function (string $v) { $v = ltrim($v, "\0") ?: "\0"; if (ord($v[0]) & 0x80) $v = "\0$v"; return "\x02" . chr(strlen($v)) . $v; };
        $seq = $int(substr($raw, 0, $n)) . $int(substr($raw, $n));
        return "\x30" . (strlen($seq) < 128 ? chr(strlen($seq)) : "\x81" . chr(strlen($seq))) . $seq;
    }
}
