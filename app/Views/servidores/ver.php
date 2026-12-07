<?php
$ips = json_decode((string) $s['ips'], true) ?: []; $vips = $vm ? (json_decode((string) $vm['ips'], true) ?: []) : [];
$manual = json_decode((string) $s['manual'], true) ?: [];
$fila = function ($t, $v, $campo = null) use ($manual) { return '<tr><th class="text-body-secondary fw-normal" style="width:38%">' . e($t) . '</th><td>' . ($v === null || $v === '' ? '<span class="text-body-secondary">—</span>' : $v) . ($campo && in_array($campo, $manual, true) ? ' <i class="bi bi-pin-angle-fill text-primary" title="Fijado a mano: la recolección no lo cambia"></i>' : '') . '</td></tr>'; };
?>
<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
  <span data-tour="uuid" class="badge text-bg-dark font-monospace fs-6" title="Llave única: UUID de la máquina"><i class="bi bi-fingerprint me-1"></i><?= e($s['uuid']) ?></span>
  <span class="badge text-bg-<?= $s['uuid_fuente'] === 'so' ? 'success' : 'warning' ?>">UUID leído <?= $s['uuid_fuente'] === 'so' ? 'del SO' : 'de VMware (sin sudo)' ?></span>
  <?php if (puede('operador')): ?><a data-tour="editar" class="btn btn-primary btn-sm ms-auto" href="/servidores/editar?id=<?= $s['id'] ?>"><i class="bi bi-pencil me-1"></i>Editar</a><?php endif ?>
</div>
<?php if ($s['ultimo_error']): ?><div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-2"></i><?= e($s['ultimo_error']) ?></div><?php endif ?>
<div class="row g-3">
  <div class="col-lg-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-boxes me-2"></i>VMware</div>
    <table class="table table-sm mb-0"><?php if ($vm): ?>
      <?= $fila('VM', e($vm['nombre'])) ?><?= $fila('Powerstate', e($vm['power'])) ?><?= $fila('DNS Name', e($vm['dns_name'])) ?>
      <?= $fila('Primary IP Address', '<code>' . e($vm['ip_primaria']) . '</code>') ?><?= $fila('Todas las IPs', implode(' ', array_map(fn($i) => '<code>' . e($i) . '</code>', $vips))) ?>
      <?= $fila('Datacenter', e($vm['datacenter'])) ?><?= $fila('Cluster / host', e($vm['cluster'] . ' / ' . $vm['host_esx'])) ?><?= $fila('OS according to VMware', e($vm['os_vmware'])) ?>
      <?= $fila('vCPU / RAM (VMware)', e($vm['cpu'] . ' / ' . round($vm['ram_mb'] / 1024) . ' GB')) ?><?= $fila('BIOS UUID', '<code>' . e($vm['bios_uuid']) . '</code>') ?><?= $fila('VMware Tools', e($vm['tools'])) ?>
      <?= $fila('vCenter', e($vm['vcenter'])) ?><?= $fila('Visto en el último barrido', fecha($vm['visto_en'], true) . ($vm['desaparecida_en'] ? ' <span class="badge text-bg-danger">ya no está en el vCenter</span>' : '')) ?>
    <?php else: ?><tr><td class="p-3 text-body-secondary">No se encontró una VM con este UUID en los vCenters de la cuenta (¿físico, otro vCenter o la VM ya no existe?).</td></tr><?php endif ?></table></div></div>
  <div class="col-lg-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-terminal me-2"></i>Sistema operativo</div>
    <table class="table table-sm mb-0">
      <?= $fila('Hostname', e($s['hostname']), 'hostname') ?><?= $fila('FQDN', e($s['fqdn']), 'fqdn') ?><?= $fila('IPs del SO', implode(' ', array_map(fn($i) => '<code>' . e($i) . '</code>', $ips))) ?>
      <?= $fila('IP por la que se entró', '<code>' . e($s['ip_acceso']) . '</code>' . ($cred ? ' con <b>' . e($cred['nombre']) . '</b> (' . e($cred['usuario']) . ')' : '')) ?>
      <?= $fila('SO', e($s['so']), 'so') ?><?= $fila('Kernel', e($s['kernel']), 'kernel') ?><?= $fila('Arquitectura', e($s['arquitectura'])) ?>
      <?= $fila('CPU / RAM / swap', e(($s['cpu'] ?? '—') . ' / ' . ($s['ram_mb'] ? round($s['ram_mb'] / 1024, 1) . ' GB' : '—') . ' / ' . ($s['swap_mb'] !== null ? round($s['swap_mb'] / 1024, 1) . ' GB' : '—'))) ?>
      <?= $fila('Último reinicio', fecha($s['ultimo_reinicio'], true)) ?><?= $fila('Último parche (rpm)', fecha($s['ultimo_parche'], true)) ?>
      <?= $fila('Python', e($s['python']), 'python') ?><?= $fila('SELinux', e($s['selinux']), 'selinux') ?><?= $fila('Zona horaria', e($s['zona_horaria']), 'zona_horaria') ?>
      <?= $fila('Fabricante / modelo', e(trim($s['fabricante'] . ' ' . $s['modelo'])), 'modelo') ?><?= $fila('Serie', e($s['serie']), 'serie') ?>
      <?= $fila('Última recolección', fecha($s['ultima_recoleccion'], true)) ?>
    </table></div></div>
  <div class="col-lg-6"><div class="atl-card"><div class="card-header"><i class="bi bi-tags me-2"></i>Datos de la cuenta</div>
    <table class="table table-sm mb-0"><?= $fila('Entorno', e($s['entorno'])) ?><?= $fila('Aplicativo', e($s['aplicativo'])) ?><?= $fila('Responsable', e($s['responsable'])) ?><?= $fila('Estado', e($s['estado'])) ?>
      <?= $fila('Notas', nl2br(e($s['notas']))) ?></table></div></div>
  <?php if ($historial): ?><div class="col-lg-6"><div class="atl-card"><div class="card-header"><i class="bi bi-activity me-2"></i>Historial en VMware</div>
    <table class="table table-sm mb-0 small"><?php foreach ($historial as $k): ?><tr><td class="text-nowrap"><?= fecha($k['fecha'], true) ?></td><td><?= cambio_badge($k['tipo']) ?></td>
      <td><?= e($k['antes']) ?><?= $k['antes'] !== null && $k['despues'] !== null ? ' → ' : ' ' ?><b><?= e($k['despues']) ?></b></td></tr><?php endforeach ?></table></div></div><?php endif ?>
  <div class="col-lg-6"><div class="atl-card"><div class="card-header"><i class="bi bi-list-check me-2"></i>Últimos intentos de conexión</div>
    <table class="table table-sm mb-0 small"><thead><tr><th>Fecha</th><th>IP</th><th>Credencial</th><th>Resultado</th></tr></thead>
    <?php foreach ($intentos as $i): ?><tr><td><?= fecha($i['fecha'], true) ?></td><td><code><?= e($i['ip']) ?></code></td><td><?= e($i['cred']) ?></td>
      <td><span class="badge text-bg-<?= $i['resultado'] === 'ok' ? 'success' : ($i['resultado'] === 'auth' ? 'danger' : 'secondary') ?>"><?= e($i['resultado']) ?></span></td></tr><?php endforeach ?></table></div></div>
</div>
