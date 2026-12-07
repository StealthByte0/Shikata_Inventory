<?php
/* Menú «Reportes Excel». Antes del require: $repPlat = 'vmware' | 'gcp' | null (ambas). */
$repTipos = array_filter(App\Services\Reportes::TIPOS, fn($k) => empty($repPlat) || str_starts_with($k, $repPlat . '-'), ARRAY_FILTER_USE_KEY);
?>
<div class="dropdown d-inline-block">
  <button class="btn btn-sm btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Excel completo de la cuenta (no depende de los filtros de la pantalla)"><i class="bi bi-file-earmark-excel me-1"></i>Reportes Excel</button>
  <ul class="dropdown-menu dropdown-menu-end" style="min-width:330px">
    <?php $prev = null; foreach ($repTipos as $k => [$plat, $tit, $desc]): if ($prev !== null && $prev !== $plat): ?><li><hr class="dropdown-divider"></li><?php endif; if ($prev !== $plat): ?><li><h6 class="dropdown-header"><?= e($plat) ?></h6></li><?php endif; $prev = $plat; ?>
    <li><a class="dropdown-item text-wrap" href="/reportes/descargar?tipo=<?= e($k) ?>"><i class="bi bi-<?= str_ends_with($k, 'ssh') ? 'terminal text-success' : 'globe2 text-primary' ?> me-2"></i><b><?= str_ends_with($k, 'ssh') ? 'Solo conectadas por SSH' : 'Global (todas las máquinas)' ?></b>
      <div class="small text-body-secondary ms-4"><?= e($desc) ?></div></a></li>
    <?php endforeach ?>
  </ul>
</div>
