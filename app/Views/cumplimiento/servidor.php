<?php
use App\Services\Csd;
$tab = 'resultados'; require __DIR__ . '/_tabs.php';
$col = fn($p) => $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 75 ? 'warning' : 'danger'));
$avisos = json_decode((string) $m['avisos'], true) ?: [];
$hayHtml = is_file(BASE_PATH . '/storage/csd/reportes/' . (int) $m['id'] . '.html');
$u = fn(array $x = []) => '/csd/servidor?' . http_build_query(['id' => $m['servidor_id'], 'm' => $m['id']] + $x);
$ok = $m['estado'] === 'ok';
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex flex-wrap align-items-center gap-3">
    <div class="flex-grow-1">
      <h4 class="mb-1"><?= e($m['host']) ?> <code class="fs-6"><?= e($m['ip']) ?></code><?= $m['provisional'] ? ' <span class="badge text-bg-warning fs-6">PROVISIONAL</span>' : '' ?></h4>
      <div class="text-body-secondary small"><?= e($m['so']) ?> · <?= e($m['doc']) ?> · medido <?= fecha($m['fecha'], true) ?> · playbook versión <?= (int) $m['playbook_version'] ?><?= $m['reevaluada_en'] ? ' · re-evaluada ' . fecha($m['reevaluada_en'], true) : '' ?></div>
      <?php if (!$ok): ?><div class="alert alert-danger small mt-2 mb-0"><i class="bi bi-x-circle me-1"></i><?= e($m['error']) ?></div><?php endif ?>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($ok): ?><a class="btn btn-sm btn-success" href="<?= e($u(['exportar' => 1])) ?>"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a><?php endif ?>
      <?php if ($hayHtml): ?><a class="btn btn-sm btn-outline-primary" target="_blank" href="/csd/reporte?id=<?= (int) $m['id'] ?>"><i class="bi bi-filetype-html me-1"></i>Reporte v5</a><?php endif ?>
      <a class="btn btn-sm btn-outline-secondary" href="/csd/exclusiones"><i class="bi bi-slash-circle me-1"></i>Parámetros excluidos</a>
    </div>
  </div>
  <?php if ($ok): ?>
  <div class="row g-2 mt-2">
    <?php foreach ([['', 'Cumplimiento', $m['pct'] !== null ? (float) $m['pct'] . ' %' : 's/d', $col($m['pct'] === null ? null : (float) $m['pct'])], ['CUMPLE', 'Cumple', $m['pass'], 'success'], ['NO_CUMPLE', 'No cumple', $m['fail'], 'danger'],
                   ['REVISAR', 'Revisar', $m['revisar'], 'warning'], ['EXCLUIDO', 'Excluidos', $m['excluidos'], 'secondary'], ['NA', 'N/A', $m['na'], 'info']] as [$k, $t, $n, $c]): ?>
      <div class="col-6 col-md-4 col-xl-2"><a class="text-decoration-none" href="<?= e($u($k ? ['r' => $k] : [])) ?>"><div class="atl-stat <?= $filtro === $k && $k ? 'border border-2 border-' . $c : '' ?>"><small><?= $t ?></small><b class="text-<?= $c === 'secondary' || $c === 'info' ? 'body' : $c ?>"><?= $n ?></b></div></a></div>
    <?php endforeach ?>
  </div>
  <?php endif ?>
  <?php foreach ($avisos as $a): ?><div class="alert alert-warning small py-2 mt-3 mb-0"><i class="bi bi-exclamation-triangle me-1"></i><?= e($a) ?></div><?php endforeach ?>
  <?php if ($viejos): ?><div class="alert alert-warning small py-2 mt-3 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Se midió con umbrales que ya cambiaron en el catálogo (<?= e(implode(', ', $viejos)) ?>): vuelve a medir para que cuenten.</div><?php endif ?>
</div>

