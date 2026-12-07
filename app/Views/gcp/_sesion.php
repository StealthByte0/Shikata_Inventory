<?php
/*
 * Inicio de sesión de Google por conexión (modal + JS). Uso en una vista:
 *   - Un contenedor de estado:  <span data-gses="ID"></span>   (se llena solo: vigente / vencida / sin sesión)
 *   - Un botón:                 <button type="button" class="gSesBtn" data-id="ID" data-cuenta="correo">…</button>
 *   - require __DIR__ . '/../gcp/_sesion.php';   y al final:  $scripts = ($scripts ?? '') . $jsSesion;
 */
?>
<div class="modal fade" id="mSes" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-google me-2 text-info"></i>Iniciar sesión de Google</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div id="sPaso1"><span class="spinner-border spinner-border-sm me-2"></span>Preparando el inicio de sesión…</div>
    <div id="sPaso2" class="d-none">
      <p class="mb-2"><b>1.</b> Abre la liga e inicia sesión con <b id="sCuenta"></b>:</p>
      <a id="sUrl" class="btn btn-primary w-100 mb-3" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1"></i>Abrir inicio de sesión de Google</a>
      <p class="mb-2"><b>2.</b> Al terminar, Google muestra un <b>código de verificación</b>. Cópialo y pégalo aquí:</p>
      <input id="sCod" class="form-control font-monospace" autocomplete="off" spellcheck="false" placeholder="4/0Ab…">
      <div class="form-text">Tienes 10 minutos. La sesión se guarda solo para esta conexión (no toca el gcloud del servidor ni otras conexiones).</div>
    </div>
    <div id="sRes" class="mt-3"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button><button type="button" id="sGo" class="btn btn-success d-none"><i class="bi bi-check-lg me-1"></i>Confirmar código</button></div>
</div></div></div>
<div class="modal fade" id="mPrb" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-plug me-2 text-info"></i>Probar conexión <span id="pNomG" class="text-body-secondary fw-normal"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div id="pResG"></div>
    <div class="form-text mt-2">No cambia nada ni manda contraseñas: la prueba del túnel solo pregunta a sshd qué métodos acepta (no cuenta para faillock).</div></div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>
