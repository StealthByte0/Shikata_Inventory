<?php
use App\Services\Ambientes;
$badge = function (?string $k, bool $chico = false) use ($cat) {
    if (!$k || !isset($cat[$k])) return '<span class="badge text-bg-light border fw-normal">sin ambiente</span>';
    $a = $cat[$k];
    return '<span class="badge text-bg-' . e($a['color']) . ($chico ? ' fw-normal' : '') . '">' . ($a['protegido'] ? '<i class="bi bi-shield-lock-fill me-1"></i>' : '') . e($a['nombre']) . '</span>';
};
$opciones = function (?string $sel, string $vacio) use ($cat) {
    $h = '<option value="">' . e($vacio) . '</option>';
    foreach ($cat as $k => $a) $h .= '<option value="' . e($k) . '"' . ($sel === $k ? ' selected' : '') . '>' . e($a['nombre']) . ($a['protegido'] ? ' 🔒' : '') . '</option>';
    return $h;
};
// conteo de lo que resulta por grupo (para ver qué hay debajo de cada regla)
$mezcla = function (array $lista) use ($badge) {
    $c = []; foreach ($lista as $s) { $k = $s['amb']['clave'] ?? ''; $c[$k] = ($c[$k] ?? 0) + 1; }
    arsort($c); return implode(' ', array_map(fn($k, $n) => $badge($k ?: null, true) . '<span class="small text-body-secondary ms-1 me-2">' . $n . '</span>', array_keys($c), $c));
};
$porAmb = []; $porOrigen = []; foreach ($srv as $s) { $porAmb[$s['amb']['clave'] ?? ''][] = $s; $porOrigen[$s['amb']['origen']] = ($porOrigen[$s['amb']['origen']] ?? 0) + 1; }
$protegidos = count(array_filter($srv, fn($s) => $s['amb']['protegido']));
$tabs = ['resumen' => ['Resumen', 'pie-chart'], 'vmware' => ['VMware', 'hdd-network'], 'gcp' => ['Google Cloud', 'cloud'], 'nombres' => ['Por nombre', 'type'], 'servidores' => ['Servidores', 'hdd-stack'], 'catalogo' => ['Catálogo', 'tags']];
?>
<ul class="nav nav-pills gap-1 mb-3">
  <?php foreach ($tabs as $k => [$t, $i]): ?><li class="nav-item"><a class="nav-link py-1 <?= $tab === $k ? 'active' : '' ?>" href="/admin/ambientes?tab=<?= $k ?>"><i class="bi bi-<?= $i ?> me-1"></i><?= $t ?></a></li><?php endforeach ?>
</ul>

<?php if ($tab === 'resumen'): ?>
<div class="row g-3 mb-3">
  <?php foreach ($cat as $k => $a): $n = count($porAmb[$k] ?? []); ?>
    <div class="col-6 col-md-4 col-xl-2"><a class="text-decoration-none text-reset" href="/admin/ambientes?tab=servidores&amb=<?= e($k) ?>"><div class="sg-kpi"><i class="bi bi-<?= $a['protegido'] ? 'shield-lock-fill' : 'hdd-stack' ?> ico" style="background:var(--bs-<?= e($a['color']) ?>-bg-subtle);color:var(--bs-<?= e($a['color']) ?>)"></i><div><div class="v"><?= $n ?></div><div class="t"><?= e($a['nombre']) ?></div></div></div></a></div>
  <?php endforeach ?>
  <div class="col-6 col-md-4 col-xl-2"><a class="text-decoration-none text-reset" href="/admin/ambientes?tab=servidores&amb=-"><div class="sg-kpi"><i class="bi bi-question-circle ico" style="background:var(--bs-secondary-bg-subtle);color:var(--bs-secondary)"></i><div><div class="v"><?= count($porAmb[''] ?? []) ?></div><div class="t">Sin ambiente</div></div></div></a></div>