<?php if ($ok): $lista = array_filter($ctl, fn($c) => $filtro === '' || $c['resultado'] === $filtro); ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-list-check me-2"></i>Controles <?= $filtro ? '· ' . Csd::RESULTADOS[$filtro][0] : '' ?> (<?= count($lista) ?>)</span>
    <?php if ($filtro): ?><a class="small" href="<?= e($u()) ?>">quitar filtro</a><?php endif ?>
    <span class="ms-auto small text-body-secondary">Valor esperado según el catálogo CSD de <b><?= e($os) ?></b>. <a href="/csd/catalogo?os=<?= e($os) ?>">ver catálogo</a></span></div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt" data-pagina="50">
    <thead class="table-light"><tr><th>Control</th><th>Tipo</th><th>Resultado</th><th>Detalle</th><th>Valor acordado (CSD)</th><th class="no-orden"></th></tr></thead>
    <tbody>
    <?php foreach ($lista as $c): [$t, $cl] = Csd::RESULTADOS[$c['resultado']]; ?>
      <tr><td class="text-nowrap"><code><?= e($c['control']) ?></code></td>
        <td><?php if ($c['tipo']): ?><span class="badge text-bg-<?= $c['tipo'] === 'S' ? 'success' : ($c['tipo'] === 'I' ? 'primary' : 'warning') ?>" title="S=cuenta · I=informativo · B=baseline · P=proceso"><?= e($c['tipo']) ?></span><?php endif ?></td>
        <td class="text-nowrap"><span class="badge text-bg-<?= $cl ?>"><?= e($t) ?></span>
          <?php if ($c['excl']): ?><div class="text-body-secondary mt-1" style="max-width:220px;white-space:normal" title="<?= e($c['excl']['motivo']) ?>"><?= $c['excl']['servidor_id'] ? 'de este servidor' : 'toda la flota' ?><?= $c['excl']['wo'] ? ' · ' . e($c['excl']['wo']) : '' ?></div><?php endif ?>
          <?php if ($c['manual']): ?><div class="text-body-secondary mt-1">el playbook no lo revisa</div><?php endif ?></td>
        <td style="min-width:280px"><div class="font-monospace text-break" style="max-height:6em;overflow:auto"<?= $c['remediacion'] && $c['resultado'] === 'NO_CUMPLE' ? ' title="Remediación: ' . e($c['remediacion']) . '"' : '' ?>><?= e($c['detalle']) ?></div></td>
        <td style="max-width:300px"><?= e(mb_strimwidth($c['acordado'], 0, 100, '…')) ?></td>
        <td><?php if (!$c['excl'] && $c['resultado'] !== 'CUMPLE' && puede('operador')): ?><a class="btn btn-sm btn-outline-secondary py-0" href="/csd/exclusiones?<?= e(http_build_query(['control' => $c['control'], 'hostname' => $m['host'], 'servidor_id' => $m['servidor_id']])) ?>#nueva">Excluir</a><?php endif ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top">% = controles que cumplen ÷ (total − excluidos − N/A), igual que la app anterior. «Revisar» cuenta como no cumplido. Un renglón por control: si alguna de sus revisiones falla, el control no cumple.</p>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Historial de mediciones</div>
  <table class="table table-sm mb-0 small align-middle"><thead><tr><th>Fecha</th><th>Cumplimiento</th><th>Cumple</th><th>No cumple</th><th>Excluidos</th><th>Playbook</th><th>Corrida</th><th></th></tr></thead><tbody>
  <?php foreach ($hist as $h): ?><tr class="<?= (int) $h['id'] === (int) $m['id'] ? 'table-active' : '' ?>">
    <td><?= fecha($h['fecha'], true) ?></td>
    <td><?= $h['estado'] === 'ok' ? '<b class="text-' . $col($h['pct'] === null ? null : (float) $h['pct']) . '">' . (float) $h['pct'] . ' %</b>' : '<span class="text-danger" title="' . e($h['error']) . '">Error</span>' ?></td>
    <td><?= $h['pass'] ?></td><td><?= $h['fail'] ?></td><td><?= $h['excluidos'] ?></td><td>v<?= (int) $h['playbook_version'] ?></td>
    <td><a href="/csd/corrida?id=<?= (int) $h['corrida_id'] ?>">#<?= (int) $h['corrida_id'] ?></a></td>
    <td><?= (int) $h['id'] !== (int) $m['id'] ? '<a href="/csd/servidor?' . e(http_build_query(['id' => $h['servidor_id'], 'm' => $h['id']])) . '">ver</a>' : '' ?></td></tr><?php endforeach ?>
  </tbody></table>
</div>