<?php ob_start() ?>
<script>
(() => {
  const csrf = <?= json_encode(csrf_token()) ?>, el = id => document.getElementById(id), m = new bootstrap.Modal(el('mSes'));
  const esc = t => { const d = document.createElement('div'); d.textContent = t ?? ''; return d.innerHTML; };
  const post = async (url, datos) => { const fd = new FormData(); fd.append('_csrf', csrf); for (const k in datos) fd.append(k, datos[k]);
    try { return await (await fetch(url, {method: 'POST', body: fd})).json(); } catch (e) { return {ok: false, msg: 'No hubo respuesta del servidor.'}; } };
  let actual = null;
  // Estado de cada conexión que aparezca en la página
  const pintar = async () => {
    const cajas = [...document.querySelectorAll('[data-gses]')]; if (!cajas.length) return;
    cajas.forEach(c => c.innerHTML = '<span class="spinner-border spinner-border-sm text-secondary"></span>');
    let r; try { r = await (await fetch('/gcp/sesion')).json(); } catch (e) { return; }
    const por = Object.fromEntries(r.conexiones.map(s => [s.id, s]));
    cajas.forEach(c => { const s = por[c.dataset.gses]; if (!s) { c.innerHTML = ''; return; }
      const quien = s.tipo === 'service_account' ? 'service account ' : '';
      c.innerHTML = s.valida ? '<span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>Sesión vigente</span> <span class="text-body-secondary">(' + quien + esc(s.cuenta) + ')</span>'
                             : '<span class="text-warning-emphasis"><i class="bi bi-exclamation-triangle-fill me-1"></i>' + esc(s.error || 'Sin sesión') + '</span>' + (s.cuenta ? ' <span class="text-body-secondary">(' + quien + esc(s.cuenta) + ')</span>' : '');
      document.querySelectorAll('.gSesBtn[data-id="' + s.id + '"]').forEach(b => { b.classList.toggle('d-none', s.tipo === 'service_account' || !r.puede);
        b.classList.toggle('btn-warning', !s.valida); b.classList.toggle('btn-outline-secondary', s.valida); b.innerHTML = '<i class="bi bi-google me-1"></i>' + (s.valida ? 'Renovar sesión' : 'Iniciar sesión'); });
    });
  };
  // Probar conexión: pasos con su resultado
  const mP = new bootstrap.Modal(el('mPrb'));
  document.addEventListener('click', async ev => {
    const b = ev.target.closest('.gPrbBtn'); if (!b) return;
    ev.preventDefault(); el('pNomG').textContent = '· ' + (b.dataset.nombre || '');
    el('pResG').innerHTML = '<div class="d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>Probando… (gcloud, identidad, permisos y túnel IAP: puede tardar hasta un minuto)</div>';
    mP.show(); b.disabled = true;
    const r = await post('/conexiones/gcp/probar', {id: b.dataset.id}); b.disabled = false;
    if (!r.pasos) { el('pResG').innerHTML = '<div class="alert alert-danger mb-0">' + esc(r.msg || 'No se pudo probar.') + '</div>'; return; }
    const ic = ok => ok === null ? '<i class="bi bi-dash-circle text-secondary"></i>' : (ok ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-x-circle-fill text-danger"></i>');
    el('pResG').innerHTML = '<div class="alert alert-' + (r.ok ? 'success' : 'danger') + ' py-2"><b>' + (r.ok ? '¡Todo bien! La conexión está lista para barrer.' : 'Hay un problema: revisa el paso en rojo.') + '</b></div>'
      + '<ul class="list-group">' + r.pasos.map(p => '<li class="list-group-item d-flex gap-2"><span class="fs-5">' + ic(p.ok) + '</span><div><b>' + esc(p.paso) + '</b><div class="small text-body-secondary">' + esc(p.msg) + '</div></div></li>').join('') + '</ul>';
    pintar();
  });
  document.addEventListener('click', async ev => {
    const b = ev.target.closest('.gSesBtn'); if (!b) return;
    ev.preventDefault(); actual = b.dataset.id;
    el('sPaso2').classList.add('d-none'); el('sPaso1').classList.remove('d-none'); el('sGo').classList.add('d-none'); el('sRes').innerHTML = ''; el('sCod').value = '';
    el('sCuenta').textContent = b.dataset.cuenta || 'la cuenta de la conexión';
    m.show();
    const r = await post('/gcp/sesion/iniciar', {id: actual});
    el('sPaso1').classList.add('d-none');
    if (!r.ok) { el('sRes').innerHTML = '<div class="alert alert-danger mb-0">' + esc(r.msg) + '</div>'; return; }
    el('sUrl').href = r.url; el('sPaso2').classList.remove('d-none'); el('sGo').classList.remove('d-none'); el('sCod').focus();
  });
  el('sCod').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); el('sGo').click(); } });
  el('sGo').addEventListener('click', async () => {
    const go = el('sGo'), res = el('sRes');
    go.disabled = true; res.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Validando el código con Google…';
    const r = await post('/gcp/sesion/codigo', {id: actual, codigo: el('sCod').value}); go.disabled = false;
    res.innerHTML = '<div class="alert alert-' + (r.ok ? 'success' : 'danger') + ' mb-0"><i class="bi bi-' + (r.ok ? 'check-circle-fill' : 'x-circle-fill') + ' me-1"></i>' + esc(r.msg) + '</div>';
    if (r.ok) { go.classList.add('d-none'); el('sPaso2').classList.add('d-none'); pintar(); }
  });
  el('mSes').addEventListener('hidden.bs.modal', () => { if (actual && !el('sGo').classList.contains('d-none')) post('/gcp/sesion/cancelar', {id: actual}); });
  pintar();
})();
</script>
<?php $jsSesion = ob_get_clean() ?>
