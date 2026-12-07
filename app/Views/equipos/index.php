<?php
$res = ['ok' => ['Recolectado', 'success'], 'red' => ['Sin red / puerto 22', 'secondary'], 'auth' => ['Credencial rechazada', 'danger'],
        'error' => ['Entró pero falló', 'warning'], 'fallo' => ['Sin respuesta de Ansible', 'secondary'], 'config' => ['Revisar credencial', 'warning']];
$credSelect = function (string $nombre, bool $todas = true) use ($creds) {
    $h = '<select name="' . $nombre . '" class="form-select form-select-sm">';
    if ($todas) $h .= '<option value="">Probar todas por prioridad</option>';
    foreach ($creds as $c) $h .= '<option value="' . (int) $c['id'] . '"' . ($c['activo'] ? '' : ' disabled') . '>' . e($c['nombre']) . ' (' . e($c['usuario']) . ')' . ($c['activo'] ? '' : ' · inactiva') . '</option>';
    return $h . '</select>';
};
$nOk = count(array_filter($equipos, fn($q) => $q['ultimo_resultado'] === 'ok'));
$nFalla = count(array_filter($equipos, fn($q) => $q['ultimo_resultado'] && $q['ultimo_resultado'] !== 'ok'));
?>
<?php if ($ansible): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-2"></i><?= e($ansible) ?></div><?php endif ?>
<?php if (!$creds): ?><div class="alert alert-warning"><i class="bi bi-key me-2"></i>La cuenta no tiene credenciales SSH. Agrégalas en <a href="/conexiones">Conexiones</a> antes de escanear.</div><?php endif ?>

<?php if ($reporte): ?>
<div class="atl-card mb-3 border-start border-4 border-<?= $reporte['agregados'] ? 'success' : 'warning' ?>">
  <div class="card-header"><i class="bi bi-clipboard-check me-2"></i>Resultado de la carga desde <?= e($reporte['fuente']) ?></div>
  <div class="card-body small p-3">
    <p class="mb-2"><b><?= count($reporte['agregados']) ?></b> equipo(s) agregados<?= $reporte['omitidos'] ? ', <b>' . count($reporte['omitidos']) . '</b> omitidos' : '' ?><?= $reporte['malas'] ? ', <b>' . count($reporte['malas']) . '</b> no se entendieron' : '' ?>.
      <?php if ($reporte['agregados']): ?>Todavía no se escanean: márcalos abajo y usa <b>«Escanear marcados»</b> (o entran en la próxima recolección completa).<?php endif ?></p>
    <?php if ($reporte['agregados']): ?><div class="d-flex flex-wrap gap-1 mb-2"><?php foreach ($reporte['agregados'] as $a): ?><span class="badge text-bg-success-subtle border border-success-subtle text-success-emphasis fw-normal"><i class="bi bi-plus-circle me-1"></i><?= e($a['nombre'] ?: $a['ip']) ?> <code class="ms-1"><?= e($a['ip']) ?></code></span><?php endforeach ?></div><?php endif ?>
    <?php if ($reporte['omitidos']): ?><div class="fw-semibold mt-2">Omitidos</div><ul class="mb-1"><?php foreach ($reporte['omitidos'] as $o): ?><li><?= e($o) ?></li><?php endforeach ?></ul><?php endif ?>
    <?php if ($reporte['malas']): ?><div class="fw-semibold mt-2">No se entendieron</div><ul class="mb-0"><?php foreach ($reporte['malas'] as $o): ?><li><?= e($o) ?></li><?php endforeach ?></ul><?php endif ?>
  </div>
</div>
<?php endif ?>

<?php if (puede('operador')): ?>
<datalist id="sitiosEq"><?php foreach ($sitios as $x): ?><option value="<?= e($x) ?>"><?php endforeach ?></datalist>
<div class="row g-3 mb-3">
  <div class="col-lg-6">
    <form method="post" action="/equipos/agregar" class="atl-card h-100"><?= csrf_field() ?>
      <div class="card-header"><i class="bi bi-clipboard-plus me-2"></i>Pegar IPs</div>
      <div class="card-body p-3">
        <textarea name="lineas" rows="6" class="form-control form-control-sm font-monospace mb-2" required placeholder="192.0.2.10 web01&#10;192.0.2.11 db01&#10;198.51.100.20"></textarea>
        <div class="form-text mt-0 mb-2">Una por línea: <code>IP</code>, <code>IP nombre</code> o <code>nombre IP</code>. El nombre es opcional; el hostname real lo dice el servidor al escanearlo.</div>
        <div class="row g-2">
          <div class="col-sm-5"><label class="form-label small fw-semibold mb-1">Escanear con</label><?= $credSelect('credencial_id') ?></div>
          <div class="col-sm-3"><label class="form-label small fw-semibold mb-1">Sitio</label><input name="sitio" list="sitiosEq" maxlength="40" class="form-control form-control-sm" placeholder="DC-Principal…"></div>
          <div class="col-sm-4"><label class="form-label small fw-semibold mb-1">Nota <span class="fw-normal text-body-secondary">(opcional)</span></label><input name="nota" maxlength="200" class="form-control form-control-sm" placeholder="Físicos HANA Qro, ticket…"></div>
        </div>
      </div>
      <div class="text-end px-3 pb-3"><button class="btn btn-sm btn-primary"><i class="bi bi-plus-lg me-1"></i>Agregar</button></div>
    </form>
  </div>
  <div class="col-lg-6">
    <form method="post" action="/equipos/importar" enctype="multipart/form-data" class="atl-card h-100"><?= csrf_field() ?>
      <div class="card-header"><i class="bi bi-filetype-yml me-2"></i>Importar inventario de Ansible</div>
      <div class="card-body p-3">
        <input type="file" name="archivo" accept=".yml,.yaml,.ini,.txt,.cfg,text/plain" class="form-control form-control-sm mb-2" required>
        <div class="form-text mt-0 mb-2">YAML o INI. Se toman los hosts que traen <code>ansible_host</code>; de sus variables se usan <code>entorno</code> y <code>sitio</code> (pasan al servidor) y <code>grupo_inventario</code>/<code>proyecto</code> (van a la nota). Ejemplo:</div>
        <pre class="small bg-body-tertiary border rounded p-2 mb-2">srv-app01:
  ansible_host: 10.0.10.21
  entorno: Desarrollo
  sitio: DC-Principal
