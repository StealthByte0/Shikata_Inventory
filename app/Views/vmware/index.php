<div class="atl-card">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-boxes me-2"></i>VMs según VMware (<?= count($filas) ?>)</span>
    <div class="btn-group btn-group-sm ms-3" data-tour="filtros">
      <?php foreach (['' => 'Todas', 'cambios' => 'Con cambios (' . $nCambios . ')', 'linux' => 'Linux', 'pendientes' => 'Encendidas sin inventario', 'apagadas' => 'Apagadas', 'desaparecidas' => 'Ya no están (' . $nFuera . ')'] as $k => $t): ?>
        <a class="btn btn-outline-secondary <?= $f === $k ? 'active' : '' ?>" href="/vmware?<?= e(http_build_query(['f' => $k, 'q' => $q])) ?>"><?= $t ?></a><?php endforeach ?>
    </div>
    <form class="d-flex gap-2 ms-auto"><input type="hidden" name="f" value="<?= e($f) ?>"><input class="form-control form-control-sm" name="q" value="<?= e($q) ?>" placeholder="Nombre, IP, SO, UUID…" style="width:220px">
      <button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i></button>
      <a data-tour="csv" class="btn btn-sm btn-outline-success" href="/vmware?<?= e(http_build_query(['f' => $f, 'q' => $q, 'exportar' => 1])) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a></form>
    <?php $repPlat = 'vmware'; require __DIR__ . '/../layout/_reportes.php'; ?>
  </div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small">
    <thead class="table-light"><tr><th>Servidor</th><th>Power</th><th>VM</th><th>Powerstate</th><th>DNS Name</th><th>Primary IP Address</th><th>Otras IPs</th><th>Datacenter</th><th>Cluster</th><th>OS according to VMware</th><th>BIOS UUID</th><th>Último barrido</th></tr></thead><tbody>
    <?php foreach ($filas as $v): $ips = json_decode((string) $v['ips'], true) ?: []; ?>
      <tr><td><?= $v['srv_id'] ? '<a href="/servidores/ver?id=' . $v['srv_id'] . '"><b>' . e($v['srv_host']) . '</b></a>' : '<span class="text-body-secondary">—</span>' ?></td>
        <td><?= $v['power'] === 'poweredOn' ? '<span class="badge text-bg-success">On</span>' : '<span class="badge text-bg-secondary">Off</span>' ?></td>
        <td><?= e($v['nombre']) ?></td><td><?= e($v['power']) ?></td><td><?= e($v['dns_name']) ?></td><td><code><?= e($v['ip_primaria']) ?></code></td>
        <td><?= implode(' ', array_map(fn($i) => '<code>' . e($i) . '</code>', array_diff($ips, [$v['ip_primaria']]))) ?></td>
        <td><?= e($v['datacenter']) ?></td><td><?= e($v['cluster']) ?></td><td><?= e($v['os_vmware']) ?></td><td><code class="small"><?= e($v['bios_uuid']) ?></code></td>
        <td class="text-nowrap"><?php foreach (array_filter(explode("\n", (string) $v['cambios'])) as $l): [$t, $a, $d] = array_pad(explode('|', $l, 3), 3, ''); echo cambio_badge($t, $a, $d) . ' '; endforeach ?><?= $v['desaparecida_en'] ? '<span class="badge text-bg-dark">fuera desde ' . fecha($v['desaparecida_en']) . '</span>' : '' ?></td></tr>
    <?php endforeach ?>
    <?php if (!$filas): ?><tr><td colspan="12" class="p-4 text-body-secondary">Sin VMs. Lanza un barrido en <a href="/corridas">Barridos y recolección</a>.</td></tr><?php endif ?>
  </tbody></table></div>
</div>
