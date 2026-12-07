<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta};
use App\Services\Reportes;

/** Descarga de reportes Excel (VMware / GCP · solo SSH / global) */
class ReportesController extends Controller
{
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
