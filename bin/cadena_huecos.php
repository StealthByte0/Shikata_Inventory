<?php
// Shikata · reconoce los huecos de numeración que ya había en la cadena de integridad (ids que se gastaron sin guardar nada,
// p. ej. eventos del vCenter repetidos antes de la corrección del 2026-12-11). Desde entonces sellar() los anota solo.
// Un hueco se reconoce únicamente si el registro que lo sigue cuadra con su sello: si se hubieran borrado registros sellados, no cuadraría.
//   php bin/cadena_huecos.php            → solo dice qué reconocería (no cambia nada)
//   php bin/cadena_huecos.php --aplicar  → lo anota en storage/cadena/<tabla>.ancla y lo deja en la bitácora
declare(strict_types=1);
define('ATL_CLI', 1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Cadena;

$aplicar = in_array('--aplicar', $argv, true);
Cadena::sellar();
foreach (array_keys(Cadena::TABLAS) as $t) {
    $r = Cadena::reconocerHuecos($t, $aplicar, 'cli:' . (get_current_user() ?: 'sistema'));
    $f = fn($l) => $l ? implode(', ', array_map(fn($h) => $h[0] === $h[1] ? "#{$h[0]}" : "#{$h[0]}–#{$h[1]}", $l)) : '—';
    printf("%-15s %s: %s\n", Cadena::TABLAS[$t][0], $aplicar ? 'reconocidos' : 'se reconocerían', $f($r['reconocidos']));
    if ($r['rechazados']) printf("%-15s NO (el registro siguiente no cuadra, posible borrado): %s\n", '', $f($r['rechazados']));
}
if (!$aplicar) echo "\nSimulación. Para anotarlos: php bin/cadena_huecos.php --aplicar\n";
