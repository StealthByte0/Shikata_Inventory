<?php
use App\Core\Auth;
use App\Services\{Dependencias, Programador, Salud};
$puede = Auth::puede('operador');
$estC = ['terminada' => 'success', 'fallida' => 'danger', 'cancelada' => 'warning', 'corriendo' => 'primary', 'en_cola' => 'secondary'];
$tipos = Programador::TIPOS;
?>
<?php if (!$latido['vivo']): ?>
<div class="alert alert-warning">
  <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>El programador no está corriendo<?= $latido['ultimo'] ? ' (última vuelta: ' . fecha($latido['ultimo'], true) . ')' : '' ?>.</div>
  <div class="small">Las programaciones solo se lanzan si el programador corre cada minuto. Agrega esta línea al crontab del usuario que corre Shikata (<code>crontab -e</code>):</div>
  <pre class="small bg-body-tertiary border rounded p-2 mt-2 mb-0 user-select-all"><?= e($latido['linea']) ?></pre>
</div>
<?php endif ?>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="text-body-secondary small"><i class="bi bi-info-circle me-1"></i>Shikata lanza estas corridas sola según su horario. Todas son de <b>solo lectura</b>. Producción queda fuera salvo que la incluyas con autorización.
    <?php if ($latido['vivo']): ?><span class="badge text-bg-success-subtle text-success-emphasis border ms-1"><i class="bi bi-check-circle me-1"></i>Programador activo</span><?php endif ?></div>
  <?php if ($puede): ?><button class="btn btn-primary btn-sm ms-auto" onclick="progEditar()"><i class="bi bi-plus-lg me-1"></i>Nueva programación</button><?php endif ?>
</div>

<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-calendar-check me-2"></i>Programaciones</div>
  <?php if (!$progs): ?>
    <div class="p-4 text-center text-body-secondary">
      <i class="bi bi-calendar-plus fs-1 d-block mb-2"></i>Todavía no hay programaciones.
      <div class="small mt-1">Ideas para empezar: el <b>inventario completo</b> cada domingo en la madrugada, el <b>healthcheck</b> de lunes a viernes antes de que entre la gente y la <b>auditoría de cuentas</b> cada lunes para ver qué vence en la semana.</div>
    </div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Nombre</th><th>Qué corre</th><th>Cuándo</th><th>A qué servidores</th><th>Usuario</th><th>Próxima</th><th>Última</th><th class="text-end"></th></tr></thead>
    <tbody>
    <?php foreach ($progs as $p): $t = $tipos[$p['tipo']] ?? [$p['tipo'], 'question', '', false]; ?>
      <tr class="<?= $p['activo'] ? '' : 'opacity-50' ?>">
        <td class="fw-semibold"><?= e($p['nombre']) ?><?php if (!$p['activo']): ?> <span class="badge text-bg-secondary fw-normal">en pausa</span><?php endif ?>
          <?php if ($p['notas']): ?><div class="small text-body-secondary fw-normal"><?= e($p['notas']) ?></div><?php endif ?></td>
        <td><i class="bi bi-<?= $t[1] ?> me-1 text-primary"></i><?= e($t[0]) ?>
          <?php $par = json_decode((string) $p['parametros'], true) ?: []; if ($p['tipo'] === 'sal'): ?><div class="small text-body-secondary"><?= e(Salud::MODOS[$par['modo'] ?? 'todo'] ?? '') ?><?= !empty($par['sudo']) ? ' · con sudo' : ' · sin sudo' ?></div><?php endif ?></td>
        <td><?= e($p['horario']) ?><div class="small text-body-secondary font-monospace"><?= e($p['cron']) ?></div></td>
        <td><?= e($p['alcance_txt']) ?>
          <?php if ($p['n_obj'] !== null): ?><div class="small text-body-secondary"><?= number_format($p['n_obj']) ?> hoy<?= $p['n_fuera'] ? ' · ' . $p['n_fuera'] . ' de producción fuera' : '' ?></div><?php endif ?>
          <?php if ($p['incluir_prod']): ?><span class="badge text-bg-danger fw-normal"><i class="bi bi-shield-exclamation me-1"></i>incluye producción</span><?php endif ?></td>
        <td class="small"><?= $p['cred_nombre'] ? e($p['cred_nombre']) . '<div class="text-body-secondary">' . e($p['cred_usuario']) . '</div>' : '<span class="text-body-secondary">la que ya entró a cada uno</span>' ?></td>
        <td class="small text-nowrap"><?php if (!$p['activo']): ?>—<?php elseif ($p['pendiente_desde']): ?><span class="badge text-bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>en espera</span><?php else: ?><?= fecha($p['proxima'], true) ?><?php endif ?></td>
        <td class="small"><?php if ($p['ultima_ejecucion']): ?><?= fecha($p['ultima_ejecucion'], true) ?>
            <?php if ($p['ultima_corrida_id']): ?> <a href="<?= e(Programador::urlCorrida($p['tipo'], (int) $p['ultima_corrida_id'])) ?>" class="badge text-bg-<?= $estC[$p['corrida_estado']] ?? 'secondary' ?> text-decoration-none">#<?= (int) $p['ultima_corrida_id'] ?> <?= e($p['corrida_estado']) ?></a><?php endif ?>
            <div class="text-body-secondary" style="max-width:260px"><?= e(mb_substr((string) $p['ultimo_resultado'], 0, 120)) ?></div>
          <?php else: ?><span class="text-body-secondary">nunca</span><?php endif ?></td>
        <td class="text-end text-nowrap"><?php if ($puede): ?>
          <form method="post" action="/programaciones/ahora" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-primary" title="Correr ahora"><i class="bi bi-play-fill"></i></button></form>
          <button class="btn btn-sm btn-outline-secondary" title="Editar" onclick='progEditar(<?= e(json_encode(['id' => (int) $p['id'], 'nombre' => $p['nombre'], 'tipo' => $p['tipo'], 'cron' => $p['cron'], 'credencial_id' => $p['credencial_id'], 'incluir_prod' => (int) $p['incluir_prod'], 'notas' => $p['notas'], 'parametros' => json_decode((string) $p['parametros'], true) ?: new stdClass, 'alcance' => json_decode((string) $p['alcance'], true) ?: ['modo' => 'todos']])) ?>)'><i class="bi bi-pencil"></i></button>
          <form method="post" action="/programaciones/activar" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-<?= $p['activo'] ? 'warning' : 'success' ?>" title="<?= $p['activo'] ? 'Pausar' : 'Activar' ?>"><i class="bi bi-<?= $p['activo'] ? 'pause-fill' : 'play-circle' ?>"></i></button></form>
          <button class="btn btn-sm btn-outline-danger" title="Borrar" onclick="progBorrar(<?= (int) $p['id'] ?>, <?= e(json_encode($p['nombre'])) ?>)"><i class="bi bi-trash"></i></button>
        <?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody></table></div>
  <?php endif ?>