</div>
<div class="row g-3">
  <div class="col-lg-7"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-info-circle me-2"></i>Cómo se decide el ambiente de un servidor</div>
    <div class="p-3 small">
      <p class="mb-2">Gana la regla <b>más específica</b>. En cada servidor se ve de dónde salió.</p>
      <ol class="mb-2">
        <li><b>Ajuste manual</b> del servidor (pestaña Servidores): para clones o casos sueltos.</li>
        <li><b>Patrón de nombre</b> (p. ej. <code>-perf</code> → Performance).</li>
        <li><b>Cluster</b>, luego <b>datacenter</b>, luego <b>vCenter</b>.</li>
        <li>GCP: <b>proyecto</b>, luego el <b>ambiente</b> que se deduce del nombre del proyecto (prd, qas, dev…).</li>
        <li>El campo <b>entorno</b> del inventario, si alguien lo capturó.</li>
        <li>Al final, los <b>sitios de producción</b> de la cuenta (Administración → Cuentas).</li>
      </ol>
      <div class="alert alert-warning mb-0 py-2"><i class="bi bi-shield-lock-fill me-1"></i>Los ambientes <b>protegidos</b> (hoy: <?= e(implode(', ', array_column(array_filter($cat, fn($a) => $a['protegido']), 'nombre'))) ?>) son producción: CVE, Cuentas y sudo, Cumplimiento y Aplicar CIS piden autorización antes de entrar.
        Si un cambio deja servidores <b>sin protección</b>, se pide confirmar con la lista y queda en la bitácora.</div>
    </div></div></div>
  <div class="col-lg-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-diagram-3 me-2"></i>De dónde sale hoy</div>
    <table class="table table-sm mb-0 small"><tbody>
      <?php foreach (Ambientes::ORIGENES as $o => $t): if (empty($porOrigen[$o])) continue; ?><tr><td><?= e($t) ?></td><td class="text-end fw-semibold"><?= (int) $porOrigen[$o] ?></td></tr><?php endforeach ?>
      <tr class="table-light"><td><i class="bi bi-shield-lock-fill me-1 text-danger"></i>Protegidos (piden autorización)</td><td class="text-end fw-semibold"><?= $protegidos ?> de <?= count($srv) ?></td></tr>
    </tbody></table></div></div>
</div>

