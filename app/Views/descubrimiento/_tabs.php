<?php /* Pestañas de Software descubierto. Antes del require: $tab = servidores | productos | componentes; opcional $repTipo, $repQs */
use App\Services\Descubrimiento;
$repTipo = $repTipo ?? 'inventario'; $repQs = $repQs ?? ''; ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
<ul class="nav nav-pills gap-1 mb-0">
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'servidores' ? 'active' : '' ?>" href="/descubrimiento"><i class="bi bi-hdd-stack me-1"></i>Servidores</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'componentes' ? 'active' : '' ?>" href="/descubrimiento/componentes"><i class="bi bi-list-ul me-1"></i>Todo lo encontrado</a></li>
</ul>
<div class="dropdown ms-auto">
  <button class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-file-earmark-arrow-down me-1"></i>Reporte</button>
  <ul class="dropdown-menu dropdown-menu-end small">
    <?php foreach (array_unique([$repTipo, ...array_keys(Descubrimiento::REPORTES)]) as $i => $t): [$tt, $td] = Descubrimiento::REPORTES[$t]; ?>
      <?php if ($i === 1): ?><li><hr class="dropdown-divider"></li><?php endif ?>
      <li class="px-3 pt-1 pb-1"><div class="fw-semibold"><?= e($tt) ?></div><div class="text-body-secondary" style="max-width:300px;white-space:normal"><?= e($td) ?></div>
        <div class="mt-1 d-flex gap-1">
          <a class="btn btn-sm btn-outline-success py-0" href="/descubrimiento/reporte?tipo=<?= $t ?>&f=xlsx<?= e($repQs) ?>"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
          <a class="btn btn-sm btn-outline-danger py-0" href="/descubrimiento/reporte?tipo=<?= $t ?>&f=pdf<?= e($repQs) ?>"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a></div></li>
    <?php endforeach ?>
  </ul>
</div>
</div>
