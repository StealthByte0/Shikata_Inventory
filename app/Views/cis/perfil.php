<?php
use App\Services\CisAplicar;
$tab = 'perfiles'; require __DIR__ . '/_tabs.php';
$base = $p['base']; $ex = array_flip($p['excluidas']);
$reglas = array_filter($cat, fn($r) => $r[$base]);
$sev = ['high' => ['alta', 'danger'], 'medium' => ['media', 'warning'], 'low' => ['baja', 'secondary']];
$num = fn($r) => (string) (end($r['cis'])[0] ?? '');
$secciones = [];
foreach ($reglas as $r) { $s = explode('.', $num($r))[0] ?: '—'; $secciones[$s][] = $r; }
uksort($secciones, fn($a, $b) => [(int) $a, $a] <=> [(int) $b, $b]);
?>
<form method="post" action="/cis/perfil/guardar" id="fPerfil"><?= csrf_field() ?>
<input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="excluidas" id="hEx">
<div class="atl-card mb-3"><div class="card-body">
  <div class="row g-3 align-items-end">
    <div class="col-lg-4"><label class="form-label fw-semibold" for="pNom">Nombre del perfil</label>
      <input class="form-control" name="nombre" id="pNom" value="<?= e($p['id'] ? $p['nombre'] : '') ?>" placeholder="<?= $p['id'] ? '' : 'p. ej. CIS N1 servidores SAP' ?>" required maxlength="120"></div>
    <div class="col-lg-3"><label class="form-label fw-semibold">Base</label>
      <?php if ($p['id']): ?><input type="hidden" name="base" value="<?= e($base) ?>"><div class="form-control-plaintext"><?= e(CisAplicar::BASES[$base]['nombre']) ?></div>
      <?php else: ?><select class="form-select" name="base" onchange="location='/cis/perfil?base=' + this.value"><?php foreach (CisAplicar::BASES as $k => $b): ?><option value="<?= $k ?>" <?= $k === $base ? 'selected' : '' ?>><?= e($b['nombre']) ?></option><?php endforeach ?></select><?php endif ?></div>
    <div class="col-lg-5"><label class="form-label fw-semibold" for="pNot">Notas</label><input class="form-control" name="notas" id="pNot" value="<?= e((string) $p['notas']) ?>" maxlength="2000" placeholder="Para qué servidores es, quién lo aprobó…"></div>
  </div>
  <?php if (!$p['id'] && $p['clave']): ?><div class="alert alert-info small mt-3 mb-0"><i class="bi bi-info-circle me-1"></i>Es un perfil incluido: al guardar se crea <b>una copia</b> con el nombre que le pongas.</div><?php endif ?>
