<?php
use App\Services\Salud;
$tab = 'general'; require __DIR__ . '/_tabs.php';
$okU = array_filter($ult, fn($e) => $e['estado'] === 'ok');
$n = ['CRIT' => count(array_filter($okU, fn($e) => $e['peor'] === 'CRIT')), 'WARN' => count(array_filter($okU, fn($e) => $e['peor'] === 'WARN')),
      'OK' => count(array_filter($okU, fn($e) => in_array($e['peor'], ['OK', 'INFO'], true))), 'ERROR' => count($ult) - count($okU)];
$sinSudo = count(array_filter($okU, fn($e) => !$e['root']));
$qs = fn(array $x) => '/salud?' . http_build_query(array_filter($x + ['f' => $f, 'rev' => $rev]));
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay un healthcheck en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/salud/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>

<div class="row g-3 mb-3">
  <?php foreach ([['', 'heart-pulse', count($ult), 'Servidores revisados', 'primary'], ['CRIT', 'x-octagon', $n['CRIT'], 'Con críticos', 'danger'],
                 ['WARN', 'exclamation-triangle', $n['WARN'], 'Con advertencias', 'warning'], ['ERROR', 'plug', $n['ERROR'], 'Sin respuesta', 'secondary']] as [$k, $i, $v, $t, $c]): ?>
    <div class="col-6 col-lg-3"><a href="<?= $k ? $qs(['f' => $f === $k ? null : $k]) : '/salud' ?>" class="text-decoration-none text-reset">
      <div class="sg-kpi <?= $f === $k && $k ? 'border border-2 border-' . $c : '' ?>"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i>
        <div><div class="v"><?= number_format($v) ?></div><div class="t"><?= $t ?></div></div></div></a></div>
  <?php endforeach ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-pie-chart me-2"></i>Cómo están los servidores</div>
    <div class="p-3"><div id="gEst"></div><span id="txtSano" hidden>bien</span>
      <?php if ($sinSudo): ?><div class="small text-body-secondary mt-3"><i class="bi bi-info-circle me-1"></i><?= $sinSudo ?> se revisaron sin sudo: lo que necesita root (mensajes del kernel, estado del cluster) puede salir «sin permiso».</div><?php endif ?>
      <?php if ($nuevos): ?>
        <div class="mt-3 small"><div class="fw-semibold text-danger mb-1"><i class="bi bi-lightning-charge-fill me-1"></i><?= count($nuevos) ?> crítico(s) nuevo(s) desde el healthcheck anterior</div>
          <?php foreach (array_slice($nuevos, 0, 8) as $x): ?><div><a href="/salud/servidor?id=<?= (int) $x['servidor_id'] ?>" class="fw-semibold"><?= e($x['host']) ?></a> · <?= e($x['revision']) ?> <span class="text-body-secondary"><?= e((string) $x['valor']) ?></span></div><?php endforeach ?>
          <?= count($nuevos) > 8 ? '<div class="text-body-secondary">+' . (count($nuevos) - 8) . ' más</div>' : '' ?></div>
      <?php endif ?></div></div></div>
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header d-flex"><span><i class="bi bi-bar-chart me-2"></i>Qué falla más</span><small class="ms-auto text-body-secondary">servidores · clic para filtrar</small></div><div class="p-3"><div id="gRev"></div></div></div></div>
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-graph-up me-2"></i>Tendencia por healthcheck</div><div class="p-3"><div id="gTen"></div></div></div></div>
</div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span>
    <?php if ($f || $rev): ?><span class="badge text-bg-primary fw-normal"><?= e($f ? Salud::est($f)[0] : '') ?><?= $f && $rev ? ' · ' : '' ?><?= e($rev) ?> <a href="/salud" class="text-white ms-1" aria-label="Quitar filtro"><i class="bi bi-x-lg"></i></a></span><?php endif ?>
    <small class="text-body-secondary" id="selCuenta"></small>
    <?php if (puede('operador')): ?><button type="button" class="btn btn-sm btn-primary ms-auto" id="btnSal" disabled><i class="bi bi-heart-pulse me-1"></i>Revisar salud</button><?php endif ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="50" id="tSal">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th>
      <th>Servidor</th><th>Sitio</th><th>Estado</th><th>Hallazgos</th><th>Encendido</th><th>Revisado</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $u = $ult[$s['id']] ?? null; $ok = $u && $u['estado'] === 'ok'; $m = $malos[$s['id']] ?? [];
      usort($m, fn($a, $b) => Salud::peso($b['estado']) <=> Salud::peso($a['estado'])); ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><?php if (!$s['motivo']): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" aria-label="Marcar <?= e($s['hostname']) ?>"><?php endif ?></td>
        <td><a class="fw-semibold text-decoration-none" href="/salud/servidor?id=<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></a><?= $s['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?>
          <div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td data-order="<?= $u ? Salud::peso($u['peor']) : -1 ?>"><?= !$u ? '<span class="text-body-tertiary">sin revisar</span>' : ($ok ? $bEst($u['peor'] === 'INFO' ? 'OK' : $u['peor']) : $bEst('ERROR')) ?></td>
        <td style="white-space:normal;max-width:560px">
          <?php if ($u && !$ok): ?><span class="text-body-secondary"><?= e(mb_strimwidth((string) $u['error'], 0, 160, '…')) ?></span><?php endif ?>
          <?php foreach (array_slice($m, 0, 5) as $x): ?><span class="badge <?= $x['estado'] === 'CRIT' ? 'text-bg-danger' : 'text-bg-warning text-dark' ?> fw-normal me-1 mb-1" title="<?= e((string) $x['detalle']) ?>"><?= e($x['revision']) ?><?= $x['valor'] !== null && $x['valor'] !== '' ? ': ' . e(mb_strimwidth((string) $x['valor'], 0, 40, '…')) : '' ?></span><?php endforeach ?>
          <?= count($m) > 5 ? '<span class="text-body-secondary">+' . (count($m) - 5) . '</span>' : '' ?></td>
        <td data-order="<?= (int) ($u['uptime'] ?? -1) ?>"><?= $ok && $u['uptime'] !== null ? e(intdiv((int) $u['uptime'], 86400) . ' d') : '' ?></td>
        <td data-order="<?= e($u['fecha'] ?? '') ?>"><?php if ($u): ?><a href="/salud/corrida?id=<?= (int) $u['corrida_id'] ?>" class="text-decoration-none"><?= fecha($u['fecha'], true) ?></a>
          <?= $ok && !$u['root'] ? '<i class="bi bi-person text-body-secondary ms-1" title="Revisado sin sudo"></i>' : '' ?><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3"><div class="card-header"><i class="bi bi-clock-history me-2"></i>Healthchecks recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): ?><tr><td><a href="/salud/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td><td><?= e($c['estado']) ?></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr><?php endforeach ?>
  </tbody></table></div>
