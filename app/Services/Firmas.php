<?php
namespace App\Services;

use App\Core\{Auth, Cuenta, Database as DB, Pq};

/**
 * Firma híbrida de los reportes (ML-DSA-65 + Ed25519). Cada Excel/PDF que sale de Shikata queda firmado y registrado:
 * en «Verificar documento» se sube el archivo y se comprueba que no cambió ni un byte desde que se generó.
 * Las llaves de firma viven en storage/llaves (permisos 0600) y se crean solas la primera vez.
 */
class Firmas
{
    private static function dir(): string { return BASE_PATH . '/storage/llaves'; }

    /** Llaves de firma de esta instalación (las crea si no existen) */
    public static function llaves(): array
    {
        static $k = null;
        if ($k) return $k;
        $d = self::dir(); if (!is_dir($d)) mkdir($d, 0700, true);
        $o = umask(0077);
        try {
            if (!is_file("$d/firma_ed25519.key")) file_put_contents("$d/firma_ed25519.key", base64_encode(sodium_crypto_sign_keypair()));
            if (Pq::soporte()['mldsa'] && !is_file("$d/firma_mldsa65.pem")) { [$priv, $pub] = Pq::dsaPar(); file_put_contents("$d/firma_mldsa65.pem", $priv); file_put_contents("$d/firma_mldsa65.pub", $pub); }
        } finally { umask($o); }
        $ed = base64_decode((string) file_get_contents("$d/firma_ed25519.key"));
        $edPub = sodium_crypto_sign_publickey($ed);
        $dsaPub = is_file("$d/firma_mldsa65.pub") ? (string) file_get_contents("$d/firma_mldsa65.pub") : null;
        return $k = ['ed_sec' => sodium_crypto_sign_secretkey($ed), 'ed_pub' => base64_encode($edPub), 'dsa_priv' => is_file("$d/firma_mldsa65.pem") ? "$d/firma_mldsa65.pem" : null,
                     'dsa_pub' => $dsaPub, 'huella' => Pq::huella($dsaPub, $edPub)];
    }

    /** Llaves públicas para verificar fuera de Shikata */
    public static function publicas(): array
    {
        $k = self::llaves();
        return ['tipo' => 'shikata-llaves-firma', 'v' => 1, 'huella' => $k['huella'], 'alg' => $k['dsa_pub'] ? 'mldsa65+ed25519' : 'ed25519', 'mldsa65_pub' => $k['dsa_pub'], 'ed25519_pub' => $k['ed_pub']];
    }

    public static function mensaje(string $sha, string $archivo, int $bytes, string $fecha, string $huella): string
    {
        return "shikata-firma-v1\nsha256=$sha\narchivo=$archivo\nbytes=$bytes\nfecha=$fecha\nllave=$huella\n";
    }

    /**
     * Firma y registra un archivo que va a salir. Nunca rompe la descarga: si algo falla lo deja en la bitácora y sigue.
     * Devuelve el id de la firma (también lo manda en la cabecera X-Shikata-Firma).
     */
    public static function registrar(string $ruta, string $nombre): ?int
    {
        try {
            $k = self::llaves();
            $sha = hash_file('sha256', $ruta); $bytes = (int) filesize($ruta); $fecha = date('c');
            $msg = self::mensaje($sha, $nombre, $bytes, $fecha, $k['huella']);
            $dsa = $k['dsa_priv'] ? base64_encode(Pq::dsaFirmar((string) file_get_contents($k['dsa_priv']), $msg)) : null;
            $id = DB::insert('firmas', ['sha256' => $sha, 'archivo' => $nombre, 'bytes' => $bytes, 'cuenta_id' => Cuenta::id() ?: null, 'usuario' => Auth::usuario()['usuario'] ?? null,
                'fecha' => $fecha, 'mensaje' => $msg, 'firma_mldsa' => $dsa, 'firma_ed25519' => base64_encode(sodium_crypto_sign_detached($msg, $k['ed_sec'])), 'llave' => $k['huella']]);
            if (!headers_sent()) header('X-Shikata-Firma: ' . $id . ' sha256=' . $sha);
            return (int) $id;
        } catch (\Throwable $e) {
            error_log('Shikata: no se pudo firmar el reporte: ' . $e->getMessage());
            return null;
        }
    }

    /** Comprueba las dos firmas de un registro contra las llaves públicas indicadas (por defecto, las de esta instalación) */
    public static function comprobar(array $f, ?array $pub = null): array
    {
        $pub ??= self::publicas();
        $ed = sodium_crypto_sign_verify_detached(base64_decode($f['firma_ed25519']), $f['mensaje'], base64_decode($pub['ed25519_pub']));
        $dsa = $f['firma_mldsa'] ? ($pub['mldsa65_pub'] ? Pq::dsaVerificar($pub['mldsa65_pub'], $f['mensaje'], base64_decode($f['firma_mldsa'])) : false) : null;
        return ['ed25519' => $ed, 'mldsa' => $dsa, 'valida' => $ed && $dsa !== false, 'postcuantica' => $dsa === true, 'llave_actual' => $f['llave'] === $pub['huella']];
    }

    /** Busca un archivo por su contenido y comprueba su firma */
    public static function verificar(string $ruta): array
    {
        $sha = hash_file('sha256', $ruta);
        $f = DB::one('SELECT * FROM firmas WHERE sha256 = ? ORDER BY id DESC', [$sha]);
        return ['sha256' => $sha, 'bytes' => (int) filesize($ruta), 'firma' => $f, 'res' => $f ? self::comprobar($f) : null];
    }

    /** Paquete para verificar fuera de Shikata (con openssl ≥ 3.5 y libsodium) */
    public static function paquete(array $f): array
    {
        return ['tipo' => 'shikata-firma', 'v' => 1, 'id' => (int) $f['id'], 'archivo' => $f['archivo'], 'sha256' => $f['sha256'], 'mensaje' => $f['mensaje'],
                'firma_mldsa65' => $f['firma_mldsa'], 'firma_ed25519' => $f['firma_ed25519'], 'llaves' => self::publicas()];
    }
}
