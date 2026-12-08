<?php
// Shikata · programador: lanza las programaciones que ya tocaron. Va en el crontab del usuario que corre la app, cada minuto:
//   * * * * * php /ruta/shikata/bin/programador.php >> /ruta/shikata/storage/programador.log 2>&1
declare(strict_types=1);
define('ATL_CLI', 1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Programador;

$lock = fopen(BASE_PATH . '/storage/programador.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);   // la vuelta anterior sigue: no se encima
file_put_contents(BASE_PATH . '/storage/programador.latido', (string) time());
try {
    foreach (Programador::tick() as $l) echo '[' . date('Y-m-d H:i:s') . "] $l\n";
    \App\Services\Cadena::sellar();
    if ($l = \App\Services\Cadena::revisionDiaria()) echo '[' . date('Y-m-d H:i:s') . "] $l\n";
} catch (Throwable $e) {
    echo '[' . date('Y-m-d H:i:s') . '] ✖ ' . $e->getMessage() . "\n";
}
flock($lock, LOCK_UN);
