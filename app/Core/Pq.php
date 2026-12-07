<?php
namespace App\Core;

/**
 * Criptografía híbrida postcuántica de Shikata (sin librerías externas: libsodium de PHP + el comando openssl ≥ 3.5).
 *
 *  · Cifrado de archivos (respaldos):  ML-KEM-768 (FIPS 203) + X25519  →  HKDF-SHA256  →  XChaCha20-Poly1305 (secretstream)
 *    Si alguno de los dos intercambios se rompe (el clásico por una computadora cuántica o el nuevo por un error
 *    aún no descubierto), el otro sigue protegiendo la llave. Si el openssl del sistema no trae ML-KEM, se usa solo
 *    X25519 y el archivo lo dice («x25519», sin protección postcuántica).
 *  · Firmas (reportes): ML-DSA-65 (FIPS 204) + Ed25519; una firma es válida solo si las dos lo son.
 *
 * Formato de archivo cifrado (.shkpq):
 *   "SHKPQ1\n" · uint32 BE largo del encabezado · encabezado JSON · encabezado secretstream (24 B) · bloques [uint32 BE largo · bloque cifrado]…
 *   El encabezado JSON va como dato autenticado del primer bloque: no se puede alterar sin que falle el descifrado.
 */
final class Pq
{
    public const MAGIA = "SHKPQ1\n";
    public const BLOQUE = 1048576;
    private const INFO = 'shikata-pq-v1';

    // ------------------------------------------------------------------ disponibilidad

    public static function openssl(): string { return (string) (Config::get('openssl_bin', '') ?: 'openssl'); }

