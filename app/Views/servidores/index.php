<?php
use App\Services\Clusters;
$pw = fn($p) => $p === 'poweredOn' ? '<span class="badge text-bg-success">On</span>' : ($p ? '<span class="badge text-bg-secondary">Off</span>' : '<span class="badge text-bg-warning" title="No está en VMware">?</span>');
$est = ['ok' => ['OK', 'success', 'check-circle-fill'], 'alerta' => ['Con alertas', 'danger', 'exclamation-octagon-fill'], 'incompleto' => ['Incompleto', 'warning', 'question-circle-fill'], 'desarmado' => ['Desarmado', 'secondary', 'slash-circle'], 'aislado' => ['Partición aislada (clon)', 'dark', 'intersect']];
$cuentaEst = array_count_values(array_column($clusters, 'estado'));
?>
<ul class="nav nav-tabs atl-tabs-cred" role="tablist">
  <li class="nav-item"><button class="nav-link <?= $vista === 'servidores' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tabSrv" type="button" data-vista="servidores">
    <i class="bi bi-server me-1"></i>Servidores <span class="badge rounded-pill text-bg-secondary"><?= count($filas) ?></span></button></li>
  <li class="nav-item"><button class="nav-link <?= $vista === 'clusters' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tabClu" type="button" data-vista="clusters">
    <i class="bi bi-diagram-3 me-1"></i>Clusters <span class="badge rounded-pill text-bg-<?= !empty($cuentaEst['alerta']) ? 'danger' : 'secondary' ?>"><?= count($clusters) ?></span></button></li>
  <?php foreach (App\Services\Marcas::CLASES as $clase => [$sing, $plur, $ico]): ?>
  <li class="nav-item"><button class="nav-link <?= $vista === $clase . 's' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tab-<?= $clase ?>" type="button" data-vista="<?= $clase ?>s">
    <i class="bi bi-<?= $ico ?> me-1"></i><?= e($plur) ?> <span class="badge rounded-pill text-bg-secondary"><?= count($marcadas[$clase]) ?></span></button></li>
  <?php endforeach ?>
</ul>
<div class="tab-content">

