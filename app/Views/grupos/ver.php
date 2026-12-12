<?php
use App\Services\GruposApp;
$colorPct = fn($p) => $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 80 ? 'warning' : 'danger'));
$sevColor = ['Critical' => 'danger', 'Important' => 'warning', 'Moderate' => 'info', 'Low' => 'secondary'];
$sevTxt = ['Critical' => 'Crítico', 'Important' => 'Importante', 'Moderate' => 'Moderado', 'Low' => 'Bajo'];
$nProd = count(array_filter($mi, fn($s) => $s['prod']));
$gid = (int) $g['id'];
$url = fn($t, $x = []) => '/grupos/ver?' . http_build_query(['id' => $gid, 'tab' => $t] + $x);
$operador = puede('operador');
?>
<div class="atl-card p-3 mb-3">
  <div class="d-flex flex-wrap align-items-start gap-2">
    <div class="me-auto">
      <h5 class="mb-1"><i class="bi bi-grid-1x2 text-primary me-2"></i><?= e($g['nombre']) ?>
        <?php if ($g['criticidad']): ?><span class="badge text-bg-<?= GruposApp::CRITICIDAD[$g['criticidad']] ?> align-middle fs-6 ms-1">criticidad <?= e($g['criticidad']) ?></span><?php endif ?></h5>
      <div class="small text-body-secondary"><?= $g['responsable'] ? 'Responsable: <b>' . e($g['responsable']) . '</b> · ' : '' ?>creado por <?= e($g['creado_por'] ?: '—') ?> · <?= fecha($g['creado_en']) ?></div>
      <?php if ($g['descripcion']): ?><div class="small mt-1" style="white-space:pre-line"><?= e($g['descripcion']) ?></div><?php endif ?>
    </div>
    <a class="btn btn-success btn-sm" href="/grupos/reporte?id=<?= $gid ?>" <?= $mi ? '' : 'aria-disabled="true" style="pointer-events:none;opacity:.5"' ?>><i class="bi bi-file-earmark-excel me-1"></i>Reporte Excel</a>
    <a class="btn btn-danger btn-sm" href="/grupos/reporte?id=<?= $gid ?>&amp;f=pdf" <?= $mi ? '' : 'aria-disabled="true" style="pointer-events:none;opacity:.5"' ?>><i class="bi bi-file-earmark-pdf me-1"></i>Reporte PDF</a>
    <?php if ($operador): ?>
      <button class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#mGrupo"><i class="bi bi-pencil me-1"></i>Editar</button>
      <form method="post" action="/grupos/borrar" onsubmit="return confirm('¿Borrar el grupo «<?= e(addslashes($g['nombre'])) ?>»? Sus servidores NO se borran del inventario.')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $gid ?>">
        <button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button></form>
    <?php endif ?>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="sg-kpi"><i class="bi bi-hdd-stack ico" style="background:var(--bs-primary-bg-subtle);color:var(--bs-primary)"></i><div><div class="v"><?= count($mi) ?></div><div class="t">Servidores<?= $nProd ? " · <b class=\"text-danger\">$nProd de producción</b>" : '' ?></div></div></div></div>
  <?php foreach (array_slice($res['csd'], 0, 2, true) as $e => $c): $col = $colorPct($c['prom']); ?>
    <div class="col-6 col-lg-3"><a class="text-decoration-none text-reset" href="<?= $url('cumplimiento', ['estandar' => $e]) ?>"><div class="sg-kpi"><i class="bi bi-shield-check ico" style="background:var(--bs-<?= $col ?>-bg-subtle);color:var(--bs-<?= $col ?>)"></i>
      <div><div class="v"><?= $c['prom'] ?> %</div><div class="t"><?= e($est[$e]['nombre'] ?? "Estándar $e") ?> · <?= $c['medidos'] ?> de <?= count($mi) ?> medidos</div></div></div></a></div>
  <?php endforeach ?>
  <?php if (!$res['csd']): ?><div class="col-6 col-lg-3"><div class="sg-kpi"><i class="bi bi-shield ico" style="background:var(--bs-secondary-bg-subtle);color:var(--bs-secondary)"></i><div><div class="v">—</div><div class="t">Sin medición de cumplimiento</div></div></div></div><?php endif ?>
  <?php $cc = $res['cve']['criticos'] ? 'danger' : ($res['cve']['importantes'] ? 'warning' : 'success'); ?>
  <div class="col-6 col-lg-3"><a class="text-decoration-none text-reset" href="<?= $url('vulnerabilidades') ?>"><div class="sg-kpi"><i class="bi bi-bug ico" style="background:var(--bs-<?= $res['cve']['escaneados'] ? $cc : 'secondary' ?>-bg-subtle);color:var(--bs-<?= $res['cve']['escaneados'] ? $cc : 'secondary' ?>)"></i>
    <div><div class="v"><?= $res['cve']['escaneados'] ? $res['cve']['criticos'] . ' / ' . $res['cve']['importantes'] : '—' ?></div><div class="t">Hallazgos críticos / importantes (suma por servidor)<?= $res['cve']['escaneados'] ? ' · ' . $res['cve']['escaneados'] . ' escaneados' : ' · sin escaneo' ?></div></div></div></a></div>
