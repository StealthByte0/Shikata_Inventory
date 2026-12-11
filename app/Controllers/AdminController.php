<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database as DB;

class AdminController extends Controller
{
    public function usuarios(): void
    {
        $filas = DB::all("SELECT u.*, c.usuario creador FROM app_usuarios u LEFT JOIN app_usuarios c ON c.id = u.creado_por ORDER BY u.activo DESC, u.rol, u.usuario");
        $porRol = [];
        foreach ($filas as $f) if ($f['activo']) $porRol[$f['rol']] = ($porRol[$f['rol']] ?? 0) + 1;
        $this->render('admin/usuarios', ['titulo' => 'Usuarios y roles', 'filas' => $filas, 'porRol' => $porRol,
            'yo' => Auth::usuario(), 'temporal' => $_SESSION['pass_temporal'] ?? null, 'conectados' => Auth::conectados()]);
        unset($_SESSION['pass_temporal']);
    }

    public function nuevo(): void
    {
        $this->render('admin/usuario_form', ['titulo' => 'Nuevo usuario', 'd' => ['rol' => 'consulta', 'activo' => 1]]);
    }

    public function editar(): void
    {
        $d = DB::one('SELECT * FROM app_usuarios WHERE id = ?', [$this->id()]);
        if (!$d) $this->redirect('admin/usuarios');
        $this->render('admin/usuario_form', ['titulo' => 'Editar ' . $d['usuario'], 'd' => $d]);
    }

    public function guardar(): void
    {
        $yo = Auth::usuario();
        $id = $this->id();
        $d = ['nombre' => (string) $this->input('nombre', ''), 'correo' => ((string) $this->input('correo', '')) ?: null,
              'rol' => (string) $this->input('rol', 'consulta')];
        if (!isset(Auth::ROLES[$d['rol']])) $d['rol'] = 'consulta';
        $volver = $id ? ['admin/usuarios/editar', ['id' => $id]] : ['admin/usuarios/nuevo', []];
        if ($d['nombre'] === '') { flash('El nombre es obligatorio.', 'error'); $this->redirect(...$volver); }
        if ($id) {
            $antes = DB::one('SELECT * FROM app_usuarios WHERE id = ?', [$id]);
            if (!$antes) $this->redirect('admin/usuarios');
            if ($antes['rol'] === 'admin' && $d['rol'] !== 'admin' && $this->adminsActivos() <= 1) {
                flash('No puedes quitar el rol al último administrador activo.', 'error'); $this->redirect(...$volver);
            }
            DB::run("UPDATE app_usuarios SET nombre = ?, correo = ?, rol = ?, actualizado_en = datetime('now','localtime') WHERE id = ?",
                [$d['nombre'], $d['correo'], $d['rol'], $id]);
            if ($antes['rol'] !== $d['rol']) Auth::log((int) $yo['id'], null, 'cambio_rol', "{$antes['usuario']}: {$antes['rol']} → {$d['rol']}");
            flash("Usuario {$antes['usuario']} actualizado.", 'ok');
            $this->redirect('admin/usuarios');
        }
        $usuario = strtolower((string) $this->input('usuario', ''));
        if (!preg_match('/^[a-z][a-z0-9._-]{2,31}$/', $usuario)) { flash('Usuario: 3 a 32 caracteres, minúsculas, números, punto o guion; empieza con letra.', 'error'); $this->redirect(...$volver); }
        if (DB::val('SELECT 1 FROM app_usuarios WHERE usuario = ?', [$usuario])) { flash("El usuario $usuario ya existe.", 'error'); $this->redirect(...$volver); }
        $tmp = self::passTemporal();
        $nid = DB::insert('app_usuarios', $d + ['usuario' => $usuario, 'pass_hash' => password_hash($tmp, PASSWORD_DEFAULT),
            'cambiar_pass' => 1, 'creado_por' => $yo['id']]);
        Auth::log((int) $yo['id'], null, 'alta', "$usuario ({$d['rol']})");
        $_SESSION['pass_temporal'] = ['usuario' => $usuario, 'pass' => $tmp];
        $this->redirect('admin/usuarios');
    }

