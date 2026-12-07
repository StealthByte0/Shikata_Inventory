<?php $col = ['login_ok' => 'success', 'login_falla' => 'warning', 'bloqueo' => 'danger', 'logout' => 'secondary', 'alta' => 'primary', 'cambio_rol' => 'info', 'reset_pass' => 'info', 'desactivar' => 'danger', 'activar' => 'success', 'cambio_pass' => 'primary']; ?>
<div class="d-flex flex-wrap gap-2 mb-3">
  <a class="btn btn-sm <?= $ev === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/admin/bitacora">Todos</a>
  <?php foreach ($eventos as $x): ?><a class="btn btn-sm <?= $ev === $x['evento'] ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/admin/bitacora?evento=<?= urlencode($x['evento']) ?>"><?= e($x['evento']) ?> <span class="badge text-bg-light"><?= $x['n'] ?></span></a><?php endforeach ?>
</div>
<div class="atl-card"><div class="table-responsive p-2">
  <table class="dt table table-sm mb-0"><thead><tr><th>Fecha</th><th>Usuario</th><th>Evento</th><th>Detalle</th><th>IP</th></tr></thead><tbody>
  <?php foreach ($filas as $f): ?>
    <tr><td class="nowrap"><?= fecha($f['fecha'], true) ?></td><td><b><?= e($f['usuario']) ?></b></td>
      <td><span class="badge text-bg-<?= $col[$f['evento']] ?? 'secondary' ?>"><?= e($f['evento']) ?></span></td><td><?= e($f['detalle']) ?></td><td><code><?= e($f['ip']) ?></code></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div></div>
