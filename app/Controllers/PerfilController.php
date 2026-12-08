<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database as DB;

class PerfilController extends Controller
{
    public function index(): void
    {
        $u = Auth::usuario();
        $accesos = DB::all("SELECT evento, detalle, ip, fecha FROM app_bitacora WHERE usuario_id = ? ORDER BY id DESC LIMIT 15", [$u['id']]);
        $this->render('auth/perfil', ['titulo' => 'Mi perfil', 'u' => $u, 'accesos' => $accesos]);
    }

    public function guardar(): void
    {
        $u = Auth::usuario();
        $nombre = (string) $this->input('nombre', '');
        $correo = (string) $this->input('correo', '');
        if ($nombre === '') { flash('El nombre no puede ir vacío.', 'error'); $this->redirect('perfil'); }
        DB::run("UPDATE app_usuarios SET nombre = ?, correo = ?, actualizado_en = datetime('now','localtime') WHERE id = ?", [$nombre, $correo ?: null, $u['id']]);
        flash('Datos actualizados.', 'ok');
        $this->redirect('perfil');
    }

    public function password(): void
    {
        $u = Auth::usuario();
        if (($u['origen'] ?? 'local') === 'sso') { flash('Tu usuario entra por SSO: la contraseña se cambia en tu proveedor de identidad.', 'error'); $this->redirect('perfil'); }
        $actual = (string) ($_POST['actual'] ?? ''); $p1 = (string) ($_POST['password'] ?? ''); $p2 = (string) ($_POST['password2'] ?? '');
        $err = !password_verify($actual, $u['pass_hash']) ? 'La contraseña actual no es correcta.'
             : ($p1 !== $p2 ? 'Las contraseñas nuevas no coinciden.'
             : (password_verify($p1, $u['pass_hash']) ? 'La nueva contraseña debe ser distinta a la actual.' : Auth::validarPass($p1, $u['usuario'])));
        if ($err) { flash($err, 'error'); $this->redirect('perfil'); }
        $nuevo = password_hash($p1, PASSWORD_DEFAULT);
        DB::run("UPDATE app_usuarios SET pass_hash = ?, cambiar_pass = 0, actualizado_en = datetime('now','localtime') WHERE id = ?", [$nuevo, $u['id']]);
        session_regenerate_id(true);
        $_SESSION['ph'] = \App\Core\Auth::huellaPass($nuevo);   // esta sesión sigue; las demás del usuario se cierran solas
        Auth::log((int) $u['id'], $u['usuario'], 'cambio_pass');
        session_regenerate_id(true);
        flash('Contraseña actualizada.', 'ok');
        $this->redirect('perfil');
    }

    /** Recibe la foto ya recortada a 256x256 por el navegador (no hay GD en el servidor) */
    public function foto(): void
    {
        $u = Auth::usuario();
        $f = $_FILES['foto'] ?? null;
        $tipos = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $err = !$f || $f['error'] !== UPLOAD_ERR_OK ? 'No llegó la imagen.' : ($f['size'] > 1024 * 1024 ? 'La imagen pesa más de 1 MB.' : null);
        if (!$err) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            $dim = @getimagesize($f['tmp_name']);
            if (!isset($tipos[$mime]) || !$dim || $dim['mime'] !== $mime) $err = 'Solo JPG, PNG o WebP.';
            elseif ($dim[0] > 1024 || $dim[1] > 1024 || $dim[0] < 32 || $dim[1] < 32) $err = 'Tamaño de imagen no válido.';
        }
        if ($err) { flash($err, 'error'); $this->redirect('perfil'); }
        $dir = self::dir();
        $nombre = $u['id'] . '_' . bin2hex(random_bytes(8)) . '.' . $tipos[$mime];
        if (!move_uploaded_file($f['tmp_name'], "$dir/$nombre")) { flash('No se pudo guardar la imagen.', 'error'); $this->redirect('perfil'); }
        @chmod("$dir/$nombre", 0640);
        if ($u['foto'] && is_file("$dir/" . basename($u['foto']))) @unlink("$dir/" . basename($u['foto']));
        DB::run("UPDATE app_usuarios SET foto = ?, actualizado_en = datetime('now','localtime') WHERE id = ?", [$nombre, $u['id']]);
        Auth::log((int) $u['id'], $u['usuario'], 'cambio_foto');
        flash('Foto de perfil actualizada.', 'ok');
        $this->redirect('perfil');
    }

    public function quitarFoto(): void
    {
        $u = Auth::usuario();
        if ($u['foto'] && is_file(self::dir() . '/' . basename($u['foto']))) @unlink(self::dir() . '/' . basename($u['foto']));
        DB::run("UPDATE app_usuarios SET foto = NULL WHERE id = ?", [$u['id']]);
        flash('Foto quitada; se muestran tus iniciales.', 'ok');
        $this->redirect('perfil');
    }

    /** Sirve la foto de un usuario (requiere sesión; vive fuera de public/) */
    public function avatar(): void
    {
        $foto = DB::val('SELECT foto FROM app_usuarios WHERE id = ?', [$this->id()]);
        $ruta = $foto ? self::dir() . '/' . basename((string) $foto) : '';
        if (!$ruta || !is_file($ruta)) { http_response_code(404); exit; }
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($ruta, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        header('Cache-Control: private, max-age=604800');
        readfile($ruta); exit;
    }

    private static function dir(): string
    {
        $d = BASE_PATH . '/storage/avatars';
        if (!is_dir($d)) mkdir($d, 0750, true);
        return $d;
    }

    /** La campanita se abrió: lo que había queda como leído */
    public function notificacionesVistas(): void
    {
        \App\Services\Notificaciones::marcarVistas();
        $this->json(['ok' => true]);
    }

    /** Limpiar: se ocultan las de este usuario hasta ahora (a los demás les siguen saliendo) */
    public function notificacionesLimpiar(): void
    {
        \App\Services\Notificaciones::limpiar();
        $this->json(['ok' => true]);
    }
}
