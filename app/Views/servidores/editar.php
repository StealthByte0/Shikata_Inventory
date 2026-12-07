<?php use App\Controllers\InventarioController as IC; $propios = ['entorno', 'sitio', 'aplicativo', 'responsable', 'estado', 'notas']; ?>
<form method="post" action="/servidores/guardar" class="atl-card p-4" style="max-width:960px">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= $s['id'] ?>">
  <p class="small text-body-secondary"><i class="bi bi-info-circle me-1"></i>UUID <code><?= e($s['uuid']) ?></code> (no editable: es la llave). Si cambias un dato que viene del SO, queda <b>fijado</b> <i class="bi bi-pin-angle-fill text-primary"></i> y la recolección ya no lo cambia; desmárcalo para que vuelva a ser automático.</p>
  <div class="row g-3">
  <?php foreach (IC::EDITABLES as $k => $t): $fij = in_array($k, $manual, true); ?>
    <div class="<?= $k === 'notas' ? 'col-12' : 'col-md-4' ?>">
      <label class="form-label small mb-1"><?= e($t) ?><?= in_array($k, $propios, true) ? '' : ' <span class="text-body-secondary">(del SO)</span>' ?></label>
      <?php if ($k === 'notas'): ?><textarea class="form-control" name="notas" rows="4"><?= e($s['notas']) ?></textarea>
      <?php elseif ($k === 'estado'): ?><select class="form-select" name="estado"><?php foreach (['activo', 'en construcción', 'en baja', 'baja'] as $o): ?><option <?= $s['estado'] === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach ?></select>
      <?php elseif ($k === 'sitio'): ?><input class="form-control" name="sitio" list="sitiosAtl" value="<?= e($s['sitio']) ?>" <?= $s['vm_id'] ? 'placeholder="' . e($s['datacenter']) . ' (de VMware)"' : 'placeholder="DC-Principal, Sitio-Norte, GCP…"' ?>><datalist id="sitiosAtl"><?php foreach (App\Controllers\EquiposController::sitios(App\Core\Cuenta::id()) as $x): ?><option value="<?= e($x) ?>"><?php endforeach ?></datalist>
        <?php if ($s['vm_id']): ?><div class="form-text">En VMs manda el datacenter de VMware; esto solo aplica a servidores que no vienen de VMware.</div><?php endif ?>
      <?php elseif ($k === 'entorno'): ?><input class="form-control" name="entorno" list="entornos" value="<?= e($s['entorno']) ?>"><datalist id="entornos"><option>Producción</option><option>Desarrollo</option><option>QA</option><option>Performance</option><option>DRP</option><option>Sandbox</option></datalist>
      <?php else: ?><input class="form-control <?= $fij ? 'border-primary' : '' ?>" name="<?= $k ?>" value="<?= e($s[$k]) ?>">
      <?php endif ?>
      <?php if ($fij): ?><div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="liberar[]" value="<?= $k ?>" id="l<?= $k ?>"><label class="form-check-label" for="l<?= $k ?>"><i class="bi bi-pin-angle-fill text-primary"></i> Fijado · volver a automático</label></div><?php endif ?>
    </div>
  <?php endforeach ?>
  </div>
  <div class="mt-4"><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Guardar</button> <a class="btn btn-link" href="/servidores/ver?id=<?= $s['id'] ?>">Cancelar</a></div>
</form>
