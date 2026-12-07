<?php /* Modal para lanzar el healthcheck. Antes: $modoDef = todo | general | cluster ; $creds. Lo abre JS con salLanzar([{id,nombre,prod}]) */
use App\Services\Salud; ?>
<div class="modal fade" id="mSal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/salud/lanzar" id="fSal"><?= csrf_field() ?><div id="salHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-heart-pulse text-primary me-2"></i>Healthcheck de <span id="salN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="salLista" style="max-height:120px;overflow:auto"></div>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label fw-semibold" for="salModo"><i class="bi bi-list-check me-1"></i>Qué revisar</label>
        <select class="form-select" name="modo" id="salModo">
          <?php foreach (Salud::MODOS as $k => $t): ?><option value="<?= $k ?>" <?= $k === $modoDef ? 'selected' : '' ?>><?= e($t) ?><?= $k === 'todo' ? ' (servidor + cluster si tiene)' : ($k === 'cluster' ? ' (solo el cluster)' : '') ?></option><?php endforeach ?>
        </select></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="salCred"><i class="bi bi-person-badge me-1"></i>Usuario para entrar</label>
        <select class="form-select" name="credencial_id" id="salCred">
          <option value="">La que ya entró a cada servidor (automático)</option>
          <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?><?= $c['become'] === 'ninguno' ? ' (sin sudo)' : '' ?></option><?php endforeach ?>
        </select></div>
    </div>
    <div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" name="sudo" value="1" id="salSudo" checked>
      <label class="form-check-label" for="salSudo">Usar sudo donde la credencial lo permita</label>
      <div class="form-text mt-0">Con sudo se ve el estado del cluster (crm_mon, recursos, fencing) y los mensajes del kernel (OOM, errores de disco). Si sudo falla en un servidor, se repite sin sudo y lo que no se pudo leer sale como «sin permiso».</div></div>
    <div class="alert alert-info small mt-3 mb-0"><b>Solo lectura.</b> El script viaja dentro del comando: <b>no se copia ni se deja nada</b> en el servidor y no cambia nada. Tarda unos 5–20 s por servidor.</div>
    <div id="salProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="salProdN"></span> de producción.</b> Es de solo lectura, pero entra al servidor.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="salProdOk"><label class="form-check-label" for="salProdOk">Tengo autorización para entrar a estos servidores de producción</label></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="salGo"><i class="bi bi-heart-pulse me-1"></i>Revisar</button></div>
</form></div></div></div>
<?php ob_start() ?>
<script>
window.salLanzar = (() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  let lista = [], mod;
  el('fSal').addEventListener('submit', e => {
    if (!el('salProd').classList.contains('d-none') && !el('salProdOk').checked) { e.preventDefault(); el('salProdOk').focus(); return; }
    el('salHid').innerHTML = lista.map(x => `<input type="hidden" name="servidores[]" value="${Number(x.id)}">`).join('');
    el('salGo').disabled = true; el('salGo').insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>');
  });
  return (l, modo) => {
    lista = l; mod ??= new bootstrap.Modal(el('mSal'));
    if (modo) el('salModo').value = modo;
    const prod = l.filter(x => String(x.prod) === '1');
    el('salN').textContent = l.length;
    el('salLista').innerHTML = l.map(x => `<span class="badge ${String(x.prod) === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)}</span>`).join('');
    el('salProd').classList.toggle('d-none', !prod.length); el('salProdN').textContent = prod.length + ' servidor(es)'; el('salProdOk').checked = false; mod.show();
  };
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
