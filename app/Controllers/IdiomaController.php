<?php
namespace App\Controllers;

use App\Core\{Controller, I18n};

class IdiomaController extends Controller
{
    /** Cambia el idioma de la interfaz y regresa a la misma pantalla */
    public function cambiar(): void
    {
        I18n::fijar((string) $this->input('l'));
        $v = (string) $this->input('volver', '/');
        // solo rutas internas (evita redirecciones abiertas)
        header('Location: ' . (preg_match('#^/(?!/)[^\s]*$#', $v) ? $v : '/'));
        exit;
    }
}
