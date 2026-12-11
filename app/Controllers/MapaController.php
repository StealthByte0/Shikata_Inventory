<?php
namespace App\Controllers;

use App\Core\{Controller, Cuenta};
use App\Services\Mapa;

/** Mapa de relaciones: grafo de puntos (servidores, hosts ESX, clusters, software, aplicativos) */
class MapaController extends Controller
{
    public function index(): void
    {
        $cuenta = Cuenta::id();
        $vista = array_key_exists((string) $this->input('vista'), Mapa::VISTAS) ? (string) $this->input('vista') : 'infra';
        $f = ['sitio' => (string) $this->input('sitio', ''), 'cat' => (string) $this->input('cat', '')];
        $this->render('mapa', ['titulo' => 'Mapa de relaciones', 'vista' => $vista, 'f' => $f, 'g' => Mapa::datos($cuenta, $vista, $f)]);
    }
}
