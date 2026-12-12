<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB, Secreto};
use App\Services\{Barrido, Recoleccion};

/** vCenters, credenciales SSH y bastiones de la cuenta activa. Los secretos nunca regresan al navegador. */
class ConexionController extends Controller
{
    private const TABLAS = ['vcenter' => 'vcenters', 'credencial' => 'credenciales', 'bastion' => 'bastiones'];

    public function index(): void
    {
        $cta = Cuenta::id();
        $this->render('conexiones/index', ['titulo' => 'Conexiones',
            'vcenters' => DB::all('SELECT v.*, b.nombre bastion FROM vcenters v LEFT JOIN bastiones b ON b.id = v.bastion_id WHERE v.cuenta_id = ? ORDER BY v.nombre', [$cta]),
            'vmsPrueba' => self::vmsPrueba($cta),
            'creds' => DB::all("SELECT c.*, b.nombre bastion, (SELECT COUNT(*) FROM servidores s WHERE s.credencial_id = c.id) usos,
                (SELECT COUNT(*) FROM intentos i WHERE i.credencial_id = c.id AND i.resultado = 'auth' AND i.fecha >= datetime('now','localtime','-1 day')) rechazos FROM credenciales c LEFT JOIN bastiones b ON b.id = c.bastion_id WHERE c.cuenta_id = ? ORDER BY c.prioridad, c.id", [$cta]),
            'bastiones' => DB::all('SELECT * FROM bastiones WHERE cuenta_id = ? ORDER BY nombre', [$cta]),
            'gcps' => DB::all('SELECT c.*, (SELECT COUNT(*) FROM vm_gcp g WHERE g.conexion_id = c.id AND g.desaparecida_en IS NULL) vms FROM gcp_conexiones c WHERE c.cuenta_id = ? ORDER BY c.nombre', [$cta])]);
    }

    public function editar(): void
    {
        $cta = Cuenta::id();
        $tipo = (string) $this->input('tipo');
        if (!isset(self::TABLAS[$tipo])) $this->redirect('/conexiones');
        $r = $this->id() ? DB::one('SELECT * FROM ' . self::TABLAS[$tipo] . ' WHERE id = ? AND cuenta_id = ?', [$this->id(), $cta]) : [];
        if ($this->id() && !$r) $this->redirect('/conexiones');
        $tiene = [];
        foreach (['secreto', 'llave', 'passphrase', 'become_pass'] as $k) { $tiene[$k] = !empty($r[$k]); unset($r[$k]); }
        $nombres = ['vcenter' => 'vCenter', 'credencial' => 'credencial SSH', 'bastion' => 'bastión'];
        if ($tipo === 'credencial' && !$this->id()) $r['prioridad'] = 10 + (int) DB::val('SELECT MAX(prioridad) FROM credenciales WHERE cuenta_id = ?', [$cta]);
        $hermanas = $tipo === 'credencial' ? DB::all('SELECT id, nombre, usuario, activo FROM credenciales WHERE cuenta_id = ? ORDER BY prioridad, id', [$cta]) : [];
        $this->render('conexiones/form', ['titulo' => ($this->id() ? 'Editar ' : 'Nuevo ') . $nombres[$tipo], 'tipo' => $tipo, 'r' => $r, 'tiene' => $tiene, 'hermanas' => $hermanas,
            'bastiones' => DB::all('SELECT id, nombre FROM bastiones WHERE cuenta_id = ? ORDER BY nombre', [$cta])]);
    }

    public function guardar(): void
    {
        $cta = Cuenta::id();
        $tipo = (string) $this->input('tipo'); $id = $this->id();
        if (!isset(self::TABLAS[$tipo])) $this->redirect('/conexiones');
        $t = self::TABLAS[$tipo];
        if ($id && !DB::val("SELECT 1 FROM $t WHERE id = ? AND cuenta_id = ?", [$id, $cta])) $this->redirect('/conexiones');
        $s = fn($k, $n = 200) => mb_substr((string) $this->input($k, ''), 0, $n);
        $bast = (int) $this->input('bastion_id') ?: null;
        if ($bast && !DB::val('SELECT 1 FROM bastiones WHERE id = ? AND cuenta_id = ?', [$bast, $cta])) $bast = null;
        $d = match ($tipo) {
            'vcenter' => ['nombre' => $s('nombre', 60), 'host' => $s('host'), 'puerto' => (int) $this->input('puerto', 443) ?: 443, 'usuario' => $s('usuario'),
                          'verificar_tls' => $this->input('verificar_tls') ? 1 : 0, 'bastion_id' => $bast, 'activo' => $this->input('activo') ? 1 : 0],
            'credencial' => ['nombre' => $s('nombre', 60), 'usuario' => $s('usuario', 64), 'auth' => $this->input('auth') === 'llave' ? 'llave' : 'password',
                             'become' => in_array($this->input('become'), ['sudo', 'su', 'ninguno'], true) ? $this->input('become') : 'sudo',
                             'bastion_id' => $bast, 'prioridad' => (int) $this->input('prioridad', 10), 'activo' => $this->input('activo') ? 1 : 0],
            'bastion' => ['nombre' => $s('nombre', 60), 'modo' => $this->input('modo') === 'alias' ? 'alias' : 'manual', 'alias' => $s('alias', 100),
                          'host' => $s('host'), 'puerto' => (int) $this->input('puerto', 22) ?: 22, 'usuario' => $s('usuario', 64), 'auth' => $this->input('auth') === 'password' ? 'password' : 'llave'],
        };
        if ($tipo === 'bastion' && $bast === null) unset($d['bastion_id']);
        // Huella del certificado: se olvida a pedido (certificado renovado) o si cambia el host/puerto; se vuelve a fijar en el siguiente «Probar» o barrido
        if ($tipo === 'vcenter' && $id) {
            $ant = DB::one('SELECT host, puerto FROM vcenters WHERE id = ?', [$id]);
            if ($this->input('olvidar_huella') || $ant['host'] !== $d['host'] || (int) $ant['puerto'] !== $d['puerto']) { $d['huella_tls'] = null; $d['huella_en'] = null; }
        }
        $faltan = array_filter(['nombre' => $d['nombre'] ?? '', 'host' => $tipo === 'vcenter' || ($tipo === 'bastion' && $d['modo'] === 'manual') ? $d['host'] : 'x',
                                'usuario' => $tipo !== 'bastion' || $d['modo'] === 'manual' ? $d['usuario'] : 'x', 'alias' => $tipo === 'bastion' && $d['modo'] === 'alias' ? $d['alias'] : 'x'], fn($v) => $v === '');
        if ($tipo === 'bastion' && $d['modo'] === 'alias' && !preg_match('/^[A-Za-z0-9._-]+$/', $d['alias'])) $faltan['alias'] = 1;
        if ($faltan) { flash('Revisa: ' . implode(', ', array_keys($faltan)) . '.', 'error'); $this->redirect('/conexiones/editar', ['tipo' => $tipo, 'id' => $id]); }
        // Secretos: vacío = se conserva el actual; "quitar_x" = se borra
        foreach (['secreto', 'llave', 'passphrase', 'become_pass'] as $k) {
            if ($tipo === 'vcenter' && $k !== 'secreto') continue;
            if ($tipo === 'bastion' && $k === 'become_pass') continue;
            $v = (string) ($_POST[$k] ?? '');
            if ($k === 'llave' && !empty($_FILES['llave_archivo']['tmp_name']) && is_uploaded_file($_FILES['llave_archivo']['tmp_name']) && $_FILES['llave_archivo']['size'] < 20000)
                $v = (string) file_get_contents($_FILES['llave_archivo']['tmp_name']);
            if ($v !== '') {
                if ($k === 'llave' && !preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $v)) { flash('La llave no parece una llave privada (falta «BEGIN … PRIVATE KEY»).', 'error'); $this->redirect('/conexiones/editar', ['tipo' => $tipo, 'id' => $id]); }
                $d[$k] = Secreto::cifrar($v);
            } elseif ($this->input("quitar_$k")) $d[$k] = null;
        }
        if (!$id && $tipo === 'vcenter' && empty($d['secreto'])) { flash('Falta la contraseña del vCenter.', 'error'); $this->redirect('/conexiones/editar', ['tipo' => $tipo]); }
        if ($id) DB::update($t, $id, $d); else $id = DB::insert($t, $d + ['cuenta_id' => $cta]);
        $fila = DB::one("SELECT * FROM $t WHERE id = ?", [$id]);
        if ($tipo === 'credencial' && $fila['auth'] === 'llave' && !$fila['llave']) flash('Ojo: la credencial es por llave y aún no tiene llave cargada.', 'info');
        if ($tipo === 'credencial' && $fila['auth'] === 'password' && !$fila['secreto']) flash('Ojo: la credencial es por contraseña y aún no tiene contraseña.', 'info');
        Auth::evento('conexion', "$tipo {$d['nombre']} guardado (sin secretos)");
        flash('Guardado. Los secretos quedaron cifrados.');
        $this->redirect('/conexiones');
    }