</div>

<?php if ($tendencia): $tSeries = array_map(fn($e, $p) => ['nombre' => $est[$e]['nombre'] ?? "Estándar $e", 'pts' => $p], array_keys($tendencia), $tendencia); ?>
<div class="atl-card mb-3"><div class="d-flex align-items-center px-3 pt-2"><b class="small"><i class="bi bi-graph-up me-1 text-primary"></i>Tendencia del cumplimiento del grupo</b>
  <span class="small text-body-secondary ms-2">promedio de la última medición de cada servidor, por fecha · 12 meses · meta 90 %</span>
  <button class="btn btn-sm btn-link ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#gTenBox" aria-expanded="true"><i class="bi bi-chevron-expand"></i></button></div>
  <div class="collapse show" id="gTenBox"><div class="px-3 pb-2" id="gTen"></div></div></div>
<script>document.addEventListener('DOMContentLoaded', () => SG.montar(document.getElementById('gTen'), 'lineas', <?= json_encode(['titulo' => 'Tendencia del cumplimiento del grupo', 'series' => $tSeries, 'meta' => 90, 'alto' => 190], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>));</script>
<?php endif ?>
<ul class="nav nav-tabs mb-3">
  <?php foreach (['servidores' => ['hdd-stack', 'Servidores'], 'cumplimiento' => ['shield-check', 'Cumplimiento CSD / CIS'], 'vulnerabilidades' => ['bug', 'Vulnerabilidades'], 'software' => ['radar', 'Software']] as $t => [$i, $txt]): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $t ? 'active' : '' ?>" href="<?= $url($t) ?>"><i class="bi bi-<?= $i ?> me-1"></i><?= $txt ?></a></li>
  <?php endforeach ?>
</ul>

<?php if ($tab === 'servidores'): ?>
<?php if ($operador): ?>
<div class="d-flex flex-wrap gap-2 mb-2">
  <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#mAgregar"><i class="bi bi-plus-lg me-1"></i>Agregar servidores</button>
  <?php if ($mi): ?>
  <div class="dropdown"><button class="btn btn-outline-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-play-circle me-1"></i>Escanear el grupo</button>
    <ul class="dropdown-menu">
      <?php foreach (['csd' => ['shield-check', 'Medir cumplimiento (CSD / CIS)'], 'cve' => ['bug', 'Escanear vulnerabilidades (CVE)'], 'dsc' => ['radar', 'Descubrir software'],
                     'sal' => ['heart-pulse', 'Healthcheck'], 'acc' => ['person-lock', 'Auditar cuentas y sudo'], 'pqc' => ['shield-lock', 'Preparación postcuántica']] as $k => [$i, $t]): ?>
        <li><a class="dropdown-item" href="#" data-escanear="<?= $k ?>"><i class="bi bi-<?= $i ?> me-2"></i><?= $t ?></a></li>
      <?php endforeach ?>
    </ul></div>
  <button class="btn btn-outline-danger btn-sm" id="btnQuitar" disabled><i class="bi bi-x-lg me-1"></i>Quitar marcados</button>
  <span class="small text-body-secondary align-self-center ms-1" id="selInfo">Marca servidores para escanear solo esos (si no marcas ninguno, se escanea todo el grupo).</span>
  <?php endif ?>
</div>
<?php endif ?>
<div class="atl-card">
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="-1" id="tMiembros">
    <thead><tr><?php if ($operador): ?><th class="no-orden"><input type="checkbox" class="form-check-input" id="chkTodos"></th><?php endif ?>
      <th>Servidor</th><th>Rol</th><th>IP de acceso</th><th>Sistema operativo</th><th>Ambiente</th>
      <?php foreach ($res['csd'] as $e => $_): ?><th title="<?= e($est[$e]['nombre'] ?? '') ?>"><?= e(mb_strimwidth($est[$e]['nombre'] ?? "Estándar $e", 0, 22, '…')) ?></th><?php endforeach ?>
      <th>CVE crít. / imp.</th><th>Software</th><th>Healthcheck</th><th>Sudo</th></tr></thead>
    <tbody>
    <?php foreach ($mi as $s): $q = $m[$s['id']]; ?>
      <tr>
        <?php if ($operador): ?><td><input type="checkbox" class="form-check-input chk-srv" value="<?= (int) $s['id'] ?>"></td><?php endif ?>
        <td><a href="/servidores/ver?id=<?= (int) $s['id'] ?>"><?= e($s['hostname'] ?: '#' . $s['id']) ?></a><?= $s['ultima_recoleccion'] ? '' : ' <span class="badge text-bg-light border fw-normal" title="Aún no se recolectan sus datos">sin datos</span>' ?></td>
        <td><?php if ($operador): ?><select class="form-select form-select-sm py-0 sel-rol" style="width:auto" data-srv="<?= (int) $s['id'] ?>"><option value="">—</option>
            <?php foreach (GruposApp::ROLES as $r): ?><option <?= $s['rol'] === $r ? 'selected' : '' ?>><?= $r ?></option><?php endforeach ?></select>
          <?php else: ?><?= e($s['rol'] ?: '—') ?><?php endif ?></td>
        <td class="font-monospace"><?= e($s['ip_acceso'] ?: '—') ?></td>
        <td class="text-truncate" style="max-width:220px" title="<?= e($s['so']) ?>"><?= e($s['so'] ?: '—') ?></td>
        <td><?= $s['ambiente'] ? '<span class="badge text-bg-' . ($s['prod'] ? 'danger' : 'light border fw-normal') . '">' . e($s['ambiente']) . '</span>' : ($s['prod'] ? '<span class="badge text-bg-danger">producción</span>' : '—') ?></td>
        <?php foreach ($res['csd'] as $e => $_): $c = $q['csd'][$e] ?? null; ?>
          <td data-order="<?= $c ? $c['pct'] : -1 ?>"><?= $c ? '<span class="badge text-bg-' . $colorPct((float) $c['pct']) . '" title="' . e(fecha($c['fecha'], true)) . '">' . round((float) $c['pct'], 1) . ' %</span>' : '<span class="text-body-secondary">—</span>' ?></td>
        <?php endforeach ?>
        <?php $c = $q['cve']; ?>
        <td data-order="<?= $c ? $c['criticos'] * 1000 + $c['importantes'] : -1 ?>"><?= $c ? '<span class="badge text-bg-' . ($c['criticos'] ? 'danger' : 'light border') . '">' . (int) $c['criticos'] . '</span> / <span class="badge text-bg-' . ($c['importantes'] ? 'warning' : 'light border') . '">' . (int) $c['importantes'] . '</span>' . ((int) $c['reinicio'] ? ' <i class="bi bi-arrow-clockwise text-warning" title="Kernel actualizado, falta reiniciar"></i>' : '') : '<span class="text-body-secondary">—</span>' ?></td>
        <td><?= $q['dsc'] ? (int) $q['dsc']['componentes'] . ' comp.' : '<span class="text-body-secondary">—</span>' ?></td>
        <td><?php if ($x = $q['sal']): $pc = ['CRIT' => 'danger', 'WARN' => 'warning', 'OK' => 'success'][$x['peor']] ?? 'secondary'; ?><span class="badge text-bg-<?= $pc ?>" title="<?= (int) $x['crit'] ?> CRIT · <?= (int) $x['warn'] ?> WARN · <?= e(fecha($x['fecha'], true)) ?>"><?= e($x['peor'] ?: $x['estado']) ?></span><?php else: ?><span class="text-body-secondary">—</span><?php endif ?></td>
        <td><?php if ($x = $q['acc']): ?><span class="badge text-bg-<?= $x['criticos'] ? 'danger' : ($x['altos'] ? 'warning' : 'success') ?>" title="<?= (int) $x['cuentas'] ?> cuentas · <?= (int) $x['root_total'] ?> con root"><?= (int) $x['criticos'] ?> crít.</span><?php else: ?><span class="text-body-secondary">—</span><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$mi): ?><tr><td colspan="12" class="text-body-secondary p-3">El grupo no tiene servidores. Usa «Agregar servidores».</td></tr><?php endif ?>
    </tbody></table>
