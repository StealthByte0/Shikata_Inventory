<?php
use App\Services\Accesos;
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
$vivo = in_array($c['estado'], ['en_cola', 'corriendo'], true);
$num = fn($n, $cls) => $n ? '<span class="badge text-bg-' . $cls . '">' . (int) $n . '</span>' : '<span class="text-body-tertiary">0</span>';
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex align-items-center mb-3">
    <div><h5 class="mb-0"><i class="bi bi-person-lock text-primary me-2"></i>Auditoría de accesos #<?= (int) $c['id'] ?></h5>
      <small class="text-body-secondary">lanzó <?= e($c['usuario']) ?> · <?= fecha($c['inicio'], true) ?> · usuario para entrar: <b><?= $cred ? e($cred['nombre']) . ' (' . e($cred['usuario']) . ')' : 'el que ya entró a cada servidor' ?></b> · solo lectura<?= !empty($par['sfit']) ? ' · con SFIT' : '' ?></small></div>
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
    <thead class="table-light"><tr><th>Servidor</th><th>Estado</th><th>Cuentas</th><th>Llegan a root</th><th>Críticos</th><th>Altos</th><th>Por definir</th><th>Vencidas</th><th>Por vencer</th><th>sudo-auditor</th><th>SFIT</th></tr></thead>
    <tbody>
    <?php foreach ($esc as $x): $ok = $x['estado'] === 'ok'; $st = $x['sfit_estado'] ?: 'no_corrido'; ?>
      <tr>
        <td><a class="fw-semibold text-decoration-none" href="/accesos/servidor?id=<?= (int) $x['servidor_id'] ?>&e=<?= (int) $x['id'] ?>"><?= e($x['host']) ?></a></td>
        <td><?= $ok ? '<span class="badge text-bg-success">revisado</span>' : '<span class="badge text-bg-danger">error</span>' ?>
          <?= !$ok && $x['error'] ? '<div class="text-danger" style="max-width:420px;white-space:normal">' . e(mb_strimwidth($x['error'], 0, 400, '…')) . '</div>' : '' ?></td>
        <?php if ($ok): ?>
          <td><?= (int) $x['cuentas'] ?></td><td><?= $num($x['root_total'], 'danger') ?></td><td><?= $num($x['criticos'], 'danger') ?></td><td><?= $num($x['altos'], 'warning') ?></td><td><?= $num($x['revisar'], 'primary') ?></td>
          <td><?= $num($x['vencidas'], 'danger') ?></td><td><?= $num($x['por_vencer'], 'warning') ?></td>
          <td><?php $sa = $x['sa_estado'] ?: 'no_corrido'; [$t, $col, $ic] = Accesos::AUDITOR[$sa]; ?><span class="badge text-bg-<?= $col ?><?= $col === 'light' ? ' border' : '' ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?></span>
            <?= $x['sa_error'] !== null && $sa !== 'error' ? '<span class="text-body-secondary ms-1">' . (int) $x['sa_error'] . ' E · ' . (int) $x['sa_warning'] . ' W</span>' : '' ?>
            <?= $sa === 'error' ? '<div class="text-body-secondary" style="max-width:300px;white-space:normal">' . e((string) $x['sa_detalle']) . '</div>' : '' ?></td>
          <td><?php [$t, $col, $ic] = Accesos::SFIT[$st]; ?><span class="badge text-bg-<?= $col ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?></span>
            <?= $x['sfit_error'] !== null && $st !== 'error' ? '<span class="text-body-secondary ms-1">' . (int) $x['sfit_error'] . ' E · ' . (int) $x['sfit_warning'] . ' W</span>' : '' ?>
            <?= $x['sfit_detalle'] ? '<div class="text-body-secondary" style="max-width:300px;white-space:normal">' . e($x['sfit_detalle']) . '</div>' : '' ?></td>
        <?php else: ?><td colspan="9"></td><?php endif ?>
      </tr>
    <?php endforeach ?>
    <?php if (!$esc): ?><tr><td colspan="10" class="text-body-secondary">Sin resultados (revisa la bitácora).</td></tr><?php endif ?>
    </tbody>
  </table>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex"><span><i class="bi bi-terminal me-2"></i>Bitácora</span><a class="ms-auto small" href="/accesos">← Cuentas y sudo</a></div>
  <pre id="log" class="m-0 p-3 small" style="max-height:40vh;overflow:auto;background:#0b1220;color:#cbd5e1"><?= e((string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")) ?: 'Esperando…' ?></pre>
  <div class="card-footer small" id="res"><?= e(error_humano($c['resumen'])) ?></div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const id = <?= (int) $c['id'] ?>, $ = x => document.getElementById(x), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const colores = {en_cola: 'secondary', corriendo: 'primary', terminada: 'success', fallida: 'danger', cancelada: 'warning'};
  const ESTH = {'en espera': ['secondary', 'hourglass', 'En espera'], revisando: ['primary', 'arrow-repeat', 'Revisando'], listo: ['success', 'check-circle-fill', 'Listo'], error: ['danger', 'x-circle-fill', 'Sin conexión']};
  let vivoAntes = <?= $vivo ? 'true' : 'false' ?>;
  async function tick() {
    let r; try { r = await (await fetch('/accesos/progreso?id=' + id, {headers: {'X-Requested-With': 'fetch'}})).json(); } catch (e) { return setTimeout(tick, 4000); }
    if (!r.ok) return;
    const p = r.p, est = r.estado, vivo = est === 'corriendo' || est === 'en_cola';
    $('est').className = 'badge ms-auto fs-6 text-bg-' + (colores[est] || 'secondary'); $('est').textContent = est;
    $('barra').innerHTML = atlBarra(p, est, 22);
    $('fase').textContent = vivo ? (p.fase || 'Preparando…') : '';
    $('pctTxt').textContent = p.total ? p.procesadas + ' de ' + p.total + ' servidores' + (p.eta ? ' · faltan ~' + Math.ceil(p.eta / 60) + ' min' : '') : '';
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
