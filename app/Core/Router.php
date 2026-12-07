<?php
namespace App\Core;

class Router
{
    private array $rutas = [];

    public function get(string $ruta, string $accion): void  { $this->rutas['GET'][$ruta] = $accion; }
    public function post(string $ruta, string $accion): void { $this->rutas['POST'][$ruta] = $accion; }

    public function despachar(string $metodo, string $uri): void
    {
        $ruta = '/' . trim(parse_url($uri, PHP_URL_PATH) ?? '/', '/');
        $accion = $this->rutas[$metodo][$ruta] ?? null;
        if (!$accion) {
            Auth::proteger('GET', $ruta);
            http_response_code(404);
            (new Controller())->render('layout/404', ['titulo' => 'No encontrado']);
            return;
        }
        Auth::proteger($metodo, $ruta);
        if ($metodo === 'POST' && !hash_equals(csrf_token(), $_POST['_csrf'] ?? '')) {
            self::sesionCaducada();
        }
        [$clase, $metodoCtl] = explode('@', $accion);
        $fq = 'App\\Controllers\\' . $clase;
        (new $fq())->$metodoCtl();
    }

    /** El formulario traía un token viejo (página abierta mucho rato, otra pestaña, reinicio de sesión): regresa a la misma página con aviso */
    private static function sesionCaducada(): never
    {
        $msg = 'La página llevaba mucho rato abierta y por seguridad no se guardó lo que enviaste. Ya la recargué: vuelve a intentarlo.';
        $ajax = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
        if ($ajax) {
            http_response_code(419);
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE));
        }
        flash($msg, 'info');
        // Solo la ruta del Referer (nunca otro dominio)
        $ref = parse_url($_SERVER['HTTP_REFERER'] ?? '');
        $volver = ($ref['path'] ?? '') !== '' && str_starts_with($ref['path'], '/') && !str_starts_with($ref['path'], '//')
            ? $ref['path'] . (isset($ref['query']) ? '?' . $ref['query'] : '') : '/';
        header('Location: ' . $volver, true, 303);
        exit;
    }
}
