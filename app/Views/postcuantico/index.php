<?php
use App\Services\Postcuantico as PQ;
$tot = array_sum($n);
$niv = function (?array $e): string {
    if (!$e) return '<span class="text-body-tertiary">sin revisar</span>';
    [$t, $c, $i] = PQ::NIVELES[$e['nivel']];
    return '<span class="badge text-bg-' . $c . ($c === 'warning' ? ' text-dark' : '') . ' fw-semibold"><i class="bi bi-' . $i . ' me-1"></i>' . e($t) . '</span>';
};
$qs = fn($x) => '/postcuantico' . ($x ? '?f=' . $x : '');
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay una revisión en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/postcuantico/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>

<div class="d-flex flex-wrap align-items-start gap-2 mb-3">
  <div class="small text-body-secondary" style="max-width:900px"><i class="bi bi-info-circle me-1"></i>
    Revisa qué ofrece el SSH de cada servidor <b>antes de pedir usuario</b>: no inicia sesión ni deja nada. <b>Híbrido postcuántico</b> = combina un algoritmo clásico (X25519) con uno postcuántico
    (ML-KEM, estándar NIST, o sntrup761): la sesión sigue protegida aunque mañana exista una computadora cuántica que rompa el clásico («guardar hoy, descifrar mañana»).</div>
  <div class="dropdown ms-auto">
    <button class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-file-earmark-arrow-down me-1"></i>Reporte</button>
    <ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="/postcuantico/reporte?f=xlsx"><i class="bi bi-file-earmark-excel me-2 text-success"></i>Excel</a></li>
      <li><a class="dropdown-item" href="/postcuantico/reporte?f=pdf"><i class="bi bi-file-earmark-pdf me-2 text-danger"></i>PDF</a></li></ul>
  </div>
</div>

<div class="row g-3 mb-3">
  <?php foreach ([['', 'hdd-network', $tot, 'Servidores revisados', 'primary'], ['hibrido', 'shield-check', $n['hibrido'], 'Híbrido postcuántico', 'success'],
                 ['clasico', 'shield-exclamation', $n['clasico'], 'Solo clásico', 'warning'], ['debiles', 'exclamation-octagon', $conDeb, 'Con algoritmos débiles', 'danger'],
                 ['error', 'plug', $n['error'], 'Sin respuesta', 'secondary']] as [$k, $i, $v, $t, $c]): ?>
    <div class="col-6 col-lg"><a href="<?= $qs($f === $k ? '' : $k) ?>" class="text-decoration-none text-reset">
      <div class="sg-kpi <?= $f === $k && $k ? 'border border-2 border-' . $c : '' ?>"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i>
        <div><div class="v"><?= number_format($v) ?></div><div class="t"><?= $t ?></div></div></div></a></div>
  <?php endforeach ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-pie-chart me-2"></i>Cómo está la flota</div><div class="p-3"><div id="gNiv"></div><span id="txtHib" hidden>híbrido</span></div></div></div>
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-bar-chart me-2"></i>Versión de OpenSSH</div><div class="p-3" id="gVer"></div></div></div>
  <div class="col-xl-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-exclamation-octagon me-2"></i>Algoritmos débiles más comunes</div><div class="p-3" id="gDeb"></div></div></div>
