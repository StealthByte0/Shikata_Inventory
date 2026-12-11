<?php $tab = 'resultados'; require __DIR__ . '/_tabs.php'; ?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex align-items-center mb-3">
    <div><h5 class="mb-0"><i class="bi bi-shield-check text-primary me-2"></i><?= e($que ?? 'Medición') ?> #<?= (int) $c['id'] ?><?= !empty($estC) ? ' · <span class="text-body-secondary">' . e($estC['nombre']) . '</span>' : '' ?></h5>
      <small class="text-body-secondary">lanzó <?= e($c['usuario']) ?> · <?= fecha($c['inicio'], true) ?> · ReporteCsd v5 (solo lectura)</small></div>
    <span class="badge ms-auto fs-6" id="est"><?= e($c['estado']) ?></span><?php include __DIR__ . '/../corridas/_cancelar.php' ?>
  </div>
  <div id="barra"></div>
  <div class="d-flex justify-content-between small text-body-secondary mt-1"><span id="fase"></span><span id="pctTxt"></span></div>
  <div class="row g-2 mt-2">
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Medidos</small><b id="sOk" class="text-success">—</b></div></div>
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Promedio</small><b id="sProm">—</b></div></div>
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Tiempo</small><b id="sSeg">—</b></div></div>
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Falta aprox.</small><b id="sEta">—</b></div></div>
  </div>
</div>
<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-hdd-stack me-2"></i>Servidores</div>
  <div class="list-group list-group-flush" id="hosts"><div class="list-group-item small text-body-secondary"><span class="spinner-border spinner-border-sm me-2"></span>Preparando…</div></div>
</div>
<div class="atl-card">
  <div class="card-header d-flex"><span><i class="bi bi-terminal me-2"></i>Bitácora</span><a class="ms-auto small" href="/csd">← Cumplimiento CSD</a></div>
  <pre id="log" class="m-0 p-3 small" style="max-height:40vh;overflow:auto;background:#0b1220;color:#cbd5e1">Esperando…</pre>
  <div class="card-footer small" id="res"><?= e(error_humano($c['resumen'])) ?></div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const id = <?= (int) $c['id'] ?>, $ = x => document.getElementById(x), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const colores = {en_cola: 'secondary', corriendo: 'primary', terminada: 'success', fallida: 'danger', cancelada: 'warning'};
  const colPct = p => p >= 90 ? 'success' : (p >= 80 ? 'warning' : 'danger');
  const ESTH = {'en espera': ['secondary', 'hourglass', 'En espera'], revisando: ['primary', 'arrow-repeat', 'Revisando'], listo: ['success', 'check-circle-fill', 'Terminado'], error: ['danger', 'x-circle-fill', 'Sin conexión']};
  async function tick() {
    let r; try { r = await (await fetch('/csd/progreso?id=' + id, {headers: {'X-Requested-With': 'fetch'}})).json(); } catch (e) { return setTimeout(tick, 4000); }
    const p = r.p, est = r.estado, vivo = est === 'corriendo' || est === 'en_cola';
    $('est').className = 'badge ms-auto fs-6 text-bg-' + (colores[est] || 'secondary'); $('est').textContent = est;
    $('barra').innerHTML = atlBarra(p, est, 22);
    $('fase').textContent = vivo ? (p.fase || 'Preparando…') : '';
    $('pctTxt').textContent = p.total ? p.procesadas + ' de ' + p.total + ' servidores' : '';
    const med = Object.fromEntries((r.mediciones || []).map(m => [m.servidor_id, m]));
    const oks = (r.mediciones || []).filter(m => m.estado === 'ok');
    $('sOk').textContent = p.total ? oks.length + ' / ' + p.total : '—';
    $('sProm').innerHTML = oks.length ? `<span class="text-${colPct(oks.reduce((a, m) => a + +m.pct, 0) / oks.length)}">${(oks.reduce((a, m) => a + +m.pct, 0) / oks.length).toFixed(1)} %</span>` : '—';
    $('sSeg').textContent = atlTiempo(p.segundos);
    $('sEta').textContent = vivo ? (p.eta != null ? atlTiempo(p.eta) : 'calculando…') : '—';
    const hs = p.hosts || [];
    if (hs.length) $('hosts').innerHTML = hs.map(h => {
      const m = med[h.id]; let e = h.estado; if (m) e = m.estado === 'ok' ? 'listo' : 'error'; else if (!vivo && e !== 'listo') e = 'error';
      const [col, ico, txt] = ESTH[e] || ESTH['en espera'];
      const fin = m && m.estado === 'ok' ? `<a href="/csd/servidor?id=${h.id}" class="fw-bold text-${colPct(+m.pct)} text-decoration-none">${(+m.pct).toFixed(1)} %</a> <small class="text-body-secondary">${m.pass} de ${m.evaluables}</small>`
                : (m ? `<small class="text-danger" title="${esc(m.error)}">${esc(String(m.error || '').slice(0, 90))}</small>` : `<small class="text-body-secondary">${h.pct} %</small>`);
      const barra = atlBarra({pct: m ? 100 : h.pct}, m ? (m.estado === 'ok' ? 'terminada' : 'fallida') : (e === 'error' ? 'fallida' : (vivo ? 'corriendo' : 'terminada')), 8);
      return `<div class="list-group-item"><div class="d-flex align-items-center gap-2 small mb-1">
          <i class="bi bi-${ico} text-${col}${e === 'revisando' ? ' atl-gira' : ''}"></i><b>${esc(h.nombre)}</b><code class="small">${esc(h.ip)}</code>
          <span class="badge text-bg-${col} bg-opacity-75">${txt}</span><span class="ms-auto">${fin}</span></div>${barra}
          <div class="small text-body-secondary mt-1 text-truncate">${!m && e === 'revisando' && h.tarea ? '<i class="bi bi-caret-right-fill me-1"></i>' + esc(h.tarea) : '&nbsp;'}</div></div>`;
    }).join('');
    const lg = $('log'), abajo = lg.scrollTop + lg.clientHeight >= lg.scrollHeight - 20;
    lg.textContent = r.log || 'Esperando…'; if (abajo) lg.scrollTop = lg.scrollHeight;
    $('res').textContent = r.resumen || '';
    if (vivo) setTimeout(tick, 2000);
  }
  tick();
})();
</script>
<style>@keyframes atlgira{to{transform:rotate(360deg)}}.atl-gira{display:inline-block;animation:atlgira 1.2s linear infinite}</style>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