</div>

<?php elseif ($tab === 'cumplimiento'): ?>
<?php if (!$res['csd']): ?>
  <div class="atl-card p-4 text-center text-body-secondary small">Ningún servidor del grupo tiene medición de cumplimiento. En «Servidores» usa <b>Escanear el grupo → Medir cumplimiento</b> con el estándar que quieras (CSD, CIS Nivel 1 o Nivel 2).</div>
<?php else: ?>
  <div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach ($res['csd'] as $e => $c): ?>
      <a href="<?= $url('cumplimiento', ['estandar' => $e]) ?>" class="btn btn-sm <?= $e === $estSel ? 'btn-primary' : 'btn-outline-primary' ?>"><?= e($est[$e]['nombre'] ?? "Estándar $e") ?> <span class="badge text-bg-<?= $colorPct($c['prom']) ?> ms-1"><?= $c['prom'] ?> %</span></a>
    <?php endforeach ?>
  </div>
  <?php $cs = $res['csd'][$estSel] ?? null; ?>
  <div class="row g-3">
    <div class="col-lg-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-hdd-stack me-2"></i>Por servidor</div>
      <table class="table table-sm mb-0 small align-middle"><tbody>
      <?php $orden = $mi; usort($orden, fn($a, $b) => (float) ($m[$a['id']]['csd'][$estSel]['pct'] ?? 999) <=> (float) ($m[$b['id']]['csd'][$estSel]['pct'] ?? 999));
        foreach ($orden as $s): $c = $m[$s['id']]['csd'][$estSel] ?? null; ?>
        <tr><td><a href="/servidores/ver?id=<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></a></td>
          <td style="width:45%"><?php if ($c): ?><div class="progress" style="height:14px" title="<?= e(fecha($c['fecha'], true)) ?>"><div class="progress-bar bg-<?= $colorPct((float) $c['pct']) ?>" style="width:<?= (float) $c['pct'] ?>%"><?= round((float) $c['pct'], 1) ?> %</div></div>
            <?php else: ?><span class="text-body-secondary">sin medir</span><?php endif ?></td></tr>
      <?php endforeach ?></tbody></table>
      <?php if ($cs): ?><div class="card-footer small text-body-secondary">Promedio <b><?= $cs['prom'] ?> %</b> · mínimo <?= $cs['min'] ?> % · <?= $cs['medidos'] ?> de <?= count($mi) ?> medidos</div><?php endif ?>
    </div></div>
    <div class="col-lg-8"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-x-octagon me-2"></i>Controles que fallan en el grupo <span class="badge text-bg-secondary ms-1"><?= count($fallidos) ?></span></div>
      <table class="table table-sm table-hover mb-0 small align-middle atl-dt" data-pagina="25">
        <thead><tr><th>Control</th><th>Título</th><th>Falla en</th><th class="no-orden">Servidores</th></tr></thead><tbody>
        <?php foreach ($fallidos as $f): ?>
          <tr><td class="font-monospace text-nowrap"><?= e($f['control']) ?></td>
            <td><?= e($f['titulo']) ?><?php if ($f['esperado']): ?><div class="text-body-secondary">Esperado: <?= e(mb_strimwidth($f['esperado'], 0, 140, '…')) ?></div><?php endif ?></td>
            <td data-order="<?= count($f['srv']) ?>"><span class="badge text-bg-<?= count($f['srv']) === count($mi) ? 'danger' : 'warning' ?>"><?= count($f['srv']) ?> de <?= $cs['medidos'] ?? count($mi) ?></span></td>
            <td class="text-body-secondary" style="max-width:260px"><?= e(implode(', ', $f['srv'])) ?></td></tr>
        <?php endforeach ?>
        <?php if (!$fallidos): ?><tr><td colspan="4" class="text-success p-3">Ningún control falla en los servidores medidos. 🎉</td></tr><?php endif ?>
        </tbody></table>
    </div></div>
  </div>