</div></div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2 position-sticky top-0" style="z-index:5">
    <span class="fs-6">Aplica <b id="cAplica">0</b> de <b><?= count($reglas) ?></b> reglas</span>
    <div class="btn-group btn-group-sm" id="chips">
      <button type="button" class="btn btn-primary" data-f="">Todas</button>
      <button type="button" class="btn btn-outline-secondary" data-f="alto">Riesgo alto</button>
      <button type="button" class="btn btn-outline-secondary" data-f="medio">Riesgo medio</button>
      <button type="button" class="btn btn-outline-secondary" data-f="excl">Excluidas</button>
      <button type="button" class="btn btn-outline-secondary" data-f="sinfix">Sin remediación</button>
    </div>
    <input type="search" class="form-control form-control-sm" id="buscar" placeholder="Buscar regla, número CIS…" style="max-width:240px">
    <div class="ms-auto d-flex gap-1">
      <button type="button" class="btn btn-sm btn-outline-secondary" id="bDef" title="Todas menos las de riesgo alto"><i class="bi bi-arrow-counterclockwise me-1"></i>Recomendado</button>
      <a class="btn btn-sm btn-outline-secondary <?= $p['clave'] ? '' : 'disabled' ?>" href="/cis/tailoring?c=<?= e($p['clave']) ?>&v=<?= (int) max($vers) ?>" title="Tailoring XCCDF que se usa con oscap"><i class="bi bi-filetype-xml"></i></a>
      <button class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Guardar</button>
    </div>
  </div>
  <table class="table table-sm align-middle mb-0 small" id="tReglas">
    <thead class="table-light"><tr><th style="width:70px">Aplicar</th><th style="width:80px">CIS</th><th>Regla</th><th>Severidad</th><th>Riesgo</th><th>RHEL</th></tr></thead>
    <?php foreach ($secciones as $sec => $rs): ?>
    <tbody data-sec="<?= e($sec) ?>">
      <tr class="table-secondary sec"><td colspan="6"><b>Sección <?= e($sec) ?></b> <span class="text-body-secondary">(<?= count($rs) ?> reglas)</span>
        <button type="button" class="btn btn-link btn-sm py-0" data-todas="1">marcar todas</button>·<button type="button" class="btn btn-link btn-sm py-0" data-todas="0">ninguna</button></td></tr>
      <?php foreach ($rs as $r): $rg = $r['riesgo']; ?>
      <tr data-id="<?= e($r['id']) ?>" data-riesgo="<?= e($rg[0] ?? '') ?>" data-fix="<?= $r['fix'] ? 1 : 0 ?>" data-txt="<?= e(mb_strtolower($r['id'] . ' ' . $r['titulo'] . ' ' . implode(' ', array_merge(...array_values($r['cis']))))) ?>">
        <td><div class="form-check form-switch m-0"><input class="form-check-input regla" type="checkbox" <?= isset($ex[$r['id']]) ? '' : 'checked' ?> aria-label="Aplicar <?= e($r['titulo']) ?>"></div></td>
        <td><code><?= e($num($r)) ?></code></td>
        <td><details><summary><?= e($r['titulo']) ?>
            <?= $r['fix'] ? '' : ' <span class="badge text-bg-secondary fw-normal" title="OpenSCAP la revisa pero no la corrige: se arregla a mano">sin remediación</span>' ?>
            <?= $r['reinicio'] ? ' <span class="badge text-bg-light border fw-normal" title="El cambio toma efecto al reiniciar">reinicio</span>' : '' ?></summary>
            <div class="text-body-secondary mt-1"><code class="small"><?= e($r['id']) ?></code></div>
            <div class="mt-1"><?= e($r['desc']) ?></div>
            <?php if ($r['bash']): ?><div class="mt-1 fw-semibold">Lo que ejecuta la remediación (bash del SSG, recortado):</div><pre class="small bg-body-tertiary p-2 rounded mb-1" style="max-height:220px;overflow:auto;white-space:pre-wrap"><?= e($r['bash']) ?></pre><?php endif ?>
          </details></td>
        <td><?php if (isset($sev[$r['sev']])): ?><span class="badge text-bg-<?= $sev[$r['sev']][1] ?> bg-opacity-75 fw-normal"><?= $sev[$r['sev']][0] ?></span><?php endif ?></td>
        <td style="max-width:360px;white-space:normal"><?php if ($rg): ?><span class="badge text-bg-<?= $rg[0] === 'alto' ? 'danger' : 'warning' ?>"><?= $rg[0] ?></span> <small class="text-body-secondary"><?= e($rg[1]) ?></small><?php endif ?></td>
        <td class="text-nowrap"><?= e(implode(', ', $r[$base])) ?></td>
      </tr>
      <?php endforeach ?>
    </tbody>
    <?php endforeach ?>
  </table>
</div>
</form>
<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), filas = [...document.querySelectorAll('#tReglas tr[data-id]')];
  const contar = () => el('cAplica').textContent = filas.filter(f => f.querySelector('.regla').checked).length;
  let filtro = '', q = '';
  const pintar = () => {
    filas.forEach(f => { const c = f.querySelector('.regla').checked;
      const ok = (!filtro || (filtro === 'excl' ? !c : filtro === 'sinfix' ? f.dataset.fix === '0' : f.dataset.riesgo === filtro)) && (!q || f.dataset.txt.includes(q));
      f.hidden = !ok; f.classList.toggle('table-danger', !c); f.classList.toggle('opacity-75', !c); });
    document.querySelectorAll('#tReglas tbody').forEach(tb => tb.hidden = ![...tb.querySelectorAll('tr[data-id]')].some(f => !f.hidden));
    contar();
  };
  document.addEventListener('change', e => { if (e.target.classList.contains('regla')) pintar(); });
  document.querySelectorAll('#chips [data-f]').forEach(b => b.addEventListener('click', () => { filtro = b.dataset.f;
    document.querySelectorAll('#chips [data-f]').forEach(x => x.className = 'btn ' + (x === b ? 'btn-primary' : 'btn-outline-secondary')); pintar(); }));
  el('buscar').addEventListener('input', e => { q = e.target.value.trim().toLowerCase(); pintar(); });
  document.querySelectorAll('[data-todas]').forEach(b => b.addEventListener('click', () => {
    b.closest('tbody').querySelectorAll('tr[data-id]').forEach(f => { if (!f.hidden) f.querySelector('.regla').checked = b.dataset.todas === '1'; }); pintar(); }));
  el('bDef').addEventListener('click', () => { filas.forEach(f => f.querySelector('.regla').checked = f.dataset.riesgo !== 'alto'); pintar(); });
  el('fPerfil').addEventListener('submit', () => { el('hEx').value = JSON.stringify(filas.filter(f => !f.querySelector('.regla').checked).map(f => f.dataset.id)); });
  pintar();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