</div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-hdd-stack me-2"></i>Servidores</span>
    <?php if ($f): ?><span class="badge text-bg-primary fw-normal"><?= e(['hibrido' => 'Híbrido', 'clasico' => 'Solo clásico', 'error' => 'Sin respuesta', 'debiles' => 'Con débiles', 'sin' => 'Sin revisar'][$f] ?? $f) ?>
      <a href="/postcuantico" class="text-white ms-1" aria-label="Quitar filtro"><i class="bi bi-x-lg"></i></a></span><?php endif ?>
    <small class="text-body-secondary" id="selCuenta"></small>
    <?php if (puede('operador')): ?><button type="button" class="btn btn-sm btn-primary ms-auto" id="btnPq" disabled><i class="bi bi-shield-lock me-1"></i>Revisar</button><?php endif ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="50" id="tPq">
    <thead class="table-light"><tr><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" aria-label="Marcar todos"></th>
      <th>Servidor</th><th>Sitio</th><th>SO</th><th>SSH</th><th>Nivel</th><th>Intercambio que usa Shikata</th><th>Débiles</th><th>Revisado</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $e = $ult[$s['id']] ?? null; $d = $e ? (json_decode((string) $e['debiles'], true) ?: []) : []; ?>
      <tr data-sid="<?= (int) $s['id'] ?>">
        <td><?php if (!$s['motivo_pq']): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname'] ?: $s['vm']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" aria-label="Marcar <?= e($s['hostname']) ?>"><?php endif ?></td>
        <td><a class="fw-semibold text-decoration-none" href="/postcuantico/servidor?id=<?= (int) $s['id'] ?>"><?= e($s['hostname'] ?: $s['vm']) ?></a><?php if ($s['prod']): ?> <span class="badge text-bg-danger fw-normal">prod</span><?php endif ?>
          <div class="text-body-secondary font-monospace"><?= e($s['ip_acceso']) ?></div></td>
        <td><?= e($s['sitio_n']) ?></td>
        <td><?= e((string) $s['so_version']) ?></td>
        <td class="text-nowrap"><?= $e && $e['version'] ? 'OpenSSH ' . e($e['version']) : '' ?></td>
        <td data-order="<?= $e ? ['clasico' => 0, 'error' => 1, 'hibrido' => 2][$e['nivel']] : 3 ?>"><?= $s['motivo_pq'] && !$e ? '<span class="text-body-tertiary">' . e($s['motivo_pq']) . '</span>' : $niv($e) ?>
          <?php if ($e && $e['estado'] !== 'ok'): ?><div class="text-body-secondary text-truncate" style="max-width:260px" title="<?= e($e['error']) ?>"><?= e($e['error']) ?></div><?php endif ?></td>
        <td class="font-monospace"><?= e((string) ($e['negociado'] ?? '')) ?></td>
        <td data-order="<?= count($d) ?>"><?= $d ? '<span class="badge text-bg-danger-subtle text-danger-emphasis border border-danger-subtle">' . count($d) . '</span>' : ($e && $e['estado'] === 'ok' ? '<i class="bi bi-check-lg text-success"></i>' : '') ?></td>
        <td class="text-nowrap" data-order="<?= e((string) ($e['fecha'] ?? '')) ?>"><?= $e ? fecha($e['fecha'], true) : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>

<?php if (puede('operador')): ?>
<div class="modal fade" id="mPq" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/postcuantico/lanzar" id="fPq"><?= csrf_field() ?><div id="pqHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-shield-lock text-primary me-2"></i>Revisar <span id="pqN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="pqLista" style="max-height:120px;overflow:auto"></div>
    <label class="form-label fw-semibold" for="pqCamino"><i class="bi bi-signpost me-1"></i>Cómo llegar</label>
    <select class="form-select" name="camino" id="pqCamino">
      <option value="auto">Por el bastión de la credencial que entra a cada servidor (automático)</option>
      <?php foreach ($bastiones as $b): ?><option value="<?= (int) $b['id'] ?>">Siempre por «<?= e($b['nombre']) ?>»</option><?php endforeach ?>
      <option value="directo">Directo desde el servidor de Shikata</option>
    </select>
    <div class="alert alert-info small mt-3 mb-0"><b>Solo lectura y sin iniciar sesión.</b> Se abre el puerto SSH, se lee la lista de algoritmos que el servidor anuncia antes de pedir usuario y se cierra.
      No pide usuario ni contraseña (no cuenta para el bloqueo por intentos) y no deja nada. En el log del servidor queda, a lo más, una conexión cerrada antes de autenticar.</div>
    <div id="pqProd" class="alert alert-danger small mt-3 mb-0 d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="pqProdN"></span> de producción.</b> No inicia sesión, pero sí abre una conexión al servidor.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="pqProdOk"><label class="form-check-label" for="pqProdOk">Tengo autorización para conectarme a estos servidores de producción</label></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="pqGo"><i class="bi bi-shield-lock me-1"></i>Revisar</button></div>
