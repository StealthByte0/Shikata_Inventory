<?php
namespace App\Core;

use App\Core\Database as DB;

/**
 * Sesión y permisos de Shikata.
 * Roles: admin > operador > consulta. Cada ruta pide un nivel mínimo (ver nivelRuta()).
 */
class Auth
{
    public const ROLES = [
        'admin'    => ['Administrador', 'Todas las cuentas, usuarios, roles y bitácora', 'danger', 3],
        'operador' => ['Operador', 'Configura conexiones de sus cuentas, barre VMware, recolecta y edita el inventario', 'primary', 2],
        'consulta' => ['Consulta', 'Solo ve el inventario de sus cuentas', 'secondary', 1],
    ];
    private const MAX_INTENTOS = 5;
    private const BLOQUEO_MIN = 15;
    private const INACTIVIDAD_SEG = 8 * 3600;

    /** Rutas sin sesión */
    private const PUBLICAS = ['/login', '/instalar', '/idioma'];
    /** Rutas que exigen admin (prefijo) */
    private const SOLO_ADMIN = ['/admin'];
    /** GET que cambian algo o lanzan trabajo: exigen operador */
    private const GET_OPERADOR = ['/conexiones', '/conexiones/editar', '/servidores/editar'];
    /** POST que cualquier usuario con sesión puede hacer */
    private const POST_TODOS = ['/logout', '/perfil/password', '/perfil/guardar', '/perfil/foto', '/perfil/foto/quitar', '/cuenta/cambiar', '/csd/estandar/escoger', '/verificar'];

    public static function iniciarSesion(): void
    {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
        session_name('atalaya');
        session_start();
    }

    public static function usuario(): ?array
    {
        static $u = false;
        if ($u !== false) return $u;
        $id = $_SESSION['uid'] ?? null;
        if (!$id) return $u = null;
        if (time() - ($_SESSION['visto'] ?? 0) > self::INACTIVIDAD_SEG) { self::cerrar('inactividad'); return $u = null; }
        $_SESSION['visto'] = time();
        $r = DB::one('SELECT * FROM app_usuarios WHERE id = ? AND activo = 1', [$id]);
        if (!$r) { self::cerrar('usuario_inactivo'); return $u = null; }
        return $u = $r;
    }

    public static function nivel(?string $rol): int { return self::ROLES[$rol][3] ?? 0; }
    public static function puede(string $rolMinimo): bool { return self::nivel(self::usuario()['rol'] ?? null) >= self::nivel($rolMinimo); }
    public static function hayUsuarios(): bool { return (int) DB::val('SELECT COUNT(*) FROM app_usuarios') > 0; }

    /** Nivel que pide una ruta: null = pública */
    public static function nivelRuta(string $metodo, string $ruta): ?string
    {
        if (in_array($ruta, self::PUBLICAS, true)) return null;
        foreach (self::SOLO_ADMIN as $p) if ($ruta === $p || str_starts_with($ruta, $p . '/')) return 'admin';
        if ($metodo === 'POST') return in_array($ruta, self::POST_TODOS, true) ? 'consulta' : 'operador';
        if (in_array($ruta, self::GET_OPERADOR, true)) return 'operador';
        return 'consulta';
    }

    /** Guarda de cada petición. Corta la respuesta si no hay permiso. */
    public static function proteger(string $metodo, string $ruta): void
    {
        $nivel = self::nivelRuta($metodo, $ruta);
        if ($nivel === null) return;
        $u = self::usuario();
        $ajax = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
        if (!$u) {
            if ($ajax || $metodo === 'POST') { http_response_code(401); exit('Sesión vencida. Vuelve a entrar.'); }
            $_SESSION['volver'] = $_SERVER['REQUEST_URI'] ?? '/';
            header('Location: ' . (self::hayUsuarios() ? '/login' : '/instalar')); exit;
        }
        if ((int) $u['cambiar_pass'] === 1 && !in_array($ruta, ['/perfil', '/perfil/password', '/logout'], true)) {
            flash('Antes de seguir, cambia tu contraseña temporal.', 'info');
            header('Location: /perfil'); exit;
        }
        if (!self::puede($nivel)) {
            http_response_code(403);
            (new Controller())->render('auth/403', ['titulo' => 'Sin permiso', 'nivel' => $nivel]);
            exit;
        }
    }