<?php endif ?>

<?php $modoDef = 'todo'; require __DIR__ . '/_lanzar.php'; ?>
<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id);
  <?php $totS = $n['CRIT'] + $n['WARN'] + $n['OK'] + $n['ERROR']; ?>
  SG.montar(el('gEst'), 'dona', {titulo: 'Servidores por estado', vacio: 'Marca servidores y dale «Revisar salud».',
    centro: {valor: '<?= $totS ? round($n['OK'] / $totS * 100) : 0 ?> %', texto: document.getElementById('txtSano').textContent}, items: [
    {label: 'Crítico', value: <?= $n['CRIT'] ?>, color: 'var(--sg-crit)', href: '/salud?f=CRIT'}, {label: 'Advertencia', value: <?= $n['WARN'] ?>, color: 'var(--sg-warn)', href: '/salud?f=WARN'},
    {label: 'Bien', value: <?= $n['OK'] ?>, color: 'var(--sg-ok)', href: '/salud?f=OK'}, {label: 'Sin respuesta', value: <?= $n['ERROR'] ?>, color: 'var(--sg-neutro)', href: '/salud?f=ERROR'}]});
  SG.montar(el('gRev'), 'barrasH', {titulo: 'Revisiones con problemas', serie: 'Servidores', vacio: 'Sin críticos ni advertencias (o aún no hay healthchecks).',
    items: <?= json_encode(array_map(fn($k, $v) => ['label' => $k, 'value' => $v['CRIT'] + $v['WARN'], 'color' => $v['CRIT'] ? 'var(--sg-crit)' : 'var(--sg-warn)',
      'nota' => $v['CRIT'] . ' en crítico · ' . $v['WARN'] . ' en advertencia', 'href' => '/salud?rev=' . rawurlencode($k)], array_keys(array_slice($porRev, 0, 12, true)), array_slice($porRev, 0, 12, true)), JSON_UNESCAPED_UNICODE) ?>});
  SG.montar(el('gTen'), 'columnas', {titulo: 'Servidores por estado en cada healthcheck', vacio: 'Cada healthcheck agrega una columna.',
    x: <?= json_encode(array_map(fn($t) => '#' . $t['id'] . ' ' . substr($t['inicio'], 5, 5), $tend)) ?>,
    series: [{nombre: 'Crítico', color: 'var(--sg-crit)', vals: <?= json_encode(array_map('intval', array_column($tend, 'crit'))) ?>},
             {nombre: 'Advertencia', color: 'var(--sg-warn)', vals: <?= json_encode(array_map('intval', array_column($tend, 'warn'))) ?>},
             {nombre: 'Bien', color: 'var(--sg-ok)', vals: <?= json_encode(array_map('intval', array_column($tend, 'ok'))) ?>},
             {nombre: 'Sin respuesta', color: 'var(--sg-neutro)', vals: <?= json_encode(array_map('intval', array_column($tend, 'err'))) ?>}]});
  const btn = el('btnSal'); if (!btn) return;
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tSal') ? jQuery('#tSal').DataTable() : null;
  const SEL = new Map();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; btn.disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {id: c.value, ...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  btn.addEventListener('click', () => salLanzar([...SEL.values()]));
  cuenta();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
