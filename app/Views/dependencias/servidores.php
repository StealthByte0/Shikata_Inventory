<?php
/** @var array $srv @var array $ult @var array $fotos @var array $creds @var ?array $enCurso @var array $corridas */
use App\Services\Dependencias;
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay una corrida de dependencias en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/dependencias/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>
<div class="alert alert-light border small">
  <i class="bi bi-camera me-1"></i>Cada corrida toma varias <b>fotos</b> de las conexiones TCP de cada servidor (una cada 30 s) y las suma a lo que ya había. Una sola corrida se pierde lo que no estaba conectado en ese momento
  (un batch nocturno, una API que se llama cada hora): <b>prográmala varias veces al día durante una o dos semanas</b> en <a href="/programaciones">Programaciones</a> y el mapa sale casi completo.
  Conviene que también tengan <a href="/descubrimiento">Software descubierto</a>: así cada puerto sale con el nombre del producto que escucha ahí.
</div>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span><small class="text-body-secondary" id="selCuenta"></small>
    <?php if (puede('operador')): ?><button type="button" class="btn btn-sm btn-primary ms-auto" id="btnEsc" disabled><i class="bi bi-camera me-1"></i>Tomar fotos de las conexiones</button><?php else: ?><span class="ms-auto" id="btnEsc"></span><?php endif ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="50" id="tDep">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th>
      <th>Servidor</th><th>Sitio</th><th>Última corrida</th><th>Fotos en total</th><th>Flujos en la última</th><th>Puertos en escucha</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $u = $ult[$s['id']] ?? null; $ok = $u && $u['estado'] === 'ok'; ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><?php if (!$s['motivo']): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" aria-label="Marcar <?= e($s['hostname']) ?>"><?php endif ?></td>
        <td><a class="fw-semibold text-decoration-none" href="/dependencias/servidor?id=<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></a><?= $s['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?>
          <div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td data-order="<?= e($u['fecha'] ?? '') ?>"><?php if (!$u): ?><span class="text-body-tertiary">nunca</span>
          <?php elseif (!$ok): ?><span class="text-danger" title="<?= e((string) $u['error']) ?>"><i class="bi bi-x-circle me-1"></i>error</span> <span class="text-body-secondary"><?= fecha($u['fecha'], true) ?></span>
          <?php else: ?><a href="/dependencias/corrida?id=<?= (int) $u['corrida_id'] ?>" class="text-decoration-none"><?= fecha($u['fecha'], true) ?></a><?php endif ?>
          <?= $s['motivo'] ? '<div class="text-body-secondary">' . e($s['motivo']) . '</div>' : '' ?></td>
        <td data-order="<?= $fotos[$s['id']] ?? 0 ?>"><?= $fotos[$s['id']] ?? '<span class="text-body-tertiary">0</span>' ?></td>
        <td data-order="<?= $ok ? (int) $u['flujos'] : -1 ?>"><?= $ok ? (int) $u['flujos'] . ($u['nuevos'] ? ' <span class="text-body-secondary">(' . (int) $u['nuevos'] . ' nuevos)</span>' : '') : '' ?></td>
        <td style="white-space:normal;max-width:280px" class="text-body-secondary"><?= $ok ? e(mb_strimwidth(str_replace(',', ', ', (string) $u['escucha']), 0, 120, '…')) : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Corridas recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): ?>
    <tr><td><a href="/dependencias/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td><td><?= e($c['estado']) ?></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<div class="modal fade" id="mEsc" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/dependencias/lanzar" id="fEsc"><?= csrf_field() ?><div id="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-camera text-primary me-2"></i>Fotos de las conexiones en <span id="mN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="mLista" style="max-height:120px;overflow:auto"></div>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label fw-semibold" for="mCred"><i class="bi bi-person-badge me-1"></i>Usuario para entrar</label>
        <select class="form-select" name="credencial_id" id="mCred"><option value="">La que ya entró a cada servidor (automático)</option>
          <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?></option><?php endforeach ?></select></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="mMue"><i class="bi bi-camera me-1"></i>Fotos por servidor</label>
        <select class="form-select" name="muestras" id="mMue"><?php foreach (Dependencias::MUESTRAS as $k => $t): ?><option value="<?= $k ?>" <?= $k === 6 ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach ?></select></div>
    </div>
    <div class="form-check mt-3"><input class="form-check-input" type="checkbox" name="sudo" value="1" id="mSudo">
      <label class="form-check-label" for="mSudo">Usar sudo, si la credencial lo tiene, para ver <b>qué proceso</b> abre cada conexión</label>
      <div class="form-text">Sin sudo igual se ven todas las conexiones y sus puertos; solo falta el nombre del proceso de las que no son del usuario que entra.</div></div>
    <div class="alert alert-info small mt-3 mb-0"><b>Solo lectura.</b> Se corre <code>ss</code> (conexiones establecidas y puertos en escucha) varias veces con una pausa: direcciones, puertos y nombre del proceso,
      <b>nunca el contenido</b> de lo que viaja. No se copia ni se deja nada en el servidor.</div>
    <div id="mProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="mProdN"></span> de producción.</b> Es de solo lectura, pero entra al servidor.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="mProdOk"><label class="form-check-label" for="mProdOk">Tengo autorización para entrar a estos servidores de producción</label></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="mGo"><i class="bi bi-camera me-1"></i>Tomar fotos</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tDep') ? jQuery('#tDep').DataTable() : null;
  const SEL = new Map();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; el('btnEsc').disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  if (!el('mEsc') || !window.bootstrap) return;
  const mod = new bootstrap.Modal(el('mEsc'));
  el('btnEsc').addEventListener('click', () => {
    const v = [...SEL.values()], prod = v.filter(x => x.prod === '1');
    el('mN').textContent = v.length;
    el('mLista').innerHTML = v.map(x => `<span class="badge ${x.prod === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)}</span>`).join('');
    el('mProd').classList.toggle('d-none', !prod.length); el('mProdN').textContent = prod.length + ' servidor(es)'; el('mProdOk').checked = false; mod.show();
  });
  el('fEsc').addEventListener('submit', e => {
    if (!el('mProd').classList.contains('d-none') && !el('mProdOk').checked) { e.preventDefault(); el('mProdOk').focus(); return; }
    el('selHid').innerHTML = [...SEL.keys()].map(id => `<input type="hidden" name="servidores[]" value="${Number(id)}">`).join('');
    el('mGo').disabled = true; el('mGo').insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>');
  });
  cuenta();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
