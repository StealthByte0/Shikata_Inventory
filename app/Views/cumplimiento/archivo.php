<?php $tab = 'playbook'; require __DIR__ . '/_tabs.php'; $esAdmin = puede('admin'); $txt = $borrador ?? $f['contenido']; ?>
<div class="d-flex align-items-center mb-2"><a href="/csd/playbook" class="small">← Playbook</a></div>
<div class="row g-3">
  <div class="col-xl-9">
    <?php if ($diff !== null): ?>
    <div class="atl-card mb-3">
      <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-file-diff me-2"></i>Cambios de la versión <b>v<?= (int) $sel['id'] ?></b> contra la anterior</span>
        <span class="small text-body-secondary"><?= e($sel['autor']) ?> · <?= fecha($sel['creado_en'], true) ?> · <?= e($sel['nota'] ?: 'sin nota') ?></span>
        <?php if ($esAdmin && (int) $sel['id'] !== (int) $f['id']): ?>
        <form method="post" action="/admin/csd/playbook/restaurar?id=<?= (int) $sel['id'] ?>" class="ms-auto"><?= csrf_field() ?><button class="btn btn-sm btn-outline-warning"><i class="bi bi-arrow-counterclockwise me-1"></i>Regresar a esta versión</button></form><?php endif ?>
        <a class="small <?= $esAdmin && (int) $sel['id'] !== (int) $f['id'] ? '' : 'ms-auto' ?>" href="/csd/playbook/archivo?a=<?= e(urlencode($a)) ?>">cerrar</a></div>
      <pre class="m-0 small" style="max-height:45vh;overflow:auto"><?php if (!$diff): ?><span class="text-body-secondary p-2 d-block">Sin diferencias (es la versión original).</span><?php endif;
        foreach ($diff as [$t, $l, $n]): $c = $t === '+' ? 'background:rgba(25,135,84,.18)' : ($t === '-' ? 'background:rgba(220,53,69,.18)' : ''); ?><div style="<?= $c ?>;padding:0 .5rem"><span class="text-body-tertiary d-inline-block" style="width:3.5em"><?= $n ?></span><?= e($t . ' ' . $l) ?></div><?php endforeach ?></pre>
    </div>
    <?php endif ?>
    <div class="atl-card">
      <form method="post" action="/admin/csd/playbook/guardar" id="fEd"><?= csrf_field() ?><input type="hidden" name="a" value="<?= e($a) ?>">
      <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-file-earmark-code me-2"></i><code><?= e($a) ?></code> · vigente v<?= (int) $f['id'] ?></span>
        <?php if ($borrador !== null): ?><span class="badge text-bg-danger">Borrador sin guardar (falló la revisión)</span><?php endif ?>
        <span class="ms-auto small text-body-secondary" id="pos"></span></div>
      <div class="d-flex" style="height:65vh;font:12.5px/1.45 var(--bs-font-monospace)">
        <pre id="nums" class="m-0 py-2 px-2 text-end text-body-tertiary bg-body-tertiary" style="overflow:hidden;user-select:none;min-width:3.5em"></pre>
        <textarea name="contenido" id="ed" class="form-control border-0 rounded-0 py-2" spellcheck="false" wrap="off" style="font:inherit;resize:none;tab-size:2" <?= $esAdmin ? '' : 'readonly' ?>><?= e($txt) ?></textarea>
      </div>
      <?php if ($esAdmin): ?>
      <div class="card-footer d-flex flex-wrap gap-2 align-items-center">
        <input class="form-control form-control-sm" style="max-width:420px" name="nota" maxlength="200" placeholder="Qué cambiaste y por qué (queda en el historial)">
        <span class="small text-body-secondary">Antes de guardar se revisa la sintaxis (<?= str_ends_with($a, '.py') ? 'py_compile' : (str_ends_with($a, '.j2') ? 'Jinja2' : 'ansible-playbook --syntax-check') ?>)</span>
        <button class="btn btn-sm btn-primary ms-auto" id="bGuardar" disabled><i class="bi bi-save me-1"></i>Guardar versión nueva</button>
      </div><?php endif ?>
      </form>
    </div>
  </div>
  <div class="col-xl-3"><div class="atl-card">
    <div class="card-header"><i class="bi bi-clock-history me-2"></i>Versiones (<?= count($versiones) ?>)</div>
    <div class="list-group list-group-flush small">
    <?php foreach ($versiones as $v): ?><a class="list-group-item list-group-item-action <?= $sel && (int) $sel['id'] === (int) $v['id'] ? 'active' : '' ?>" href="/csd/playbook/archivo?<?= e(http_build_query(['a' => $a, 'v' => $v['id']])) ?>">
      <div class="d-flex"><b>v<?= (int) $v['id'] ?></b><?= (int) $v['id'] === (int) $f['id'] ? ' <span class="badge text-bg-success ms-1">vigente</span>' : '' ?><span class="ms-auto opacity-75"><?= fecha($v['creado_en'], true) ?></span></div>
      <div><?= e($v['nota'] ?: 'sin nota') ?></div><div class="opacity-75"><?= e($v['autor'] === 'v5' ? 'original v5' : $v['autor']) ?></div></a><?php endforeach ?>
    </div></div></div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const ed = document.getElementById('ed'), nums = document.getElementById('nums'), pos = document.getElementById('pos'), bG = document.getElementById('bGuardar');
  const orig = ed.value;
  const pinta = () => { const n = ed.value.split('\n').length; let s = ''; for (let i = 1; i <= n; i++) s += i + '\n'; nums.textContent = s; nums.scrollTop = ed.scrollTop; };
  const cursor = () => { const a = ed.value.slice(0, ed.selectionStart).split('\n'); pos.textContent = 'Línea ' + a.length + ', columna ' + (a[a.length - 1].length + 1); };
  ed.addEventListener('input', () => { pinta(); if (bG) bG.disabled = ed.value === orig && <?= $borrador === null ? 'true' : 'false' ?>; });
  ed.addEventListener('scroll', () => nums.scrollTop = ed.scrollTop);
  ['keyup', 'click'].forEach(e => ed.addEventListener(e, cursor));
  ed.addEventListener('keydown', e => {   // Tab = 2 espacios (YAML no acepta tabuladores)
    if (e.key === 'Tab' && !ed.readOnly) { e.preventDefault(); const s = ed.selectionStart; ed.setRangeText('  ', s, ed.selectionEnd, 'end'); ed.dispatchEvent(new Event('input')); }
    if ((e.ctrlKey || e.metaKey) && e.key === 's' && bG && !bG.disabled) { e.preventDefault(); document.getElementById('fEd').requestSubmit(); }
  });
  window.addEventListener('beforeunload', e => { if (bG && !bG.disabled && !window.__enviando) { e.preventDefault(); e.returnValue = ''; } });
  document.getElementById('fEd').addEventListener('submit', () => { window.__enviando = true; if (bG) { bG.disabled = true; bG.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>'); } });
  if (bG && <?= $borrador !== null ? 'true' : 'false' ?>) bG.disabled = false;
  pinta(); cursor();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