<div class="tab-pane fade <?= $vista === 'servidores' ? 'show active' : '' ?>" id="tabSrv">
<div class="atl-card rounded-top-0">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-server me-2"></i>Servidores<?= $q !== '' ? ' que coinciden con «' . e($q) . '» <a class="small ms-1" href="/servidores">quitar filtro</a>' : '' ?></span>
    <a data-tour="csv" class="btn btn-sm btn-outline-success ms-auto" href="/servidores?<?= e(http_build_query(['q' => $q, 'sitio' => $fSitio, 'plataforma' => $fPlat, 'estado' => $fEst, 'exportar' => 1])) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
    <?php $repPlat = $fPlat === 'GCP' ? 'gcp' : ($fPlat === 'VMware' ? 'vmware' : null); require __DIR__ . '/../layout/_reportes.php'; ?>
  </div>
  <?php $lnk = fn(array $cambia) => '/servidores' . (($qs = http_build_query(array_filter(array_merge(['q' => $q, 'sitio' => $fSitio, 'plataforma' => $fPlat, 'estado' => $fEst], $cambia), 'strlen'))) !== '' ? '?' . e($qs) : '');
        $chip = fn(string $txt, ?int $n, bool $act, string $href, string $extra = '') => '<a href="' . $href . '" class="btn btn-sm py-0 ' . ($act ? 'btn-primary' : 'btn-outline-secondary') . '">' . $extra . e($txt) . ($n !== null ? ' <span class="badge rounded-pill ' . ($act ? 'text-bg-light' : 'text-bg-secondary') . '">' . $n . '</span>' : '') . '</a>'; ?>
  <div class="d-flex flex-wrap gap-3 px-3 py-2 border-bottom small align-items-center">
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-power me-1"></i>Estado</span>
      <?= $chip('Encendidas', $porEstado['encendidas'], $fEst === '', $lnk(['estado' => '']), '<i class="bi bi-circle-fill text-success me-1" style="font-size:.55rem"></i>') ?>
      <?= $chip('Apagadas', $porEstado['apagadas'], $fEst === 'apagadas', $lnk(['estado' => 'apagadas']), '<i class="bi bi-circle-fill text-secondary me-1" style="font-size:.55rem"></i>') ?></div>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-geo-alt me-1"></i>Sitio</span>
      <?= $chip('Todos', array_sum($porSitio), $fSitio === '', $lnk(['sitio' => ''])) ?>
      <?php foreach ($porSitio as $st => $n): ?><?= $chip($st, $n, $fSitio === $st, $lnk(['sitio' => $st])) ?><?php endforeach ?>
      <?php if ($fSitio !== '' && !isset($porSitio[$fSitio])): ?><?= $chip($fSitio, 0, true, $lnk(['sitio' => $fSitio])) ?><?php endif ?></div>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-cpu me-1"></i>Plataforma</span>
      <?= $chip('Todas', array_sum($porPlat), $fPlat === '', $lnk(['plataforma' => ''])) ?>
      <?php foreach (App\Services\Plataforma::TIPOS as $pl => [$ico]): if (empty($porPlat[$pl]) && $fPlat !== $pl) continue; ?><?= $chip($pl, $porPlat[$pl] ?? 0, $fPlat === $pl, $lnk(['plataforma' => $pl]), '<i class="bi bi-' . $ico . ' me-1"></i>') ?><?php endforeach ?></div>
  </div>
  <?php if ($fPlat === 'GCP'): $gb = fn($mb) => $mb ? rtrim(rtrim(number_format($mb / 1024, 1, '.', ''), '0'), '.') . ' GB' : ''; $estG = ['RUNNING' => 'success', 'TERMINATED' => 'secondary', 'STOPPING' => 'warning', 'SUSPENDED' => 'warning']; ?>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50">
    <thead class="table-light"><tr><th>Servidor</th><th>Estado GCP</th><th>Último parche</th><th>Nombre de proyecto</th><th>Nombre de maquina</th><th>Nombre de maquina interna</th>
      <th>Sistema operativo</th><th>Entorno</th><th>IPs <small class="fw-normal text-body-secondary">(interfaces y alias)</small></th><th>Version De Kernel</th><th>Memoria RAM</th><th>Memoria Swap</th><th>uuid</th><th>Escaneado</th></tr></thead><tbody>
    <?php foreach ($filas as $s): $g = $s['gcp']; ?>
      <tr data-href="/servidores/ver?id=<?= $s['id'] ?>">
        <td><b><?= e($s['hostname']) ?></b></td>
        <td><?= $g ? '<span class="badge text-bg-' . ($estG[$g['estado']] ?? 'light') . '">' . e(ucfirst(strtolower($g['estado']))) . '</span>' . (!empty($s['apagada_desde']) ? ' <small class="text-body-secondary" title="Apagada desde">' . fecha($s['apagada_desde'], true) . '</small>' : '') . ($g['desaparecida_en'] ? ' <span class="badge text-bg-danger" title="Ya no aparece en GCP">ya no existe</span>' : '') : '<span class="text-body-tertiary">—</span>' ?></td>
        <td data-order="<?= e($s['ultimo_parche']) ?>"><?= e(substr((string) $s['ultimo_parche'], 0, 10)) ?></td>
        <td><?= e($g['proyecto'] ?? '') ?></td><td><?= e($g['nombre'] ?? '') ?></td><td><?= e($s['fqdn']) ?></td>
        <td><?= e($s['so']) ?></td><td><?= e($s['entorno'] ?: ($g['ambiente'] ?? '')) ?></td>
        <td data-search="<?= e($g ? App\Services\Gcp::ipsTexto($g['nics'], $g['ip_primaria']) : $s['ip_acceso']) ?>"><?= $g ? App\Services\Gcp::ipsHtml($g['nics'], $g['ip_primaria']) : '<code>' . e($s['ip_acceso']) . '</code>' ?></td>
        <td><?= e($s['kernel']) ?></td><td data-order="<?= (int) $s['ram_mb'] ?>"><?= $gb($s['ram_mb']) ?></td><td data-order="<?= (int) $s['swap_mb'] ?>"><?= $s['swap_mb'] !== null ? ($gb((int) $s['swap_mb']) ?: '0 GB') : '' ?></td>
        <td><code class="small"><?= e($s['uuid']) ?></code></td>
        <td data-order="<?= e($s['ultima_recoleccion']) ?>"><?= fecha($s['ultima_recoleccion'], true) ?><?= $s['ultimo_error'] ? ' <i class="bi bi-exclamation-triangle text-warning" title="' . e($s['ultimo_error']) . '"></i>' : '' ?></td></tr>
    <?php endforeach ?>
  </tbody></table></div>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-info-circle me-1"></i>Servidores de GCP en los que ya entró un usuario SSH. <b>IPs</b>: cada interfaz (nic0, nic1…) con sus IPs alias debajo, las que tenga.
    Para ver también las que aún no se conectan: <a href="/gcp">VMs en GCP</a>.</p>
  <?php else: $selec = puede('operador'); ?>
  <?php if ($selec): ?>
  <div class="d-flex flex-wrap align-items-center gap-2 px-3 py-2 border-bottom small">
    <span class="text-body-secondary" id="srvSelN">Marca los servidores de VMware que en realidad son appliances o templates</span>
    <?php foreach (App\Services\Marcas::CLASES as $clase => [, $plur, $ico, $color]): ?>
      <button type="button" class="btn btn-sm btn-outline-<?= $color ?> srvMarca" data-clase="<?= $clase ?>" disabled data-bs-toggle="modal" data-bs-target="#mSrvMarca"
        title="Salen de Servidores y ya no se recolectan, miden ni escanean"><i class="bi bi-<?= $ico ?> me-1"></i>Enviar a <?= e($plur) ?></button>
    <?php endforeach ?>
  </div>
  <?php endif ?>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-estado="1">
    <thead class="table-light" data-tour="cabecera">
      <tr><?= $selec ? '<th class="no-orden"></th>' : '' ?><th>Servidor</th><th>Plataforma</th><th>Power</th><th>VM</th><th>DNS Name</th><th>Primary IP</th><th>Sitio</th><th class="border-end">OS según VMware</th>
      <th>Hostname</th><th>IP de acceso</th><th>SO</th><th>Kernel</th><th>CPU / RAM</th><th>Cluster HA</th><th>Aplicativo</th><th>Recolectado</th></tr></thead><tbody>
    <?php foreach ($filas as $s): ?>
      <tr data-href="/servidores/ver?id=<?= $s['id'] ?>">
        <?php if ($selec): ?><td><?php if ($s['vm_id'] && $s['vm'] && !$s['desaparecida_en']): ?><input type="checkbox" class="form-check-input srvSel" value="<?= (int) $s['vm_id'] ?>" data-nombre="<?= e($s['hostname'] ?: $s['vm']) ?>" aria-label="Seleccionar"><?php endif ?></td><?php endif ?>
        <td><b><?= e($s['hostname'] ?: $s['vm']) ?></b><?= $s['equipo_ip'] !== null && !$s['vm'] ? ' <span class="badge text-bg-light border fw-normal" title="No viene de VMware: dado de alta en Equipos por IP">por IP</span>' : '' ?></td>
        <td data-search="<?= e($s['plataforma']) ?>"><?= App\Services\Plataforma::badge($s['plataforma']) ?></td><td><?= $s['vm'] ? $pw($s['power']) : '' ?><?= !empty($s['apagada_desde']) ? '<div class="text-body-secondary" style="font-size:.7rem" title="Apagada desde">' . fecha($s['apagada_desde'], true) . '</div>' : '' ?></td><td><?= e($s['vm'] ?? ($s['gcp']['nombre'] ?? '—')) ?></td><td><?= e($s['dns_name']) ?></td><td><code><?= e($s['ip_primaria'] ?? ($s['gcp']['ip_primaria'] ?? '')) ?></code></td>
        <td><?= $s['sitio_ef'] !== null ? e($s['sitio_ef']) : '<a href="/servidores/editar?id=' . (int) $s['id'] . '" class="text-warning small" title="No viene de VMware: captura su sitio" onclick="event.stopPropagation()"><i class="bi bi-pencil"></i> sin sitio</a>' ?></td><td class="border-end"><?= e($s['os_vmware']) ?></td>
        <td><?= e($s['hostname']) ?></td><td><code><?= e($s['ip_acceso']) ?></code></td><td><?= e($s['so']) ?></td><td class="text-nowrap"><?= e($s['kernel']) ?></td>
        <td class="text-nowrap" data-order="<?= (int) $s['ram_mb'] ?>"><?= (int) $s['cpu'] ?> / <?= $s['ram_mb'] ? round($s['ram_mb'] / 1024) . ' GB' : '—' ?></td>
        <td><?= $s['cluster_ha'] ? '<span class="badge text-bg-info"><i class="bi bi-diagram-3"></i> ' . e($s['cluster_ha']) . '</span>' : '' ?></td>
        <td><?= e($s['aplicativo']) ?></td>
        <td class="text-nowrap" data-order="<?= e($s['ultima_recoleccion']) ?>"><?= fecha($s['ultima_recoleccion'], true) ?><?= $s['ultimo_error'] ? ' <i class="bi bi-exclamation-triangle text-warning" title="' . e($s['ultimo_error']) . '"></i>' : '' ?><?= $s['manual'] && $s['manual'] !== '[]' ? ' <i class="bi bi-pin-angle text-primary" title="Tiene campos fijados a mano"></i>' : '' ?></td></tr>
    <?php endforeach ?>
  </tbody></table></div>
  <?php endif ?>
  <?php if (!$filas): ?><div class="p-4 text-body-secondary">Sin servidores todavía. Corre un barrido de VMware y luego la recolección en <a href="/corridas">Barridos y recolección</a>.</div><?php endif ?>
