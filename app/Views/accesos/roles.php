<?php
use App\Services\Accesos;
$tab = 'roles'; require __DIR__ . '/_tabs.php';
$admin = puede('admin');
?>
<?php if ($sinDefinir): ?>
<div class="alert alert-warning small"><i class="bi bi-question-circle me-1"></i>Cuentas con sudo hacia root y sin rol definido: <?= implode(' ', array_map(fn($u) => '<code>' . e($u) . '</code>', $sinDefinir)) ?>.
  <?= $admin ? 'Defínelas abajo para que dejen de salir como «Revisar».' : 'Pide a un administrador que las defina.' ?></div>
<?php endif ?>
<div class="atl-card">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-person-gear me-2"></i>Qué acceso a root debería tener cada cuenta</span>
    <?php if ($admin): ?><button type="button" class="btn btn-sm btn-primary ms-auto" data-rol='{}'><i class="bi bi-plus-lg me-1"></i>Agregar</button><?php endif ?></div>
  <div class="px-3 py-2 small text-body-secondary border-bottom">Se compara contra lo que la cuenta tiene en cada servidor para calcular la severidad. Primero se busca el nombre exacto; si no está, los patrones en orden.
    Las cuentas sin regla con UID ≤ <?= (int) $uidMax ?> y sin shell se toman como cuentas de sistema. Al guardar se reclasifican los últimos escaneos sin entrar a los servidores.</div>
  <table class="table table-sm table-hover mb-0 small align-middle">
    <thead class="table-light"><tr><th>Cuenta o patrón</th><th>Rol</th><th>Nivel esperado</th><th>Plantilla</th><th>Actualizado</th><?php if ($admin): ?><th></th><?php endif ?></tr></thead>
    <tbody><?php foreach ($roles as $r): ?>
      <tr><td><?= $r['tipo'] === 'patron' ? '<span class="badge text-bg-light border me-1">patrón</span><code>' . e($r['clave']) . '</code>' : '<b>' . e($r['clave']) . '</b>' ?></td>
        <td><?= e((string) $r['rol']) ?></td>
        <td><span class="badge text-bg-<?= ['TOTAL' => 'danger', 'PARCIAL' => 'info', 'NINGUNO' => 'success', 'REVISAR' => 'primary'][$r['nivel']] ?? 'secondary' ?>"><?= e(Accesos::NIVELES_ESPERADOS[$r['nivel']] ?? $r['nivel']) ?></span></td>
        <td><?= e((string) $r['plantilla']) ?></td><td class="text-body-secondary"><?= e((string) $r['actualizado_por']) ?> · <?= fecha($r['actualizado_en'], true) ?></td>
        <?php if ($admin): ?><td class="text-end text-nowrap"><button type="button" class="btn btn-sm btn-link p-0 me-2" data-rol='<?= e(json_encode(['id' => $r['id'], 'tipo' => $r['tipo'], 'clave' => $r['clave'], 'rol' => $r['rol'], 'nivel' => $r['nivel'], 'plantilla' => $r['plantilla']])) ?>' title="Editar"><i class="bi bi-pencil"></i></button>
          <button type="button" class="btn btn-sm btn-link p-0 text-danger" data-borrar="<?= (int) $r['id'] ?>" data-nombre="<?= e($r['clave']) ?>" title="Quitar"><i class="bi bi-trash"></i></button></td><?php endif ?></tr>
    <?php endforeach ?></tbody>
  </table>
</div>
<?php if ($admin): ?>
<div class="modal fade" id="mRol" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/accesos/roles/guardar"><?= csrf_field() ?><input type="hidden" name="id" id="rId">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-person-gear me-2"></i>Rol esperado</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="row g-2">
      <div class="col-4"><label class="form-label" for="rTipo">Tipo</label><select class="form-select" name="tipo" id="rTipo"><option value="cuenta">Cuenta</option><option value="patron">Patrón (regex)</option></select></div>
      <div class="col-8"><label class="form-label" for="rClave">Cuenta o patrón</label><input class="form-control" name="clave" id="rClave" required list="dlSin">
        <datalist id="dlSin"><?php foreach ($sinDefinir as $u): ?><option value="<?= e($u) ?>"><?php endforeach ?></datalist></div>
      <div class="col-12"><label class="form-label" for="rRol">Rol</label><input class="form-control" name="rol" id="rRol" placeholder="p. ej. Monitoreo, SA, cuenta de servicio de la aplicación…"></div>
      <div class="col-6"><label class="form-label" for="rNivel">Nivel esperado</label><select class="form-select" name="nivel" id="rNivel"><?php foreach (Accesos::NIVELES_ESPERADOS as $k => $t): ?><option value="<?= $k ?>"><?= e($t) ?></option><?php endforeach ?></select></div>
      <div class="col-6"><label class="form-label" for="rPl">Plantilla</label><input class="form-control" name="plantilla" id="rPl" placeholder="p. ej. 402_ZABBIX_LCL"></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Guardar</button></div>
</form></div></div></div>
<div class="modal fade" id="mBorrar" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/accesos/roles/borrar"><?= csrf_field() ?><input type="hidden" name="id" id="bId">
  <div class="modal-header"><h5 class="modal-title">Quitar rol</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">¿Quitar <b id="bNom"></b>? Sus cuentas pasarán a «Sin definir» (o al patrón que coincida) en los últimos escaneos.</div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger">Quitar</button></div>
</form></div></div></div>
<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), mR = new bootstrap.Modal(el('mRol')), mB = new bootstrap.Modal(el('mBorrar'));
  document.querySelectorAll('[data-rol]').forEach(b => b.addEventListener('click', () => { const r = JSON.parse(b.dataset.rol || '{}');
    el('rId').value = r.id || ''; el('rTipo').value = r.tipo || 'cuenta'; el('rClave').value = r.clave || ''; el('rRol').value = r.rol || ''; el('rNivel').value = r.nivel || 'REVISAR'; el('rPl').value = r.plantilla || ''; mR.show(); }));
  document.querySelectorAll('[data-borrar]').forEach(b => b.addEventListener('click', () => { el('bId').value = b.dataset.borrar; el('bNom').textContent = b.dataset.nombre; mB.show(); }));
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
<?php endif ?>
