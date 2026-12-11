<?php $tipos = ['vmware' => 'Barrido VMware', 'recoleccion' => 'Recolección del SO', 'completo' => 'VMware + SO', 'barrido' => 'Barrido de cambios (VMware + GCP)', 'equipos' => 'Equipos por IP', 'gcp' => 'Barrido GCP']; ?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex align-items-center mb-3">
    <div><h5 class="mb-0"><?= e($tipos[$c['tipo']] ?? $c['tipo']) ?></h5><small class="text-body-secondary">lanzó <?= e($c['usuario']) ?> · <?= fecha($c['inicio'], true) ?></small></div>
    <span class="badge ms-auto fs-6" id="est"><?= e($c['estado']) ?></span><?php include __DIR__ . '/../corridas/_cancelar.php' ?>
  </div>
  <div id="barra"></div>
  <div class="d-flex justify-content-between small text-body-secondary mt-1"><span id="fase"></span><span id="pctTxt"></span></div>
  <div class="row g-2 mt-2">
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Recolectadas</small><b id="sOk" class="text-success">—</b></div></div>
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Procesadas</small><b id="sProc">—</b></div></div>
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Tiempo</small><b id="sSeg">—</b></div></div>
    <div class="col-6 col-md-3"><div class="atl-stat"><small>Falta aprox.</small><b id="sEta">—</b></div></div>
  </div>
  <div id="loteBox" class="mt-3 d-none">
    <div class="d-flex justify-content-between small"><span><i class="bi bi-layers me-1"></i>Lote actual: <span id="loteNom"></span></span><span id="loteTxt"></span></div>
    <div id="loteBarra" class="mt-1"></div>
  </div>
</div>
<?php if ($cambios): $porTipo = []; foreach ($cambios as $k) $porTipo[$k['tipo']][] = $k; ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex"><span><i class="bi bi-activity me-2"></i>Cambios contra el barrido anterior (<?= count($cambios) ?>)</span><a class="ms-auto small" href="/cambios?periodo=todo">Historial completo</a></div>
  <div class="p-3">
    <?php foreach ($porTipo as $t => $lista): ?>
      <details class="mb-2" <?= count($porTipo) <= 3 ? 'open' : '' ?>><summary><?= cambio_badge($t) ?> <b><?= count($lista) ?></b></summary>
        <ul class="small mb-0 mt-1">
          <?php foreach (array_slice($lista, 0, 200) as $k): ?><li><?= $k['srv_id'] ? '<a href="/servidores/ver?id=' . $k['srv_id'] . '">' . e($k['vm_nombre']) . '</a>' : '<b>' . e($k['vm_nombre']) . '</b>' ?>
            <?php if ($k['antes'] !== null || $k['despues'] !== null): ?><span class="text-body-secondary"><?= e($k['antes']) ?></span><?= $k['antes'] !== null && $k['despues'] !== null ? ' → ' : ' ' ?><?= e($k['despues']) ?><?php endif ?></li><?php endforeach ?>
          <?php if (count($lista) > 200): ?><li><a href="/cambios?periodo=ultimo&tipo=<?= e($t) ?>">y <?= count($lista) - 200 ?> más…</a></li><?php endif ?>
        </ul></details>
    <?php endforeach ?>
  </div>
</div>
<?php endif ?>
<div class="atl-card">
  <div class="card-header d-flex"><span><i class="bi bi-terminal me-2"></i>Bitácora</span>
    <span class="ms-auto small"><a href="/sin-acceso">Sin acceso</a> · <a href="/servidores">Servidores</a></span></div>
  <pre id="log" class="m-0 p-3 small" style="max-height:45vh;overflow:auto;background:#0b1220;color:#cbd5e1"><?= e($log ?: 'Esperando…') ?></pre>
  <div class="card-footer small" id="res"><?= e(error_humano($c['resumen'])) ?></div>
</div>
<p class="mt-2"><a href="/corridas">← Historial</a></p>
<?php ob_start() ?>
<script>
const colores = {en_cola: 'secondary', corriendo: 'primary', terminada: 'success', fallida: 'danger', cancelada: 'warning'};
const $ = id => document.getElementById(id);
function pinta(estado, p) {
  $('est').className = 'badge ms-auto fs-6 text-bg-' + (colores[estado] || 'secondary'); $('est').textContent = estado;
  $('barra').innerHTML = atlBarra(p, estado, 22);
  $('fase').textContent = estado === 'corriendo' ? (p.fase || 'Trabajando…') : '';
  $('pctTxt').textContent = p.total ? p.procesadas + ' de ' + p.total + ' VMs' : '';
  $('sOk').textContent = p.total ? p.ok + ' / ' + p.total : (p.ok ?? '—');
  $('sProc').textContent = p.total ? p.procesadas : '—';
  $('sSeg').textContent = atlTiempo(p.segundos);
  $('sEta').textContent = estado === 'corriendo' ? (p.eta != null ? atlTiempo(p.eta) : 'calculando…') : '—';
  const l = p.lote;
  if (l && estado === 'corriendo') {
    $('loteBox').classList.remove('d-none'); $('loteNom').textContent = p.fase || '';
    const lp = l.hechos != null && l.total ? Math.floor(l.hechos * 100 / l.total) : null;
    $('loteTxt').textContent = (l.hechos != null ? l.hechos + ' de ' + l.total + ' terminadas · ' : l.total + ' VMs · ') + l.ok + ' ok';
    $('loteBarra').innerHTML = atlBarra({pct: lp}, 'corriendo', 8);
  } else $('loteBox').classList.add('d-none');
}
pinta(<?= json_encode($c['estado']) ?>, <?= json_encode($prog) ?>);
(function poll() {
  if (!['en_cola', 'corriendo'].includes($('est').textContent)) return;
  setTimeout(async () => {
    try {
      const r = await (await fetch('/corridas/ver?id=<?= (int) $c['id'] ?>&json=1')).json();
      const l = $('log'), abajo = l.scrollTop + l.clientHeight >= l.scrollHeight - 20;
      l.textContent = r.log || 'Esperando…'; if (abajo) l.scrollTop = l.scrollHeight;
      $('res').textContent = r.resumen || ''; pinta(r.estado, r.prog || {});
    } catch (e) {}
    poll();
  }, 2500);
})();
</script>
<?php $scripts = ob_get_clean() ?>