    /** @return string|null mensaje de error, null si entró */
    public static function intentar(string $usuario, string $pass): ?string
    {
        $u = DB::one('SELECT * FROM app_usuarios WHERE usuario = ?', [$usuario]);
        $generico = 'Usuario o contraseña incorrectos.';
        if (!$u) { password_verify($pass, password_hash('sin-usuario', PASSWORD_DEFAULT)); /* mismo costo que un usuario real */ self::log(null, $usuario, 'login_falla', 'no existe'); return $generico; }
        if (!(int) $u['activo']) { self::log($u['id'], $u['usuario'], 'login_falla', 'inactivo'); return $generico; }
        if ($u['bloqueado_hasta'] && strtotime($u['bloqueado_hasta']) > time()) {
            self::log($u['id'], $u['usuario'], 'login_falla', 'bloqueado');
            return 'Cuenta bloqueada por intentos fallidos. Intenta después de las ' . date('H:i', strtotime($u['bloqueado_hasta'])) . '.';
        }
        if (!password_verify($pass, $u['pass_hash'])) {
            $n = (int) $u['intentos'] + 1;
            if ($n >= self::MAX_INTENTOS) {
                $hasta = date('Y-m-d H:i:s', time() + self::BLOQUEO_MIN * 60);
                DB::run('UPDATE app_usuarios SET intentos = 0, bloqueado_hasta = ? WHERE id = ?', [$hasta, $u['id']]);
                self::log($u['id'], $u['usuario'], 'bloqueo', self::MAX_INTENTOS . ' intentos fallidos');
                return 'Demasiados intentos. Cuenta bloqueada ' . self::BLOQUEO_MIN . ' minutos.';
            }
            DB::run('UPDATE app_usuarios SET intentos = ? WHERE id = ?', [$n, $u['id']]);
            self::log($u['id'], $u['usuario'], 'login_falla', "intento $n");
            return $generico;
        }
        if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT))
            DB::run('UPDATE app_usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
        DB::run("UPDATE app_usuarios SET intentos = 0, bloqueado_hasta = NULL, ultimo_acceso = datetime('now','localtime') WHERE id = ?", [$u['id']]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        $_SESSION['visto'] = time();
        unset($_SESSION['csrf']);
        self::log($u['id'], $u['usuario'], 'login_ok');
        return null;
    }

    public static function cerrar(string $motivo = 'logout'): void
    {
        if (!empty($_SESSION['uid'])) self::log((int) $_SESSION['uid'], null, $motivo === 'logout' ? 'logout' : 'sesion_cerrada', $motivo === 'logout' ? null : $motivo);
        $_SESSION = [];
        session_regenerate_id(true);
    }

    /** Reglas de contraseña. @return string|null error */
    public static function validarPass(string $p, string $usuario = ''): ?string
    {
        if (mb_strlen($p) < 12) return 'La contraseña debe tener al menos 12 caracteres.';
        $clases = (int) preg_match('/[a-z]/', $p) + (int) preg_match('/[A-Z]/', $p) + (int) preg_match('/\d/', $p) + (int) preg_match('/[^a-zA-Z\d]/', $p);
        if ($clases < 3) return 'Usa al menos 3 de: minúsculas, mayúsculas, números y símbolos.';
        if ($usuario !== '' && stripos($p, $usuario) !== false) return 'La contraseña no puede contener el usuario.';
        return null;
    }

    /** Evento del usuario en sesión */
    public static function evento(string $evento, ?string $detalle = null): void
    {
        $u = self::usuario(); self::log($u['id'] ?? null, $u['usuario'] ?? null, $evento, $detalle);
    }

    public static function log(?int $uid, ?string $usuario, string $evento, ?string $detalle = null): void
    {
        if ($usuario === null && $uid) $usuario = DB::val('SELECT usuario FROM app_usuarios WHERE id = ?', [$uid]);
        DB::insert('app_bitacora', ['usuario_id' => $uid, 'usuario' => $usuario, 'evento' => $evento, 'cuenta_id' => $_SESSION['cuenta_id'] ?? null,
            'detalle' => $detalle, 'ip' => $_SERVER['REMOTE_ADDR'] ?? 'cli']);
    }
}
