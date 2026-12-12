<?php
use App\Services\{CisAplicar, Oscap};
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
$esAdmin = puede('admin');
$color = fn($p) => $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 80 ? 'warning' : 'danger'));
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay una corrida de CIS en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/cis/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>
<div class="alert alert-warning small">
  <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Aplicar CIS <b>cambia la configuración</b> de los servidores. El orden es obligatorio:</div>
  <ol class="mb-1 ps-3">
    <li><b>Simular</b> (solo lectura): dice qué reglas se corregirían en cada servidor. Vale <?= CisAplicar::VIGENCIA_SIM ?> días y solo para el perfil tal como estaba al simular.</li>
    <li><b>Canario</b>: aplica el perfil en <b>un</b> servidor, revisa que las aplicaciones, el SSH y el sudo sigan bien.</li>
    <li><b>Aplicar en bloques</b> en el resto (de 5 en 5 por omisión).</li>
  </ol>
  Antes de aplicar se respalda <code>/etc</code> en Shikata. Si al terminar sshd, sudo o fstab quedan inválidos, se regresan solos desde una copia. No se reinicia nada.
  Las reglas riesgosas vienen <b>excluidas</b> en los perfiles base; personaliza el perfil en <a href="/cis/perfiles">Perfiles</a>.
</div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores medibles</span><small class="text-body-secondary" id="selCuenta"></small>
    <button type="button" class="btn btn-sm btn-primary ms-auto" id="btnCis" disabled><i class="bi bi-tools me-1"></i>Simular / aplicar CIS</button>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50" id="tCis">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas"></th>
      <th>Servidor</th><th>Sitio</th><th>SO</th><th>OpenSCAP</th><th>CIS N1</th><th>CIS N2</th><th>Última simulación</th><th>Última aplicación</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $u = $ult[$s['id']] ?? []; $oe = $s['oscap_estado'] ?? null; $sim = $u['simular'] ?? null; $apl = $u['aplicar'] ?? null; ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" data-ver="<?= (int) $s['ver'] ?>"
          data-cubierto="<?= $s['cubierto'] ? 1 : 0 ?>" data-oscap="<?= e($oe ?? '') ?>" data-sims="<?= e(json_encode($simOk[$s['id']] ?? [])) ?>" data-sinshell="<?= $s['sudo_sin_shell'] ? 1 : 0 ?>" data-credid="<?= (int) $s['credencial_id'] ?>"></td>
        <td><b><?= e($s['hostname']) ?></b><?= $s['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?><div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td data-order="<?= (int) $s['ver'] ?>"><span class="badge text-bg-light border">RHEL <?= (int) $s['ver'] ?></span><?= $s['cubierto'] ? '' : ' <span class="badge text-bg-secondary" title="Shikata no tiene el catálogo SSG de esta versión">sin catálogo</span>' ?></td>
        <td><span class="badge text-bg-<?= $oe ? (Oscap::ESTADOS[$oe][1] ?? 'secondary') : 'light border' ?> fw-normal" title="<?= e((string) ($s['oscap_detalle'] ?? '')) ?>"><?= $oe ? e(Oscap::ESTADOS[$oe][0] ?? $oe) : 'sin validar' ?></span></td>
        <?php foreach (['cis-l1', 'cis-l2'] as $k): $m = $cis[$s['id']][$k] ?? null; ?>
          <td data-order="<?= $m['pct'] ?? -1 ?>"><?= $m ? '<a class="fw-semibold text-' . $color((float) $m['pct']) . '" href="/csd/servidor?id=' . (int) $s['id'] . '" title="' . e(fecha($m['fecha'], true)) . '">' . e($m['pct']) . ' %</a>' : '<span class="text-body-tertiary">—</span>' ?></td>
        <?php endforeach ?>
        <td data-order="<?= e($sim['fecha'] ?? '') ?>"><?php if ($sim): ?><a href="/cis/corrida?id=<?= (int) $sim['corrida_id'] ?>" class="text-decoration-none">
            <?= $sim['estado'] === 'ok' ? '<b>' . count(json_decode((string) $sim['por_corregir'], true) ?: []) . '</b> por corregir' : '<span class="text-danger">error</span>' ?></a>
            <div class="text-body-secondary"><?= e(mb_strimwidth($sim['perfil_nombre'], 0, 34, '…')) ?> · <?= fecha($sim['fecha'], true) ?></div><?php else: ?><span class="text-body-tertiary">—</span><?php endif ?></td>
        <td data-order="<?= e($apl['fecha'] ?? '') ?>"><?php if ($apl): ?><a href="/cis/corrida?id=<?= (int) $apl['corrida_id'] ?>" class="text-decoration-none">
            <?= ['ok' => '<span class="text-success">aplicado</span>', 'restaurado' => '<span class="text-warning-emphasis">restaurado</span>'][$apl['estado']] ?? '<span class="text-danger">error</span>' ?><?= $apl['pct_despues'] !== null ? ' · <b>' . e($apl['pct_despues']) . ' %</b>' : '' ?></a>
            <div class="text-body-secondary"><?= e(mb_strimwidth($apl['perfil_nombre'], 0, 34, '…')) ?> · <?= fecha($apl['fecha'], true) ?></div><?php else: ?><span class="text-body-tertiary">—</span><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Corridas recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): $pc = json_decode((string) $c['parametros'], true) ?: []; ?>
    <tr><td><a href="/cis/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= ($pc['modo'] ?? '') === 'aplicar' ? '<span class="badge text-bg-danger">aplicar</span>' : '<span class="badge text-bg-info">simular</span>' ?></td>
      <td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td><td><?= e($c['estado']) ?></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<div class="modal fade" id="mCis" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/cis/lanzar" id="fCis"><?= csrf_field() ?><div id="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-tools text-primary me-2"></i>CIS en <span id="mN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="mLista" style="max-height:120px;overflow:auto"></div>
    <div class="row g-3">
      <div class="col-md-7">
        <label class="form-label fw-semibold" for="mPerfil"><i class="bi bi-ui-checks me-1"></i>Perfil</label>
        <select class="form-select" name="perfil" id="mPerfil">
          <?php foreach ($perfiles as $p): ?><option value="<?= e($p['clave']) ?>" data-firma="<?= e($p['firma']) ?>" data-canario="<?= in_array($p['firma'], $canarios, true) ? 1 : 0 ?>"><?= e($p['nombre']) ?> — <?= $p['aplica'] ?> de <?= $p['total'] ?> reglas</option><?php endforeach ?>
        </select>
        <div class="form-text"><a href="/cis/perfiles" target="_blank">Ver o personalizar qué reglas aplica cada perfil</a></div>
      </div>
      <div class="col-md-5">
        <label class="form-label fw-semibold d-block">¿Qué hacer?</label>
        <div class="btn-group w-100" role="group">
          <input type="radio" class="btn-check" name="modo" value="simular" id="moSim" checked><label class="btn btn-outline-primary" for="moSim"><i class="bi bi-eye me-1"></i>Simular</label>
          <input type="radio" class="btn-check" name="modo" value="aplicar" id="moApl" <?= $esAdmin ? '' : 'disabled' ?>><label class="btn btn-outline-danger" for="moApl" title="<?= $esAdmin ? '' : 'Solo administradores' ?>"><i class="bi bi-lightning-charge me-1"></i>Aplicar</label>
        </div>
      </div>
      <div class="col-md-7">
        <label class="form-label fw-semibold" for="mCred"><i class="bi bi-person-badge me-1"></i>Usuario para entrar</label>
        <select class="form-select" name="credencial_id" id="mCred">
          <option value="">La que ya entró a cada servidor (automático)</option>
          <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $c['become'] === 'ninguno' ? 'disabled' : '' ?>><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?> · <?= $c['become'] === 'ninguno' ? 'sin sudo' : e($c['become']) ?></option><?php endforeach ?>
        </select>
      </div>
      <div class="col-md-5 mApl d-none">
        <label class="form-label fw-semibold" for="mBloque">Servidores a la vez</label>
        <input type="number" class="form-control" name="bloque" id="mBloque" value="5" min="1" max="20">
      </div>
    </div>
    <div class="alert small mt-3 mb-0" id="mAviso"></div>
    <div id="mProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="mProdN"></span> de producción.</b></div>
      <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="prod" value="1" id="mProdOk"><label class="form-check-label" for="mProdOk">Tengo autorización para estos servidores de producción</label></div>
      <div class="mApl d-none"><label class="form-label mb-1" for="mCrq">CRQ del cambio aprobado</label><input class="form-control form-control-sm" name="crq" id="mCrq" placeholder="CRQ000000…" autocomplete="off"></div>
    </div>
    <div class="mApl d-none mt-3">
      <label class="form-label small" for="mConf">Para aplicar escribe <b>APLICAR</b>:</label>
      <input class="form-control" name="confirmar" id="mConf" autocomplete="off">
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="mGo"><i class="bi bi-eye me-1"></i>Simular</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tCis') ? jQuery('#tCis').DataTable() : null;
  const SEL = new Map();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; el('btnCis').disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  const mod = new bootstrap.Modal(el('mCis'));
  const OSC = <?= json_encode(array_map(fn($x) => $x[0], Oscap::ESTADOS), JSON_UNESCAPED_UNICODE) ?>;
  const revisar = () => {
    const v = [...SEL.values()], apl = el('moApl').checked, o = el('mPerfil').selectedOptions[0], firma = o.dataset.firma;
    document.querySelectorAll('.mApl').forEach(x => x.classList.toggle('d-none', !apl));
    const prod = v.filter(x => x.prod === '1');
    el('mProd').classList.toggle('d-none', !prod.length); el('mProdN').textContent = prod.length + ' servidor(es)';
    const msg = [], malo = [];
    const sinCat = v.filter(x => x.cubierto !== '1'); if (sinCat.length) malo.push(`<b>${sinCat.length}</b> sin catálogo SSG de su versión de RHEL: se saltan.`);
    const sinOsc = v.filter(x => x.oscap && x.oscap !== 'listo'); if (sinOsc.length) malo.push(`<b>${sinOsc.length}</b> necesitan OpenSCAP (${[...new Set(sinOsc.map(x => OSC[x.oscap] || x.oscap))].join(', ')}): fallarán con el aviso, sin cambiar nada.`);
    const sinVal = v.filter(x => !x.oscap); if (sinVal.length) msg.push(`<b>${sinVal.length}</b> sin validar OpenSCAP: se revisa al entrar.`);
    if (apl) {
      const sinSim = v.filter(x => !JSON.parse(x.sims || '[]').includes(firma));
      if (sinSim.length) malo.push(`<b>${sinSim.length}</b> sin simulación vigente de este perfil (tal como está): ${sinSim.slice(0, 6).map(x => esc(x.nombre)).join(', ')}${sinSim.length > 6 ? '…' : ''}. Simúlalos primero.`);
      if (v.length > 1 && o.dataset.canario !== '1') malo.push('Este perfil no se ha aplicado en ningún servidor: primero aplícalo en <b>uno</b> (canario).');
      msg.push('Se respalda /etc en Shikata, se aplica con <code>oscap --remediate</code>, se valida sshd/sudo/fstab y se mide de nuevo con el perfil completo. No se reinicia nada.');
    } else msg.push('Solo lectura: evalúa el perfil y lista qué reglas se corregirían. No cambia nada.');
    const box = el('mAviso'); box.className = 'alert small mt-3 mb-0 ' + (malo.length ? (apl ? 'alert-danger' : 'alert-warning') : 'alert-info');
    box.innerHTML = [...malo, ...msg].join('<br>');
    el('mGo').className = 'btn ' + (apl ? 'btn-danger' : 'btn-primary');
    el('mGo').innerHTML = apl ? '<i class="bi bi-lightning-charge me-1"></i>Aplicar' : '<i class="bi bi-eye me-1"></i>Simular';
    el('mGo').disabled = apl && malo.some(m => m.includes('Simúlalos') || m.includes('canario'));
  };
  ['mPerfil', 'moSim', 'moApl'].forEach(i => el(i).addEventListener('change', revisar));
  el('btnCis').addEventListener('click', () => {
    const v = [...SEL.values()];
    el('mN').textContent = v.length;
    el('mLista').innerHTML = v.map(x => `<span class="badge ${x.prod === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)} <span class="opacity-75">RHEL ${esc(x.ver)}</span></span>`).join('');
    el('moSim').checked = true; el('mProdOk').checked = false; el('mConf').value = ''; el('mCrq').value = ''; revisar(); mod.show();
  });
  el('fCis').addEventListener('submit', e => {
    const apl = el('moApl').checked;
    if (!el('mProd').classList.contains('d-none') && !el('mProdOk').checked) { e.preventDefault(); el('mProdOk').focus(); return; }
    if (apl && !['APLICAR', 'APPLY'].includes(el('mConf').value.trim().toUpperCase())) { e.preventDefault(); el('mConf').focus(); el('mConf').classList.add('is-invalid'); return; }
    el('selHid').innerHTML = [...SEL.keys()].map(id => `<input type="hidden" name="servidores[]" value="${Number(id)}">`).join('');
    el('mGo').disabled = true; el('mGo').insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>');
  });
  cuenta();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
