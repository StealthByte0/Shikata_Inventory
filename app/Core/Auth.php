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
    private const INACTIVIDAD_SEG = 2 * 3600;     // sin actividad (las páginas de progreso cuentan como actividad)
    private const SESION_MAX_SEG = 12 * 3600;     // vida máxima de una sesión aunque haya actividad
    private const IP_MAX_FALLAS = 20;             // fallas de login desde una misma IP en IP_VENTANA_MIN → se frena esa IP
    private const IP_VENTANA_MIN = 15;

    /** Rutas sin sesión */
    private const PUBLICAS = ['/login', '/instalar', '/idioma', '/sso/entrar', '/sso/regreso'];
    /** Rutas que exigen admin (prefijo) */
    private const SOLO_ADMIN = ['/admin'];
    /** GET que cambian algo o lanzan trabajo: exigen operador */
    private const GET_OPERADOR = ['/conexiones', '/conexiones/editar', '/servidores/editar'];
    /** POST que cualquier usuario con sesión puede hacer */
    private const POST_TODOS = ['/logout', '/perfil/password', '/perfil/guardar', '/perfil/foto', '/perfil/foto/quitar', '/cuenta/cambiar', '/csd/estandar/escoger', '/verificar', '/notificaciones/vistas', '/notificaciones/limpiar'];

    public static function iniciarSesion(): void
    {
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
        ini_set('session.use_strict_mode', '1');      // no acepta IDs de sesión inventados (fijación de sesión)
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/', 'secure' => $https]);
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
        if (isset($_SESSION['inicio']) && time() - $_SESSION['inicio'] > self::SESION_MAX_SEG) { self::cerrar('sesion_vencida'); return $u = null; }
        $_SESSION['visto'] = time();
        $r = DB::one('SELECT * FROM app_usuarios WHERE id = ? AND activo = 1', [$id]);
        if (!$r) { self::cerrar('usuario_inactivo'); return $u = null; }
        // Si la contraseña cambió (el usuario o un admin la reseteó), las demás sesiones abiertas se cierran
        if (isset($_SESSION['ph']) && !hash_equals($_SESSION['ph'], self::huellaPass($r['pass_hash']))) { self::cerrar('contrasena_cambiada'); return $u = null; }
        self::marcarSesion((int) $r['id']);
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
        $generico = 'Usuario o contraseña incorrectos.';
        // Freno por IP: muchas fallas desde la misma dirección (prueba de contraseñas contra varios usuarios)
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        if ((int) DB::val("SELECT COUNT(*) FROM app_bitacora WHERE evento = 'login_falla' AND ip = ? AND fecha >= datetime('now','localtime', ?)", [$ip, '-' . self::IP_VENTANA_MIN . ' minutes']) >= self::IP_MAX_FALLAS) {
            self::log(null, $usuario, 'login_frenado', "IP $ip");
            return 'Demasiados intentos desde esta dirección. Espera ' . self::IP_VENTANA_MIN . ' minutos.';
        }
        $u = DB::one('SELECT * FROM app_usuarios WHERE usuario = ?', [$usuario]);
        if (!$u) { password_verify($pass, password_hash('sin-usuario', PASSWORD_DEFAULT)); /* mismo costo que un usuario real */ self::log(null, $usuario, 'login_falla', 'no existe'); return $generico; }
        if (!(int) $u['activo']) { self::log($u['id'], $u['usuario'], 'login_falla', 'inactivo'); return $generico; }
        // Los usuarios que vienen del SSO no tienen contraseña en Shikata: solo entran por su proveedor
        if (($u['origen'] ?? 'local') === 'sso') { self::log($u['id'], $u['usuario'], 'login_falla', 'usuario SSO por login local'); return $generico; }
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
        self::abrirSesion($u, 'login_ok');
        return null;
    }

    /** Deja al usuario dentro (login local o SSO): nuevo ID de sesión, marcas de tiempo y huella de contraseña */
    public static function abrirSesion(array $u, string $evento, ?string $detalle = null): void
    {
        DB::run("UPDATE app_usuarios SET intentos = 0, bloqueado_hasta = NULL, ultimo_acceso = datetime('now','localtime') WHERE id = ?", [$u['id']]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        $_SESSION['visto'] = time();
        $_SESSION['inicio'] = time();
        $_SESSION['ph'] = self::huellaPass($u['pass_hash']);
        unset($_SESSION['csrf'], $_SESSION['sso'], $_SESSION['sk'], $_SESSION['sv'], $_SESSION['sa']);
        self::marcarSesion((int) $u['id']);
        self::log((int) $u['id'], $u['usuario'], $evento, $detalle);
    }

    /** Minutos sin ninguna petición para dar a alguien por desconectado (la pestaña abierta pregunta cada 15 s) */
    public const CONECTADO_MIN = 5;

    /**
     * Registro de la sesión en app_sesiones (quién está conectado). Se escribe a lo más una vez por minuto.
     * «actividad» solo avanza con lo que hace la persona (abrir una página, enviar un formulario), no con las consultas de fondo.
     */
    private static function marcarSesion(int $uid): void
    {
        if (PHP_SAPI === 'cli') return;
        try {
            $t = time(); $ahora = date('Y-m-d H:i:s', $t);
            $modo = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '';
            $ruta = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
            $fondo = $modo !== '' ? ($modo !== 'navigate' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET')
                                  : (isset($_GET['json']) || in_array($ruta, ['/corridas/en-curso'], true));
            if (empty($_SESSION['sk'])) {
                $_SESSION['sk'] = bin2hex(random_bytes(16));
                $ini = date('Y-m-d H:i:s', (int) ($_SESSION['inicio'] ?? $t));
                DB::run('INSERT OR IGNORE INTO app_sesiones (clave, usuario_id, inicio, visto, actividad, ip, navegador) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [hash('sha256', $_SESSION['sk']), $uid, $ini, $ahora, $ahora, $_SERVER['REMOTE_ADDR'] ?? null, mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300)]);
                $_SESSION['sv'] = $_SESSION['sa'] = $t;
                return;
            }
            $act = !$fondo && $t - (int) ($_SESSION['sa'] ?? 0) >= 60;
            if (!$act && $t - (int) ($_SESSION['sv'] ?? 0) < 60) return;
            DB::run('UPDATE app_sesiones SET visto = ?' . ($act ? ', actividad = ?' : '') . ' WHERE clave = ? AND fin IS NULL',
                $act ? [$ahora, $ahora, hash('sha256', $_SESSION['sk'])] : [$ahora, hash('sha256', $_SESSION['sk'])]);
            $_SESSION['sv'] = $t; if ($act) $_SESSION['sa'] = $t;
        } catch (\Throwable $e) {}   // el registro nunca debe impedir entrar
    }

    /** Sesiones abiertas ahora (con petición en los últimos CONECTADO_MIN minutos), la más reciente primero */
    public static function conectados(): array
    {
        $limite = date('Y-m-d H:i:s', time() - self::CONECTADO_MIN * 60);
        DB::run("DELETE FROM app_sesiones WHERE visto < ?", [date('Y-m-d H:i:s', time() - 30 * 86400)]);
        return DB::all("SELECT s.*, u.usuario, u.nombre, u.rol, u.foto, u.correo FROM app_sesiones s JOIN app_usuarios u ON u.id = s.usuario_id
                        WHERE s.fin IS NULL AND s.visto >= ? ORDER BY s.actividad DESC", [$limite]);
    }

    /** Huella corta del hash de la contraseña: si cambia, la sesión deja de valer */
    public static function huellaPass(?string $hash): string { return substr(hash('sha256', (string) $hash), 0, 20); }

    public static function cerrar(string $motivo = 'logout'): void
    {
        if (!empty($_SESSION['uid'])) self::log((int) $_SESSION['uid'], null, $motivo === 'logout' ? 'logout' : 'sesion_cerrada', $motivo === 'logout' ? null : $motivo);
        if (!empty($_SESSION['sk']))
            try { DB::run("UPDATE app_sesiones SET fin = datetime('now','localtime'), motivo = ? WHERE clave = ? AND fin IS NULL", [$motivo, hash('sha256', $_SESSION['sk'])]); } catch (\Throwable $e) {}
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
        try { \App\Services\Cadena::sellar('app_bitacora'); } catch (\Throwable $e) {}   // se reintenta en la siguiente vuelta del programador
    }
}