</div>
</div>

<div class="tab-pane fade <?= $vista === 'clusters' ? 'show active' : '' ?>" id="tabClu">
<div class="atl-card rounded-top-0">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-diagram-3 me-2"></i>Clusters detectados</span>
    <?php foreach ($est as $k => [$t, $c, $i]): if (empty($cuentaEst[$k])) continue; ?><span class="badge text-bg-<?= $c ?>"><i class="bi bi-<?= $i ?>"></i> <?= $cuentaEst[$k] ?> <?= $t ?></span><?php endforeach ?>
    <a class="btn btn-sm btn-outline-success ms-auto" href="/servidores?exportar=clusters"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
  </div>
  <?php if ($sinDatoCluster): ?><div class="alert alert-info small m-3 mb-0"><i class="bi bi-info-circle me-1"></i><b><?= $sinDatoCluster ?></b> servidores se recolectaron antes de que Shikata buscara clusters. Corre otra <b>recolección</b> en <a href="/corridas">Barridos y recolección</a> para revisarlos.</div><?php endif ?>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50">
    <thead class="table-light"><tr><th>Servidor</th><th>Cluster</th><th>Sitio</th><th>Tipo de cluster</th><th>Función</th><th>IP del nodo</th><th>Estado en el cluster</th><th>VIPs del cluster</th><th>Servicios</th></tr></thead><tbody>
    <?php foreach ($clusters as $c): [$et, $ec, $ei] = $est[$c['estado']] ?? [$c['estado'], 'secondary', 'dot']; [$tt, $ti] = Clusters::TIPOS[$c['tipo']] ?? [$c['tipo'], 'diagram-3'];
      $al = json_decode((string) $c['alertas'], true) ?: []; $vips = json_decode((string) $c['vips'], true) ?: [];
      foreach ($nodos[$c['id']] ?? [] as $n):
        $en = $n['estado_nodo'] ?? ''; $ecol = match (true) { $en === 'online' => 'success', str_contains($en, 'standby') => 'warning', str_contains(strtolower($en), 'unclean') || $en === 'offline' => 'danger', $en === '' => 'secondary', default => 'secondary' }; ?>
      <tr<?= $n['servidor_id'] ? ' data-href="/servidores/ver?id=' . $n['servidor_id'] . '"' : '' ?>>
        <td><?php if ($n['servidor_id']): ?><b><?= e($n['hostname'] ?: $n['nodo']) ?></b><?= $n['vm'] && strcasecmp($n['vm'], (string) $n['hostname']) ? ' <small class="text-body-secondary">VM ' . e($n['vm']) . '</small>' : '' ?><?php else: ?><span class="text-body-secondary" title="Declarado en el cluster pero no está en el inventario de esta cuenta (o no se pudo entrar)"><i class="bi bi-question-circle me-1"></i><?= e($n['nodo']) ?></span><?php endif ?></td>
        <td data-search="<?= e($c['nombre'] . ' ' . $et) ?>"><b><?= e($c['nombre'] ?: '(sin nombre)') ?></b>
          <span class="badge text-bg-<?= $ec ?> ms-1" title="<?= e($al ? implode("\n", $al) : 'Sin alertas') ?>"><i class="bi bi-<?= $ei ?>"></i> <?= e($et) ?></span></td>
        <td><?= e($n['sitio']) ?></td>
        <td><i class="bi bi-<?= $ti ?> me-1"></i><?= e($tt) ?></td>
        <td><?= e($n['funcion']) ?></td>
        <td><code><?= e($n['ip']) ?></code></td>
        <td><span class="badge text-bg-<?= $ecol ?>"><?= e($en ?: '—') ?></span></td>
        <td><?php foreach ($vips as $v): $aqui = $v['nodo'] && $v['nodo'] === strtolower(explode('.', $n['hostname'] ?: $n['nodo'])[0]); ?>
          <div class="<?= $aqui ? 'fw-bold' : 'text-body-secondary' ?>" title="<?= e($v['nombre']) . ($v['nodo'] ? ' · activa en ' . e($v['nodo']) : '') ?>"><code><?= e($v['ip']) ?></code> <small><?= e($v['nombre']) ?><?= $aqui ? ' <i class="bi bi-geo-alt-fill text-success"></i>' : '' ?></small></div>
        <?php endforeach ?><?= $vips ? '' : '<span class="text-body-secondary">—</span>' ?></td>
        <td class="text-wrap" style="min-width:220px"><?= e($n['servicios']) ?></td>
      </tr>
    <?php endforeach; endforeach ?>
  </tbody></table></div>
  <?php if (!$clusters): ?><div class="p-4 text-body-secondary">Ningún cluster detectado todavía. Shikata los identifica en la recolección: Pacemaker/Corosync (<code>corosync.conf</code> + <code>crm_mon</code>), Oracle RAC (Grid: <code>olsnodes</code>) y Veritas VCS (<code>llthosts</code>). Oracle Restart (un solo nodo) no cuenta como cluster.</div><?php endif ?>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-info-circle me-1"></i>Una fila por nodo. En «VIPs del cluster», en negritas y con <i class="bi bi-geo-alt-fill text-success"></i> la que está activa en ese nodo; pasa el mouse sobre el estado del cluster para ver sus alertas. Se recalcula con cada recolección, en solo lectura.</p>
