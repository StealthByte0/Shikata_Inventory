<?php
use App\Services\Postcuantico as PQ;
$vivo = in_array($c['estado'], ['en_cola', 'corriendo'], true);
$num = fn($n, $cls) => $n ? '<span class="badge text-bg-' . $cls . '">' . (int) $n . '</span>' : '<span class="text-body-tertiary">0</span>';
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex align-items-center mb-3">
    <div><h5 class="mb-0"><i class="bi bi-shield-lock text-primary me-2"></i>Preparación postcuántica #<?= (int) $c['id'] ?></h5>
      <small class="text-body-secondary"><?= $c['usuario'] ? 'lanzó ' . e($c['usuario']) : 'programada' ?> · <?= fecha($c['inicio'], true) ?> · solo lectura, sin iniciar sesión</small></div>
    <span class="badge ms-auto fs-6" id="est"><?= e($c['estado']) ?></span><?php include __DIR__ . '/../corridas/_cancelar.php' ?>
  </div>
  <div id="barra"></div>
  <div class="d-flex justify-content-between small text-body-secondary mt-1"><span id="fase"></span><span id="pctTxt"></span></div>
</div>

<?php if (!$vivo): ?>
<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-list-check me-2"></i>Resultado por servidor</div>
  <table class="table table-sm align-middle mb-0 small atl-izq">
    <thead class="table-light"><tr><th>Servidor</th><th>SSH</th><th>Nivel</th><th>Intercambio que usa Shikata</th><th>Débiles</th></tr></thead>
    <tbody>
    <?php foreach ($esc as $x): [$t, $cl] = PQ::NIVELES[$x['nivel']]; $d = json_decode((string) $x['debiles'], true) ?: []; ?>
      <tr>
        <td><a class="fw-semibold text-decoration-none" href="/postcuantico/servidor?id=<?= (int) $x['servidor_id'] ?>"><?= e($x['host']) ?></a> <code class="small"><?= e($x['ip']) ?></code></td>
        <td><?= $x['version'] ? 'OpenSSH ' . e($x['version']) : '' ?></td>
        <td><span class="badge text-bg-<?= $cl ?><?= $cl === 'warning' ? ' text-dark' : '' ?>"><?= e($t) ?></span></td>
        <td class="font-monospace"><?= $x['estado'] === 'ok' ? e((string) $x['negociado']) : '<span class="text-danger">' . e((string) $x['error']) . '</span>' ?></td>
        <td><?= $x['estado'] === 'ok' ? ($d ? '<span class="badge text-bg-danger-subtle text-danger-emphasis border border-danger-subtle">' . count($d) . '</span>' : '<i class="bi bi-check-lg text-success"></i>') : '' ?></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$esc): ?><tr><td colspan="5" class="text-body-secondary">Sin resultados (revisa la bitácora).</td></tr><?php endif ?>
    </tbody>
  </table>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex"><span><i class="bi bi-terminal me-2"></i>Bitácora</span><a class="ms-auto small" href="/postcuantico">← Preparación postcuántica</a></div>
  <pre id="log" class="m-0 p-3 small" style="max-height:40vh;overflow:auto;background:#0b1220;color:#cbd5e1"><?= e((string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")) ?: 'Esperando…' ?></pre>
  <div class="card-footer small" id="res"><?= e(error_humano($c['resumen'])) ?></div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const id = <?= (int) $c['id'] ?>, $ = x => document.getElementById(x), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const colores = {en_cola: 'secondary', corriendo: 'primary', terminada: 'success', fallida: 'danger', cancelada: 'warning'};
  let vivoAntes = <?= $vivo ? 'true' : 'false' ?>;
  async function tick() {
    let r; try { r = await (await fetch('/postcuantico/progreso?id=' + id, {headers: {'X-Requested-With': 'fetch'}})).json(); } catch (e) { return setTimeout(tick, 4000); }
    if (!r.ok) return;
    const p = r.p, est = r.estado, vivo = est === 'corriendo' || est === 'en_cola';
    $('est').className = 'badge ms-auto fs-6 text-bg-' + (colores[est] || 'secondary'); $('est').textContent = est;
    $('barra').innerHTML = atlBarra(p, est, 22);
    $('fase').textContent = vivo ? (p.fase || 'Preparando…') : '';
    $('pctTxt').textContent = p.total ? p.procesadas + ' de ' + p.total + ' servidores' + (p.eta ? ' · faltan ~' + Math.ceil(p.eta / 60) + ' min' : '') : '';
    const lg = $('log'), abajo = lg.scrollTop + lg.clientHeight >= lg.scrollHeight - 20;
    lg.textContent = r.log || 'Esperando…'; if (abajo) lg.scrollTop = lg.scrollHeight;
    $('res').textContent = r.resumen || '';
    if (vivo) setTimeout(tick, 2000); else if (vivoAntes) location.reload();
  }
  tick();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
