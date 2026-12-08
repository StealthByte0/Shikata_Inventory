<?php use App\Services\Barrido; $tot = array_sum(array_column($resumen, 'n')); $qs = fn(array $x) => e(http_build_query(array_merge(['dias' => $dias, 'q' => $q, 'tipo' => $tipo], $x))); ?>
<div class="text-body-secondary small mb-3"><i class="bi bi-info-circle me-1"></i>En cada barrido Shikata lee del vCenter los eventos de las VMs (solo lectura): quién las creó, borró, apagó, renombró, reconfiguró o movió,
  incluido lo que pasó <b>entre dos barridos</b>. Las migraciones automáticas de DRS no se leen (serían ruido).</div>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <a class="btn btn-sm btn-outline-secondary" href="/cambios"><i class="bi bi-arrow-left me-1"></i>Cambios</a>
  <div class="btn-group btn-group-sm">
    <?php foreach ([1 => '24 h', 7 => '7 días', 30 => '30 días', 365 => 'Todo'] as $k => $t): ?>
      <a class="btn btn-outline-secondary <?= $dias === $k ? 'active' : '' ?>" href="/cambios/eventos?<?= $qs(['dias' => $k]) ?>"><?= $t ?></a>
    <?php endforeach ?>
  </div>
  <form class="d-flex gap-2 ms-auto"><input type="hidden" name="dias" value="<?= $dias ?>"><input type="hidden" name="tipo" value="<?= e($tipo) ?>">
    <input class="form-control form-control-sm" name="q" value="<?= e($q) ?>" placeholder="VM, usuario, texto…" style="width:230px"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i></button>
    <a class="btn btn-sm btn-outline-success" href="/cambios/eventos?<?= $qs(['exportar' => 1]) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a></form>
</div>
<div class="d-flex flex-wrap gap-2 mb-2">
  <a class="atl-chip <?= $tipo === '' ? 'on' : '' ?>" href="/cambios/eventos?<?= $qs(['tipo' => '']) ?>"><b><?= $tot ?></b> Todos</a>
  <?php foreach ($resumen as $r): ?><a class="atl-chip <?= $tipo === $r['tipo'] ? 'on' : '' ?>" href="/cambios/eventos?<?= $qs(['tipo' => $r['tipo']]) ?>"><b><?= $r['n'] ?></b> <?= e(Barrido::EVENTOS[$r['tipo']] ?? $r['tipo']) ?></a><?php endforeach ?>
</div>
<?php if ($usuarios): ?><div class="small text-body-secondary mb-3"><i class="bi bi-people me-1"></i>Quién: <?php foreach ($usuarios as $u): ?><a class="me-2" href="/cambios/eventos?<?= $qs(['q' => $u['u'] === '(vCenter)' ? '' : $u['u']]) ?>"><?= e($u['u']) ?> <span class="badge text-bg-light"><?= $u['n'] ?></span></a><?php endforeach ?></div><?php endif ?>
<div class="atl-card"><div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small">
  <thead class="table-light"><tr><th>Fecha</th><th>vCenter</th><th>VM</th><th>Evento</th><th>Usuario</th><th>Detalle</th></tr></thead><tbody>
  <?php foreach ($filas as $f): ?>
    <tr><td class="text-nowrap"><?= fecha($f['fecha'], true) ?></td><td><?= e($f['vcenter']) ?></td>
      <td><b><?= e($f['vm_nombre']) ?></b><?= $f['srv_id'] ? '<div><a href="/servidores/ver?id=' . (int) $f['srv_id'] . '">' . e($f['hostname']) . '</a></div>' : '' ?></td>
      <td class="text-nowrap"><?= e(Barrido::EVENTOS[$f['tipo']] ?? $f['tipo']) ?></td>
      <td class="text-nowrap"><?= $f['usuario'] ? e($f['usuario']) : '<span class="text-body-secondary">vCenter</span>' ?></td>
      <td class="text-body-secondary" style="max-width:520px"><div class="text-truncate" title="<?= e($f['mensaje']) ?>"><?= $f['antes'] || $f['despues'] ? e($f['antes'] . ' → ' . $f['despues']) : e($f['mensaje']) ?></div></td></tr>
  <?php endforeach ?>
  <?php if (!$filas): ?><tr><td colspan="6" class="p-4 text-body-secondary">Sin eventos en ese periodo. Se leen en cada barrido de VMware desde el barrido anterior (máximo 7 días hacia atrás).</td></tr><?php endif ?>
</tbody></table></div></div>
