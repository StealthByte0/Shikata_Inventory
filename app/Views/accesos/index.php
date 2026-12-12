<?php
use App\Services\Accesos;
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
$num = fn($n, $cls) => $n ? '<span class="badge text-bg-' . $cls . '">' . (int) $n . '</span>' : '<span class="text-body-tertiary">0</span>';
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay una auditoría de accesos en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/accesos/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>

<div class="row g-3 mb-3">
  <div class="col-lg-7"><div class="atl-card h-100"><div class="card-header d-flex"><span><i class="bi bi-person-lock me-2"></i>Accesos de la flota</span>
    <small class="ms-auto text-body-secondary"><?= (int) $kpi['escaneados'] ?> servidor(es) revisados</small></div>
    <div class="p-3">
      <div class="row g-3 mb-3">
        <?php foreach ([['person-fill-exclamation', $kpi['root'], 'Cuentas que llegan a root', 'danger', '/accesos/cuentas'], ['signpost-split', $kpi['escalan'], 'Pueden escalar a root', 'warning', '/accesos/cuentas'],
                       ['shield-exclamation', $kpi['criticos'] + $kpi['altos'], 'Hallazgos críticos y altos', 'danger', '/accesos/cuentas'],
                       ['calendar-x', $kpi['vencidas'], 'Vencidas', 'danger', '/accesos/vigencias'], ['hourglass-split', $kpi['por_vencer'], 'Por vencer (' . Accesos::DIAS_AVISO . ' d) o deben cambiar', 'warning', '/accesos/vigencias'],
                       ['clipboard-x', $kpi['sfit']['no_cumple'] ?? 0, 'No cumplen lineamientos (SFIT)', 'danger', '/accesos/sfit']] as [$i, $n, $t, $c, $h]): ?>
          <div class="col-6 col-md-4"><a class="text-decoration-none text-reset" href="<?= $h ?>"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= number_format($n) ?></div><div class="t"><?= $t ?></div></div></div></a></div>
        <?php endforeach ?>
      </div>
      <div class="small text-body-secondary mb-1">Lineamientos de sudo según SFIT</div><div id="gSfit"></div>
    </div></div></div>
  <div class="col-lg-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-info-circle me-2"></i>Cómo funciona</div>
    <div class="p-3 small">
      <ol class="ps-3 mb-2">
        <li>Shikata entra con el usuario que escojas y, <b>como root</b>, revisa las cuentas con shell, UID 0 o nombradas en sudo: qué les deja hacer <code>sudo -l</code>, sus grupos, llaves SSH, último acceso y las <b>fechas de vencimiento</b> de <code>/etc/shadow</code>. Nunca lee ni guarda contraseñas.</li>
        <li>Clasifica cada cuenta: <b>llega a root</b> (ALL, shells, <code>su</code>), <b>puede escalar</b> (comandos como root que abren una shell) o acotada, y la compara contra su <a href="/accesos/roles">rol esperado</a>.</li>
        <li>Corre <b>SFIT</b> con el filtro global: él dice si sudo cumple los lineamientos (plantillas, versiones, reglas). Corre en <code>/dev/shm</code> y no deja nada.</li>
      </ol>
      <div class="text-body-secondary">Solo lectura: no cambia cuentas, contraseñas ni sudo. Los reportes salen en Excel y PDF con el botón <b>Reporte</b>.</div>
    </div></div></div>