<?php elseif ($tab === 'vmware'): ?>
<?php foreach ($vcenters as $v): $vid = (int) $v['id']; $ramas = array_filter($arbol, fn($x) => (int) $x['vcenter_id'] === $vid); $deVc = array_filter($srv, fn($s) => (int) $s['vcenter_id'] === $vid && !$s['g_id']); $rv = $reglas['vcenter']["$vid|$vid"] ?? null; ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span class="fw-semibold"><i class="bi bi-hdd-network me-2"></i><?= e($v['nombre']) ?></span><code class="small"><?= e($v['host']) ?></code>
    <span class="small text-body-secondary"><?= count($deVc) ?> servidores del inventario</span>
    <form method="post" action="/admin/ambientes/regla" class="ms-auto d-flex align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="tipo" value="vcenter"><input type="hidden" name="vcenter_id" value="<?= $vid ?>">
      <label class="small text-body-secondary text-nowrap" for="vc<?= $vid ?>">Todo el vCenter es</label>
      <select class="form-select form-select-sm" id="vc<?= $vid ?>" name="ambiente" onchange="this.form.submit()" style="min-width:190px"><?= $opciones($rv['ambiente'] ?? null, 'Sin definir') ?></select></form>
  </div>
  <div class="px-3 py-2 small border-bottom">Resultado hoy: <?= $mezcla($deVc) ?: '<span class="text-body-secondary">sin servidores</span>' ?></div>
  <table class="table table-sm mb-0 small align-middle">
    <thead class="table-light"><tr><th>Datacenter / cluster</th><th>VMs</th><th>En inventario</th><th>Resultado hoy</th><th style="width:230px">Ambiente</th></tr></thead>
    <tbody>
    <?php foreach (array_unique(array_column($ramas, 'datacenter')) as $dc): $rd = $reglas['datacenter']["$vid|" . mb_strtolower($dc)] ?? null; $deDc = array_filter($deVc, fn($s) => (string) $s['datacenter'] === $dc); $cl = array_filter($ramas, fn($x) => $x['datacenter'] === $dc); ?>
      <tr class="table-light"><td><i class="bi bi-building me-1"></i><b><?= e($dc ?: '(sin datacenter)') ?></b></td><td><?= array_sum(array_column($cl, 'vms')) ?></td><td><?= count($deDc) ?></td><td><?= $mezcla($deDc) ?></td>
        <td><?php if ($dc !== ''): ?><form method="post" action="/admin/ambientes/regla"><?= csrf_field() ?><input type="hidden" name="tipo" value="datacenter"><input type="hidden" name="vcenter_id" value="<?= $vid ?>"><input type="hidden" name="valor" value="<?= e($dc) ?>">
          <select class="form-select form-select-sm" name="ambiente" onchange="this.form.submit()" aria-label="Ambiente del datacenter <?= e($dc) ?>"><?= $opciones($rd['ambiente'] ?? null, 'Hereda del vCenter') ?></select></form><?php endif ?></td></tr>
      <?php foreach ($cl as $c): $rc = $reglas['cluster']["$vid|" . mb_strtolower($c['cluster'])] ?? null; $deCl = array_filter($deDc, fn($s) => (string) $s['cluster'] === $c['cluster']); ?>
      <tr><td class="ps-4"><i class="bi bi-boxes me-1 text-body-secondary"></i><?= e($c['cluster'] ?: '(sin cluster)') ?></td><td><?= (int) $c['vms'] ?></td><td><?= count($deCl) ?></td><td><?= $mezcla($deCl) ?></td>
        <td><?php if ($c['cluster'] !== ''): ?><form method="post" action="/admin/ambientes/regla"><?= csrf_field() ?><input type="hidden" name="tipo" value="cluster"><input type="hidden" name="vcenter_id" value="<?= $vid ?>"><input type="hidden" name="valor" value="<?= e($c['cluster']) ?>">
          <select class="form-select form-select-sm" name="ambiente" onchange="this.form.submit()" aria-label="Ambiente del cluster <?= e($c['cluster']) ?>"><?= $opciones($rc['ambiente'] ?? null, 'Hereda del datacenter') ?></select></form><?php endif ?></td></tr>
      <?php endforeach ?>
    <?php endforeach ?>
    </tbody>
  </table>
</div>
<?php endforeach ?>
<?php if (!$vcenters): ?><div class="alert alert-info">Esta cuenta no tiene vCenters.</div><?php endif ?>
<div class="small text-body-secondary">Un cluster puede tener mezcla (p. ej. Desarrollo y Performance en el mismo): define el general aquí y separa lo demás con un <a href="/admin/ambientes?tab=nombres">patrón de nombre</a> o un ajuste manual.</div>