<?php endif ?>

<?php elseif ($tab === 'vulnerabilidades'): ?>
<?php if (!$res['cve']['escaneados']): ?>
  <div class="atl-card p-4 text-center text-body-secondary small">Ningún servidor del grupo tiene escaneo de CVE. En «Servidores» usa <b>Escanear el grupo → Escanear vulnerabilidades</b>.</div>
<?php else: ?>
  <div class="row g-3 mb-3">
    <?php foreach (['criticos' => ['Critical', 'Críticos'], 'importantes' => ['Important', 'Importantes'], 'moderados' => ['Moderate', 'Moderados'], 'bajos' => ['Low', 'Bajos']] as $k => [$sv, $t]):
      $n = count(array_filter($vulns, fn($v) => $v['severidad'] === $sv)); ?>
      <div class="col-6 col-lg-3"><div class="sg-kpi"><i class="bi bi-bug ico" style="background:var(--bs-<?= $sevColor[$sv] ?>-bg-subtle);color:var(--bs-<?= $sevColor[$sv] ?>)"></i><div><div class="v"><?= $n ?></div><div class="t">Avisos <?= mb_strtolower($t) ?> distintos</div></div></div></div>
    <?php endforeach ?>
  </div>
  <div class="atl-card">
    <table class="table table-sm table-hover align-middle mb-0 small atl-dt" data-pagina="50">
      <thead><tr><th>Aviso</th><th>Severidad</th><th>Título</th><th>CVSS</th><th>CVEs</th><th>Servidores</th><th class="no-orden">Paquetes</th></tr></thead><tbody>
      <?php $peso = ['Critical' => 4, 'Important' => 3, 'Moderate' => 2, 'Low' => 1]; foreach ($vulns as $v): ?>
        <tr><td class="text-nowrap"><?= $v['url'] ? '<a href="' . e($v['url']) . '" target="_blank" rel="noopener">' . e($v['aviso']) . '</a>' : e($v['aviso']) ?></td>
          <td data-order="<?= $peso[$v['severidad']] ?? 0 ?>"><span class="badge text-bg-<?= $sevColor[$v['severidad']] ?? 'secondary' ?>"><?= e($sevTxt[$v['severidad']] ?? $v['severidad']) ?></span></td>
          <td><?= e($v['titulo']) ?></td><td><?= $v['cvss'] ? number_format($v['cvss'], 1) : '—' ?></td>
          <td data-order="<?= count($v['cves']) ?>"><span title="<?= e(implode(' ', array_keys($v['cves']))) ?>"><?= count($v['cves']) ?></span></td>
          <td data-order="<?= count($v['srv']) ?>"><span class="badge text-bg-<?= count($v['srv']) === count($mi) ? 'danger' : 'secondary' ?>"><?= count($v['srv']) ?></span> <span class="text-body-secondary"><?= e(mb_strimwidth(implode(', ', $v['srv']), 0, 80, '…')) ?></span></td>
          <td class="text-body-secondary"><?= e(mb_strimwidth(implode(', ', array_keys($v['paquetes'])), 0, 80, '…')) ?></td></tr>
      <?php endforeach ?></tbody></table>
  </div>