    public function borrar(): void
    {
        $cta = Cuenta::id(); $tipo = (string) $this->input('tipo');
        if (isset(self::TABLAS[$tipo])) { DB::run('DELETE FROM ' . self::TABLAS[$tipo] . ' WHERE id = ? AND cuenta_id = ?', [$this->id(), $cta]); Auth::evento('conexion', "$tipo #{$this->id()} borrado"); flash('Borrado.'); }
        $this->redirect('/conexiones');
    }

    /** Sube o baja una credencial en el orden de intentos (renumera 10, 20, 30…) */
    public function mover(): void
    {
        $cta = Cuenta::id();
        $ids = array_column(DB::all('SELECT id FROM credenciales WHERE cuenta_id = ? ORDER BY prioridad, id', [$cta]), 'id');
        $k = array_search($this->id(), $ids);
        $d = $this->input('dir') === 'arriba' ? -1 : 1;
        if ($k !== false && isset($ids[$k + $d])) { [$ids[$k], $ids[$k + $d]] = [$ids[$k + $d], $ids[$k]]; }
        foreach ($ids as $n => $id) DB::run('UPDATE credenciales SET prioridad = ? WHERE id = ?', [($n + 1) * 10, $id]);
        $this->redirect('/conexiones');
    }

    /** Prueba una credencial en una sola VM (AJAX) */
    public function probarCredencial(): void
    {
        $cta = Cuenta::id();
        set_time_limit(180);
        $r = Recoleccion::probar($cta, $this->id(), (int) $this->input('vm_id'));
        Auth::evento('probar_credencial', "credencial #{$this->id()} en VM #" . (int) $this->input('vm_id') . ': ' . ($r['ok'] ? 'ok' : ($r['tipo'] ?? 'error')));
        $this->json($r);
    }

