<?php
// Carga el Catálogo CSD en Shikata.
//   php bin/importar_csd_catalogo.php --desde-db <otra_base.db>   copia todas las versiones de otra base con tabla csd_catalogo
//   php bin/importar_csd_catalogo.php <catalogo.csv> <version>    CSV generado con bin/convertir_csd.py
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Services\CatalogoCsd;

try {
    if (($argv[1] ?? '') === '--desde-db') {
        $res = CatalogoCsd::copiarDesdeBase((string) ($argv[2] ?? ''));
        foreach ($res as $v => $n) echo str_pad($v, 22) . " $n controles\n";
        echo 'Total: ' . array_sum($res) . " controles en " . count($res) . " versiones\n";
        Auth::log(null, 'cli', 'csd_catalogo_cargado', 'copia desde otra base: ' . array_sum($res) . ' controles');
    } elseif (isset($argv[1], $argv[2])) {
        $n = CatalogoCsd::importarCsv($argv[1], $argv[2]);
        echo "Catálogo {$argv[2]} cargado: $n controles\n";
        Auth::log(null, 'cli', 'csd_catalogo_cargado', "{$argv[2]}: $n controles");
    } else {
        fwrite(STDERR, "Uso:\n  php bin/importar_csd_catalogo.php --desde-db <base.db>\n  php bin/importar_csd_catalogo.php <catalogo.csv> <version>\n");
        exit(1);
    }
} catch (\Throwable $t) {
    fwrite(STDERR, 'Error: ' . $t->getMessage() . "\n");
    exit(1);
}
