<?php
namespace App\Services;

use App\Core\{Auth, Config, Database as DB, Pq};

/**
 * Respaldos de Shikata cifrados con criptografía híbrida postcuántica (ver App\Core\Pq).
 * Contenido: base de datos (copia consistente con VACUUM INTO), llaves de storage/llaves (incluida la maestra que cifra
 * las credenciales), known_hosts y config/config.php. Sin una llave privada de destinatario nadie puede leerlos,
 * ni siquiera quien tenga acceso al servidor de Shikata.
 */
class Respaldos
{
    public static function dir(): string
    {
        $d = (string) (Config::get('respaldos_dir', '') ?: BASE_PATH . '/storage/respaldos_cifrados');
        if (!is_dir($d)) mkdir($d, 0700, true);
        return $d;
    }

    public static function conservar(): int { return max(1, (int) Config::get('respaldos_conservar', 14)); }

    public static function destinatarios(bool $soloActivos = true): array
    {
        return DB::all('SELECT * FROM pq_destinatarios' . ($soloActivos ? ' WHERE activo = 1' : '') . ' ORDER BY nombre COLLATE NOCASE');
    }

    /** Crea el respaldo cifrado; devuelve la fila registrada */
    public static function crear(?int $corrida = null, ?callable $log = null): array
    {
        $log ??= fn($m) => null;
        $dest = self::destinatarios();
        if (!$dest) throw new \RuntimeException('No hay llaves de destinatario activas: da de alta al menos una en Administración → Respaldos cifrados.');
        $tmp = BASE_PATH . '/storage/tmp/resp_' . bin2hex(random_bytes(6));
        $o = umask(0077); mkdir("$tmp/shikata/storage", 0700, true); umask($o);
        try {
            $log('Copiando la base de datos (VACUUM INTO, copia consistente aunque esté en uso)…');
            $db = (string) Config::get('db_path');
            $pdo = new \PDO('sqlite:' . $db); $pdo->exec("VACUUM INTO " . $pdo->quote("$tmp/shikata/storage/atalaya.db")); $pdo = null;
            $cont = ['storage/atalaya.db'];
            if (is_dir(BASE_PATH . '/storage/llaves')) { self::copiarDir(BASE_PATH . '/storage/llaves', "$tmp/shikata/storage/llaves"); $cont[] = 'storage/llaves/'; }
            foreach (['storage/known_hosts', 'config/config.php'] as $f) if (is_file(BASE_PATH . "/$f")) {
                @mkdir(dirname("$tmp/shikata/$f"), 0700, true); copy(BASE_PATH . "/$f", "$tmp/shikata/$f"); $cont[] = $f;
            }
            file_put_contents("$tmp/shikata/RESPALDO.txt", "Respaldo de Shikata del " . date('Y-m-d H:i:s') . "\nContenido: " . implode(', ', $cont) .
                "\nPara restaurar: detén Shikata, copia estos archivos a la misma ruta dentro de la carpeta del proyecto y vuelve a iniciarlo.\n");
            $log('Empaquetando: ' . implode(', ', $cont));
            exec('chmod -R go-rwx ' . escapeshellarg($tmp));
            exec('tar -C ' . escapeshellarg($tmp) . ' -czf ' . escapeshellarg("$tmp/r.tgz") . ' shikata 2>&1', $out, $rc);
            if ($rc !== 0) throw new \RuntimeException('tar: ' . implode(' ', $out));
            $nombre = 'shikata_respaldo_' . date('Ymd_His') . '.tgz.shkpq';
            $log('Cifrando para ' . count($dest) . ' destinatario(s): ' . implode(', ', array_column($dest, 'nombre')));
            $h = Pq::cifrarArchivo("$tmp/r.tgz", self::dir() . "/$nombre", $dest, ['contenido' => 'tar.gz', 'origen' => 'Shikata']);
            $alg = implode(', ', array_unique(array_column($h['destinatarios'], 'alg')));
            $id = DB::insert('respaldos', ['archivo' => $nombre, 'bytes' => filesize(self::dir() . "/$nombre"), 'sha256' => hash_file('sha256', self::dir() . "/$nombre"),
                'alg' => $alg, 'destinatarios' => json_encode(array_map(fn($d) => $d['nombre'] . ' ' . $d['huella'], $dest), JSON_UNESCAPED_UNICODE),
                'contenido' => implode(', ', $cont), 'corrida_id' => $corrida, 'creado_por' => Auth::usuario()['usuario'] ?? ($corrida ? 'programador' : null)]);
            $log(sprintf('Listo: %s (%s, %s)', $nombre, self::tam((int) filesize(self::dir() . "/$nombre")), $alg));
            if (str_contains($alg, 'x25519') && !str_contains($alg, 'mlkem')) $log('⚠ Sin protección postcuántica: el openssl de este servidor no trae ML-KEM (hace falta OpenSSL 3.5 o más nuevo).');
            self::podar($log);
            return DB::one('SELECT * FROM respaldos WHERE id = ?', [$id]);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    private static function copiarDir(string $de, string $a): void
    {
        $o = umask(0077); @mkdir($a, 0700, true); umask($o);
        foreach (scandir($de) ?: [] as $f) if ($f !== '.' && $f !== '..' && is_file("$de/$f")) { copy("$de/$f", "$a/$f"); chmod("$a/$f", 0600); }
    }

    /** Borra los más viejos que pasen del número a conservar */
    public static function podar(?callable $log = null): void
    {
        $viejos = DB::all('SELECT * FROM respaldos ORDER BY id DESC LIMIT -1 OFFSET ' . self::conservar());
        foreach ($viejos as $r) { @unlink(self::dir() . '/' . basename($r['archivo'])); DB::run('DELETE FROM respaldos WHERE id = ?', [$r['id']]); }
        if ($viejos && $log) $log('Se borraron ' . count($viejos) . ' respaldo(s) viejo(s) (se conservan los últimos ' . self::conservar() . ').');
    }

    public static function ruta(array $r): string { return self::dir() . '/' . basename($r['archivo']); }

    public static function tam(int $b): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $u) { if ($b < 1024 || $u === 'GB') return ($u === 'B' ? $b : number_format($b, 1)) . " $u"; $b /= 1024; }
        return '';
    }

    /** Corrida tipo «respaldo» (Programaciones) */
    public static function ejecutar(int $corrida, callable $log): string
    {
        $r = self::crear($corrida, $log);
        return "Respaldo cifrado {$r['archivo']} (" . self::tam((int) $r['bytes']) . ", {$r['alg']})";
    }
}