<?php elseif ($tab === 'gcp'): ?>
<div class="row g-3">
  <div class="col-lg-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-cloud me-2"></i>Por ambiente detectado</div>
    <div class="px-3 py-2 small text-body-secondary border-bottom">Shikata deduce el ambiente del nombre del proyecto (<code>miapp-prd-…</code> → PRD). Aquí dices a qué ambiente equivale cada uno.</div>
    <table class="table table-sm mb-0 small align-middle"><thead class="table-light"><tr><th>Detectado</th><th>Proyectos</th><th>VMs</th><th style="width:210px">Ambiente</th></tr></thead><tbody>
    <?php foreach ($gcpAmb as $g): $r = $reglas['gcp_ambiente']['0|' . mb_strtolower((string) $g['ambiente'])] ?? null; $def = Ambientes::GCP_DEFECTO[$g['ambiente']] ?? null; ?>
      <tr><td><span class="badge text-bg-light border"><?= e((string) $g['ambiente']) ?></span></td><td><?= (int) $g['proyectos'] ?></td><td><?= (int) $g['vms'] ?> <span class="text-body-secondary">(<?= (int) $g['srv'] ?> en inv.)</span></td>
        <td><form method="post" action="/admin/ambientes/regla"><?= csrf_field() ?><input type="hidden" name="tipo" value="gcp_ambiente"><input type="hidden" name="valor" value="<?= e((string) $g['ambiente']) ?>">
          <select class="form-select form-select-sm" name="ambiente" onchange="this.form.submit()" aria-label="Ambiente para <?= e((string) $g['ambiente']) ?>"><?= $opciones($r['ambiente'] ?? null, 'Por omisión: ' . ($def && isset($cat[$def]) ? $cat[$def]['nombre'] : 'sin ambiente')) ?></select></form></td></tr>
    <?php endforeach ?></tbody></table></div></div>
  <div class="col-lg-7"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-folder2 me-2"></i>Por proyecto <small class="text-body-secondary">(gana sobre el ambiente detectado)</small></div>
    <table class="table table-sm mb-0 small align-middle atl-dt" data-pagina="25"><thead class="table-light"><tr><th>Proyecto</th><th>Detectado</th><th>VMs</th><th style="width:210px">Ambiente</th></tr></thead><tbody>
    <?php foreach ($proyectos as $p): $r = $reglas['gcp_proyecto']['0|' . mb_strtolower($p['proyecto'])] ?? null; ?>
      <tr><td><code><?= e($p['proyecto']) ?></code></td><td><span class="badge text-bg-light border"><?= e((string) $p['ambiente']) ?></span></td><td><?= (int) $p['vms'] ?></td>
        <td data-order="<?= e($r['ambiente'] ?? '') ?>"><form method="post" action="/admin/ambientes/regla"><?= csrf_field() ?><input type="hidden" name="tipo" value="gcp_proyecto"><input type="hidden" name="valor" value="<?= e($p['proyecto']) ?>">
          <select class="form-select form-select-sm" name="ambiente" onchange="this.form.submit()" aria-label="Ambiente del proyecto <?= e($p['proyecto']) ?>"><?= $opciones($r['ambiente'] ?? null, 'Según lo detectado') ?></select></form></td></tr>
    <?php endforeach ?></tbody></table></div></div>
</div>

<?php elseif ($tab === 'nombres'): $pats = array_values($reglas['patron'] ?? []); ?>
<div class="row g-3">
  <div class="col-lg-7"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-type me-2"></i>Patrones de nombre <small class="text-body-secondary">(se prueban en orden; gana el primero)</small></div>
    <table class="table table-sm mb-0 small align-middle"><thead class="table-light"><tr><th>#</th><th>Expresión</th><th>Ambiente</th><th>Coinciden</th><th></th></tr></thead><tbody>
    <?php foreach ($pats as $i => $p): $n = count(array_filter($srv, fn($s) => @preg_match('~' . str_replace('~', '\~', $p['valor']) . '~i', (string) $s['hostname']))); $ganan = count(array_filter($srv, fn($s) => $s['amb']['origen'] === 'patron' && $s['amb']['detalle'] === $p['valor'])); ?>
      <tr><td><?= $i + 1 ?></td><td><code><?= e($p['valor']) ?></code><?= $p['nota'] ? '<div class="text-body-secondary">' . e($p['nota']) . '</div>' : '' ?></td><td><?= $badge($p['ambiente']) ?></td>
        <td><?= $ganan ?><?= $n !== $ganan ? ' <span class="text-body-secondary" title="Coinciden pero los decide antes un ajuste manual u otro patrón">(de ' . $n . ')</span>' : '' ?></td>
        <td class="text-end text-nowrap"><form method="post" action="/admin/ambientes/patron" class="d-inline"><?= csrf_field() ?>
          <?php if ($i): ?><button class="btn btn-sm btn-link p-0 me-2" name="subir" value="<?= (int) $p['id'] ?>" title="Subir prioridad"><i class="bi bi-arrow-up"></i></button><?php endif ?>
          <button class="btn btn-sm btn-link p-0 text-danger" name="borrar" value="<?= (int) $p['id'] ?>" title="Quitar"><i class="bi bi-trash"></i></button></form></td></tr>
    <?php endforeach ?>
    <?php if (!$pats): ?><tr><td colspan="5" class="text-body-secondary">Sin patrones. Úsalos cuando el nombre dice el ambiente (p. ej. <code>-perf</code> = Performance).</td></tr><?php endif ?>
    </tbody></table>
    <form method="post" action="/admin/ambientes/patron" class="p-3 border-top row g-2 align-items-end"><?= csrf_field() ?>
      <div class="col-md-4"><label class="form-label small" for="pVal">Expresión regular</label><input class="form-control form-control-sm" id="pVal" name="valor" placeholder="-perf\d*$" required></div>
      <div class="col-md-3"><label class="form-label small" for="pAmb">Ambiente</label><select class="form-select form-select-sm" id="pAmb" name="ambiente" required><?= $opciones(null, '—') ?></select></div>
      <div class="col-md-3"><label class="form-label small" for="pNota">Nota</label><input class="form-control form-control-sm" id="pNota" name="nota" placeholder="opcional"></div>
      <div class="col-md-2"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-plus-lg me-1"></i>Agregar</button></div>
      <div class="col-12 small text-body-secondary" id="pPrueba"></div>
    </form></div></div>
  <div class="col-lg-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-lightbulb me-2"></i>Prefijos más comunes</div>
    <div class="px-3 py-2 small text-body-secondary border-bottom">Las primeras 5 letras del nombre y lo que resulta hoy. Clic en <b>usar</b> para llenar el patrón.</div>
    <table class="table table-sm mb-0 small align-middle"><tbody>
    <?php foreach ($prefijos as $k => $x): ?>
      <tr><td><code><?= e($k) ?></code></td><td><?= $x['n'] ?></td><td><?php foreach ($x['amb'] as $a => $n): ?><?= $badge($a === '—' ? null : $a, true) ?><span class="text-body-secondary ms-1 me-2"><?= $n ?></span><?php endforeach ?></td>
        <td class="text-end"><button type="button" class="btn btn-sm btn-link p-0" data-usar="^<?= e($k) ?>">usar</button></td></tr>
    <?php endforeach ?></tbody></table></div></div>