    /** ¿El openssl del sistema trae ML-KEM y ML-DSA? (3.5 o más nuevo) */
    public static function soporte(): array
    {
        static $s = null;
        if ($s !== null) return $s;
        exec(escapeshellarg(self::openssl()) . ' version 2>/dev/null', $v);
        exec(escapeshellarg(self::openssl()) . ' list -kem-algorithms 2>/dev/null', $k);
        exec(escapeshellarg(self::openssl()) . ' list -signature-algorithms 2>/dev/null', $f);
        return $s = ['version' => trim($v[0] ?? 'no encontrado'), 'mlkem' => (bool) preg_grep('/ML-KEM-768/i', $k), 'mldsa' => (bool) preg_grep('/ML-DSA-65/i', $f),
                     'sodium' => function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')];
    }

    /** Corre openssl con stdin opcional; devuelve stdout o lanza excepción */
    private static function correr(array $args, string $stdin = ''): string
    {
        $p = proc_open(array_merge([self::openssl()], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
        if (!is_resource($p)) throw new \RuntimeException('No se pudo ejecutar openssl');
        fwrite($pp[0], $stdin); fclose($pp[0]);
        $out = stream_get_contents($pp[1]); $err = stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]);
        if (proc_close($p) !== 0) throw new \RuntimeException('openssl: ' . trim(strtok($err ?: 'error', "\n")));
        return $out;
    }

    private static function tmp(string $datos): string
    {
        $d = BASE_PATH . '/storage/tmp';
        if (!is_dir($d) && !@mkdir($d, 0700, true)) $d = sys_get_temp_dir();   // fuera de Shikata (bin/shikata_pq.php en otra máquina)
        $f = $d . '/pq_' . bin2hex(random_bytes(8)); $o = umask(0077); file_put_contents($f, $datos); umask($o);
        return $f;
    }

    // ------------------------------------------------------------------ ML-KEM-768

    /** @return array{0:string,1:string} [privada PEM, pública PEM] */
    public static function kemPar(): array
    {
        $priv = self::correr(['genpkey', '-algorithm', 'ML-KEM-768']);
        return [$priv, self::correr(['pkey', '-pubout', '-in', '/dev/stdin'], $priv)];
    }

    /** @return array{0:string,1:string} [texto cifrado 1088 B, secreto compartido 32 B] */
    public static function kemEncap(string $pubPem): array
    {
        $pub = self::tmp($pubPem); $ct = self::tmp('');
        try { $ss = self::correr(['pkeyutl', '-encap', '-pubin', '-inkey', $pub, '-out', $ct, '-secret', '/dev/stdout']); return [(string) file_get_contents($ct), $ss]; }
        finally { @unlink($pub); @unlink($ct); }
    }

    public static function kemDecap(string $privPem, string $ct): string
    {
        $f = self::tmp($ct);
        try { return self::correr(['pkeyutl', '-decap', '-inkey', '/dev/stdin', '-in', $f, '-secret', '/dev/stdout'], $privPem); }
        finally { @unlink($f); }
    }

    // ------------------------------------------------------------------ ML-DSA-65

    public static function dsaPar(): array
    {
        $priv = self::correr(['genpkey', '-algorithm', 'ML-DSA-65']);
        return [$priv, self::correr(['pkey', '-pubout', '-in', '/dev/stdin'], $priv)];
    }

    public static function dsaFirmar(string $privPem, string $msg): string
    {
        $m = self::tmp($msg); $k = self::tmp($privPem); $s = self::tmp('');
        try { self::correr(['pkeyutl', '-sign', '-rawin', '-inkey', $k, '-in', $m, '-out', $s]); return (string) file_get_contents($s); }
        finally { @unlink($m); @unlink($k); @unlink($s); }
    }

    public static function dsaVerificar(string $pubPem, string $msg, string $firma): bool
    {
        $m = self::tmp($msg); $k = self::tmp($pubPem); $s = self::tmp($firma);
        try { self::correr(['pkeyutl', '-verify', '-rawin', '-pubin', '-inkey', $k, '-in', $m, '-sigfile', $s]); return true; }
        catch (\RuntimeException) { return false; }
        finally { @unlink($m); @unlink($k); @unlink($s); }
    }

    // ------------------------------------------------------------------ destinatarios

    /** Huella corta de una llave pública híbrida (para reconocerla a simple vista) */
    public static function huella(?string $kemPub, string $xPub): string
    {
        $h = hash('sha256', ($kemPub ? preg_replace('/\s+/', '', $kemPub) : '') . '|' . $xPub);
        return implode(':', str_split(substr($h, 0, 20), 4));
    }

    /**
     * Par de llaves de un destinatario. La privada se entrega una sola vez (archivo .shkkey) y no se guarda.
     * Con frase de paso la privada va cifrada con Argon2id + XChaCha20-Poly1305.
     * @return array{publica: array, privada: string}
     */
    public static function nuevoDestinatario(string $nombre, string $frase = ''): array
    {
        $s = self::soporte();
        [$kPriv, $kPub] = $s['mlkem'] ? self::kemPar() : [null, null];
        $x = sodium_crypto_box_keypair();
        $xPub = sodium_crypto_box_publickey($x); $xSec = sodium_crypto_box_secretkey($x);
        $huella = self::huella($kPub, $xPub);
        $priv = json_encode(['tipo' => 'shikata-llave-privada', 'v' => 1, 'nombre' => $nombre, 'huella' => $huella, 'alg' => $kPub ? 'mlkem768+x25519' : 'x25519',
                             'mlkem' => $kPriv, 'x25519' => base64_encode($xSec)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($frase !== '') {
            $sal = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES); $n = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $k = sodium_crypto_pwhash(32, $frase, $sal, SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $priv = json_encode(['tipo' => 'shikata-llave-privada-protegida', 'v' => 1, 'nombre' => $nombre, 'huella' => $huella, 'kdf' => 'argon2id-moderate',
                                 'sal' => base64_encode($sal), 'nonce' => base64_encode($n),
                                 'datos' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($priv, $huella, $n, $k))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            sodium_memzero($k);
        }
        sodium_memzero($xSec);
        return ['publica' => ['nombre' => $nombre, 'huella' => $huella, 'alg' => $kPub ? 'mlkem768+x25519' : 'x25519', 'mlkem_pub' => $kPub, 'x25519_pub' => base64_encode($xPub)],
                'privada' => "# Llave privada de Shikata para descifrar respaldos. Guárdala fuera del servidor (bóveda de contraseñas o medio offline).\n# Quien la tenga puede leer los respaldos cifrados para «{$nombre}» (huella $huella).\n" . $priv . "\n"];
    }

    /** Lee un archivo .shkkey (pide la frase si está protegido) */
    public static function abrirPrivada(string $texto, ?callable $frase = null): array
    {
        $j = json_decode(preg_replace('/^#.*$/m', '', $texto), true);
        if (!is_array($j) || !str_starts_with((string) ($j['tipo'] ?? ''), 'shikata-llave-privada')) throw new \RuntimeException('Ese archivo no es una llave privada de Shikata.');
        if ($j['tipo'] === 'shikata-llave-privada-protegida') {
            if (!$frase) throw new \RuntimeException('La llave está protegida con frase de paso.');
            $k = sodium_crypto_pwhash(32, (string) $frase(), base64_decode($j['sal']), SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $t = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(base64_decode($j['datos']), $j['huella'], base64_decode($j['nonce']), $k);
            sodium_memzero($k);
            if ($t === false) throw new \RuntimeException('Frase de paso incorrecta.');
            $j = json_decode($t, true);
        }
        return $j;
    }

    // ------------------------------------------------------------------ cifrado de archivos

    /** Llave que envuelve la llave del archivo para un destinatario: HKDF sobre los dos secretos y todo el intercambio */
    private static function kek(string $ssKem, string $ssX, string $kemCt, string $xEph, string $xPub, string $huella): string
    {
        return hash_hkdf('sha256', $ssKem . $ssX, 32, self::INFO . '|' . $huella . '|' . hash('sha256', $kemCt . $xEph . $xPub, true), '');
    }

    /**
     * Cifra $entrada en $salida para uno o varios destinatarios (cualquiera de ellos puede descifrar).
     * @param array $dest filas con nombre, huella, mlkem_pub, x25519_pub
     */
    public static function cifrarArchivo(string $entrada, string $salida, array $dest, array $extra = []): array
    {
        if (!$dest) throw new \RuntimeException('No hay destinatarios: da de alta al menos una llave.');
        $llave = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $hd = [];
        foreach ($dest as $d) {
            $xPub = base64_decode($d['x25519_pub']);
            $eph = sodium_crypto_box_keypair();
            $ssX = sodium_crypto_scalarmult(sodium_crypto_box_secretkey($eph), $xPub);
            $ephPub = sodium_crypto_box_publickey($eph);
            [$ct, $ssK] = !empty($d['mlkem_pub']) && self::soporte()['mlkem'] ? self::kemEncap($d['mlkem_pub']) : ['', ''];
            $kek = self::kek($ssK, $ssX, $ct, $ephPub, $xPub, $d['huella']);
            $n = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $hd[] = ['nombre' => $d['nombre'], 'huella' => $d['huella'], 'alg' => $ct !== '' ? 'mlkem768+x25519' : 'x25519',
                     'mlkem_ct' => base64_encode($ct), 'x25519_eph' => base64_encode($ephPub), 'nonce' => base64_encode($n),
                     'llave' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($llave, $d['huella'], $n, $kek))];
            sodium_memzero($kek); sodium_memzero($ssX); if ($ssK !== '') sodium_memzero($ssK);
        }
        $enc = json_encode(['formato' => 'shikata-cifrado', 'v' => 1, 'cifrado' => 'xchacha20poly1305-secretstream', 'kdf' => 'hkdf-sha256', 'creado' => date('c'),
                            'destinatarios' => $hd] + $extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$st, $cab] = sodium_crypto_secretstream_xchacha20poly1305_init_push($llave);
        sodium_memzero($llave);
        $in = fopen($entrada, 'rb'); $o = umask(0077); $out = fopen($salida, 'wb'); umask($o);
        if (!$in || !$out) throw new \RuntimeException('No se pudo abrir el archivo para cifrar.');
        fwrite($out, self::MAGIA . pack('N', strlen($enc)) . $enc . $cab);
        $ad = hash('sha256', $enc, true); $sig = fread($in, self::BLOQUE);
        do {
            $sigte = feof($in) ? '' : fread($in, self::BLOQUE);
            $fin = $sigte === '' && feof($in);
            $c = sodium_crypto_secretstream_xchacha20poly1305_push($st, (string) $sig, $ad, $fin ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            fwrite($out, pack('N', strlen($c)) . $c);
            $ad = ''; $sig = $sigte;
        } while (!$fin);
        fclose($in); fclose($out);
        return json_decode($enc, true);
    }

    /** Lee el encabezado de un .shkpq sin descifrar */
    public static function encabezado($fh): array
    {
        if (fread($fh, strlen(self::MAGIA)) !== self::MAGIA) throw new \RuntimeException('No es un archivo cifrado por Shikata (.shkpq).');
        $n = unpack('N', (string) fread($fh, 4))[1] ?? 0;
        if ($n < 2 || $n > 1048576) throw new \RuntimeException('Encabezado dañado.');
        $raw = (string) fread($fh, $n);
        $j = json_decode($raw, true);
        if (!is_array($j)) throw new \RuntimeException('Encabezado dañado.');
        return $j + ['_raw' => $raw];
    }

    /** Descifra $entrada a $salida con una llave privada abierta (abrirPrivada) */
    public static function descifrarArchivo(string $entrada, string $salida, array $priv): array
    {
        $in = fopen($entrada, 'rb'); if (!$in) throw new \RuntimeException("No se pudo abrir $entrada");
        $h = self::encabezado($in);
        $d = null; foreach ($h['destinatarios'] as $x) if ($x['huella'] === $priv['huella']) { $d = $x; break; }
        if (!$d) throw new \RuntimeException('Esta llave (' . $priv['huella'] . ') no está entre los destinatarios del archivo: ' . implode(', ', array_map(fn($x) => $x['nombre'] . ' ' . $x['huella'], $h['destinatarios'])));
        $xSec = base64_decode($priv['x25519']); $xPub = sodium_crypto_box_publickey_from_secretkey($xSec);
        $ephPub = base64_decode($d['x25519_eph']);
        $ssX = sodium_crypto_scalarmult($xSec, $ephPub);
        $ct = base64_decode($d['mlkem_ct']);
        if ($ct !== '' && empty($priv['mlkem'])) throw new \RuntimeException('El archivo usa ML-KEM y la llave no trae la parte ML-KEM.');
        $ssK = $ct !== '' ? self::kemDecap($priv['mlkem'], $ct) : '';
        $kek = self::kek($ssK, $ssX, $ct, $ephPub, $xPub, $d['huella']);
        $llave = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(base64_decode($d['llave']), $d['huella'], base64_decode($d['nonce']), $kek);
        sodium_memzero($kek); sodium_memzero($ssX); sodium_memzero($xSec);
        if ($llave === false) throw new \RuntimeException('La llave no abre este archivo (¿llave equivocada o archivo alterado?).');
        $st = sodium_crypto_secretstream_xchacha20poly1305_init_pull((string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $llave);
        sodium_memzero($llave);
        $o = umask(0077); $out = fopen($salida . '.parcial', 'wb'); umask($o);
        $ad = hash('sha256', $h['_raw'], true); $fin = false;
        while (!$fin) {
            $l = fread($in, 4);
            if (strlen((string) $l) !== 4) break;
            $n = unpack('N', $l)[1];
            if ($n > self::BLOQUE + 64) break;
            $r = sodium_crypto_secretstream_xchacha20poly1305_pull($st, (string) fread($in, $n), $ad);
            if ($r === false) { fclose($out); @unlink($salida . '.parcial'); throw new \RuntimeException('El archivo fue alterado o está dañado (falló la autenticación).'); }
            fwrite($out, $r[0]); $ad = '';
            $fin = $r[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }
        fclose($in); fclose($out);
        if (!$fin) { @unlink($salida . '.parcial'); throw new \RuntimeException('El archivo está incompleto (truncado).'); }
        rename($salida . '.parcial', $salida);
        unset($h['_raw']);
        return $h;
    }
}
