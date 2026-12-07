<?php
/**
 * Shikata · herramienta de criptografía híbrida postcuántica para usar SIN Shikata y sin red.
 * Solo necesita PHP 8.2+ con sodium y el comando openssl 3.5 o más nuevo (para ML-KEM / ML-DSA).
 *
 *   php bin/shikata_pq.php descifrar  <respaldo.shkpq> <llave.shkkey> [salida]
 *   php bin/shikata_pq.php info       <respaldo.shkpq>
 *   php bin/shikata_pq.php verificar  <reporte.pdf|xlsx> <reporte.firma.json>
 *   php bin/shikata_pq.php soporte
 *
 * La frase de paso de una llave protegida se pide sin eco (o en la variable SHIKATA_FRASE).
 */
if (PHP_SAPI !== 'cli') exit(1);
define('BASE_PATH', dirname(__DIR__));
// Sin bootstrap (no hace falta la base de datos): solo la clase de criptografía y un Config mínimo
if (!class_exists('App\Core\Config')) { eval('namespace App\Core; final class Config { public static function get($k, $d = null) { return $d; } }'); }
require BASE_PATH . '/app/Core/Pq.php';
use App\Core\Pq;

function falla(string $m): never { fwrite(STDERR, "✖ $m\n"); exit(1); }
function frase(): string
{
    if (($f = getenv('SHIKATA_FRASE')) !== false) return $f;
    fwrite(STDERR, 'Frase de paso de la llave: ');
    $tty = @shell_exec('stty -g 2>/dev/null'); if ($tty) shell_exec('stty -echo 2>/dev/null');
    $f = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) shell_exec('stty ' . escapeshellarg(trim($tty)) . ' 2>/dev/null');
    fwrite(STDERR, "\n");
    return $f;
}

if (!extension_loaded('sodium')) falla('PHP no trae la extensión sodium (php-sodium).');
[$yo, $cmd] = [$argv[0], $argv[1] ?? ''];
try {
    switch ($cmd) {
        case 'soporte':
            $s = Pq::soporte();
            echo "openssl: {$s['version']}\nML-KEM-768: " . ($s['mlkem'] ? 'sí' : 'NO') . "\nML-DSA-65: " . ($s['mldsa'] ? 'sí' : 'NO') . "\nsodium: " . ($s['sodium'] ? 'sí' : 'NO') . "\n";
            break;

        case 'info':
            $fh = @fopen($argv[2] ?? '', 'rb') ?: falla("Uso: php $yo info <archivo.shkpq>");
            $h = Pq::encabezado($fh); unset($h['_raw']);
            echo "Creado: {$h['creado']}\nCifrado: {$h['cifrado']} · {$h['kdf']}\nDestinatarios (cualquiera puede abrirlo):\n";
            foreach ($h['destinatarios'] as $d) echo "  · {$d['nombre']}  huella {$d['huella']}  ({$d['alg']})\n";
            break;

        case 'descifrar':
            [$ent, $llave] = [$argv[2] ?? '', $argv[3] ?? ''];
            if (!is_file($ent) || !is_file($llave)) falla("Uso: php $yo descifrar <archivo.shkpq> <llave.shkkey> [salida]");
            $sal = $argv[4] ?? preg_replace('/\.shkpq$/', '', $ent);
            if ($sal === $ent) $sal .= '.descifrado';
            if (file_exists($sal)) falla("Ya existe $sal: no lo sobrescribo.");
            $p = Pq::abrirPrivada((string) file_get_contents($llave), 'frase');
            $h = Pq::descifrarArchivo($ent, $sal, $p);
            echo "✔ Descifrado en $sal (" . number_format(filesize($sal)) . " bytes) con la llave «{$p['nombre']}» {$p['huella']}\n";
            if (str_ends_with($sal, '.tgz')) echo "  Para ver el contenido: tar -tzf " . escapeshellarg($sal) . "\n";
            break;

        case 'verificar':
            [$doc, $fj] = [$argv[2] ?? '', $argv[3] ?? ''];
            if (!is_file($doc) || !is_file($fj)) falla("Uso: php $yo verificar <reporte> <reporte.firma.json>");
            $f = json_decode((string) file_get_contents($fj), true);
            if (($f['tipo'] ?? '') !== 'shikata-firma') falla('Ese .json no es una firma de Shikata.');
            $sha = hash_file('sha256', $doc);
            $okSha = hash_equals($f['sha256'], $sha) && str_contains($f['mensaje'], "sha256=$sha\n");
            $k = $f['llaves'];
            $okEd = sodium_crypto_sign_verify_detached(base64_decode($f['firma_ed25519']), $f['mensaje'], base64_decode($k['ed25519_pub']));
            $okDsa = $f['firma_mldsa65'] ? Pq::dsaVerificar((string) $k['mldsa65_pub'], $f['mensaje'], base64_decode($f['firma_mldsa65'])) : null;
            $okHuella = Pq::huella($k['mldsa65_pub'] ?? null, base64_decode($k['ed25519_pub'])) === $k['huella'];
            echo ($okSha ? '✔' : '✖') . " Contenido: el SHA-256 del archivo " . ($okSha ? 'coincide' : 'NO coincide (el archivo cambió)') . "\n";
            echo ($okDsa === null ? '–' : ($okDsa ? '✔' : '✖')) . ' ML-DSA-65 (postcuántica): ' . ($okDsa === null ? 'no viene (instalación sin OpenSSL 3.5)' : ($okDsa ? 'válida' : 'NO válida')) . "\n";
            echo ($okEd ? '✔' : '✖') . ' Ed25519: ' . ($okEd ? 'válida' : 'NO válida') . "\n";
            echo ($okHuella ? '✔' : '✖') . " Huella de la llave: {$k['huella']} (compárala con la que muestra Shikata en Verificar documento)\n";
            echo "\n" . $f['mensaje'];
            exit($okSha && $okEd && $okDsa !== false && $okHuella ? 0 : 2);

        default:
            fwrite(STDERR, "Uso:\n  php $yo descifrar <archivo.shkpq> <llave.shkkey> [salida]\n  php $yo info <archivo.shkpq>\n  php $yo verificar <reporte> <reporte.firma.json>\n  php $yo soporte\n");
            exit(1);
    }
} catch (RuntimeException $e) { falla($e->getMessage()); }
