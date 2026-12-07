<?php $est = ['en_cola' => 'secondary', 'corriendo' => 'primary', 'terminada' => 'success', 'fallida' => 'danger'];
$tipos = ['vmware' => 'Barrido VMware', 'recoleccion' => 'Recolección del SO', 'completo' => 'VMware + SO', 'equipos' => 'Equipos por IP', 'gcp' => 'Barrido GCP', 'csd' => 'Medición de cumplimiento', 'cis' => 'Aplicar CIS', 'cve' => 'Escaneo de CVE', 'acc' => 'Auditoría de accesos', 'dsc' => 'Descubrimiento de software', 'sal' => 'Healthcheck', 'pqc' => 'Preparación postcuántica', 'respaldo' => 'Respaldo cifrado']; ?>
<?php if (puede('operador')): ?>
<div class="row g-3 mb-3">
  <div class="col-md-4"><form method="post" action="/corridas/lanzar" class="atl-card p-3 h-100" data-tour="barrer"><?= csrf_field() ?><input type="hidden" name="tipo" value="vmware">
    <h6><i class="bi bi-boxes me-2"></i>1 · Barrido VMware</h6><p class="small text-body-secondary">Lista de VMs, power, DNS, todas las IPs, datacenter, SO según VMware y BIOS UUID.</p>
    <select class="form-select form-select-sm mb-2" name="vcenter_id"><option value="">Todos los vCenters</option><?php foreach ($vcenters as $v): ?><option value="<?= $v['id'] ?>"><?= e($v['nombre']) ?></option><?php endforeach ?></select>
    <button class="btn btn-primary btn-sm" <?= $vcenters ? '' : 'disabled' ?>>Barrer</button></form></div>
  <div class="col-md-4"><form method="post" action="/corridas/lanzar" class="atl-card p-3 h-100" data-tour="recolectar"><?= csrf_field() ?><input type="hidden" name="tipo" value="recoleccion">
    <h6><i class="bi bi-terminal me-2"></i>2 · Recolección del SO</h6><p class="small text-body-secondary">Ansible entra a cada VM Linux encendida, probando cada IP con cada credencial. Solo lectura.</p>
    <button class="btn btn-primary btn-sm" <?= $ansible ? 'disabled title="' . e($ansible) . '"' : '' ?>>Recolectar</button></form></div>
  <div class="col-md-4"><form method="post" action="/corridas/lanzar" class="atl-card p-3 h-100"><?= csrf_field() ?><input type="hidden" name="tipo" value="completo">
    <h6><i class="bi bi-lightning-charge me-2"></i>Todo</h6><p class="small text-body-secondary">Barre todos los vCenters y en seguida recolecta.</p>
    <button class="btn btn-success btn-sm" <?= $vcenters && !$ansible ? '' : 'disabled' ?>>Barrer y recolectar</button></form></div>
</div>
<?php if ($ansible): ?><div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-2"></i><?= e($ansible) ?> Instálalo con <code>bin/instalar_ansible.sh</code>.</div><?php endif ?>
<?php endif ?>
<div class="atl-card" data-tour="historial"><div class="card-header"><i class="bi bi-clock-history me-2"></i>Historial</div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>#</th><th>Tipo</th><th>Estado</th><th style="min-width:260px">Progreso / resumen</th><th>Lanzó</th><th>Inicio</th><th>Fin</th></tr></thead><tbody>
    <?php foreach ($filas as $c): ?><tr onclick="location='/corridas/ver?id=<?= $c['id'] ?>'" style="cursor:pointer"><td><?= $c['id'] ?></td><td><?= e($tipos[$c['tipo']] ?? $c['tipo']) ?></td>
      <td><span data-est-corrida="<?= $c['id'] ?>" class="badge text-bg-<?= $est[$c['estado']] ?? 'secondary' ?>"><?= e($c['estado']) ?></span></td>
      <td class="small"><?php if (in_array($c['estado'], ['en_cola', 'corriendo'], true)): ?><div data-prog-corrida="<?= $c['id'] ?>"><div class="progress atl-prog" style="height:8px"><div class="progress-bar progress-bar-striped progress-bar-animated opacity-50" style="width:100%"></div></div></div>
        <?php else: ?><?= e(mb_substr((string) $c['resumen'], 0, 160)) ?><?php endif ?></td><td><?php if (!$c['usuario'] && str_contains((string) ($c['parametros'] ?? ''), '"programacion_id"')): ?><span class="badge text-bg-info-subtle text-info-emphasis border fw-normal"><i class="bi bi-calendar-check me-1"></i>programada</span><?php else: ?><?= e($c['usuario']) ?><?php endif ?></td><td><?= fecha($c['inicio'], true) ?></td><td><?= fecha($c['fin'], true) ?></td></tr><?php endforeach ?>
    <?php if (!$filas): ?><tr><td colspan="7" class="text-body-secondary">Sin corridas.</td></tr><?php endif ?>
  </tbody></table></div></div>