</div>

<?php elseif ($tab === 'servidores'): $f = (string) ($_GET['amb'] ?? ''); ?>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span><small class="text-body-secondary" id="selCuenta"></small>
    <div class="btn-group btn-group-sm flex-wrap" id="chips">
      <button type="button" class="btn <?= $f === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" data-f="">Todos (<?= count($srv) ?>)</button>
      <?php foreach ($cat as $k => $a): if (empty($porAmb[$k])) continue; ?><button type="button" class="btn <?= $f === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" data-f="<?= e($k) ?>"><?= e($a['nombre']) ?> (<?= count($porAmb[$k]) ?>)</button><?php endforeach ?>
      <?php if (!empty($porAmb[''])): ?><button type="button" class="btn <?= $f === '-' ? 'btn-primary' : 'btn-outline-secondary' ?>" data-f="-">Sin ambiente (<?= count($porAmb['']) ?>)</button><?php endif ?>
    </div>
    <form method="post" action="/admin/ambientes/servidores" id="fSrv" class="ms-auto d-flex gap-1 align-items-center"><?= csrf_field() ?><div id="selHid"></div>
      <select class="form-select form-select-sm" name="ambiente" id="srvAmb" style="min-width:200px" aria-label="Ambiente para los marcados"><?= $opciones(null, 'Quitar ajuste (según reglas)') ?></select>
      <button class="btn btn-sm btn-primary text-nowrap" id="btnSrv" disabled><i class="bi bi-check2-square me-1"></i>Aplicar a marcados</button></form>
  </div>
  <table class="table table-sm table-hover mb-0 small align-middle atl-dt atl-izq" data-pagina="50" id="tSrv">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th><th>Servidor</th><th>Dónde está</th><th>Ambiente</th><th>De dónde sale</th><th>Entorno capturado</th></tr></thead>
    <tbody><?php foreach ($srv as $s): $a = $s['amb']; ?>
      <tr data-sid="<?= (int) $s['id'] ?>" data-amb="<?= e($a['clave'] ?? '-') ?>">
        <td><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" aria-label="Marcar <?= e((string) $s['hostname']) ?>"></td>
        <td><b><?= e((string) $s['hostname']) ?></b><div class="text-body-secondary"><code class="small"><?= e((string) $s['ip_acceso']) ?></code></div></td>
        <td><?= $s['g_id'] ? '<i class="bi bi-cloud me-1"></i>' . e((string) $s['g_proyecto']) . ' <span class="badge text-bg-light border">' . e((string) $s['g_ambiente']) . '</span>' : ($s['vcenter_id'] ? '<i class="bi bi-hdd-network me-1"></i>' . e((string) $s['vcenter_nombre']) . ' <span class="text-body-secondary">· ' . e((string) $s['cluster']) . '</span>' : '<span class="text-body-secondary">' . e((string) ($s['sitio_ef'] ?: 'sin VMware/GCP')) . '</span>') ?></td>
        <td data-order="<?= e($a['clave'] ?? 'zz') ?>"><?= $badge($a['clave']) ?></td>
        <td><?= e(Ambientes::ORIGENES[$a['origen']]) ?><?= $a['detalle'] !== '' ? ' <span class="text-body-secondary">· ' . e($a['detalle']) . '</span>' : '' ?></td>
        <td class="text-body-secondary"><?= e((string) $s['entorno']) ?></td>
      </tr>
    <?php endforeach ?></tbody>
  </table>