</div>

<?php if ($corridas): ?>
<div class="atl-card">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Últimas corridas programadas</div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>#</th><th>Programación</th><th>Estado</th><th>Resumen</th><th>Inicio</th><th>Fin</th></tr></thead>
    <tbody><?php foreach ($corridas as $c): ?>
      <tr style="cursor:pointer" onclick="location='<?= e(Programador::urlCorrida($c['tipo'], (int) $c['id'])) ?>'"><td><?= (int) $c['id'] ?></td><td><?= e($c['prog']) ?></td>
        <td><span class="badge text-bg-<?= $estC[$c['estado']] ?? 'secondary' ?>"><?= e($c['estado']) ?></span></td>
        <td class="small"><?= e(mb_substr(error_humano($c['resumen']), 0, 160)) ?></td><td class="small text-nowrap"><?= fecha($c['inicio'], true) ?></td><td class="small text-nowrap"><?= fecha($c['fin'], true) ?></td></tr>
    <?php endforeach ?></tbody></table></div>
</div>
<?php endif ?>

<?php if ($puede): ?>
<!-- Nueva / editar -->
<div class="modal fade" id="mProg" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content">
<form method="post" action="/programaciones/guardar" id="fProg"><?= csrf_field() ?><input type="hidden" name="id" id="pId">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-calendar-check text-primary me-2"></i><span id="pTit">Nueva programación</span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label fw-semibold" for="pTipo">Qué se corre</label>
        <select class="form-select" name="tipo" id="pTipo"><?php foreach ($tipos as $k => $t): ?><option value="<?= $k ?>"><?= e($t[0]) ?></option><?php endforeach ?></select>
        <div class="form-text" id="pTipoD"></div></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="pNom">Nombre</label><input class="form-control" name="nombre" id="pNom" maxlength="80" placeholder="Ej. Inventario semanal"></div>

      <div class="col-12 d-none" id="pOptSal"><div class="row g-2">
        <div class="col-md-6"><label class="form-label small mb-1" for="pSalModo">Qué revisar</label>
          <select class="form-select form-select-sm" name="sal_modo" id="pSalModo"><?php foreach (Salud::MODOS as $k => $t): ?><option value="<?= $k ?>"><?= e($t) ?></option><?php endforeach ?></select></div>
        <div class="col-md-6 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="sal_sudo" value="1" id="pSalSudo" checked><label class="form-check-label small" for="pSalSudo">Usar sudo donde la credencial lo permita</label></div></div>
      </div></div>
      <div class="col-12 d-none" id="pOptDep"><div class="row g-2">
        <div class="col-md-6"><label class="form-label small mb-1" for="pDepMue">Fotos por servidor (una cada 30 s)</label>
          <select class="form-select form-select-sm" name="dep_muestras" id="pDepMue"><?php foreach (Dependencias::MUESTRAS as $k => $t): ?><option value="<?= $k ?>"><?= e($t) ?></option><?php endforeach ?></select></div>
        <div class="col-md-6 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="dep_sudo" value="1" id="pDepSudo" checked><label class="form-check-label small" for="pDepSudo">Usar sudo donde la credencial lo permita (para ver el proceso)</label></div></div>
      </div></div>
      <div class="col-md-6 d-none" id="pOptCsd"><label class="form-label small mb-1" for="pEst">Estándar</label>
        <select class="form-select form-select-sm" name="estandar_id" id="pEst"><option value="">El que esté escogido en la cuenta</option><?php foreach ($estandares as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['nombre']) ?></option><?php endforeach ?></select></div>

      <div class="col-12"><label class="form-label fw-semibold">Cuándo</label>
        <div class="d-flex flex-wrap gap-1 mb-2"><?php foreach (Programador::PLANTILLAS as $t => $c): ?><button type="button" class="btn btn-sm btn-outline-secondary py-0" data-cron="<?= e($c) ?>"><?= e($t) ?></button><?php endforeach ?></div>
        <div class="input-group"><span class="input-group-text font-monospace small">cron</span><input class="form-control font-monospace" name="cron" id="pCron" value="0 2 * * 0" required autocomplete="off">
          <span class="input-group-text small text-body-secondary">min · hora · día · mes · día-sem</span></div>
        <div class="small mt-1" id="pCronTxt"></div></div>

      <div class="col-12" id="pAlc"><label class="form-label fw-semibold">A qué servidores</label>
        <div class="d-flex flex-wrap gap-3 mb-2"><?php foreach (Programador::ALCANCES as $k => $t): ?>
          <div class="form-check"><input class="form-check-input" type="radio" name="alcance" value="<?= $k ?>" id="pA_<?= $k ?>" <?= $k === 'todos' ? 'checked' : '' ?>><label class="form-check-label" for="pA_<?= $k ?>"><?= e($t) ?></label></div>
        <?php endforeach ?></div>
        <div class="pAv d-none" data-a="sitios"><div class="d-flex flex-wrap gap-2"><?php foreach ($sitios as $k => $n): ?>
          <label class="btn btn-sm btn-outline-primary"><input type="checkbox" class="form-check-input me-1" name="valores_sitios[]" value="<?= e($k) ?>"><?= e($n) ?> <span class="text-body-secondary">(<?= (int) ($porSitio[$k] ?? 0) ?>)</span></label><?php endforeach ?></div></div>
        <div class="pAv d-none" data-a="ambientes"><div class="d-flex flex-wrap gap-2"><?php foreach ($porAmb as $k => $n): ?>
          <label class="btn btn-sm btn-outline-primary"><input type="checkbox" class="form-check-input me-1" name="valores_ambientes[]" value="<?= e($k) ?>"><?= e($k === '-' ? 'Sin ambiente' : ($amb[$k]['nombre'] ?? $k)) ?> <span class="text-body-secondary">(<?= (int) $n ?>)</span></label><?php endforeach ?></div></div>
        <div class="pAv d-none" data-a="lista">
          <input class="form-control form-control-sm mb-2" id="pBus" placeholder="Filtrar por nombre…">
          <div id="pLista" class="border rounded p-2" style="max-height:180px;overflow:auto"></div>
          <div class="form-text"><span id="pListaN">0</span> marcados</div></div>
        <div class="form-text">Con «todos», «por sitio» o «por ambiente» los servidores nuevos entran solos en la siguiente corrida.</div>
      </div>
      <div class="col-12 d-none" id="pAlcInv"><div class="alert alert-light border small mb-0"><i class="bi bi-info-circle me-1"></i><span id="pAlcInvT">El inventario completo barre todos los vCenter y conexiones de GCP activos de la cuenta y recolecta el SO de sus servidores.</span></div></div>

      <div class="col-md-6" id="pCredBox"><label class="form-label fw-semibold" for="pCred">Usuario para entrar</label>
        <select class="form-select" name="credencial_id" id="pCred"><option value="">La que ya entró a cada servidor (automático)</option>
          <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?><?= $c['become'] === 'ninguno' ? ' (sin sudo)' : '' ?></option><?php endforeach ?></select>
        <div class="form-text">Un usuario fijo de servicio hace que la corrida no dependa de quién la programó.</div></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="pNotas">Notas</label><input class="form-control" name="notas" id="pNotas" maxlength="500" placeholder="Para qué es, quién la pidió…"></div>

      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="incluir_prod" value="1" id="pProd"><label class="form-check-label" for="pProd">Incluir servidores de <b>producción</b></label></div>
        <div id="pProdOk" class="alert alert-danger small mt-2 mb-0 d-none"><div class="mb-1"><i class="bi bi-shield-exclamation me-1"></i>Cada vez que corra entrará a producción (solo lectura). Queda en la bitácora.</div>
          <div class="form-check"><input class="form-check-input" type="checkbox" name="prod_ok" value="1" id="pProdChk"><label class="form-check-label" for="pProdChk">Tengo autorización para entrar a producción con esta frecuencia</label></div></div></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="pGo"><i class="bi bi-check-lg me-1"></i>Guardar</button></div>
