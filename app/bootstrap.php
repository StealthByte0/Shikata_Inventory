<?php
declare(strict_types=1);

date_default_timezone_set('America/Mexico_City');
define('BASE_PATH', dirname(__DIR__));
umask(0077);   // todo lo que Shikata crea (base, logs, respaldos, temporales) queda solo para su usuario

spl_autoload_register(function (string $clase): void {
    if (str_starts_with($clase, 'App\\')) {
        $ruta = BASE_PATH . '/app/' . str_replace('\\', '/', substr($clase, 4)) . '.php';
        if (is_file($ruta)) require $ruta;
    }
});

require BASE_PATH . '/app/Core/helpers.php';
App\Core\Config::cargar(BASE_PATH . '/config/config.php');
App\Core\Database::migrar();