</form></div></div></div>
<?php endif ?>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  // Dona: el centro dice qué % ya negocia híbrido postcuántico; al pasar el mouse, cada segmento
  <?php $totPq = $n['hibrido'] + $n['clasico'] + $n['error']; ?>
  SG.montar(el('gNiv'), 'dona', {titulo: 'Servidores por nivel', vacio: 'Marca servidores y dale «Revisar».',
    centro: {valor: '<?= $totPq ? round($n['hibrido'] / $totPq * 100) : 0 ?> %', texto: el('txtHib').textContent}, items: [
    {label: 'Híbrido postcuántico', value: <?= $n['hibrido'] ?>, color: 'var(--sg-ok)', href: '/postcuantico?f=hibrido'},
    {label: 'Solo clásico', value: <?= $n['clasico'] ?>, color: 'var(--sg-warn)', href: '/postcuantico?f=clasico'},
    {label: 'Sin respuesta', value: <?= $n['error'] ?>, color: 'var(--sg-neutro)', href: '/postcuantico?f=error'}]});
  SG.montar(el('gVer'), 'barrasH', {titulo: 'Servidores por versión de OpenSSH', serie: 'Servidores', vacio: 'Aún no hay revisiones.',
    items: <?= json_encode(array_map(fn($k, $v) => ['label' => $k, 'value' => array_sum($v), 'color' => !empty($v['hibrido']) && empty($v['clasico']) ? 'var(--sg-ok)' : (!empty($v['hibrido']) ? 'var(--sg-1)' : 'var(--sg-warn)'),
      'nota' => ($v['hibrido'] ?? 0) . ' híbridos · ' . ($v['clasico'] ?? 0) . ' solo clásicos'], array_keys($ver), $ver), JSON_UNESCAPED_UNICODE) ?>});
  SG.montar(el('gDeb'), 'barrasH', {titulo: 'Algoritmos débiles anunciados', serie: 'Servidores', vacio: 'Ningún algoritmo débil (o aún no hay revisiones).',
    items: <?= json_encode(array_map(fn($k, $v) => ['label' => explode('|', $k)[1], 'value' => $v, 'color' => 'var(--sg-crit)', 'nota' => (PQ::TIPOS_DEBIL[explode('|', $k)[0]] ?? '') . ' · ' . $v . ' servidores', 'href' => '/postcuantico?f=debiles'], array_keys($deb), $deb), JSON_UNESCAPED_UNICODE) ?>});
  const btn = el('btnPq'); if (!btn) return;
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tPq') ? jQuery('#tPq').DataTable() : null;
  const SEL = new Map(); let mod;
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; btn.disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {id: c.value, ...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  btn.addEventListener('click', () => {
    const l = [...SEL.values()], prod = l.filter(x => String(x.prod) === '1'); mod ??= new bootstrap.Modal(el('mPq'));
    el('pqN').textContent = l.length;
    el('pqLista').innerHTML = l.map(x => `<span class="badge ${String(x.prod) === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)}</span>`).join('');
    el('pqHid').innerHTML = l.map(x => `<input type="hidden" name="servidores[]" value="${Number(x.id)}">`).join('');
    el('pqProd').classList.toggle('d-none', !prod.length); el('pqProdN').textContent = prod.length + ' servidor(es)'; el('pqProdOk').checked = false; mod.show();
  });
  el('fPq').addEventListener('submit', e => {
    if (!el('pqProd').classList.contains('d-none') && !el('pqProdOk').checked) { e.preventDefault(); el('pqProdOk').focus(); return; }
    el('pqGo').disabled = true; el('pqGo').insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>');
  });
  cuenta();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
