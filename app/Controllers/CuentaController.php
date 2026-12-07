<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};

class CuentaController extends Controller
{
    public function cambiar(): void
    {
        if (!Cuenta::cambiar($this->id())) flash('No tienes acceso a esa cuenta.', 'error');
        $v = (string) $this->input('volver', '/');
        $this->redirect(preg_match('#^/[a-z0-9/_-]*$#i', $v) && !str_contains($v, 'editar') && !str_contains($v, 'ver') ? $v : '/');
    }

    public function index(): void
    {
        $cuentas = DB::all("SELECT c.*,
            (SELECT COUNT(*) FROM servidores s WHERE s.cuenta_id = c.id) servidores,
            (SELECT COUNT(*) FROM vm_vmware v WHERE v.cuenta_id = c.id AND v.desaparecida_en IS NULL) vms,
            (SELECT COUNT(*) FROM vcenters v WHERE v.cuenta_id = c.id) vcenters,
            (SELECT group_concat(u.usuario, ', ') FROM usuario_cuenta uc JOIN app_usuarios u ON u.id = uc.usuario_id WHERE uc.cuenta_id = c.id) usuarios
            FROM cuentas c ORDER BY c.activa DESC, c.nombre");
        $this->render('admin/cuentas', ['titulo' => 'Cuentas', 'cuentas' => $cuentas]);
    }

    public function editar(): void
    {
        $c = $this->id() ? DB::one('SELECT * FROM cuentas WHERE id = ?', [$this->id()]) : ['id' => 0, 'nombre' => '', 'descripcion' => '', 'color' => '#0d9488', 'activa' => 1, 'sitios_prod' => '', 'logo' => null];
        if (!$c) $this->redirect('/admin/cuentas');
        $usuarios = DB::all("SELECT u.id, u.usuario, u.nombre, u.rol, u.activo, EXISTS(SELECT 1 FROM usuario_cuenta uc WHERE uc.usuario_id = u.id AND uc.cuenta_id = ?) asignado FROM app_usuarios u ORDER BY u.activo DESC, u.usuario", [$c['id']]);
        $this->render('admin/cuenta_form', ['titulo' => $c['id'] ? "Cuenta {$c['nombre']}" : 'Nueva cuenta', 'c' => $c, 'usuarios' => $usuarios]);
    }

    /** data URL de imagen rasterizada, chica y que de verdad sea imagen; si no, null */
    private static function validarLogo(string $l): ?string
    {
        if (strlen($l) > 400000 || !preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$#', $l, $m)) return null;
        $bin = base64_decode($m[2], true);
        $info = $bin !== false ? @getimagesizefromstring($bin) : false;
        if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true) || $info[0] > 512 || $info[1] > 512) return null;
        return 'data:' . $info['mime'] . ';base64,' . base64_encode($bin);
    }

    public function guardar(): void
    {
        $id = $this->id();
        $d = ['nombre' => mb_substr((string) $this->input('nombre'), 0, 60), 'descripcion' => mb_substr((string) $this->input('descripcion'), 0, 300),
              'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) $this->input('color')) ? $this->input('color') : '#0d9488', 'activa' => $this->input('activa') ? 1 : 0,
              // Sitios de producción (datacenter de VMware o sitio del servidor), separados por coma: piden autorización para medir
              'sitios_prod' => implode(', ', array_slice(array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 60), explode(',', (string) $this->input('sitios_prod')))))), 0, 30)) ?: null];
        // Imagen de la cuenta: llega ya reducida por el navegador (data URL PNG/JPEG/WebP, máx. 256 px). Nunca SVG (puede llevar scripts).
        if ($this->input('logo_quitar')) $d['logo'] = null;
        elseif (($l = (string) $this->input('logo')) !== '') {
            if (!($img = self::validarLogo($l))) { flash('La imagen no es válida: usa PNG, JPG o WebP.', 'error'); $this->redirect('/admin/cuentas/editar', ['id' => $id]); }
            $d['logo'] = $img;
        }
        if ($d['nombre'] === '') { flash('El nombre es obligatorio.', 'error'); $this->redirect('/admin/cuentas/editar', ['id' => $id]); }
        $dup = DB::val('SELECT id FROM cuentas WHERE nombre = ? AND id <> ?', [$d['nombre'], $id]);
        if ($dup) { flash('Ya existe una cuenta con ese nombre.', 'error'); $this->redirect('/admin/cuentas/editar', ['id' => $id]); }
        DB::transaccion(function () use (&$id, $d) {
            if ($id) DB::update('cuentas', $id, $d); else $id = DB::insert('cuentas', $d);
            DB::run('DELETE FROM usuario_cuenta WHERE cuenta_id = ?', [$id]);
            foreach ((array) ($_POST['usuarios'] ?? []) as $u) DB::run('INSERT OR IGNORE INTO usuario_cuenta (usuario_id, cuenta_id) SELECT id, ? FROM app_usuarios WHERE id = ?', [$id, (int) $u]);
        });
        Auth::evento('cuenta', "{$d['nombre']} guardada");
        if (!Cuenta::actual()) Cuenta::cambiar($id);
        flash("Cuenta {$d['nombre']} guardada.");
        $this->redirect('/admin/cuentas');
    }
}