    public function probar(): void
    {
        $cta = Cuenta::id();
        $v = DB::one('SELECT * FROM vcenters WHERE id = ? AND cuenta_id = ?', [$this->id(), $cta]);
        if (!$v) $this->json(['ok' => false, 'error' => 'No existe']);
        set_time_limit(180);
        $r = Barrido::consultar($v, true);
        DB::update('vcenters', (int) $v['id'], $r['ok'] ? ['version' => $r['version'], 'ultimo_error' => null] : ['ultimo_error' => $r['error']]);
        $h = $r['ok'] ? Barrido::fijarHuella($v, $r) : null;
        $this->json(['ok' => $r['ok'], 'mensaje' => $r['ok'] ? "Conexión correcta: {$r['version']}" . ($h ? " · huella del certificado fijada ($h)" : '') : $r['error']]);
    }

    /** VMs Linux encendidas para elegir dónde probar: primero las que aún no entran */
    private static function vmsPrueba(int $cta): array
    {
        $out = [];
        foreach (Recoleccion::candidatas($cta) as $v) {
            $srv = DB::val('SELECT hostname FROM servidores WHERE vm_id = ?', [$v['id']]);
            $out[] = ['id' => $v['id'], 'nombre' => $v['nombre'], 'ip' => json_decode($v['ips'], true)[0] ?? '', 'dentro' => (bool) $srv];
        }
        usort($out, fn($a, $b) => [$a['dentro'], $a['nombre']] <=> [$b['dentro'], $b['nombre']]);
        return $out;
    }
}
