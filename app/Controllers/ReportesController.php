<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{CentroReportes, Firmas, Reportes};

/**
 * Centro de reportes (/reportes): un reporte por módulo y el reporte general, en Excel y PDF, con filtro de alcance.
 * También la descarga de los reportes Excel de inventario (VMware / GCP · solo SSH / global) que usan otras pantallas.
 */
class ReportesController extends Controller
{
    public function index(): void
    {
        $cuenta = Cuenta::id();
        $f = CentroReportes::filtro($_GET);
        $mods = CentroReportes::armar($cuenta, $f, array_keys(CentroReportes::MODULOS));
        $recientes = DB::all("SELECT usuario, detalle, fecha FROM app_bitacora WHERE cuenta_id = ? AND evento = 'reporte_descargado' ORDER BY id DESC LIMIT 8", [$cuenta]);
        $this->render('reportes/index', ['titulo' => 'Centro de reportes', 'f' => $f, 'op' => CentroReportes::opciones($cuenta), 'mods' => $mods,
            'nSrv' => CentroReportes::nServidores(), 'alcance' => CentroReportes::describir($cuenta, $f), 'recientes' => $recientes]);
    }

    /** Descarga un reporte: ?que=general|<módulo> &f=xlsx|pdf &nivel=ejecutivo|completo &mods[]=… + filtros */
    public function generar(): void
    {
        $cuenta = Cuenta::id();
        $que = (string) $this->input('que', 'general');
        $general = $que === 'general';
        if (!$general && !isset(CentroReportes::MODULOS[$que])) { flash('Reporte no válido.', 'error'); $this->redirect('/reportes'); }
        $claves = $general ? array_values(array_intersect(array_keys(CentroReportes::MODULOS), (array) ($_GET['mods'] ?? array_keys(CentroReportes::MODULOS)))) : [$que];
        if (!$claves) { flash('Elige al menos un módulo para el reporte general.', 'error'); $this->redirect('/reportes'); }
        $formato = $this->input('f') === 'pdf' ? 'pdf' : 'xlsx';
        $completo = $this->input('nivel') === 'completo';
        $f = CentroReportes::filtro($_GET);
        $cta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        $token = preg_replace('/[^a-z0-9]/', '', (string) $this->input('tk'));
        soltar_sesion();
        set_time_limit(600);
        $mods = CentroReportes::armar($cuenta, $f, $claves);
        $nombreBase = ($general ? 'reporte_general' : 'reporte_' . $que) . ($formato === 'pdf' ? ($completo ? '_completo' : '_ejecutivo') : '');
        $alcance = CentroReportes::describir($cuenta, $f);
        // la pantalla espera esta cookie para quitar el aviso «Generando…»
        if ($token) setcookie('shk_dl', $token, ['expires' => time() + 120, 'path' => '/', 'samesite' => 'Strict']);
        Auth::evento('reporte_descargado', ($general ? 'Reporte general' : CentroReportes::MODULOS[$que][0]) . ' · ' . strtoupper($formato) . ($formato === 'pdf' ? ($completo ? ' completo' : ' ejecutivo') : '') . ' · ' . $alcance);
        if ($formato === 'xlsx') CentroReportes::excel($cuenta, $mods, $f, $general)->descargar(CentroReportes::nombreArchivo($cuenta, $nombreBase, 'xlsx'));
        try { $pdf = CentroReportes::pdf(CentroReportes::datosPdf($cuenta, $mods, $f, $general, $completo), $cta); }
        catch (\RuntimeException $e) { session_start(); flash($e->getMessage(), 'error'); $this->redirect('/reportes'); }
        $nombre = CentroReportes::nombreArchivo($cuenta, $nombreBase, 'pdf');
        Firmas::registrar($pdf, $nombre);   // firma híbrida ML-DSA-65 + Ed25519, verificable en /verificar
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '"');
        header('Content-Length: ' . filesize($pdf));
        readfile($pdf); @unlink($pdf);
        exit;
    }

    public function descargar(): void
    {
        $tipo = (string) $this->input('tipo');
        if (!isset(Reportes::TIPOS[$tipo])) { flash('Reporte no válido.', 'error'); $this->redirect('/servidores'); }
        $cuenta = Cuenta::id();
        $x = Reportes::generar($tipo, $cuenta);
        Auth::evento('reporte_descargado', Reportes::TIPOS[$tipo][1]);
        $x->descargar(Reportes::nombreArchivo($tipo, $cuenta));
    }
}