</div>
</div>

<?php foreach (App\Services\Marcas::CLASES as $clase => [$sing, $plur, $ico, $color, , $expl]): $lista = $marcadas[$clase]; ?>
<div class="tab-pane fade <?= $vista === $clase . 's' ? 'show active' : '' ?>" id="tab-<?= $clase ?>">
<div class="atl-card rounded-top-0">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-<?= $ico ?> me-2"></i><?= e($plur) ?> <small class="text-body-secondary"><?= e($expl) ?>; la recolección no las intenta</small></span>
    <?php $porTipo = array_count_values(array_map(fn($a) => $a['marca'] ? ($a['marca_tipo'] ?: 'Sin tipo') : 'Template de VMware', $lista)); arsort($porTipo);
      foreach (array_slice($porTipo, 0, 8, true) as $t => $n): ?><span class="badge text-bg-light border"><?= e($t) ?>: <?= $n ?></span><?php endforeach ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50">
    <thead class="table-light"><tr><?php if (puede('operador')): ?><th class="no-orden"></th><?php endif ?><th>VM</th><th>Tipo</th><th>Power</th><th>DNS Name</th><th>IPs (VMware)</th><th>OS según VMware</th><th>Datacenter</th><th>vCenter</th><th>Nota</th><th>Marcada por</th></tr></thead>
    <tbody>
    <?php foreach ($lista as $a): $deVmware = !$a['marca']; ?>
      <tr<?= $a['desaparecida_en'] ? ' class="text-body-secondary"' : '' ?>>
        <?php if (puede('operador')): ?><td><?php if ($deVmware): ?><span class="text-body-secondary" title="Es template en VMware: Shikata nunca la recolecta y no se puede regresar desde aquí"><i class="bi bi-lock"></i></span><?php else: ?>
          <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-bs-toggle="modal" data-bs-target="#mRegresar" data-id="<?= (int) $a['id'] ?>" data-nombre="<?= e($a['nombre']) ?>" data-tipo="<?= e($a['marca_tipo']) ?>" data-clase="<?= e(strtolower($sing)) ?>" title="Ya no es <?= e(strtolower($sing)) ?>: regresarla a la recolección"><i class="bi bi-arrow-counterclockwise"></i> Regresar</button><?php endif ?></td><?php endif ?>
        <td><b><?= e($a['nombre']) ?></b><?= $a['desaparecida_en'] ? ' <span class="badge text-bg-secondary" title="Ya no está en VMware desde ' . e($a['desaparecida_en']) . '">ya no está</span>' : '' ?></td>
        <td><?= $deVmware ? '<span class="badge text-bg-secondary" title="Marcada como template en el vCenter"><i class="bi bi-hdd-stack"></i> Template de VMware</span>' : ($a['marca_tipo'] ? '<span class="badge text-bg-' . $color . '">' . e($a['marca_tipo']) . '</span>' : '<span class="text-body-secondary">—</span>') ?></td>
        <td><?= $deVmware ? '<span class="badge text-bg-secondary">Template</span>' : $pw($a['power']) ?></td>
        <td><?= e($a['dns_name']) ?></td>
        <td><?= implode(' ', array_map(fn($i) => '<code>' . e($i) . '</code>', json_decode((string) $a['ips'], true) ?: [])) ?></td>
        <td><?= e($a['os_vmware']) ?></td>
        <td><?= e($a['datacenter']) ?></td>
        <td><?= e($a['vcenter']) ?></td>
        <td class="text-wrap" style="min-width:160px"><?= e($a['marca_nota']) ?></td>
        <td data-order="<?= e($a['marca_en']) ?>"><?= $deVmware ? '<span class="text-body-secondary">vCenter</span>' : e($a['marca_por']) . ' <small class="text-body-secondary">' . fecha($a['marca_en'], true) . '</small>' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php if (!$lista): ?><div class="p-4 text-body-secondary">Ninguna VM clasificada como <?= e(strtolower($sing)) ?>. En <a href="/sin-acceso">Sin acceso</a> marca las que correspondan y usa «Enviar a <?= e($plur) ?>».</div><?php endif ?>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-shield-check me-1"></i>La marca vive en la VM y se respeta en todos los barridos y recolecciones, aunque la VM se re-registre en vCenter (se reconoce por su instanceUuid). «Regresar» la devuelve a «Sin acceso».<?= $clase === 'template' ? ' Las marcadas como template en el propio vCenter aparecen aquí solo para consulta.' : '' ?></p>