    public function estado(): void
    {
        $yo = Auth::usuario();
        $u = DB::one('SELECT * FROM app_usuarios WHERE id = ?', [$this->id()]);
        if (!$u) $this->redirect('admin/usuarios');
        if ((int) $u['id'] === (int) $yo['id']) { flash('No puedes desactivar tu propia cuenta.', 'error'); $this->redirect('admin/usuarios'); }
        $nuevo = (int) $u['activo'] ? 0 : 1;
        if (!$nuevo && $u['rol'] === 'admin' && $this->adminsActivos() <= 1) { flash('Es el último administrador activo.', 'error'); $this->redirect('admin/usuarios'); }
        DB::run("UPDATE app_usuarios SET activo = ?, intentos = 0, bloqueado_hasta = NULL, actualizado_en = datetime('now','localtime') WHERE id = ?", [$nuevo, $u['id']]);
        Auth::log((int) $yo['id'], null, $nuevo ? 'activar' : 'desactivar', $u['usuario']);
        flash("Usuario {$u['usuario']} " . ($nuevo ? 'activado' : 'desactivado') . '.', 'ok');
        $this->redirect('admin/usuarios');
    }

    public function reset(): void
    {
        $yo = Auth::usuario();
        $u = DB::one('SELECT * FROM app_usuarios WHERE id = ?', [$this->id()]);
        if (!$u) $this->redirect('admin/usuarios');
        if (($u['origen'] ?? 'local') === 'sso') { flash("{$u['usuario']} entra por SSO: su contraseña se administra en el proveedor de identidad.", 'error'); $this->redirect('admin/usuarios'); }
        $tmp = self::passTemporal();
        DB::run("UPDATE app_usuarios SET pass_hash = ?, cambiar_pass = 1, intentos = 0, bloqueado_hasta = NULL, actualizado_en = datetime('now','localtime') WHERE id = ?",
            [password_hash($tmp, PASSWORD_DEFAULT), $u['id']]);
        Auth::log((int) $yo['id'], null, 'reset_pass', $u['usuario']);
        $_SESSION['pass_temporal'] = ['usuario' => $u['usuario'], 'pass' => $tmp];
        $this->redirect('admin/usuarios');
    }

    public function bitacora(): void
    {
        $ev = (string) $this->input('evento', '');
        $w = $ev !== '' ? 'WHERE evento = ?' : '';
        $filas = DB::all("SELECT * FROM app_bitacora $w ORDER BY id DESC LIMIT 1000", $ev !== '' ? [$ev] : []);
        $eventos = DB::all('SELECT evento, COUNT(*) n FROM app_bitacora GROUP BY evento ORDER BY n DESC');
        $this->render('admin/bitacora', ['titulo' => 'Bitácora de accesos', 'filas' => $filas, 'eventos' => $eventos, 'ev' => $ev]);
    }

    /** Integridad de la bitácora, cambios y eventos (cadena de sellos) */
    public function integridad(): void
    {
        $res = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $res = \App\Services\Cadena::verificarTodo();
            $mal = array_filter($res, fn($r) => !$r['ok']);
            Auth::evento('integridad', $mal ? 'verificación con problemas: ' . implode(', ', array_column($mal, 'nombre')) : 'verificación correcta');
        }
        $this->render('admin/integridad', ['titulo' => 'Integridad de registros', 'res' => $res,
            'ultima' => DB::one("SELECT fecha, detalle, evento FROM app_bitacora WHERE evento IN ('integridad', 'integridad_rota') ORDER BY id DESC LIMIT 1")]);
    }

    private function adminsActivos(): int
    {
        return (int) DB::val("SELECT COUNT(*) FROM app_usuarios WHERE rol = 'admin' AND activo = 1");
    }

    /** 16 caracteres legibles con las 4 clases; se muestra una sola vez */
    private static function passTemporal(): string
    {
        $sets = ['abcdefghijkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '#%+=@!?'];
        $p = [];
        foreach ($sets as $s) $p[] = $s[random_int(0, strlen($s) - 1)];
        $todo = implode('', $sets);
        while (count($p) < 16) $p[] = $todo[random_int(0, strlen($todo) - 1)];
        for ($i = count($p) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$p[$i], $p[$j]] = [$p[$j], $p[$i]]; }
        return implode('', $p);
    }
}
