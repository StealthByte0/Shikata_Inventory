<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database as DB;

class AuthController extends Controller
{
    public function login(): void
    {
        if (!Auth::hayUsuarios()) $this->redirect('instalar');
        if (Auth::usuario()) $this->redirect('');
        $this->renderSolo('auth/login', ['error' => null, 'usuario' => '']);
    }

    public function entrar(): void
    {
        $usuario = (string) $this->input('usuario', '');
        $err = Auth::intentar($usuario, (string) ($_POST['password'] ?? ''));
        if ($err) { $this->renderSolo('auth/login', ['error' => $err, 'usuario' => $usuario]); return; }
        $volver = $_SESSION['volver'] ?? '/';
        unset($_SESSION['volver']);
        if (!is_string($volver) || !str_starts_with($volver, '/') || str_starts_with($volver, '//')) $volver = '/';
        header('Location: ' . $volver); exit;
    }

    public function salir(): void
    {
        Auth::cerrar();
        flash('Sesión cerrada. ¡Hasta luego!', 'ok');
        $this->redirect('login');
    }

    /** Primer arranque: crear el administrador (solo si no hay ningún usuario) */
    public function instalar(): void
    {
        if (Auth::hayUsuarios()) $this->redirect('login');
        $this->renderSolo('auth/instalar', ['error' => null, 'd' => []]);
    }

    public function crearAdmin(): void
    {
        if (Auth::hayUsuarios()) $this->redirect('login');
        $d = ['usuario' => strtolower((string) $this->input('usuario', '')), 'nombre' => (string) $this->input('nombre', ''),
              'correo' => (string) $this->input('correo', '')];
        $p1 = (string) ($_POST['password'] ?? ''); $p2 = (string) ($_POST['password2'] ?? '');
        $err = !preg_match('/^[a-z][a-z0-9._-]{2,31}$/', $d['usuario']) ? 'Usuario: 3 a 32 caracteres, minúsculas, números, punto, guion.'
             : ($d['nombre'] === '' ? 'Escribe tu nombre.' : ($p1 !== $p2 ? 'Las contraseñas no coinciden.' : Auth::validarPass($p1, $d['usuario'])));
        if ($err) { $this->renderSolo('auth/instalar', ['error' => $err, 'd' => $d]); return; }
        $id = DB::insert('app_usuarios', $d + ['rol' => 'admin', 'pass_hash' => password_hash($p1, PASSWORD_DEFAULT)]);
        Auth::log($id, $d['usuario'], 'alta', 'administrador inicial');
        Auth::intentar($d['usuario'], $p1);
        flash('Bienvenido a Shikata. Ya puedes dar de alta a tu equipo en Administración → Usuarios.', 'ok');
        $this->redirect('');
    }
}