<?php endif ?>

<?php elseif ($tab === 'software'): ?>
<?php if (!$software): ?>
  <div class="atl-card p-4 text-center text-body-secondary small">Ningún servidor del grupo tiene descubrimiento de software. En «Servidores» usa <b>Escanear el grupo → Descubrir software</b>.</div>
<?php else: ?>
  <div class="atl-card">
    <table class="table table-sm table-hover align-middle mb-0 small atl-dt" data-pagina="50">
      <thead><tr><th>Categoría</th><th>Producto</th><th>Versión</th><th>Servidores</th><th>Estado</th><th>Puertos</th></tr></thead><tbody>
      <?php foreach ($software as $p): ?>
        <tr><td><?= e($p['categoria']) ?></td><td><a href="/descubrimiento/componentes?producto=<?= rawurlencode($p['producto']) ?>"><?= e($p['producto']) ?></a></td>
          <td class="font-monospace"><?= e($p['version'] ?: '—') ?></td>
          <td data-order="<?= count($p['srv']) ?>"><b><?= count($p['srv']) ?></b> <span class="text-body-secondary"><?= e(mb_strimwidth(implode(', ', $p['srv']), 0, 80, '…')) ?></span></td>
          <td><?php foreach ($p['estados'] as $k => $n): ?><span class="badge text-bg-<?= str_starts_with($k, 'corriendo') ? 'success' : (str_starts_with($k, 'detenido') ? 'warning' : 'light border fw-normal') ?> me-1"><?= e($k) ?><?= $n > 1 ? " ×$n" : '' ?></span><?php endforeach ?></td>
          <td class="font-monospace text-body-secondary"><?= e(mb_strimwidth(implode(' ', array_keys($p['puertos'])), 0, 60, '…')) ?></td></tr>
      <?php endforeach ?></tbody></table>
  </div>
