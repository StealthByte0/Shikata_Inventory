<?php use App\Services\Barrido; $tot = array_sum(array_column($resumen, 'n')); ?>
<?php foreach ($avisos as [$col, $ic, $txt]): ?>
  <div class="alert alert-<?= $col ?> py-2 small mb-2"><i class="bi bi-<?= $ic ?> me-1"></i><?= $txt ?></div>
<?php endforeach ?>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <div class="btn-group btn-group-sm">
    <?php foreach (['' => ['Todo', 'layers'], 'vmware' => ['VMware', 'hdd-stack'], 'gcp' => ['GCP', 'google']] as $k => [$t, $ic]): ?>
      <a class="btn btn-outline-primary <?= $origen === $k ? 'active' : '' ?>" href="/cambios?<?= e(http_build_query(['periodo' => $periodo, 'q' => $q, 'origen' => $k])) ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?><?= $k !== '' ? ' <span class="badge text-bg-light">' . (int) ($porOrigen[$k] ?? 0) . '</span>' : '' ?></a>
    <?php endforeach ?>
  </div>
  <div class="btn-group btn-group-sm">
    <?php foreach (['ultimo' => 'Último barrido', '1' => '24 h', '7' => '7 días', '30' => '30 días', 'todo' => 'Todo'] as $k => $t): ?>
      <a class="btn btn-outline-secondary <?= $periodo === (string) $k ? 'active' : '' ?>" href="/cambios?<?= e(http_build_query(['periodo' => $k, 'q' => $q, 'origen' => $origen])) ?>"><?= $t ?></a>
    <?php endforeach ?>
  </div>
  <form class="d-flex gap-2 ms-auto"><input type="hidden" name="periodo" value="<?= e($periodo) ?>"><input type="hidden" name="tipo" value="<?= e($tipo) ?>"><input type="hidden" name="origen" value="<?= e($origen) ?>">
    <input class="form-control form-control-sm" name="q" value="<?= e($q) ?>" placeholder="VM, IP, nombre anterior…" style="width:230px"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i></button>
    <a class="btn btn-sm btn-outline-success" href="/cambios?<?= e(http_build_query(['periodo' => $periodo, 'tipo' => $tipo, 'q' => $q, 'origen' => $origen, 'exportar' => 1])) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
    <a class="btn btn-sm btn-outline-secondary" href="/cambios/eventos"><i class="bi bi-journal-text me-1"></i>Eventos del vCenter</a></form>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
  <a class="atl-chip <?= $tipo === '' ? 'on' : '' ?>" href="/cambios?<?= e(http_build_query(['periodo' => $periodo, 'q' => $q, 'origen' => $origen])) ?>"><b><?= $tot ?></b> Todos</a>
  <?php foreach ($resumen as $r): [$nom, $ico, $col] = Barrido::TIPOS[$r['tipo']] ?? [$r['tipo'], 'dot', 'secondary']; ?>
    <a class="atl-chip <?= $tipo === $r['tipo'] ? 'on' : '' ?>" href="/cambios?<?= e(http_build_query(['periodo' => $periodo, 'q' => $q, 'origen' => $origen, 'tipo' => $r['tipo']])) ?>"><i class="bi bi-<?= $ico ?> text-<?= $col ?>"></i><b><?= $r['n'] ?></b> <?= e($nom) ?></a>
  <?php endforeach ?>
</div>

<div class="atl-card">
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small">
    <thead class="table-light"><tr><th>Fecha</th><th>Origen</th><th>VM</th><th>Cambio</th><th>Antes</th><th></th><th>Después</th><th>Quién</th><th>Servidor</th></tr></thead><tbody>
    <?php foreach ($filas as $f): ?>
      <tr><td class="text-nowrap"><?= fecha($f['fecha'], true) ?></td>
        <td><?= $f['origen'] === 'gcp' ? '<span class="badge text-bg-info"><i class="bi bi-google me-1"></i>GCP</span>' : '<span class="badge text-bg-secondary"><i class="bi bi-hdd-stack me-1"></i>VMware</span>'
          . (($dc = $f['datacenter'] ?: $f['vcenter']) ? '<div class="text-body-secondary text-nowrap" style="font-size:.75rem"><i class="bi bi-building me-1"></i>' . e($dc) . '</div>' : '') ?></td>
        <td><b><?= e($f['vm_nombre']) ?></b><?= $f['proyecto'] ? '<div class="text-body-secondary" style="font-size:.75rem">' . e($f['proyecto']) . '</div>' : '' ?><?= $f['desaparecida_en'] && $f['tipo'] !== 'desaparecio' ? ' <span class="badge text-bg-dark">ya no está</span>' : '' ?></td>
        <td><?= cambio_badge($f['tipo']) ?></td>
        <td class="text-body-secondary"><?= e($f['antes']) ?></td><td class="text-body-secondary"><?= $f['antes'] !== null && $f['despues'] !== null ? '<i class="bi bi-arrow-right"></i>' : '' ?></td><td><b><?= e($f['despues']) ?></b></td>
        <td class="text-nowrap"><?= $f['usuario_vc'] ? '<i class="bi bi-person me-1 text-body-secondary"></i>' . e($f['usuario_vc']) : ($f['origen'] === 'vmware' ? '<span class="text-body-secondary" title="Sin evento en el vCenter que lo explique (o el barrido aún no leía eventos)">—</span>' : '') ?></td>
        <td><?= $f['srv_id'] ? '<a href="/servidores/ver?id=' . $f['srv_id'] . '">' . e($f['hostname']) . '</a>' : '' ?></td></tr>
    <?php endforeach ?>
    <?php if (!$filas): ?><tr><td colspan="9" class="p-4 text-body-secondary">
      <?= $tot || $tipo || $q ? 'Nada con ese filtro.' : 'Sin cambios registrados todavía. Se detectan comparando cada barrido de VMware o de GCP contra el anterior: el siguiente barrido ya mostrará lo que cambie.' ?></td></tr><?php endif ?>
  </tbody></table></div>
</div>