</div>
</div>
<?php endforeach ?>
</div>

<?php if (puede('operador')): ?>
<div class="modal fade" id="mSrvMarca" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="post" action="/marcas/marcar" class="m-0" id="fSrvMarca"><?= csrf_field() ?><input type="hidden" name="clase" id="mSmClase"><input type="hidden" name="volver" value="servidores">
  <div class="modal-header"><h5 class="modal-title"><i class="bi me-2" id="mSmIco"></i>Enviar <span id="mSmN">0</span> a <span id="mSmPlur"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
  <div class="modal-body small">
    <div class="mb-2 text-body-secondary" id="mSmLista"></div>
    <ul class="mb-3"><li>Salen de la lista de <b>Servidores</b> y pasan a la pestaña <b id="mSmPlur2"></b>.</li>
      <li>Ninguna recolección, medición de cumplimiento, CVE ni healthcheck los vuelve a intentar.</li>
      <li>Sus datos no se borran. Si te equivocas, «Regresar» en esa pestaña los devuelve.</li></ul>
    <label class="form-label">Tipo <span class="text-body-secondary">(opcional)</span></label>
    <input name="marca_tipo" class="form-control form-control-sm mb-2" maxlength="60" list="mSmTipos" id="mSmTipo"><datalist id="mSmTipos"></datalist>
    <label class="form-label">Nota <span class="text-body-secondary">(opcional)</span></label>
    <textarea name="marca_nota" rows="2" class="form-control form-control-sm" maxlength="300" placeholder="Por qué, quién lo administra, ticket…"></textarea>
    <div id="mSmVms"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><i class="bi bi-send me-1"></i>Enviar</button></div>
  </form>
