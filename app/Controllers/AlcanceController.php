<?php
namespace App\Controllers;

use App\Core\{Controller, Cuenta};
use App\Services\Alcance;

/** Datos de la barra «Alcance» (en qué corre cada servidor de la cuenta activa) */
class AlcanceController extends Controller
{
    public function mapa(): void
    {
        header('Cache-Control: private, max-age=60');
        $this->json(Alcance::mapa(Cuenta::id()));
    }
}