<?php endif ?>
<?php endif ?>

<p class="mt-3"><a href="/grupos">← Grupos de aplicación</a></p>

<?php require __DIR__ . '/_form.php'; ?>

<?php if ($operador): ?>
<!-- Agregar servidores: marcar del inventario o pegar una lista -->
<div class="modal fade" id="mAgregar" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable"><div class="modal-content">
<form method="post" action="/grupos/agregar" class="d-flex flex-column" style="min-height:0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $gid ?>">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-plus-lg me-2"></i>Agregar servidores a «<?= e($g['nombre']) ?>»</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-lg-8">
        <div class="d-flex gap-2 mb-2"><input class="form-control form-control-sm" id="fltDisp" placeholder="Filtrar por nombre, IP, SO, aplicativo… (<?= count($disponibles) ?> en el inventario)">
          <button type="button" class="btn btn-outline-secondary btn-sm text-nowrap" id="btnMarcarVis">Marcar los visibles</button></div>
        <div class="border rounded" style="max-height:48vh;overflow:auto">
          <table class="table table-sm table-hover mb-0 small align-middle" id="tDisp"><thead class="sticky-top"><tr><th></th><th>Servidor</th><th>IP</th><th>SO</th><th>Entorno</th><th>Aplicativo</th></tr></thead><tbody>
          <?php foreach ($disponibles as $d): ?>
            <tr><td><input type="checkbox" class="form-check-input" name="servidores[]" value="<?= (int) $d['id'] ?>"></td><td><?= e($d['hostname'] ?: '#' . $d['id']) ?></td>
              <td class="font-monospace"><?= e($d['ip_acceso']) ?></td><td class="text-truncate" style="max-width:200px"><?= e($d['so']) ?></td><td><?= e($d['entorno']) ?></td><td><?= e($d['aplicativo']) ?></td></tr>
          <?php endforeach ?>
          <?php if (!$disponibles): ?><tr><td colspan="6" class="text-body-secondary p-3">No hay más servidores en el inventario.</td></tr><?php endif ?>
          </tbody></table>
        </div>
        <div class="small text-body-secondary mt-1"><span id="nMarcados">0</span> marcado(s)</div>
      </div>
      <div class="col-lg-4">
        <label class="form-label small mb-1">…o pega una lista (hostname, FQDN o IP; uno por renglón o separados por coma)</label>
        <textarea class="form-control form-control-sm font-monospace" name="lista" rows="9" placeholder="web01&#10;app01.ejemplo.local&#10;192.0.2.15"></textarea>
        <label class="form-label small mb-1 mt-3">Rol en el aplicativo (opcional)</label>
        <select class="form-select form-select-sm" name="rol"><option value="">—</option><?php foreach (GruposApp::ROLES as $r): ?><option><?= $r ?></option><?php endforeach ?></select>
        <div class="form-text">Se aplica a todos los que agregues ahora; luego lo cambias uno por uno en la tabla.</div>
      </div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button><button class="btn btn-primary btn-sm">Agregar</button></div>