</div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span><small class="text-body-secondary" id="selCuenta"></small>
    <button type="button" class="btn btn-sm btn-primary ms-auto" id="btnEsc" disabled><i class="bi bi-person-lock me-1"></i>Revisar accesos</button>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap atl-izq" data-pagina="50" id="tAcc">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th>
      <th>Servidor</th><th>Sitio</th><th>Última revisión</th><th title="Cuentas distintas de root que llegan a root">Llegan a root</th><th>Críticos</th><th>Altos</th><th title="Cuentas con sudo a root sin rol definido">Por definir</th><th>Vencidas</th><th title="En los próximos <?= Accesos::DIAS_AVISO ?> días o deben cambiar la contraseña">Por vencer</th><th>sudo-auditor</th><th>SFIT</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $u = $ult[$s['id']] ?? null; $ok = $u && $u['estado'] === 'ok'; $st = $ok ? ($u['sfit_estado'] ?: 'no_corrido') : null; ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><?php if (!$s['motivo'] || str_starts_with($s['motivo'], 'SO no soportado') || preg_match('/^RHEL \d+: no soportado/', $s['motivo'])): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" data-sincred="<?= $s['sin_cred'] ? 1 : 0 ?>" data-sinshell="<?= $s['sudo_sin_shell'] ? 1 : 0 ?>" data-cred="<?= (int) $s['credencial_id'] ?>" aria-label="Marcar <?= e($s['hostname']) ?>"><?php endif ?></td>
        <td><a class="fw-semibold text-decoration-none" href="/accesos/servidor?id=<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></a><?= $s['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?>
          <div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td data-order="<?= e($u['fecha'] ?? '') ?>"><?php if (!$u): ?><span class="text-body-tertiary">nunca</span>
          <?php elseif (!$ok): ?><span class="text-danger" title="<?= e((string) $u['error']) ?>"><i class="bi bi-x-circle me-1"></i>error</span> <span class="text-body-secondary"><?= fecha($u['fecha'], true) ?></span>
          <?php else: ?><a href="/accesos/corrida?id=<?= (int) $u['corrida_id'] ?>" class="text-decoration-none"><?= fecha($u['fecha'], true) ?></a> <span class="text-body-secondary">· <?= (int) $u['cuentas'] ?> cuentas</span><?php endif ?></td>
        <?php foreach ([['root_total', 'danger'], ['criticos', 'danger'], ['altos', 'warning'], ['revisar', 'primary'], ['vencidas', 'danger'], ['por_vencer', 'warning']] as [$k, $c]): ?>
          <td data-order="<?= $ok ? (int) $u[$k] : -1 ?>"><?= $ok ? $num($u[$k], $c) : '' ?></td>
        <?php endforeach ?>
        <?php $sa = $ok ? ($u['sa_estado'] ?: 'no_corrido') : null; ?>
        <td data-order="<?= $ok ? ['no_cumple' => 0, 'warnings' => 1, 'error' => 2, 'no_corrido' => 3, 'cumple' => 4][$sa] : 9 ?>"><?php if ($ok): [$t, $col, $ic] = Accesos::AUDITOR[$sa]; ?>
          <span class="badge text-bg-<?= $col ?><?= $col === 'light' ? ' border' : '' ?>" title="<?= e((string) $u['sa_detalle']) ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?></span>
          <?= $u['sa_error'] !== null && in_array($sa, ['no_cumple', 'warnings'], true) ? '<span class="text-body-secondary">' . (int) $u['sa_error'] . ' E · ' . (int) $u['sa_warning'] . ' W</span>' : '' ?>
          <?php endif ?></td>
        <td data-order="<?= $ok ? ['no_cumple' => 0, 'warnings' => 1, 'error' => 2, 'no_corrido' => 3, 'cumple' => 4][$st] : 9 ?>"><?php if ($ok): [$t, $col, $ic] = Accesos::SFIT[$st]; ?>
          <span class="badge text-bg-<?= $col ?><?= $col === 'light' ? ' border' : '' ?>" title="<?= e((string) $u['sfit_detalle']) ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?></span>
          <?= $u['sfit_error'] !== null && in_array($st, ['no_cumple', 'warnings'], true) ? '<span class="text-body-secondary">' . (int) $u['sfit_error'] . ' E · ' . (int) $u['sfit_warning'] . ' W</span>' : '' ?>
          <?php endif ?><?= $s['motivo'] && !$u ? '<span class="text-body-secondary">' . e($s['motivo']) . '</span>' : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Revisiones recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): ?>
    <tr><td><a href="/accesos/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td><td><?= e($c['estado']) ?></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<div class="modal fade" id="mEsc" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/accesos/lanzar" id="fEsc"><?= csrf_field() ?><div id="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-person-lock text-primary me-2"></i>Revisar accesos en <span id="mN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="mLista" style="max-height:120px;overflow:auto"></div>
    <label class="form-label fw-semibold" for="mCred"><i class="bi bi-person-badge me-1"></i>Usuario para entrar</label>
    <select class="form-select" name="credencial_id" id="mCred">
      <option value="">La que ya entró a cada servidor (automático)</option>
      <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>" data-become="<?= e($c['become']) ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?><?= $c['become'] === 'ninguno' ? ' · sin sudo (no sirve aquí)' : '' ?></option><?php endforeach ?>
    </select>
    <div class="form-text">Necesita <b>root</b> (sudo con shell): <code>/etc/shadow</code> y <code>sudo -l</code> de otras cuentas solo los lee root.</div>
    <div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" name="auditor" value="1" id="mAud">
      <label class="form-check-label" for="mAud"><b>Revisar sudo con sudo-auditor</b> <span class="text-body-secondary">— herramienta propia (GPL-3.0) con reglas de GTFOBins; usa el Python del servidor. <b class="text-warning-emphasis">En pruebas: puede disparar controles de seguridad del servidor</b></span></label></div>
