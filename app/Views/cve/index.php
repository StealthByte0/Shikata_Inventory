<?php
use App\Services\Cve;
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
$sinFuente = array_filter($fuentes, fn($f) => !$f['existe']);
$num = fn($n, $cls) => $n ? '<span class="badge text-bg-' . $cls . '">' . (int) $n . '</span>' : '<span class="text-body-tertiary">0</span>';
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay un escaneo de CVE en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/cve/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>
<?php if ($sinFuente): ?>
<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>Falta bajar la fuente de <?= e(implode(', ', array_column($sinFuente, 'nombre'))) ?>. Se baja sola al escanear; si Shikata no tiene internet, súbela en <a href="/cve/fuentes">Fuentes</a>.</div>
<?php endif ?>

<div class="row g-3 mb-3">
  <div class="col-lg-7"><div class="atl-card h-100"><div class="card-header d-flex"><span><i class="bi bi-bug me-2"></i>Riesgo de la flota</span>
    <small class="ms-auto text-body-secondary"><?= (int) $kpi['escaneados'] ?> servidor(es) escaneados</small></div>
    <div class="p-3">
      <div class="row g-3 mb-3">
        <?php foreach ([['shield-exclamation', $kpi['con_criticos'], 'Servidores con avisos críticos', 'danger'], ['exclamation-triangle', $kpi['con_importantes'], 'Servidores con importantes', 'warning'],
                       ['bug', $kpi['cves'], 'CVE distintos pendientes', 'primary'], ['arrow-clockwise', $kpi['reinicio'], 'Kernel nuevo sin reiniciar', 'secondary']] as [$i, $n, $t, $c]): ?>
          <div class="col-6 col-md-3"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= number_format($n) ?></div><div class="t"><?= $t ?></div></div></div></div>
        <?php endforeach ?>
      </div>
      <div class="small text-body-secondary mb-1">Cada servidor por su aviso más grave</div><div id="gRiesgo"></div>
    </div></div></div>
  <div class="col-lg-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-info-circle me-2"></i>Cómo funciona</div>
    <div class="p-3 small">
      <ol class="ps-3 mb-2">
        <li>Shikata entra con el usuario que escojas y lee <b>la lista de paquetes</b> (<code>rpm -qa</code>), el SO y el kernel que corre. <b>Sin sudo</b>, sin instalar nada y sin dejar archivos.</li>
        <li>Compara cada paquete contra los avisos oficiales de Red Hat (OVAL): si la versión instalada es menor a la que corrige, el aviso queda <b>pendiente</b> con sus CVE.</li>
        <li>Si el kernel nuevo ya está instalado pero corre el viejo, lo marca como <b>falta reiniciar</b>.</li>
      </ol>
      <div class="text-body-secondary">Las fuentes se bajan solas cada <?= Cve::VIGENCIA_FUENTE_H ?> h al escanear. Con <b>Re-evaluar</b> se comparan los paquetes guardados contra las fuentes nuevas, sin entrar a los servidores.</div>
    </div></div></div>