</form></div></div></div>

<!-- Escanear el grupo: reutiliza los lanzadores de cada módulo (todos de solo lectura) -->
<div class="modal fade" id="mEscanear" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" id="fEscanear"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-play-circle me-2"></i><span id="escTitulo">Escanear el grupo</span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">
    <p class="mb-2">Se escanean <b id="escCuantos"></b> del grupo. <span class="text-body-secondary">Solo lectura: no se cambia nada en los servidores.</span></p>
    <div id="escEstandar" class="mb-2"><label class="form-label mb-1">Estándar</label>
      <select class="form-select form-select-sm" name="estandar_id"><?php foreach ($est as $e): ?><option value="<?= (int) $e['id'] ?>"><?= e($e['nombre']) ?></option><?php endforeach ?></select></div>
    <label class="form-label mb-1">Usuario para entrar</label>
    <select class="form-select form-select-sm mb-2" name="credencial_id"><option value="">El que ya entró a cada servidor</option>
      <?php foreach ($creds as $cr): ?><option value="<?= (int) $cr['id'] ?>"><?= e($cr['nombre']) ?> (<?= e($cr['usuario']) ?>)</option><?php endforeach ?></select>
    <div id="escFondo" class="form-check mb-2"><input class="form-check-input" type="checkbox" name="permisos_fondo" value="1" id="chkFondo"><label class="form-check-label" for="chkFondo">Permisos de archivos en segundo plano (servidores grandes: físicos, HANA, RAC)</label>
      <div class="form-text mt-0"><span>La búsqueda de archivos se corta a los</span> <b><?= \App\Services\CsdPermisos::limiteRapido() ?> s</b><span>; donde no termine, sigue sola en otra corrida que no bloquea y actualiza el % al acabar.</span></div></div>
    <div id="escSudo" class="form-check mb-2"><input class="form-check-input" type="checkbox" name="sudo" value="1" id="chkSudo" checked><label class="form-check-label" for="chkSudo">Usar sudo (revisión más completa)</label></div>
    <?php if ($nProd): ?>
      <div class="alert alert-danger py-2 mb-0"><div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="chkProd">
        <label class="form-check-label" for="chkProd">El grupo tiene <b><?= $nProd ?> servidor(es) de producción</b>: confirmo que tengo autorización para entrar (aunque sea solo lectura).</label></div></div>
    <?php endif ?>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button><button class="btn btn-primary btn-sm">Lanzar</button></div>
</form></div></div></div>

<form method="post" action="/grupos/quitar" id="fQuitar" class="d-none"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $gid ?>"></form>