srv-db01 ansible_host=10.0.20.15 entorno=Produccion</pre>
        <div class="row g-2">
          <div class="col-sm-7"><label class="form-label small fw-semibold mb-1">Escanear con</label><?= $credSelect('credencial_id') ?></div>
          <div class="col-sm-5"><label class="form-label small fw-semibold mb-1">Sitio <span class="fw-normal text-body-secondary">(si el host no trae <code>sitio</code>)</span></label><input name="sitio" list="sitiosEq" maxlength="40" class="form-control form-control-sm" placeholder="DC-Principal…"></div>
        </div>
      </div>
      <div class="text-end px-3 pb-3"><button class="btn btn-sm btn-primary"><i class="bi bi-upload me-1"></i>Importar</button></div>
    </form>
  </div>
</div>
<?php endif ?>

<form method="post" action="/equipos/accion" id="fEquipos"><?= csrf_field() ?>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-pc-display me-2"></i>Equipos por IP (<?= count($equipos) ?>)
      <?php if ($equipos): ?><span class="badge text-bg-success ms-1"><?= $nOk ?> recolectados</span><?php if ($nFalla): ?> <span class="badge text-bg-danger"><?= $nFalla ?> sin acceso</span><?php endif ?><?php endif ?></span>
    <?php if (puede('operador') && $equipos): ?>
      <span class="ms-auto small text-body-secondary" id="eqCuenta"></span>
      <button name="accion" value="escanear" class="btn btn-sm btn-primary eqReq" disabled <?= $ansible || !$creds ? 'disabled data-bloq="1"' : '' ?>><i class="bi bi-arrow-repeat me-1"></i>Escanear marcados</button>
      <div class="input-group input-group-sm w-auto" style="max-width:24rem"><?= $credSelect('credencial_id') ?><button name="accion" value="credencial" class="btn btn-outline-secondary eqReq" disabled title="Cambiar con qué credencial se escanean los marcados"><i class="bi bi-key"></i> Cambiar</button></div>
      <button type="button" class="btn btn-sm btn-outline-danger eqReq" disabled data-bs-toggle="modal" data-bs-target="#mQuitar"><i class="bi bi-trash me-1"></i>Quitar</button>
    <?php endif ?>
  </div>
  <?php if ($equipos): ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50">
    <thead class="table-light"><tr><?php if (puede('operador')): ?><th class="no-orden"><input type="checkbox" class="form-check-input" id="eqTodos"></th><?php endif ?>
      <th>Equipo</th><th>IP</th><th>Credencial</th><th>Último resultado</th><th>SO</th><th>Fabricante / modelo</th><th>Serie</th><th>Sitio</th><th>Entorno</th><th>Nota</th><th>Alta</th></tr></thead>
    <tbody>
    <?php foreach ($equipos as $q): [$rt, $rc] = $res[$q['ultimo_resultado']] ?? ['Sin escanear', 'light border']; ?>
      <tr>
        <?php if (puede('operador')): ?><td><input type="checkbox" class="form-check-input eqSel" name="equipos[]" value="<?= (int) $q['id'] ?>" data-nombre="<?= e($q['nombre'] ?: $q['ip']) ?>"></td><?php endif ?>
        <td><?php if ($q['servidor_id']): ?><a href="/servidores/ver?id=<?= (int) $q['servidor_id'] ?>" class="fw-bold"><?= e($q['hostname'] ?: $q['nombre'] ?: $q['ip']) ?></a>
            <?= $q['nombre'] && $q['hostname'] && strcasecmp(explode('.', $q['hostname'])[0], $q['nombre']) ? ' <small class="text-body-secondary" title="Nombre con el que se dio de alta">(' . e($q['nombre']) . ')</small>' : '' ?>
          <?php else: ?><b><?= e($q['nombre'] ?: '—') ?></b><?php endif ?></td>
        <td><code><?= e($q['ip']) ?></code></td>
        <td><?= $q['cred'] ? e($q['cred']) . ' <small class="text-body-secondary">(' . e($q['cred_usuario']) . ')</small>' : '<span class="text-body-secondary">Todas por prioridad</span>' ?></td>
        <td data-order="<?= e($q['ultimo_resultado'] ?? 'zz') ?>"><span class="badge text-bg-<?= $rc ?>" title="<?= e($q['ultimo_detalle']) ?>"><?= $rt ?></span>
          <?php if ($q['ultimo_intento']): ?><small class="text-body-secondary ms-1"><?= fecha($q['ultimo_intento'], true) ?></small><?php endif ?>
          <?php if ($q['ultimo_resultado'] && $q['ultimo_resultado'] !== 'ok'): ?><div class="text-wrap text-body-secondary" style="max-width:22rem;font-size:.75rem"><?= e(mb_substr((string) $q['ultimo_detalle'], 0, 160)) ?></div><?php endif ?></td>
        <td><?= e($q['so']) ?></td>
        <td><?= e(trim($q['fabricante'] . ' ' . $q['modelo'])) ?></td>
        <td><?= e($q['serie']) ?></td>
        <td><?= e($q['sitio']) ?></td>
        <td><?= e($q['entorno']) ?></td>
        <td class="text-wrap" style="min-width:160px"><?= e($q['nota']) ?></td>
        <td data-order="<?= e($q['creado_en']) ?>"><?= e($q['creado_por']) ?> <small class="text-body-secondary"><?= fecha($q['creado_en'], true) ?> · <?= e($q['origen']) ?></small></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php else: ?>
  <div class="p-4 text-body-secondary"><i class="bi bi-info-circle me-1"></i>Aquí van los servidores que <b>no salen de VMware</b>: físicos (HANA, Oracle Rack…) u otras plataformas. Pega sus IPs o importa el inventario de Ansible, elige con qué credencial entrar y escanéalos.</div>
  <?php endif ?>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-shield-check me-1"></i>El escaneo es el mismo de las VMs: <b>solo lectura</b>, por SSH y con la credencial elegida. Con más de 3 equipos primero prueba en 3 (canario): si los 3 rechazan la credencial, no se usa en los demás, para no bloquear la cuenta por faillock.
    Los recolectados aparecen en <a href="/servidores">Servidores</a> y también entran en cada recolección completa.</p>
