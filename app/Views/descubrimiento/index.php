<?php
use App\Services\Descubrimiento;
$tab = 'servidores'; require __DIR__ . '/_tabs.php'; require __DIR__ . '/_comp.php';
$okUlt = array_filter($ult, fn($e) => $e['estado'] === 'ok');
$apps = array_filter($prods, fn($p) => in_array($p['categoria'], Descubrimiento::APLICATIVO, true));
$agentes = array_filter($prods, fn($p) => in_array($p['categoria'], ['Monitoreo', 'Seguridad', 'Gestión', 'Respaldo'], true));
$sinClas = array_sum(array_column($okUlt, 'sin_clasificar'));
$porCat = []; foreach ($apps as $p) $porCat[$p['categoria']][] = $p;
$top = array_slice(array_values(array_filter($apps, fn($p) => $p['categoria'] !== 'Aplicación Java')), 0, 999);
usort($top, fn($a, $b) => count($b['srv']) <=> count($a['srv']));
$pill = fn($p) => '<a class="badge rounded-pill text-bg-light border fw-normal text-decoration-none me-1 mb-1" href="/descubrimiento/componentes?producto=' . rawurlencode($p['producto']) . '" title="'
    . e(implode(', ', array_keys(array_slice($p['versiones'], 0, 6, true))) ?: 'sin versión') . '">' . e($p['producto']) . ' <b>' . count($p['srv']) . '</b></a>';
// Gráficas: estado de las instancias, servidores por categoría, versiones de los productos clave y cobertura de agentes
$nSrv = max(1, count($okUlt));
$estInst = ['corriendo' => 0, 'detenido' => 0, 'instalado' => 0];
foreach ($apps as $p) foreach ($estInst as $k => $_) $estInst[$k] += $p[$k];
$srvCat = []; foreach ($apps as $p) foreach ($p['srv'] as $sid => $_) $srvCat[$p['categoria']][$sid] = 1;
$srvCat = array_map('count', $srvCat); arsort($srvCat);
$conVer = array_values(array_filter($prods, fn($p) => count($p['versiones']) > 1 && in_array($p['categoria'], [...Descubrimiento::APLICATIVO, 'Runtime'], true) && $p['categoria'] !== 'Aplicación Java'));
usort($conVer, fn($a, $b) => count($b['srv']) <=> count($a['srv']));
$conVer = array_slice($conVer, 0, 6);
$cobertura = array_map(fn($p) => ['label' => $p['producto'], 'value' => round(100 * count($p['srv']) / $nSrv, 1), 'nota' => count($p['srv']) . ' de ' . count($okUlt) . ' servidores · ' . $p['corriendo'] . ' corriendo',
    'href' => '/descubrimiento/componentes?producto=' . rawurlencode($p['producto'])], array_values($agentes));
usort($cobertura, fn($a, $b) => $b['value'] <=> $a['value']);
$cobertura = array_slice($cobertura, 0, 14);
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay un descubrimiento en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/descubrimiento/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>

<div class="row g-3 mb-3">
  <?php foreach ([['hdd-stack', count($okUlt), 'Servidores descubiertos', 'primary', ''], ['boxes', count($apps), 'Productos de aplicación distintos', 'info', '/descubrimiento/componentes'],
                 ['play-circle', array_sum(array_column($apps, 'corriendo')), 'Instancias corriendo', 'success', '/descubrimiento/componentes'],
                 ['question-circle', $sinClas, 'Procesos sin clasificar', 'secondary', '/descubrimiento/componentes?categoria=' . rawurlencode('Sin clasificar')]] as [$i, $n, $t, $c, $h]): ?>
    <div class="col-6 col-lg-3"><<?= $h ? 'a href="' . $h . '"' : 'div' ?> class="text-decoration-none text-reset"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= number_format($n) ?></div><div class="t"><?= $t ?></div></div></div></<?= $h ? 'a' : 'div' ?>></div>
  <?php endforeach ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-7"><div class="atl-card h-100"><div class="card-header d-flex"><span><i class="bi bi-boxes me-2"></i>Qué hay en la flota</span><small class="ms-auto text-body-secondary">número = servidores · clic para ver dónde</small></div>
    <div class="p-3 small">
      <?php foreach (Descubrimiento::CATEGORIAS as $cat => [$ico, $col]): if (empty($porCat[$cat])) continue; ?>
        <div class="d-flex gap-2 mb-2"><div class="text-body-secondary text-nowrap" style="min-width:190px"><?= $badgeCat($cat) ?></div>
          <div class="flex-grow-1"><?php foreach (array_slice($porCat[$cat], 0, $cat === 'Aplicación Java' ? 12 : 40) as $p) echo $pill($p) ?>
            <?php if (count($porCat[$cat]) > 12 && $cat === 'Aplicación Java'): ?><a class="small" href="/descubrimiento/componentes?categoria=<?= rawurlencode($cat) ?>">+<?= count($porCat[$cat]) - 12 ?> más</a><?php endif ?></div></div>
      <?php endforeach ?>
      <?php if (!$porCat): ?><div class="text-body-secondary">Aún no hay descubrimientos. Marca servidores abajo y dale <b>Descubrir software</b>.</div><?php endif ?>
      <?php if ($agentes): ?>
        <hr class="my-2"><div class="d-flex gap-2"><div class="text-body-secondary text-nowrap" style="min-width:190px"><i class="bi bi-shield-check me-1"></i>Agentes</div>
          <div class="flex-grow-1"><?php foreach ($agentes as $p) echo $pill($p) ?></div></div>
      <?php endif ?>
    </div></div></div>
  <div class="col-xl-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-bar-chart me-2"></i>En más servidores</div><div class="p-3"><div id="gTop"></div></div></div></div>
