<?php /* Celdas comunes de un componente: $badgeCat($cat), $badgeEst($estado) */
use App\Services\Descubrimiento;
$badgeCat = function (string $c): string { [$i, $col] = Descubrimiento::CATEGORIAS[$c] ?? ['dot', 'secondary'];
    return '<span class="text-nowrap"><i class="bi bi-' . $i . ' me-1 text-' . ($col === 'light' ? 'body-secondary' : $col) . '"></i>' . e($c) . '</span>'; };
$badgeEst = function (?string $e): string { [$t, $col] = Descubrimiento::estado((string) $e);
    return '<span class="badge text-bg-' . $col . ($col === 'success' ? ' bg-opacity-75' : '') . '" title="' . e((string) $e) . '">' . e($t) . '</span>'; };
