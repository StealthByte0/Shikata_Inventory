<?php
namespace App\Core;

/**
 * Cifrado de credenciales (contraseñas, llaves privadas, passphrases) con libsodium.
 * La llave maestra vive en storage/llaves/maestra.key (0600), FUERA de la base: sin ese
 * archivo, un respaldo de la base no revela nada. Si se pierde, hay que recapturar los secretos.
 */
class Secreto
{
    private static ?string $k = null;

    private static function llave(): string
    {
        if (self::$k) return self::$k;
        $f = BASE_PATH . '/storage/llaves/maestra.key';
        if (!is_file($f)) {
            @mkdir(dirname($f), 0700, true);
            $old = umask(0077);
            file_put_contents($f, base64_encode(sodium_crypto_secretbox_keygen()));
            umask($old);
            chmod($f, 0600);
        }
        return self::$k = base64_decode(trim(file_get_contents($f)));
    }

    /** Llave derivada para otro uso (p. ej. sellar la bitácora), sin exponer la maestra */
    public static function derivar(string $contexto): string
    {
        return sodium_crypto_generichash('shikata:' . $contexto, self::llave(), 32);
    }

    public static function cifrar(?string $plano): ?string
    {
        if ($plano === null || $plano === '') return null;
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($n . sodium_crypto_secretbox($plano, $n, self::llave()));
    }

    public static function descifrar(?string $c): ?string
    {
        if (!$c) return null;
        if (!str_starts_with($c, 'v1:')) throw new \RuntimeException('Secreto con formato desconocido');
        $b = base64_decode(substr($c, 3));
        $p = sodium_crypto_secretbox_open(substr($b, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($b, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::llave());
        if ($p === false) throw new \RuntimeException('No se pudo descifrar (¿cambió storage/llaves/maestra.key?)');
        return $p;
    }
}
