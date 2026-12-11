<?php
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
$aplicar = ($par['modo'] ?? '') === 'aplicar';
$vivo = in_array($c['estado'], ['en_cola', 'corriendo'], true);
$lista = function (?string $j) use ($cat) {
    $ids = json_decode((string) $j, true) ?: [];
    if (!$ids) return '<span class="text-body-tertiary">—</span>';
    $h = '<details><summary>' . count($ids) . ' regla(s)</summary><ul class="mb-0 ps-3">';
    foreach ($ids as $i) { $r = $cat[$i] ?? null; $h .= '<li>' . ($r ? '<code>' . e((string) (end($r['cis'])[0] ?? '')) . '</code> ' . e($r['titulo']) : '<code>' . e($i) . '</code>') . '</li>'; }
    return $h . '</ul></details>';
};
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex align-items-center mb-3">
    <div><h5 class="mb-0"><i class="bi bi-<?= $aplicar ? 'lightning-charge text-danger' : 'eye text-primary' ?> me-2"></i><?= $aplicar ? 'Aplicar' : 'Simular' ?> CIS #<?= (int) $c['id'] ?> · <span class="text-body-secondary"><?= e($p['nombre'] ?? $par['perfil'] ?? '') ?></span></h5>
      <small class="text-body-secondary">lanzó <?= e($c['usuario']) ?> · <?= fecha($c['inicio'], true) ?><?= !empty($par['crq']) ? ' · CRQ ' . e($par['crq']) : '' ?> · <?= $aplicar ? 'cambia la configuración (respaldo de /etc antes)' : 'solo lectura' ?></small></div>
    <span class="badge ms-auto fs-6" id="est"><?= e($c['estado']) ?></span><?php include __DIR__ . '/../corridas/_cancelar.php' ?>
  </div>
  <div id="barra"></div>
  <div class="d-flex justify-content-between small text-body-secondary mt-1"><span id="fase"></span><span id="pctTxt"></span></div>
</div>

<?php if ($vivo): ?>
<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-hdd-stack me-2"></i>Servidores</div>
  <div class="list-group list-group-flush" id="hosts"><div class="list-group-item small text-body-secondary"><span class="spinner-border spinner-border-sm me-2"></span>Preparando…</div></div>
