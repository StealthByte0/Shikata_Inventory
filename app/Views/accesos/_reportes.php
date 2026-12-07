<?php
/* Botón de reportes Excel/PDF. Variables: $repTipo (privilegiadas|vigencias|sfit|completo), $repQs (query extra, p. ej. "&id=92&dias=30") */
use App\Services\Accesos;
?>
<div class="dropdown ms-auto">
  <button class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-file-earmark-arrow-down me-1"></i>Reporte</button>
  <ul class="dropdown-menu dropdown-menu-end small">
    <?php foreach (array_unique([$repTipo, 'completo', 'privilegiadas', 'vigencias', 'sfit']) as $i => $t): [$tt, $td] = Accesos::REPORTES[$t]; ?>
      <?php if ($i === 1): ?><li><hr class="dropdown-divider"></li><?php endif ?>
      <li class="px-3 pt-1 pb-1"><div class="fw-semibold"><?= e($tt) ?></div><div class="text-body-secondary" style="max-width:300px;white-space:normal"><?= e($td) ?></div>
        <div class="mt-1 d-flex gap-1">
          <a class="btn btn-sm btn-outline-success py-0" href="/accesos/reporte?tipo=<?= $t ?>&f=xlsx<?= e($repQs) ?>"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
          <a class="btn btn-sm btn-outline-danger py-0" href="/accesos/reporte?tipo=<?= $t ?>&f=pdf<?= e($repQs) ?>"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a></div></li>
    <?php endforeach ?>
  </ul>
</div>