<?php if (is_file(BASE_PATH . '/storage/accesos/sfit/sfit.pl')): ?>
    <div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" name="sfit" value="1" id="mSfit" checked>
      <label class="form-check-label" for="mSfit"><b>Medir lineamientos de sudo con SFIT</b> <span class="text-body-secondary">— necesita <code>perl</code>; tarda ~30 s más por servidor</span></label></div>
<?php endif ?>
    <div class="alert small mt-3 mb-0" id="mAviso"></div>
    <div id="mProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="mProdN"></span> de producción.</b> La revisión es de solo lectura, pero entra como root.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="mProdOk"><label class="form-check-label" for="mProdOk">Tengo autorización para entrar a estos servidores de producción</label></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="mGo"><i class="bi bi-person-lock me-1"></i>Revisar</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  SG.montar(el('gSfit'), 'tramos', {titulo: 'Lineamientos de sudo según SFIT', vacio: 'Revisa servidores con SFIT para ver aquí si cumplen.', segs: [
    {label: 'No cumple', value: <?= (int) ($kpi['sfit']['no_cumple'] ?? 0) ?>, color: 'var(--sg-crit)', href: '/accesos/sfit'},
    {label: 'Cumple con avisos', value: <?= (int) ($kpi['sfit']['warnings'] ?? 0) ?>, color: 'var(--sg-warn)', href: '/accesos/sfit'},
    {label: 'Cumple', value: <?= (int) ($kpi['sfit']['cumple'] ?? 0) ?>, color: 'var(--sg-ok)', href: '/accesos/sfit'},
    {label: 'Sin SFIT o no se pudo correr', value: <?= (int) (($kpi['sfit']['error'] ?? 0) + ($kpi['sfit']['no_corrido'] ?? 0)) ?>, color: 'var(--sg-neutro)', href: '/accesos/sfit'}]});
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tAcc') ? jQuery('#tAcc').DataTable() : null;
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
    const v = [...SEL.values()], prod = v.filter(x => x.prod === '1'), cred = el('mCred').value, msg = [];
    const opt = el('mCred').selectedOptions[0]; let malo = false;
    el('mProd').classList.toggle('d-none', !prod.length); el('mProdN').textContent = prod.length + ' servidor(es)';
    if (cred && opt.dataset.become === 'ninguno') { msg.push('<b>Esa credencial no usa sudo</b>: no puede leer /etc/shadow ni el sudo de las demás cuentas. Escoge una con root.'); malo = true; }
    const sinCred = v.filter(x => x.sincred === '1'); if (!cred && sinCred.length) msg.push(`<b>${sinCred.length}</b> sin credencial que haya entrado: con «automático» se saltan; escoge un usuario para incluirlos.`);
    const sinShell = v.filter(x => x.sinshell === '1' && (!cred || cred === x.cred)); if (sinShell.length) msg.push(`<b>${sinShell.length}</b> con una credencial cuyo sudo no deja abrir shell: se saltan. Escoge otra con root real.`);
    msg.push('Solo lectura: no cambia cuentas, contraseñas ni sudo, y no deja archivos en los servidores.');
    const box = el('mAviso'); box.className = 'alert small mt-3 mb-0 ' + (malo ? 'alert-danger' : msg.length > 1 ? 'alert-warning' : 'alert-info'); box.innerHTML = msg.join('<br>');
    el('mGo').disabled = malo;
  };
  el('mCred').addEventListener('change', revisar);
  el('btnEsc').addEventListener('click', () => {
    const v = [...SEL.values()];
    el('mN').textContent = v.length;
    el('mLista').innerHTML = v.map(x => `<span class="badge ${x.prod === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)}</span>`).join('');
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