</form></div></div></div>

<!-- Confirmar borrado -->
<div class="modal fade" id="mProgDel" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/programaciones/borrar"><?= csrf_field() ?><input type="hidden" name="id" id="pDelId">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-trash text-danger me-2"></i>Borrar programación</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">¿Borrar «<b id="pDelN"></b>»? Ya no se lanzará; sus corridas anteriores se quedan en el historial.<div class="small text-body-secondary mt-2">Si solo quieres detenerla un tiempo, usa <i class="bi bi-pause-fill"></i> Pausar.</div></div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger"><i class="bi bi-trash me-1"></i>Borrar</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const TIPOS = <?= json_encode(array_map(fn($t) => ['d' => $t[2], 's' => $t[3]], $tipos)) ?>, CAND = <?= json_encode($cand) ?>;
  let mod, modDel, marcados = new Set(), tCron;
  const tipo = () => {
    const t = el('pTipo').value; el('pTipoD').textContent = TIPOS[t].d;
    el('pOptSal').classList.toggle('d-none', t !== 'sal'); el('pOptCsd').classList.toggle('d-none', t !== 'csd'); el('pOptDep').classList.toggle('d-none', t !== 'dep');
    el('pAlc').classList.toggle('d-none', !TIPOS[t].s); el('pAlcInv').classList.toggle('d-none', TIPOS[t].s);
    el('pCredBox').classList.toggle('d-none', ['pqc', 'respaldo'].includes(t));
    el('pAlcInvT').dataset.inv ??= el('pAlcInvT').innerHTML;
    el('pAlcInvT').innerHTML = t === 'respaldo' ? 'El respaldo no entra a ningún servidor: copia la base de datos, las llaves y la configuración de Shikata y los cifra para las llaves de <b>Administración → Respaldos cifrados</b>.' : el('pAlcInvT').dataset.inv;
  };
  const alcance = () => { const a = document.querySelector('input[name=alcance]:checked').value; document.querySelectorAll('.pAv').forEach(x => x.classList.toggle('d-none', x.dataset.a !== a)); };
  const lista = () => {
    const q = el('pBus').value.trim().toLowerCase();
    el('pLista').innerHTML = CAND.filter(s => !q || s.n.toLowerCase().includes(q) || marcados.has(String(s.id))).slice(0, 400).map(s =>
      `<div class="form-check"><input class="form-check-input" type="checkbox" name="valores_lista[]" value="${s.id}" id="pS${s.id}" ${marcados.has(String(s.id)) ? 'checked' : ''}><label class="form-check-label small" for="pS${s.id}">${esc(s.n)}${s.p ? ' <span class="badge text-bg-danger fw-normal">prod</span>' : ''}</label></div>`).join('')
      || '<div class="small text-body-secondary">Nada coincide.</div>';
    el('pListaN').textContent = marcados.size;
  };
  const cron = () => {
    clearTimeout(tCron);
    tCron = setTimeout(async () => {
      const r = await (await fetch('/programaciones/horario?cron=' + encodeURIComponent(el('pCron').value))).json().catch(() => ({ok: false, error: 'sin respuesta'}));
      el('pCronTxt').innerHTML = r.ok ? `<i class="bi bi-check-circle text-success me-1"></i><b>${esc(r.texto)}</b> <span class="text-body-secondary">· próximas: ${r.proximas.map(esc).join(' · ')}</span>`
                                      : `<i class="bi bi-x-circle text-danger me-1"></i>${esc(r.error)}`;
    }, 250);
  };
  el('pTipo').addEventListener('change', tipo);
  document.querySelectorAll('input[name=alcance]').forEach(x => x.addEventListener('change', alcance));
  el('pBus').addEventListener('input', lista);
  el('pLista').addEventListener('change', e => { if (e.target.checked) marcados.add(e.target.value); else marcados.delete(e.target.value); el('pListaN').textContent = marcados.size; });
  el('pCron').addEventListener('input', cron);
  document.querySelectorAll('[data-cron]').forEach(b => b.addEventListener('click', () => { el('pCron').value = b.dataset.cron; cron(); }));
  el('pProd').addEventListener('change', () => { el('pProdOk').classList.toggle('d-none', !el('pProd').checked); el('pProdChk').checked = false; });
  el('fProg').addEventListener('submit', e => {
    if (el('pProd').checked && !el('pProdChk').checked) { e.preventDefault(); el('pProdChk').focus(); return; }
    // los marcados que el filtro esconde también se mandan
    el('pLista').querySelectorAll('input[type=hidden]').forEach(x => x.remove());
    marcados.forEach(v => { if (!el('pS' + v)) el('pLista').insertAdjacentHTML('beforeend', `<input type="hidden" name="valores_lista[]" value="${Number(v)}">`); });
    el('pGo').disabled = true;
  });
  window.progEditar = (p = null) => {
    mod ??= new bootstrap.Modal(el('mProg'));
    el('pTit').textContent = p ? 'Editar programación' : 'Nueva programación';
    el('pId').value = p?.id ?? ''; el('pNom').value = p?.nombre ?? ''; el('pTipo').value = p?.tipo ?? 'completo'; el('pCron').value = p?.cron ?? '0 2 * * 0';
    el('pCred').value = p?.credencial_id ?? ''; el('pNotas').value = p?.notas ?? '';
    el('pSalModo').value = p?.parametros?.modo ?? 'todo'; el('pSalSudo').checked = p ? !!Number(p.parametros?.sudo ?? 1) : true; el('pEst').value = p?.parametros?.estandar_id ?? '';
    el('pDepMue').value = p?.parametros?.muestras ?? 6; el('pDepSudo').checked = p ? !!Number(p.parametros?.sudo ?? 1) : true;
    const a = p?.alcance ?? {modo: 'todos', valores: []};
    el('pA_' + (a.modo || 'todos')).checked = true;
    document.querySelectorAll('input[name="valores_sitios[]"], input[name="valores_ambientes[]"]').forEach(x => x.checked = (a.valores || []).map(String).includes(x.value) && x.name.includes(a.modo));
    marcados = new Set(a.modo === 'lista' ? (a.valores || []).map(String) : []); el('pBus').value = ''; lista();
    el('pProd').checked = !!Number(p?.incluir_prod ?? 0); el('pProdOk').classList.toggle('d-none', !el('pProd').checked); el('pProdChk').checked = false;
    el('pGo').disabled = false; tipo(); alcance(); cron(); mod.show();
  };
  window.progBorrar = (id, n) => { modDel ??= new bootstrap.Modal(el('mProgDel')); el('pDelId').value = id; el('pDelN').textContent = n; modDel.show(); };
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
<?php endif ?>
