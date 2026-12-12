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
                'verificar_tls' => (bool) $v['verificar_tls'], 'huella' => $v['huella_tls'] ?? null, 'bastion' => $this->bastion($v['bastion_id'] ? (int) $v['bastion_id'] : null),
                'known_hosts' => BASE_PATH . '/storage/known_hosts', 'tmp' => self::tmp(), 'solo_probar' => $soloProbar];
    }

    /**
     * Inventario de Ansible (YAML, que acepta la sintaxis JSON) con los datos que vienen de fuera marcados «!unsafe»:
     * Ansible evalúa «{{ … }}» en cualquier variable, así que una contraseña o un usuario con esa forma ejecutaría
     * plantillas (p. ej. lookup('pipe', …)) EN LA MÁQUINA DE SHIKATA. Con !unsafe se usan tal cual, como texto.
     */
    public static function inventario(array $inv): string
    {
        $marcas = []; $n = 0;
        $walk = function (&$x) use (&$walk, &$marcas, &$n) {
            foreach ($x as $k => &$v) {
                if (is_array($v)) { $walk($v); continue; }
                if (is_string($v) && in_array($k, self::INSEGURAS, true)) { $tok = "__ATL_UNSAFE_" . ($n++) . "__"; $marcas['"' . $tok . '"'] = '!unsafe ' . json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $v = $tok; }
            }
        };
        $walk($inv);
        return strtr(json_encode($inv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $marcas);
    }
    /** Variables que pueden traer texto elegido por un usuario: se pasan a Ansible sin evaluar */
    private const INSEGURAS = ['ansible_password', 'ansible_become_password', 'ansible_ssh_pass', 'ansible_become_pass', 'ansible_user',
        'ansible_become_user', 'ansible_ssh_private_key_passphrase', 'ansible_ssh_private_key_file'];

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
