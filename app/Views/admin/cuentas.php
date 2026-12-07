<div class="atl-card">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-buildings me-2"></i>Cuentas (<?= count($cuentas) ?>)</span>
    <a class="btn btn-primary btn-sm ms-auto" href="/admin/cuentas/editar"><i class="bi bi-plus-lg me-1"></i>Nueva cuenta</a></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Cuenta</th><th>vCenters</th><th>VMs</th><th>Servidores</th><th>Usuarios asignados</th><th>Estado</th><th></th></tr></thead><tbody>
    <?php foreach ($cuentas as $c): ?>
      <tr><td><?php if (!empty($c['logo'])): ?><img src="<?= e($c['logo']) ?>" alt="" class="atl-cuenta-logo me-2"><?php else: ?><i class="bi bi-circle-fill me-2" style="color:<?= e($c['color']) ?>"></i><?php endif ?><b><?= e($c['nombre']) ?></b><div class="small text-body-secondary"><?= e($c['descripcion']) ?></div></td>
        <td><?= $c['vcenters'] ?></td><td><?= $c['vms'] ?></td><td><?= $c['servidores'] ?></td>
        <td class="small"><?= e($c['usuarios'] ?: '— (solo admins)') ?></td>
        <td><?= $c['activa'] ? '<span class="badge text-bg-success">Activa</span>' : '<span class="badge text-bg-secondary">Inactiva</span>' ?></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="/admin/cuentas/editar?id=<?= $c['id'] ?>"><i class="bi bi-pencil"></i></a></td></tr>
    <?php endforeach ?>
    <?php if (!$cuentas): ?><tr><td colspan="7" class="text-body-secondary p-4">Crea la primera cuenta (un cliente o proyecto).</td></tr><?php endif ?>
  </tbody></table></div>
</div>
<p class="small text-body-secondary mt-2"><i class="bi bi-info-circle me-1"></i>Los administradores ven todas las cuentas. Operadores y consultas solo ven las que se les asignan aquí.</p>