</div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span><small class="text-body-secondary" id="selCuenta"></small>
    <div class="ms-auto d-flex gap-1">
      <form method="post" action="/cve/reevaluar" class="d-inline" id="fRe"><?= csrf_field() ?>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#mRe" title="Comparar los últimos escaneos contra las fuentes actuales"><i class="bi bi-arrow-repeat me-1"></i>Re-evaluar</button></form>
      <button type="button" class="btn btn-sm btn-primary" id="btnEsc" disabled><i class="bi bi-search me-1"></i>Escanear CVE</button>
    </div>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50" id="tCve">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th>
      <th>Servidor</th><th>Sitio</th><th>SO</th><th>Último escaneo</th><th title="Avisos críticos">Críticos</th><th title="Avisos importantes">Importantes</th><th title="Avisos moderados">Moderados</th><th title="Avisos de severidad baja">Bajos</th><th>CVE</th><th>CVSS máx</th><th>Kernel</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $u = $ult[$s['id']] ?? null; $ok = $u && $u['estado'] === 'ok'; ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><?php if (!$s['motivo']): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" data-ver="<?= (int) $s['ver'] ?>" data-sincred="<?= $s['sin_cred'] ? 1 : 0 ?>" aria-label="Marcar <?= e($s['hostname']) ?>"><?php endif ?></td>
        <td><a class="fw-semibold text-decoration-none" href="/cve/servidor?id=<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></a><?= $s['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?>
          <div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td data-order="<?= (int) $s['ver'] ?>"><span class="badge text-bg-light border"><?= $s['ver'] ? 'RHEL ' . (int) $s['ver'] : e(mb_strimwidth((string) $s['so'], 0, 20, '…')) ?></span></td>
        <td data-order="<?= e($u['fecha'] ?? '') ?>"><?php if (!$u): ?><span class="text-body-tertiary">nunca</span>
          <?php elseif ($u['estado'] === 'error'): ?><span class="text-danger" title="<?= e((string) $u['error']) ?>"><i class="bi bi-x-circle me-1"></i>error</span> <span class="text-body-secondary"><?= fecha($u['fecha'], true) ?></span>
          <?php elseif ($u['estado'] === 'sin_fuente'): ?><span class="text-warning-emphasis" title="<?= e((string) $u['error']) ?>"><i class="bi bi-question-circle me-1"></i>sin fuente</span> <span class="text-body-secondary"><?= fecha($u['fecha'], true) ?></span>
          <?php else: ?><a href="/cve/corrida?id=<?= (int) $u['corrida_id'] ?>" class="text-decoration-none"><?= fecha($u['fecha'], true) ?></a> <span class="text-body-secondary">· <?= (int) $u['paquetes'] ?> paq.</span><?php endif ?></td>
        <td data-order="<?= $ok ? (int) $u['criticos'] : -1 ?>"><?= $ok ? $num($u['criticos'], 'danger') : '' ?></td>
        <td data-order="<?= $ok ? (int) $u['importantes'] : -1 ?>"><?= $ok ? $num($u['importantes'], 'warning') : '' ?></td>
        <td data-order="<?= $ok ? (int) $u['moderados'] : -1 ?>"><?= $ok ? $num($u['moderados'], 'info') : '' ?></td>
        <td data-order="<?= $ok ? (int) $u['bajos'] : -1 ?>"><?= $ok ? $num($u['bajos'], 'secondary') : '' ?></td>
        <td data-order="<?= $ok ? (int) $u['cves'] : -1 ?>"><?= $ok ? '<a href="/cve/servidor?id=' . (int) $s['id'] . '" class="fw-semibold">' . (int) $u['cves'] . '</a>' : '' ?></td>
        <td data-order="<?= $ok ? (float) $u['cvss_max'] : -1 ?>"><?= $ok && $u['cvss_max'] !== null ? e($u['cvss_max']) : '' ?></td>
        <td><?= $ok && $u['reinicio'] ? '<span class="badge text-bg-secondary" title="Corre ' . e($u['kernel_corre']) . '; instalado ' . e((string) $u['kernel_instalado']) . '"><i class="bi bi-arrow-clockwise me-1"></i>falta reiniciar</span>' : ($ok ? '<span class="text-body-tertiary">al día</span>' : '') ?>
          <?= $s['motivo'] ? '<span class="text-body-secondary">' . e($s['motivo']) . '</span>' : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Escaneos recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): ?>
    <tr><td><a href="/cve/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td><td><?= e($c['estado']) ?></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<div class="modal fade" id="mRe" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-arrow-repeat me-2"></i>Re-evaluar</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">Compara el último escaneo de cada servidor contra las fuentes que hay ahora. No entra a ningún servidor: usa la lista de paquetes que ya se guardó. Sirve después de actualizar las fuentes.</div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" form="fRe"><i class="bi bi-arrow-repeat me-1"></i>Re-evaluar</button></div>
