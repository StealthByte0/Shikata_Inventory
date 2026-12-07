<?php $tab = 'resultados'; require __DIR__ . '/_tabs.php'; $hoy = date('Y-m-d'); $puede = puede('operador'); ?>
<div class="d-flex align-items-center mb-2"><a href="/csd" class="small">← Resultados</a></div>
<?php if ($puede): ?>
<div class="atl-card mb-3" id="nueva">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-plus-circle me-2"></i>Nueva exclusión</span>
    <span class="small text-body-secondary">el control deja de contar en el % (por servidor o para toda la flota)</span>
    <?php if (puede('admin') && $origen): ?>
    <button type="button" class="btn btn-sm btn-outline-primary ms-auto" data-bs-toggle="modal" data-bs-target="#mImp"><i class="bi bi-box-arrow-in-down me-1"></i>Importar de la app anterior</button><?php endif ?></div>
  <form method="post" action="/csd/exclusiones/guardar" class="p-3"><?= csrf_field() ?>
    <div class="row g-2">
      <div class="col-md-3"><label class="form-label small mb-1" for="xC">Control *</label><input class="form-control form-control-sm font-monospace" id="xC" name="control" value="<?= e($pre['control']) ?>" placeholder="IZ.C.1.1.2.4.2" required></div>
      <div class="col-md-3"><label class="form-label small mb-1" for="xS">Servidor</label>
        <select class="form-select form-select-sm" id="xS" name="servidor_id"><option value="">Toda la flota</option>
          <?php foreach ($servidores as $s): ?><option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === $pre['servidor_id'] ? 'selected' : '' ?>><?= e($s['hostname']) ?> · <?= e($s['ip_acceso']) ?></option><?php endforeach ?></select></div>
      <div class="col-md-2"><label class="form-label small mb-1" for="xW">WO / excepción</label><input class="form-control form-control-sm font-monospace" id="xW" name="wo"></div>
      <div class="col-md-2"><label class="form-label small mb-1" for="xA">Aprobado por</label><input class="form-control form-control-sm" id="xA" name="aprobado_por"></div>
      <div class="col-md-2"><label class="form-label small mb-1" for="xV">Vigente hasta</label><input type="date" class="form-control form-control-sm" id="xV" name="vigencia" title="Último día en que cuenta la exclusión. Vacío = sin vencimiento"><div class="form-text">vacío = sin vencimiento</div></div>
      <div class="col-12"><label class="form-label small mb-1" for="xM">Motivo *</label><textarea class="form-control form-control-sm" id="xM" name="motivo" rows="2" required placeholder="Ej. /var no se puede montar nosuid por el aplicativo X; excepción aprobada por Seguridad"></textarea></div>
      <div class="col-12 text-end"><button class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Guardar exclusión</button></div>
    </div>
  </form>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-slash-circle me-2"></i>Exclusiones registradas (<?= count($lista) ?>)</span>
    <div class="ms-auto d-flex flex-wrap gap-1 small" id="chipsX">
      <?php foreach (['' => 'Todas', 'flota' => 'Toda la flota', 'srv' => 'Por servidor', 'vencida' => 'Vencidas'] as $k => $t): ?><button type="button" class="btn btn-sm py-0 <?= $k === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" data-x="<?= $k ?>"><?= $t ?></button><?php endforeach ?></div></div>
  <table class="table table-sm table-hover small align-middle mb-0 atl-dt" data-pagina="50" id="tX">
    <thead class="table-light"><tr><th>Control</th><th>Alcance</th><th>Motivo</th><th>WO</th><th>Aprobó</th><th>Vigencia</th><th>Origen</th><?= $puede ? '<th class="no-orden"></th>' : '' ?></tr></thead><tbody>
    <?php foreach ($lista as $x): $venc = $x['vigencia'] && $x['vigencia'] < $hoy; ?>
      <tr data-x="<?= $venc ? 'vencida' : ($x['servidor_id'] ? 'srv' : 'flota') ?>">
        <td class="text-nowrap"><code><?= e($x['control']) ?></code></td>
        <td><?= $x['servidor_id'] ? '<a href="/csd/servidor?id=' . (int) $x['servidor_id'] . '">' . e($x['srv']) . '</a>' : '<span class="badge text-bg-primary">toda la flota</span>' ?></td>
        <td style="min-width:280px"><?= e($x['motivo']) ?></td><td class="font-monospace"><?= e($x['wo']) ?></td><td><?= e($x['aprobado_por']) ?></td>
        <td class="text-nowrap" data-order="<?= e($x['vigencia'] ?? '9999') ?>"><?= $x['vigencia'] ? fecha($x['vigencia']) : 'sin vencimiento' ?> <?= $venc ? '<span class="badge text-bg-danger">vencida</span>' : '' ?></td>
        <td class="text-body-secondary"><?= e($x['origen']) ?></td>
        <?php if ($puede): ?><td><button type="button" class="btn btn-sm btn-outline-danger py-0 xQuitar" data-id="<?= (int) $x['id'] ?>" data-control="<?= e($x['control']) ?>" data-alcance="<?= e($x['srv'] ?: 'toda la flota') ?>">Quitar</button></td><?php endif ?></tr>
    <?php endforeach ?>
  </tbody></table>
  <?php if (!$lista): ?><div class="p-3 small text-body-secondary">Sin exclusiones.</div><?php endif ?>
</div>

<?php if ($puede): ?>
<div class="modal fade" id="mQuitar" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/csd/exclusiones/borrar" id="fQuitar"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-trash text-danger me-2"></i>Quitar exclusión</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">¿Quitar la exclusión de <code id="qC"></code> (<span id="qA"></span>)? El control vuelve a contar en el % y se recalculan los porcentajes.</div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger">Quitar</button></div>
</form></div></div></div>
<?php endif ?>
<?php if (puede('admin') && $origen): ?>
<div class="modal fade" id="mImp" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/csd/exclusiones/importar"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-box-arrow-in-down text-primary me-2"></i>Importar de la app anterior</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">Copia las exclusiones del CSD de la app de inventario anterior, con motivo, WO, aprobó y vigencia. El servidor se busca por hostname y, si no, por IP (solo si es única). Las que ya existen no se duplican y se recalculan los porcentajes.</div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Importar</button></div>
</form></div></div></div>
<?php endif ?>
<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id);
  const t = el('tX'); const dt = t && window.jQuery && jQuery.fn.dataTable.isDataTable(t) ? jQuery(t).DataTable() : null; let f = '';
  if (dt) DataTable.ext.search.push((s, d, i) => s.nTable.id !== 'tX' || f === '' || dt.row(i).node().dataset.x === f);
  document.querySelectorAll('#chipsX [data-x]').forEach(b => b.addEventListener('click', () => { f = b.dataset.x;
    document.querySelectorAll('#chipsX [data-x]').forEach(x => x.className = 'btn btn-sm py-0 ' + (x === b ? 'btn-primary' : 'btn-outline-secondary')); dt?.draw(); }));
  if (el('mQuitar')) { const m = new bootstrap.Modal(el('mQuitar'));
    document.addEventListener('click', e => { const b = e.target.closest('.xQuitar'); if (!b) return;
      el('fQuitar').action = '/csd/exclusiones/borrar?id=' + Number(b.dataset.id); el('qC').textContent = b.dataset.control; el('qA').textContent = b.dataset.alcance; m.show(); }); }
  if (location.hash === '#nueva' && el('xM')) el('xM').focus();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