</div>
<?php else: ?>
<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-list-check me-2"></i>Resultado por servidor</div>
  <table class="table table-sm align-middle mb-0 small">
    <thead class="table-light"><tr><th>Servidor</th><th>Estado</th>
      <?php if ($aplicar): ?><th>Corregidas</th><th>Sin corregir</th><th>CIS después</th><th>Respaldo /etc</th><?php else: ?><th>Cumple hoy</th><th>Se corregirían</th><th>Fallan sin remediación</th><?php endif ?><th>Avisos</th></tr></thead>
    <tbody>
    <?php foreach ($apl as $a): $av = json_decode((string) $a['avisos'], true) ?: []; ?>
      <tr>
        <td><b><?= e($a['host']) ?></b> <span class="badge text-bg-light border">RHEL <?= (int) $a['ver'] ?></span></td>
        <td><?= ['ok' => '<span class="badge text-bg-success">' . ($aplicar ? 'aplicado' : 'simulado') . '</span>', 'restaurado' => '<span class="badge text-bg-warning">restaurado</span>'][$a['estado']] ?? '<span class="badge text-bg-danger">error</span>' ?>
          <?= $a['error'] ? '<div class="text-danger" style="max-width:420px;white-space:normal">' . e(mb_strimwidth($a['error'], 0, 400, '…')) . '</div>' : '' ?></td>
        <?php if ($aplicar): ?>
          <td><?= $lista($a['corregidas']) ?></td><td><?= $lista($a['fallidas']) ?></td>
          <td><?= $a['pct_despues'] !== null ? '<a href="/csd/servidor?id=' . (int) $a['servidor_id'] . '&m=' . (int) $a['medicion_id'] . '"><b>' . e($a['pct_despues']) . ' %</b></a> <a class="small" href="/csd/reporte?id=' . (int) $a['medicion_id'] . '" target="_blank">reporte</a>' : '—' ?></td>
          <td><?= $a['respaldo'] && puede('admin') ? '<a href="/admin/cis/respaldo?id=' . (int) $a['id'] . '"><i class="bi bi-download me-1"></i>etc.tgz</a>' : ($a['respaldo'] ? 'guardado' : '—') ?></td>
        <?php else: ?>
          <td><?= $a['pct_antes'] !== null ? e($a['pct_antes']) . ' %' : '—' ?></td><td><?= $lista($a['por_corregir']) ?></td><td><?= $lista($a['fallidas']) ?></td>
        <?php endif ?>
        <td style="max-width:320px;white-space:normal" class="text-body-secondary"><?= implode('<br>', array_map('e', $av)) ?></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$apl): ?><tr><td colspan="8" class="text-body-secondary">Sin resultados (revisa la bitácora).</td></tr><?php endif ?>
    </tbody>
  </table>
  <?php if (!$aplicar && $apl && puede('admin')): ?><p class="small px-3 py-2 mb-0 border-top"><i class="bi bi-arrow-right-circle me-1"></i>Si la lista te late, regresa a <a href="/cis">Servidores</a>, marca <b>uno</b> de estos y usa <b>Aplicar</b> (canario); después el resto en bloques.</p><?php endif ?>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex"><span><i class="bi bi-terminal me-2"></i>Bitácora</span><a class="ms-auto small" href="/cis">← Aplicar CIS</a></div>
  <pre id="log" class="m-0 p-3 small" style="max-height:40vh;overflow:auto;background:#0b1220;color:#cbd5e1"><?= e((string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")) ?: 'Esperando…' ?></pre>
  <div class="card-footer small" id="res"><?= e(error_humano($c['resumen'])) ?></div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const id = <?= (int) $c['id'] ?>, $ = x => document.getElementById(x), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const colores = {en_cola: 'secondary', corriendo: 'primary', terminada: 'success', fallida: 'danger', cancelada: 'warning'};
  const ESTH = {'en espera': ['secondary', 'hourglass', 'En espera'], revisando: ['primary', 'arrow-repeat', 'Trabajando'], listo: ['success', 'check-circle-fill', 'Terminado'], error: ['danger', 'x-circle-fill', 'Sin conexión']};
  let vivoAntes = <?= $vivo ? 'true' : 'false' ?>;
  async function tick() {
    let r; try { r = await (await fetch('/cis/progreso?id=' + id, {headers: {'X-Requested-With': 'fetch'}})).json(); } catch (e) { return setTimeout(tick, 4000); }
    const p = r.p, est = r.estado, vivo = est === 'corriendo' || est === 'en_cola';
    $('est').className = 'badge ms-auto fs-6 text-bg-' + (colores[est] || 'secondary'); $('est').textContent = est;
    $('barra').innerHTML = atlBarra(p, est, 22);
    $('fase').textContent = vivo ? (p.fase || 'Preparando…') : '';
    $('pctTxt').textContent = p.total ? p.procesadas + ' de ' + p.total + ' servidores' : '';
    if ($('hosts') && (p.hosts || []).length) $('hosts').innerHTML = p.hosts.map(h => {
      const [col, ico, txt] = ESTH[h.estado] || ESTH['en espera'];
      return `<div class="list-group-item"><div class="d-flex align-items-center gap-2 small mb-1"><i class="bi bi-${ico} text-${col}"></i><b>${esc(h.nombre)}</b><code class="small">${esc(h.ip)}</code>
        <span class="badge text-bg-${col} bg-opacity-75">${txt}</span><span class="ms-auto text-body-secondary">${h.pct} %</span></div>${atlBarra({pct: h.pct}, h.estado === 'error' ? 'fallida' : (vivo ? 'corriendo' : 'terminada'), 8)}
        <div class="small text-body-secondary mt-1 text-truncate">${h.tarea ? '<i class="bi bi-caret-right-fill me-1"></i>' + esc(h.tarea) : '&nbsp;'}</div></div>`;
    }).join('');
    const lg = $('log'), abajo = lg.scrollTop + lg.clientHeight >= lg.scrollHeight - 20;
    lg.textContent = r.log || 'Esperando…'; if (abajo) lg.scrollTop = lg.scrollHeight;
    $('res').textContent = r.resumen || '';
    if (vivo) setTimeout(tick, 2000); else if (vivoAntes) location.reload();
  }
  tick();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
