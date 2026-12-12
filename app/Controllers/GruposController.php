<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Estandar, GruposApp};

/** Grupos de aplicación: juntar los servidores de un aplicativo y ver/reportar su seguridad y cumplimiento como uno solo */
class GruposController extends Controller
{
    public function index(): void
    {
        $cuenta = Cuenta::id();
        $this->render('grupos/index', ['titulo' => 'Grupos de aplicación',
            'grupos' => GruposApp::lista($cuenta),
            'estandares' => array_column(Estandar::lista($cuenta), null, 'id'),
            'conAplicativo' => (int) DB::val("SELECT COUNT(DISTINCT TRIM(aplicativo)) FROM servidores WHERE cuenta_id = ? AND TRIM(COALESCE(aplicativo, '')) <> ''", [$cuenta])]);
    }

    public function ver(): void
    {
        $cuenta = Cuenta::id();
        $g = GruposApp::uno($cuenta, $this->id());
        if (!$g) { flash('Ese grupo no existe.', 'error'); $this->redirect('/grupos'); }
        $tab = in_array($this->input('tab'), ['servidores', 'vulnerabilidades', 'cumplimiento', 'software'], true) ? $this->input('tab') : 'servidores';
        $mi = GruposApp::miembros($cuenta, (int) $g['id']);
        $ids = array_map(fn($s) => (int) $s['id'], $mi);
        $hosts = array_column($mi, 'hostname', 'id');
        $m = GruposApp::metricas($cuenta, $ids);
        $res = GruposApp::resumir($ids, $m);
        $est = array_column(Estandar::lista($cuenta), null, 'id');
        $estSel = (int) $this->input('estandar') ?: (array_key_first($res['csd']) ?? 0);
        $this->render('grupos/ver', ['titulo' => 'Grupo · ' . $g['nombre'], 'g' => $g, 'tab' => $tab, 'mi' => $mi, 'm' => $m, 'res' => $res, 'est' => $est, 'estSel' => $estSel,
            'tendencia' => GruposApp::tendencia($cuenta, $ids),
            'vulns' => $tab === 'vulnerabilidades' ? GruposApp::vulnerabilidades($m, $hosts) : [],
            'fallidos' => $tab === 'cumplimiento' && $estSel ? GruposApp::controlesFallidos($m, $estSel, $hosts) : [],
            'software' => $tab === 'software' ? GruposApp::software($m, $hosts) : [],
            // Para el modal «Agregar servidores»: el inventario que aún no está en el grupo
            'disponibles' => DB::all('SELECT id, hostname, ip_acceso, so, entorno, aplicativo FROM servidores WHERE cuenta_id = ?' . ($ids ? ' AND id NOT IN (' . implode(',', $ids) . ')' : '') . ' ORDER BY hostname COLLATE NOCASE', [$cuenta]),
            'creds' => DB::all('SELECT id, nombre, usuario, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, id', [$cuenta])]);
    }

    public function guardar(): void
    {
        $id = (int) $this->input('id') ?: null;
        if ($id && !GruposApp::uno(Cuenta::id(), $id)) $this->redirect('/grupos');
        try { $id = GruposApp::guardar(Cuenta::id(), $_POST, $id); flash('Grupo guardado.'); $this->redirect('/grupos/ver', ['id' => $id]); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); $id ? $this->redirect('/grupos/ver', ['id' => $id]) : $this->redirect('/grupos'); }
    }

    public function borrar(): void
    {
        $g = GruposApp::uno(Cuenta::id(), $this->id());
        if ($g) { DB::run('DELETE FROM grupos_app WHERE id = ?', [$g['id']]); Auth::evento('grupo_app_borrado', $g['nombre']); flash("Grupo «{$g['nombre']}» borrado. Sus servidores no se tocaron."); }
        $this->redirect('/grupos');
    }

    public function agregar(): void
    {
        $cuenta = Cuenta::id();
        $g = GruposApp::uno($cuenta, $this->id());
        if (!$g) $this->redirect('/grupos');
        $ids = (array) ($_POST['servidores'] ?? []);
        $faltan = [];
        if (trim((string) $this->input('lista')) !== '') { [$porLista, $faltan] = GruposApp::resolverLista($cuenta, (string) $this->input('lista')); $ids = array_merge($ids, $porLista); }
        $n = GruposApp::agregar($cuenta, (int) $g['id'], $ids, $this->input('rol') ?: null);
        flash("$n servidor(es) agregado(s) al grupo." . ($faltan ? ' No se encontraron en el inventario: ' . implode(', ', array_slice($faltan, 0, 20)) . (count($faltan) > 20 ? '…' : '') : ''), $faltan && !$n ? 'error' : 'ok');
        if ($n) Auth::evento('grupo_app_servidores', "+$n en {$g['nombre']}");
        $this->redirect('/grupos/ver', ['id' => $g['id']]);
    }

    public function quitar(): void
    {
        $g = GruposApp::uno(Cuenta::id(), $this->id());
        if (!$g) $this->redirect('/grupos');
        $ids = array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])));
        $n = $ids ? DB::run('DELETE FROM grupo_app_servidores WHERE grupo_id = ? AND servidor_id IN (' . implode(',', $ids) . ')', [$g['id']]) : 0;
        if ($n) Auth::evento('grupo_app_servidores', "-$n en {$g['nombre']}");
        flash("$n servidor(es) quitado(s) del grupo (siguen en el inventario).");
        $this->redirect('/grupos/ver', ['id' => $g['id']]);
    }

    public function rol(): void
    {
        $g = GruposApp::uno(Cuenta::id(), $this->id());
        if (!$g) $this->json(['ok' => false]);
        $rol = (string) $this->input('rol');
        DB::run('UPDATE grupo_app_servidores SET rol = ? WHERE grupo_id = ? AND servidor_id = ?', [in_array($rol, GruposApp::ROLES, true) ? $rol : null, $g['id'], (int) $this->input('servidor_id')]);
        $this->json(['ok' => true]);
    }

    public function aplicativo(): void
    {
        [$creados, $agregados, $apps] = GruposApp::desdeAplicativo(Cuenta::id());
        flash("$apps aplicativo(s) en el inventario: $creados grupo(s) nuevo(s), $agregados servidor(es) agregado(s).");
        $this->redirect('/grupos');
    }

    public function reporte(): void
    {
        $cuenta = Cuenta::id();
        $g = GruposApp::uno($cuenta, $this->id());
        if (!$g) $this->redirect('/grupos');
        if ($this->input('f') === 'pdf') {
            $cta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
            soltar_sesion();
            try { $pdf = \App\Services\Accesos::pdf(GruposApp::datosPdf($cuenta, $g), $cta); }
            catch (\RuntimeException $e) { session_start(); flash($e->getMessage(), 'error'); $this->redirect('/grupos/ver', ['id' => $g['id']]); }
            $nombre = GruposApp::nombreArchivo($g, 'pdf');
            \App\Services\Firmas::registrar($pdf, $nombre);   // firma híbrida ML-DSA-65 + Ed25519, como los demás PDF
            Auth::evento('reporte_descargado', "Grupo de aplicación {$g['nombre']} (PDF)");
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $nombre . '"');
            header('Content-Length: ' . filesize($pdf));
            readfile($pdf); @unlink($pdf);
            exit;
        }
        $x = GruposApp::reporte($cuenta, $g);
        Auth::evento('reporte_descargado', "Grupo de aplicación {$g['nombre']}");
        $x->descargar(GruposApp::nombreArchivo($g));
    }
}
