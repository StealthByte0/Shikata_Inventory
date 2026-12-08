<?php use App\Services\GruposApp; /* Modal crear / editar grupo. $g = grupo a editar o null para uno nuevo */ ?>
<?php if (puede('operador')): ?>
<div class="modal fade" id="mGrupo" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/grupos/guardar"><?= csrf_field() ?><?php if ($g): ?><input type="hidden" name="id" value="<?= (int) $g['id'] ?>"><?php endif ?>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-grid-1x2 me-2"></i><?= $g ? 'Editar grupo' : 'Nuevo grupo de aplicación' ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <label class="form-label small mb-1">Nombre del aplicativo</label>
    <input class="form-control form-control-sm mb-2" name="nombre" required maxlength="120" value="<?= e($g['nombre'] ?? '') ?>" placeholder="Ej. Portal de clientes">
    <label class="form-label small mb-1">Descripción</label>
    <textarea class="form-control form-control-sm mb-2" name="descripcion" rows="2" maxlength="1000" placeholder="Qué hace, ligas, notas…"><?= e($g['descripcion'] ?? '') ?></textarea>
    <div class="row g-2">
      <div class="col-7"><label class="form-label small mb-1">Responsable</label>
        <input class="form-control form-control-sm" name="responsable" maxlength="200" value="<?= e($g['responsable'] ?? '') ?>" placeholder="Dueño o equipo"></div>
      <div class="col-5"><label class="form-label small mb-1">Criticidad</label>
        <select class="form-select form-select-sm" name="criticidad"><option value="">—</option>
          <?php foreach (GruposApp::CRITICIDAD as $k => $_): ?><option value="<?= $k ?>" <?= ($g['criticidad'] ?? '') === $k ? 'selected' : '' ?>><?= ucfirst($k) ?></option><?php endforeach ?></select></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button><button class="btn btn-primary btn-sm">Guardar</button></div>
</form></div></div></div>
<?php endif ?>