</div></div></div>
<div class="modal fade" id="mRegresar" tabindex="-1" aria-labelledby="mRegresarT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <form method="post" action="/marcas/quitar" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" id="mRegId">
  <div class="modal-header"><h5 class="modal-title" id="mRegresarT"><i class="bi bi-arrow-counterclockwise text-primary me-2"></i>Regresar <span id="mRegNom"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
  <div class="modal-body small">
    <p class="mb-2">Dejará de ser <span id="mRegClase">appliance</span><span id="mRegTipo"></span>:</p>
    <ul class="mb-0"><li>Regresa a la lista de <b>Servidores</b> (o a <b>«Sin acceso»</b> si nunca se pudo entrar).</li><li>La <b>próxima recolección</b> intentará entrar con las credenciales de la cuenta.</li></ul>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><i class="bi bi-arrow-counterclockwise me-1"></i>Regresar a la recolección</button></div>
  </form>
</div></div></div>
<?php endif ?>
<?php ob_start() ?>
<script>
document.querySelectorAll('tr[data-href]').forEach(tr => tr.addEventListener('click', e => { if (!e.target.closest('a, input, label')) location = tr.dataset.href; }));
// Enviar a appliances / templates: la selección se guarda aunque la tabla cambie de página
(() => {
  const SEL = new Map(), CLASES = <?= json_encode(array_map(fn($c) => ['plur' => $c[1], 'ico' => $c[2], 'color' => $c[3], 'tipos' => $c[4]], App\Services\Marcas::CLASES)) ?>;
  const pintar = () => {
    const n = SEL.size, t = document.getElementById('srvSelN'); if (!t) return;
    t.textContent = n ? n + ' seleccionado(s)' : 'Marca los servidores de VMware que en realidad son appliances o templates';
    document.querySelectorAll('.srvMarca').forEach(b => b.disabled = !n);
  };
  document.addEventListener('change', e => {
    const c = e.target.closest?.('.srvSel'); if (!c) return;
    c.checked ? SEL.set(c.value, c.dataset.nombre) : SEL.delete(c.value); pintar();
  });
  // al dibujar otra página de la tabla, conservar las palomitas
  document.addEventListener('draw.dt', () => document.querySelectorAll('.srvSel').forEach(c => c.checked = SEL.has(c.value)));
  document.getElementById('mSrvMarca')?.addEventListener('show.bs.modal', e => {
    if (!SEL.size) { e.preventDefault(); return; }
    const k = e.relatedTarget.dataset.clase, c = CLASES[k], el = id => document.getElementById(id);
    el('mSmClase').value = k; el('mSmN').textContent = SEL.size; el('mSmPlur').textContent = el('mSmPlur2').textContent = c.plur;
    el('mSmIco').className = 'bi bi-' + c.ico + ' text-' + c.color + ' me-2';
    el('mSmTipos').innerHTML = c.tipos.map(t => '<option value="' + t.replace(/"/g, '&quot;') + '">').join(''); el('mSmTipo').value = '';
    const nom = [...SEL.values()]; el('mSmLista').textContent = nom.slice(0, 8).join(', ') + (nom.length > 8 ? ' y ' + (nom.length - 8) + ' más' : '');
    el('mSmVms').innerHTML = ''; SEL.forEach((_, id) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'vms[]'; i.value = id; el('mSmVms').appendChild(i); });
  });
})();
document.getElementById('mRegresar')?.addEventListener('show.bs.modal', e => {
  const b = e.relatedTarget; document.getElementById('mRegId').value = b.dataset.id; document.getElementById('mRegNom').textContent = b.dataset.nombre;
  document.getElementById('mRegTipo').textContent = b.dataset.tipo ? ' (' + b.dataset.tipo + ')' : '';
  document.getElementById('mRegClase').textContent = b.dataset.clase || 'appliance';
});
document.querySelectorAll('[data-vista]').forEach(b => b.addEventListener('shown.bs.tab', () => history.replaceState(null, '', '/servidores?' + new URLSearchParams({...Object.fromEntries(new URLSearchParams(location.search)), vista: b.dataset.vista}))));
</script>
<?php $scripts = ob_get_clean() ?>