</div>

<?php elseif ($tab === 'catalogo'): ?>
<div class="atl-card">
  <div class="card-header"><i class="bi bi-tags me-2"></i>Ambientes de esta cuenta</div>
  <form method="post" action="/admin/ambientes/catalogo"><?= csrf_field() ?>
  <table class="table table-sm mb-0 small align-middle">
    <thead class="table-light"><tr><th>Clave</th><th>Nombre</th><th>Color</th><th>Protegido <i class="bi bi-info-circle" title="Producción: pide autorización antes de entrar a sus servidores"></i></th><th>Orden</th><th>Servidores</th><th></th></tr></thead>
    <tbody><?php foreach ($cat as $k => $a): ?>
      <tr><td><code><?= e($k) ?></code></td>
        <td><input class="form-control form-control-sm" name="amb[<?= e($k) ?>][nombre]" value="<?= e($a['nombre']) ?>" maxlength="40" aria-label="Nombre"></td>
        <td><select class="form-select form-select-sm" name="amb[<?= e($k) ?>][color]" aria-label="Color"><?php foreach (Ambientes::COLORES as $c => $t): ?><option value="<?= $c ?>" <?= $a['color'] === $c ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></td>
        <td><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="amb[<?= e($k) ?>][protegido]" value="1" <?= $a['protegido'] ? 'checked' : '' ?> aria-label="Protegido"></div></td>
        <td><input class="form-control form-control-sm" type="number" name="amb[<?= e($k) ?>][orden]" value="<?= (int) $a['orden'] ?>" style="width:70px" aria-label="Orden"></td>
        <td><?= $badge($k) ?> <?= count($porAmb[$k] ?? []) ?></td>
        <td class="text-end"><button type="submit" form="fQuitar" name="clave" value="<?= e($k) ?>" class="btn btn-sm btn-link p-0 text-danger" title="Quitar (solo si nada lo usa)"><i class="bi bi-trash"></i></button></td></tr>
    <?php endforeach ?>
      <tr class="table-light"><td><input class="form-control form-control-sm" name="nueva_clave" placeholder="DRP" maxlength="12" aria-label="Clave nueva"></td>
        <td><input class="form-control form-control-sm" name="nuevo_nombre" placeholder="Nuevo ambiente (opcional)" maxlength="40" aria-label="Nombre nuevo"></td>
        <td><select class="form-select form-select-sm" name="nuevo_color" aria-label="Color nuevo"><?php foreach (Ambientes::COLORES as $c => $t): ?><option value="<?= $c ?>"><?= $t ?></option><?php endforeach ?></select></td>
        <td><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="nuevo_protegido" value="1" aria-label="Protegido nuevo"></div></td><td colspan="3"></td></tr>
    </tbody>
  </table>
  <div class="p-3 border-top d-flex"><button class="btn btn-primary ms-auto"><i class="bi bi-check-lg me-1"></i>Guardar catálogo</button></div>
  </form>
  <form method="post" action="/admin/ambientes/quitar" id="fQuitar"><?= csrf_field() ?></form>
