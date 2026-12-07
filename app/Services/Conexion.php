<?php
namespace App\Services;

use App\Core\Database as DB;
use App\Core\Secreto;

/** Arma la configuración de conexión con secretos descifrados y llaves en archivos temporales 0600. */
class Conexion
{
    private array $temporales = [];

    public static function tmp(): string
    {
        $d = BASE_PATH . '/storage/tmp';
        if (!is_dir($d)) mkdir($d, 0700, true);
        return $d;
    }

    public function archivoLlave(string $contenido): string
    {
        $f = self::tmp() . '/k_' . bin2hex(random_bytes(8));
        $old = umask(0077); file_put_contents($f, rtrim(str_replace("\r", '', $contenido)) . "\n"); umask($old); chmod($f, 0600);
        return $this->temporales[] = $f;
    }

    public function bastion(?int $id): ?array
    {
        if (!$id) return null;
        $b = DB::one('SELECT * FROM bastiones WHERE id = ?', [$id]);
        if (!$b) return null;
        if ($b['modo'] === 'alias') return ['modo' => 'alias', 'alias' => $b['alias']];
        $o = ['modo' => 'manual', 'host' => $b['host'], 'puerto' => (int) $b['puerto'], 'usuario' => $b['usuario'], 'auth' => $b['auth']];
        if ($b['auth'] === 'llave') { $o['llave_path'] = $this->archivoLlave(Secreto::descifrar($b['llave'])); $o['passphrase'] = Secreto::descifrar($b['passphrase']); }
        else $o['password'] = Secreto::descifrar($b['secreto']);
        return $o;
    }

    public function vcenter(array $v, bool $soloProbar = false): array
    {
        return ['host' => $v['host'], 'puerto' => (int) $v['puerto'], 'usuario' => $v['usuario'], 'password' => Secreto::descifrar($v['secreto']),
                'verificar_tls' => (bool) $v['verificar_tls'], 'bastion' => $this->bastion($v['bastion_id'] ? (int) $v['bastion_id'] : null),
                'known_hosts' => BASE_PATH . '/storage/known_hosts', 'tmp' => self::tmp(), 'solo_probar' => $soloProbar];
    }

    public static function python(): string
    {
        $p = \App\Core\Config::get('python');
        return $p && is_executable($p) ? $p : 'python3';
    }

    public function __destruct()
    {
        foreach ($this->temporales as $f) if (is_file($f)) { @file_put_contents($f, str_repeat("\0", (int) filesize($f))); @unlink($f); }
    }
}