<?php ob_start() ?>
<script>
(() => {
  const $ = id => document.getElementById(id), csrf = document.querySelector('#fQuitar input[name="_csrf"]')?.value;
  const marcados = () => [...document.querySelectorAll('.chk-srv:checked')].map(c => c.value);
  const todos = <?= json_encode(array_map(fn($s) => (int) $s['id'], $mi)) ?>;
  const refrescar = () => { const n = marcados().length; if ($('btnQuitar')) $('btnQuitar').disabled = !n;
    if ($('selInfo')) $('selInfo').textContent = n ? n + ' marcado(s): «Escanear» y «Quitar» usan solo esos.' : 'Marca servidores para escanear solo esos (si no marcas ninguno, se escanea todo el grupo).'; };
  document.addEventListener('change', e => { if (e.target.classList.contains('chk-srv')) refrescar(); });
  $('chkTodos')?.addEventListener('change', e => { document.querySelectorAll('.chk-srv').forEach(c => c.checked = e.target.checked); refrescar(); });

  // Rol por servidor (se guarda al cambiarlo)
  document.querySelectorAll('.sel-rol').forEach(s => s.addEventListener('change', async () => {
    const f = new FormData(); f.append('_csrf', csrf); f.append('id', <?= $gid ?>); f.append('servidor_id', s.dataset.srv); f.append('rol', s.value);
    const r = await fetch('/grupos/rol', {method: 'POST', body: f}); s.classList.toggle('is-valid', r.ok); setTimeout(() => s.classList.remove('is-valid'), 1200);
  }));

  // Quitar marcados
  $('btnQuitar')?.addEventListener('click', () => {
    const ids = marcados(); if (!ids.length || !confirm('¿Quitar ' + ids.length + ' servidor(es) del grupo? Siguen en el inventario.')) return;
    ids.forEach(v => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'servidores[]'; i.value = v; $('fQuitar').appendChild(i); });
    $('fQuitar').submit();
  });

  // Escanear: cada acción va al lanzador de su módulo
  const acciones = {csd: ['/csd/medir', 'Medir cumplimiento'], cve: ['/cve/lanzar', 'Escanear vulnerabilidades (CVE)'], dsc: ['/descubrimiento/lanzar', 'Descubrir software'],
                    sal: ['/salud/lanzar', 'Healthcheck'], acc: ['/accesos/lanzar', 'Auditar cuentas y sudo'], pqc: ['/postcuantico/lanzar', 'Preparación postcuántica']};
  const modal = $('mEscanear') && new bootstrap.Modal($('mEscanear'));
  document.querySelectorAll('[data-escanear]').forEach(a => a.addEventListener('click', ev => {
    ev.preventDefault(); const k = a.dataset.escanear, f = $('fEscanear');
    f.action = acciones[k][0]; $('escTitulo').textContent = acciones[k][1] + ' · <?= e(addslashes($g['nombre'])) ?>';
    $('escEstandar').classList.toggle('d-none', k !== 'csd'); f.estandar_id.disabled = k !== 'csd';
    $('escSudo').classList.toggle('d-none', k !== 'sal'); f.sudo.disabled = k !== 'sal';
    $('escFondo').classList.toggle('d-none', k !== 'csd'); f.permisos_fondo.disabled = k !== 'csd';
    f.credencial_id.disabled = k === 'pqc';
    f.querySelectorAll('input[name="servidores[]"]').forEach(i => i.remove());
    const ids = marcados().length ? marcados() : todos;
    ids.forEach(v => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'servidores[]'; i.value = v; f.appendChild(i); });
    $('escCuantos').textContent = ids.length + ' servidor(es)' + (marcados().length ? ' marcados' : ' (todo el grupo)');
    modal.show();
  }));

  // Modal agregar: filtro y conteo
  const filas = [...document.querySelectorAll('#tDisp tbody tr')];
  $('fltDisp')?.addEventListener('input', e => { const t = e.target.value.toLowerCase().trim(); filas.forEach(r => r.classList.toggle('d-none', !!t && !r.textContent.toLowerCase().includes(t))); });
  const contar = () => $('nMarcados').textContent = document.querySelectorAll('#tDisp input:checked').length;
  $('tDisp')?.addEventListener('change', contar);
  $('btnMarcarVis')?.addEventListener('click', () => { filas.filter(r => !r.classList.contains('d-none')).forEach(r => { const c = r.querySelector('input'); if (c) c.checked = true; }); contar(); });
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean(); ?>
<?php endif ?>