</div>

<?php if ($okUlt): ?>
<div class="row g-3 mb-3">
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-activity me-2"></i>Aplicaciones: corriendo o no</div>
    <div class="p-3"><div id="gEstI"></div><div class="mt-4" id="gCat"></div></div></div></div>
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header d-flex"><span><i class="bi bi-tags me-2"></i>Versiones en la flota</span><small class="ms-auto text-body-secondary">instancias por versión</small></div>
    <div class="p-3"><?php foreach ($conVer as $i => $p): ?><div class="mb-3"><div class="small fw-semibold mb-1"><a class="text-reset text-decoration-none" href="/descubrimiento/componentes?producto=<?= rawurlencode($p['producto']) ?>"><?= e($p['producto']) ?></a>
      <span class="text-body-secondary fw-normal"><?= count($p['versiones']) ?> versiones</span></div><div id="gVer<?= $i ?>"></div></div><?php endforeach ?>
      <?php if (!$conVer): ?><div class="text-body-secondary small">Sin productos con varias versiones.</div><?php endif ?></div></div></div>
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header d-flex"><span><i class="bi bi-shield-check me-2"></i>Cobertura de agentes</span><small class="ms-auto text-body-secondary">% de servidores</small></div>
    <div class="p-3"><div id="gAge"></div><div class="small text-body-secondary mt-2"><i class="bi bi-square-fill me-1" style="color:var(--sg-1)"></i>en 90 % o más de los servidores <i class="bi bi-square-fill ms-2 me-1" style="color:var(--sg-2)"></i>en menos: le falta a varios</div></div></div></div>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span><small class="text-body-secondary" id="selCuenta"></small>
    <?php if (puede('operador')): ?><button type="button" class="btn btn-sm btn-primary ms-auto" id="btnEsc" disabled><i class="bi bi-radar me-1"></i>Descubrir software</button><?php else: ?><span class="ms-auto" id="btnEsc"></span><?php endif ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="50" id="tDsc">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th>
      <th>Servidor</th><th>Sitio</th><th>SO</th><th>Último descubrimiento</th><th>Aplicaciones encontradas</th><th title="Procesos que no se reconocieron">Sin clasificar</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $u = $ult[$s['id']] ?? null; $ok = $u && $u['estado'] === 'ok'; $ap = $porSrv[$s['id']] ?? []; arsort($ap); ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><?php if (!$s['motivo']): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" data-sincred="<?= $s['sin_cred'] ? 1 : 0 ?>" aria-label="Marcar <?= e($s['hostname']) ?>"><?php endif ?></td>
        <td><a class="fw-semibold text-decoration-none" href="/descubrimiento/servidor?id=<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></a><?= $s['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?>
          <div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td><span class="badge text-bg-light border fw-normal"><?= e(mb_strimwidth((string) ($ok && $u['so'] ? preg_replace('/Red Hat Enterprise Linux( Server)?/', 'RHEL', $u['so']) : ($s['ver'] ? 'RHEL ' . $s['ver'] : $s['so'])), 0, 26, '…')) ?></span></td>
        <td data-order="<?= e($u['fecha'] ?? '') ?>"><?php if (!$u): ?><span class="text-body-tertiary">nunca</span>
          <?php elseif (!$ok): ?><span class="text-danger" title="<?= e((string) $u['error']) ?>"><i class="bi bi-x-circle me-1"></i>error</span> <span class="text-body-secondary"><?= fecha($u['fecha'], true) ?></span>
          <?php else: ?><a href="/descubrimiento/corrida?id=<?= (int) $u['corrida_id'] ?>" class="text-decoration-none"><?= fecha($u['fecha'], true) ?></a><?php endif ?>
          <?= $s['motivo'] ? '<div class="text-body-secondary">' . e($s['motivo']) . '</div>' : '' ?></td>
        <td data-order="<?= count($ap) ?>" style="white-space:normal"><?php foreach (array_slice($ap, 0, 6, true) as $pr => $n): ?><span class="badge text-bg-light border fw-normal me-1"><?= e($pr) ?><?= $n > 1 ? " ×$n" : '' ?></span><?php endforeach ?><?= count($ap) > 6 ? '<span class="text-body-secondary">+' . (count($ap) - 6) . '</span>' : '' ?></td>
        <td data-order="<?= $ok ? (int) $u['sin_clasificar'] : -1 ?>"><?= $ok ? ($u['sin_clasificar'] ? (int) $u['sin_clasificar'] : '<span class="text-body-tertiary">0</span>') : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Descubrimientos recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): ?>
    <tr><td><a href="/descubrimiento/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td><td><?= e($c['estado']) ?></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<div class="modal fade" id="mEsc" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/descubrimiento/lanzar" id="fEsc"><?= csrf_field() ?><div id="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-radar text-primary me-2"></i>Descubrir software en <span id="mN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="mLista" style="max-height:120px;overflow:auto"></div>
    <label class="form-label fw-semibold" for="mCred"><i class="bi bi-person-badge me-1"></i>Usuario para entrar</label>
    <select class="form-select" name="credencial_id" id="mCred">
      <option value="">La que ya entró a cada servidor (automático)</option>
      <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?></option><?php endforeach ?>
    </select>
    <div class="form-text">No hace falta sudo. Con la opción automática, cada servidor usa la credencial que ya le funcionó en la recolección.</div>
    <div class="alert alert-info small mt-3 mb-0" id="mAviso">
      <b>Solo lectura.</b> Se leen los procesos, los paquetes y los archivos de versión de lo que esté instalado; el descubridor viaja dentro del comando: <b>no se copia ni se deja nada</b> en el servidor y no cambia nada.
      Lo que parezca contraseña en una línea de comando se oculta en el servidor, antes de salir.</div>
    <div id="mProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="mProdN"></span> de producción.</b> Es de solo lectura, pero entra al servidor.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="mProdOk"><label class="form-check-label" for="mProdOk">Tengo autorización para entrar a estos servidores de producción</label></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="mGo"><i class="bi bi-radar me-1"></i>Descubrir</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  if (el('gEstI')) {
    SG.montar(el('gEstI'), 'tramos', {titulo: 'Instancias de aplicación', segs: [
      {label: 'Corriendo', value: <?= $estInst['corriendo'] ?>, color: 'var(--sg-ok)'}, {label: 'Detenido', value: <?= $estInst['detenido'] ?>, color: 'var(--sg-warn)'},
      {label: 'Instalado sin correr', value: <?= $estInst['instalado'] ?>, color: 'var(--sg-neutro)'}]});
    SG.montar(el('gCat'), 'barrasH', {titulo: 'Servidores por categoría', serie: 'Servidores',
      items: <?= json_encode(array_map(fn($k, $v) => ['label' => $k, 'value' => $v, 'color' => 'var(--sg-1)', 'nota' => round(100 * $v / $nSrv) . ' % de los servidores descubiertos', 'href' => '/descubrimiento/componentes?categoria=' . rawurlencode($k)], array_keys($srvCat), $srvCat), JSON_UNESCAPED_UNICODE) ?>});
    const VER = <?= json_encode(array_map(function ($p) { $v = $p['versiones']; $top = array_slice($v, 0, 4, true); $otras = array_sum($v) - array_sum($top);
        $segs = []; $i = 0; foreach ($top as $k => $n) $segs[] = ['label' => (string) $k, 'value' => $n, 'color' => 'var(--sg-' . (++$i) . ')'];
        if ($otras) $segs[] = ['label' => 'Otras ' . (count($v) - count($top)), 'value' => $otras, 'color' => 'var(--sg-neutro)'];
        return ['titulo' => $p['producto'], 'segs' => $segs]; }, $conVer), JSON_UNESCAPED_UNICODE) ?>;
    VER.forEach((d, i) => SG.montar(el('gVer' + i), 'tramos', d));
    SG.montar(el('gAge'), 'barrasH', {titulo: 'Servidores con el agente', serie: '% de servidores', sufijo: ' %', max: 100, vacio: 'No se encontraron agentes.',
      items: <?= json_encode(array_map(fn($c) => $c + ['color' => $c['value'] >= 90 ? 'var(--sg-1)' : 'var(--sg-2)'], $cobertura), JSON_UNESCAPED_UNICODE) ?>});
  }
  SG.montar(el('gTop'), 'barrasH', {titulo: 'Productos en más servidores', serie: 'Servidores', vacio: 'Aún no hay descubrimientos.',
    items: <?= json_encode(array_map(fn($p) => ['label' => $p['producto'], 'value' => count($p['srv']), 'color' => 'var(--sg-1)', 'nota' => $p['categoria'], 'href' => '/descubrimiento/componentes?producto=' . rawurlencode($p['producto'])], array_slice($top, 0, 15)), JSON_UNESCAPED_UNICODE) ?>});
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tDsc') ? jQuery('#tDsc').DataTable() : null;
  const SEL = new Map();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; el('btnEsc').disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  const mod = new bootstrap.Modal(el('mEsc'));
  el('btnEsc').addEventListener('click', () => {
    const v = [...SEL.values()], prod = v.filter(x => x.prod === '1');
    el('mN').textContent = v.length;
    el('mLista').innerHTML = v.map(x => `<span class="badge ${x.prod === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)}</span>`).join('');
    el('mProd').classList.toggle('d-none', !prod.length); el('mProdN').textContent = prod.length + ' servidor(es)'; el('mProdOk').checked = false; mod.show();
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
