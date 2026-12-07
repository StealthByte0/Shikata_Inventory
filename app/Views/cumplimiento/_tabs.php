<?php
/* Pestañas del módulo + estándar en uso. Antes del require: $tab = 'resultados' | 'cobertura' | 'playbook' | 'estandares' | 'catalogo' */
$estT = $est ?? \App\Services\Estandar::actual(\App\Core\Cuenta::id());
$listaT = $estandares ?? \App\Services\Estandar::lista(\App\Core\Cuenta::id());
$esPb = $estT['motor'] === 'playbook';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <form method="post" action="/csd/estandar/escoger" class="d-flex align-items-center gap-2" id="fEst"><?= csrf_field() ?>
    <input type="hidden" name="volver" value="<?= e(strtok($_SERVER['REQUEST_URI'] ?? '/csd', '?') === '/csd/servidor' ? '/csd' : strtok($_SERVER['REQUEST_URI'] ?? '/csd', '?')) ?>">
    <label class="small text-body-secondary text-nowrap" for="selEst"><i class="bi bi-patch-check me-1"></i>Estándar</label>
    <select class="form-select form-select-sm fw-semibold" name="id" id="selEst" style="min-width:260px" onchange="this.form.submit()">
      <optgroup label="CSD de la cuenta (importados en zip)">
        <?php foreach ($listaT as $x) if ($x['motor'] === 'playbook'): ?><option value="<?= (int) $x['id'] ?>" <?= (int) $x['id'] === (int) $estT['id'] ? 'selected' : '' ?>><?= e($x['nombre']) ?></option><?php endif ?>
      </optgroup>
      <optgroup label="Incluidos (OpenSCAP)">
        <?php foreach ($listaT as $x) if ($x['motor'] === 'openscap'): ?><option value="<?= (int) $x['id'] ?>" <?= (int) $x['id'] === (int) $estT['id'] ? 'selected' : '' ?>><?= e($x['nombre']) ?></option><?php endif ?>
      </optgroup>
    </select>
    <span class="badge <?= $esPb ? 'text-bg-primary' : 'text-bg-info' ?>"><?= $esPb ? 'playbook propio' : 'OpenSCAP' ?></span>
  </form>
  <ul class="nav nav-pills gap-1 ms-lg-3">
    <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'resultados' ? 'active' : '' ?>" href="/csd"><i class="bi bi-shield-check me-1"></i>Resultados y medición</a></li>
    <?php if ($esPb): ?>
    <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'cobertura' ? 'active' : '' ?>" href="/csd/cobertura"><i class="bi bi-diagram-3 me-1"></i>Cobertura y umbrales</a></li>
    <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'playbook' ? 'active' : '' ?>" href="/csd/playbook"><i class="bi bi-file-earmark-code me-1"></i>Playbook</a></li>
    <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'catalogo' ? 'active' : '' ?>" href="/csd/catalogo"><i class="bi bi-journal-check me-1"></i>Catálogo (Excel)</a></li>
    <?php endif ?>
    <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'estandares' ? 'active' : '' ?>" href="/csd/estandares"><i class="bi bi-collection me-1"></i>Estándares</a></li>
  </ul>
</div>