</div>
<?php endif ?>

<?php if ($pend): ?>
<div class="modal fade" id="mConf" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="<?= e($pend['accion']) ?>"><?= csrf_field() ?><input type="hidden" name="confirmo" value="1">
  <?php $campo = function ($k, $v) use (&$campo) { if (is_array($v)) { foreach ($v as $i => $x) $campo($k . '[' . $i . ']', $x); return; } echo '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">'; };
        foreach ($pend['post'] as $k => $v) $campo($k, $v); ?>
  <div class="modal-header"><h5 class="modal-title text-danger"><i class="bi bi-shield-exclamation me-2"></i>Servidores que dejan de estar protegidos</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">
    <p><b><?= e($pend['que']) ?></b> cambia el ambiente de <?= (int) $pend['cambian'] ?> servidor(es). <b class="text-danger"><?= count($pend['pierden']) ?></b> dejarían de ser producción: ya no se pedirá autorización para entrar a ellos.</p>
    <div class="d-flex flex-wrap gap-1 mb-2" style="max-height:220px;overflow:auto"><?php foreach ($pend['pierden'] as $h): ?><span class="badge text-bg-danger fw-normal"><?= e($h) ?></span><?php endforeach ?></div>
    <div class="form-check"><input class="form-check-input" type="checkbox" id="cOk" required><label class="form-check-label" for="cOk">Confirmo que estos servidores no son producción</label></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar (no se guardó nada)</button><button class="btn btn-danger">Guardar de todos modos</button></div>
</form></div></div></div>
<?php endif ?>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id);
  <?php if ($pend): ?>new bootstrap.Modal(el('mConf')).show();<?php endif ?>
  document.querySelectorAll('[data-usar]').forEach(b => b.addEventListener('click', () => { el('pVal').value = b.dataset.usar; el('pVal').focus(); el('pVal').dispatchEvent(new Event('input')); }));
  const nombres = <?= json_encode(array_values(array_map(fn($s) => (string) $s['hostname'], $srv))) ?>;
  el('pVal')?.addEventListener('input', e => { let r; try { r = new RegExp(e.target.value, 'i'); } catch (x) { el('pPrueba').textContent = 'Expresión no válida'; return; }
    const m = e.target.value ? nombres.filter(n => r.test(n)) : []; el('pPrueba').textContent = e.target.value ? `Coincide con ${m.length} servidor(es)${m.length ? ': ' + m.slice(0, 8).join(', ') + (m.length > 8 ? '…' : '') : ''}` : ''; });
  if (!el('tSrv')) return;
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tSrv') ? jQuery('#tSrv').DataTable() : null; let f = <?= json_encode((string) ($_GET['amb'] ?? '')) ?>;
  if (dt) { jQuery.fn.dataTable.ext.search.push((s, d, i) => s.nTable.id !== 'tSrv' || !f || dt.row(i).node().dataset.amb === f); dt.draw(); }
  document.querySelectorAll('#chips [data-f]').forEach(b => b.addEventListener('click', () => { f = b.dataset.f;
    document.querySelectorAll('#chips [data-f]').forEach(x => x.className = 'btn ' + (x === b ? 'btn-primary' : 'btn-outline-secondary')); dt?.draw(); }));
  const SEL = new Set();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { el('selCuenta').textContent = SEL.size ? SEL.size + ' marcados' : ''; el('btnSrv').disabled = !SEL.size;
    const fl = filtradas(), t = el('selTodas'), k = fl.filter(c => SEL.has(c.value)).length; t.checked = fl.length > 0 && k === fl.length; t.indeterminate = k > 0 && k < fl.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.add(c.value) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  el('fSrv').addEventListener('submit', () => { el('selHid').innerHTML = [...SEL].map(id => `<input type="hidden" name="servidores[]" value="${Number(id)}">`).join(''); });
  cuenta();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