</div></div></div>

<div class="modal fade" id="mEsc" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/cve/lanzar" id="fEsc"><?= csrf_field() ?><div id="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-search text-primary me-2"></i>Escanear CVE en <span id="mN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="mLista" style="max-height:120px;overflow:auto"></div>
    <label class="form-label fw-semibold" for="mCred"><i class="bi bi-person-badge me-1"></i>Usuario para entrar</label>
    <select class="form-select" name="credencial_id" id="mCred">
      <option value="">La que ya entró a cada servidor (automático)</option>
      <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?><?= $c['become'] === 'ninguno' ? ' · sin sudo (sirve)' : '' ?></option><?php endforeach ?>
    </select>
    <div class="form-text">No hace falta sudo: <code>rpm -qa</code> lo puede leer cualquier usuario. Con la opción automática, cada servidor usa la credencial que ya le funcionó en la recolección.</div>
    <div class="alert small mt-3 mb-0" id="mAviso"></div>
    <div id="mProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="mProdN"></span> de producción.</b> El escaneo es de solo lectura, pero entra al servidor.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="mProdOk"><label class="form-check-label" for="mProdOk">Tengo autorización para entrar a estos servidores de producción</label></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="mGo"><i class="bi bi-search me-1"></i>Escanear</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  SG.montar(el('gRiesgo'), 'tramos', {titulo: 'Cada servidor por su aviso más grave', vacio: 'Escanea servidores para ver su riesgo aquí.', segs: [
    {label: 'Crítico', value: <?= (int) $kpi['peor']['crit'] ?>, color: 'var(--sg-crit)'}, {label: 'Importante', value: <?= (int) $kpi['peor']['imp'] ?>, color: 'var(--sg-serio)'},
    {label: 'Moderado o bajo', value: <?= (int) $kpi['peor']['mod'] ?>, color: 'var(--sg-warn)'}, {label: 'Sin pendientes', value: <?= (int) $kpi['peor']['limpio'] ?>, color: 'var(--sg-ok)'}]});
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tCve') ? jQuery('#tCve').DataTable() : null;
  const SEL = new Map();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; el('btnEsc').disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  const mod = new bootstrap.Modal(el('mEsc'));
  const revisar = () => {
    const v = [...SEL.values()], prod = v.filter(x => x.prod === '1'), auto = !el('mCred').value, msg = [];
    el('mProd').classList.toggle('d-none', !prod.length); el('mProdN').textContent = prod.length + ' servidor(es)';
    const sinCred = v.filter(x => x.sincred === '1'); if (auto && sinCred.length) msg.push(`<b>${sinCred.length}</b> sin credencial que haya entrado: con «automático» se saltan; escoge un usuario para incluirlos.`);
    const r10 = v.filter(x => x.ver === '10'); if (r10.length) msg.push(`<b>${r10.length}</b> RHEL 10: se leen sus paquetes, pero Red Hat no publica OVAL para RHEL 10 todavía (quedan como «sin fuente»).`);
    msg.push('Solo lectura: se lee la lista de paquetes y se compara en Shikata. No cambia nada en los servidores.');
    const box = el('mAviso'); box.className = 'alert small mt-3 mb-0 ' + (msg.length > 1 ? 'alert-warning' : 'alert-info'); box.innerHTML = msg.join('<br>');
  };
  el('mCred').addEventListener('change', revisar);
  el('btnEsc').addEventListener('click', () => {
    const v = [...SEL.values()];
    el('mN').textContent = v.length;
    el('mLista').innerHTML = v.map(x => `<span class="badge ${x.prod === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)}${x.ver !== '0' ? ` <span class="opacity-75">RHEL ${esc(x.ver)}</span>` : ''}</span>`).join('');
    el('mProdOk').checked = false; revisar(); mod.show();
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