</div>

<?php if (puede('operador') && $equipos): ?>
<div class="modal fade" id="mQuitar" tabindex="-1" aria-labelledby="mQuitarT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="mQuitarT"><i class="bi bi-trash text-danger me-2"></i>Quitar <span class="eqN">0</span> equipo(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
  <div class="modal-body small">
    <div id="eqLista" class="border rounded p-2 mb-3 d-flex flex-wrap gap-1" style="max-height:8rem;overflow:auto"></div>
    <ul class="mb-0"><li>Salen de esta lista y <b>ya no se vuelven a escanear</b>.</li><li>Si ya estaban en el inventario, <b>ahí siguen</b> con sus últimos datos (bórralos de Servidores si ya no existen).</li></ul>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button name="accion" value="quitar" class="btn btn-danger"><i class="bi bi-trash me-1"></i>Quitar <span class="eqN">0</span></button></div>
</div></div></div>
<?php endif ?>
</form>

<?php ob_start() ?>
<script>
const eqMarcados = () => [...document.querySelectorAll('.eqSel:checked')];
const eqCuenta = () => {
  const n = eqMarcados().length, s = document.getElementById('eqCuenta');
  if (s) s.textContent = n ? n + ' marcados' : 'Marca equipos para escanear, cambiar credencial o quitar';
  document.querySelectorAll('.eqReq').forEach(b => b.toggleAttribute('disabled', !n || b.dataset.bloq === '1'));
};
document.addEventListener('change', e => { if (e.target.id === 'eqTodos') document.querySelectorAll('.eqSel').forEach(c => c.checked = e.target.checked); eqCuenta(); });
eqCuenta();
const eqEsc = t => String(t).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
document.getElementById('mQuitar')?.addEventListener('show.bs.modal', e => {
  const sel = eqMarcados(); if (!sel.length) { e.preventDefault(); return; }
  document.querySelectorAll('.eqN').forEach(x => x.textContent = sel.length);
  document.getElementById('eqLista').innerHTML = sel.map(c => `<span class="badge text-bg-light border fw-normal">${eqEsc(c.dataset.nombre)}</span>`).join('');
});
document.getElementById('fEquipos')?.addEventListener('submit', e => {
  if (!eqMarcados().length) { e.preventDefault(); return; }
  const b = e.submitter; if (b) { setTimeout(() => b.disabled = true); b.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>'); }
});
</script>
<?php $scripts = ob_get_clean() ?>
