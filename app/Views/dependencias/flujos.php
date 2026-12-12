<?php
/** @var array $f @var array $rows @var array $fotos @var array $fn */
$qs = http_build_query(array_filter(['gestion' => $f['gestion'] ? 1 : null, 'min' => $f['min'] > 1 ? $f['min'] : null, 'srv' => $f['srv']]));
$extraTabs = '<a class="btn btn-sm btn-outline-success ms-auto" href="/dependencias/flujos?csv=1' . ($qs ? '&' . e($qs) : '') . '"><i class="bi bi-filetype-csv me-1"></i>CSV</a>';
$tab = 'flujos'; require __DIR__ . '/_tabs.php';
$T = \App\Services\Dependencias::TIPOS; $maxV = max([1, ...array_column($rows, 'vistas')]);
$nodo = fn($id, $nom) => '<i class="sg-fn" style="background:' . $T[$fn[$id] ?? 'ext'][1] . '" title="' . e($T[$fn[$id] ?? 'ext'][0]) . '"></i>'
  . (str_starts_with($id, 's') ? '<a class="fw-semibold text-decoration-none" href="/dependencias/servidor?id=' . (int) substr($id, 1) . '">' . e($nom) . '</a>' : '<code>' . e($nom) . '</code> <span class="badge text-bg-light border fw-normal">fuera del inventario</span>');
?>
<form class="d-flex flex-wrap align-items-center gap-2 mb-3" method="get" action="/dependencias/flujos">
  <?php if ($f['srv']): ?><input type="hidden" name="srv" value="<?= (int) $f['srv'] ?>"><?php endif ?>
  <select name="min" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Fotos mínimas">
    <?php foreach ([1 => 'Todo lo visto', 2 => 'Visto en 2+ fotos', 5 => 'Visto en 5+ fotos', 20 => 'Visto en 20+ fotos'] as $k => $t): ?><option value="<?= $k ?>" <?= $f['min'] === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
  <div class="form-check form-switch ms-1"><input class="form-check-input" type="checkbox" name="gestion" value="1" id="fGest" <?= $f['gestion'] ? 'checked' : '' ?> onchange="this.form.submit()">
    <label class="form-check-label small" for="fGest">Incluir SSH, monitoreo y agentes</label></div>
  <small class="text-body-secondary ms-auto"><?= number_format(count($rows)) ?> flujos</small>
</form>
<div class="sg-ley mb-2 small"><?php foreach (array_intersect(array_keys($T), array_values($fn)) as $k): ?><span><i style="background:<?= $T[$k][1] ?>"></i><?= e($T[$k][0]) ?></span><?php endforeach ?>
  <span class="ms-auto text-body-secondary"><span class="sg-pers"><i style="width:60%"></i></span>barra = en cuántas fotos se vio (más llena = más constante)</span></div>
<div class="atl-card">
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="50">
    <thead class="table-light"><tr><th>Origen (cliente)</th><th></th><th>Destino (servicio)</th><th>Puerto</th><th>Servicio</th><th>Proceso</th><th title="En cuántas fotos se vio">Fotos</th><th>Primera vez</th><th>Última vez</th><th>Visto desde</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $x): ?>
      <tr>
        <td data-order="<?= e($x['o_nombre']) ?>"><?= $nodo($x['o'], $x['o_nombre']) ?></td>
        <td class="text-body-secondary"><i class="bi bi-arrow-right"></i></td>
        <td data-order="<?= e($x['d_nombre']) ?>"><?= $nodo($x['d'], $x['d_nombre']) ?></td>
        <td data-order="<?= $x['puerto'] ?>"><code><?= $x['puerto'] ?></code></td>
        <td><?= e($x['servicio']) ?><?= $x['gestion'] ? ' <span class="badge text-bg-light border fw-normal">gestión</span>' : '' ?></td>
        <td class="text-body-secondary"><?= e(implode(' → ', array_filter([$x['proc_cli'], $x['proc_srv']]))) ?: '<span class="text-body-tertiary">—</span>' ?></td>
        <td data-order="<?= $x['vistas'] ?>" class="text-nowrap"><span class="sg-pers" title="<?= (int) $x['vistas'] ?> foto(s)"><i style="width:<?= max(4, round($x['vistas'] / $maxV * 100)) ?>%"></i></span><?= (int) $x['vistas'] ?></td>
        <td data-order="<?= e($x['primera']) ?>"><?= fecha($x['primera'], true) ?></td>
        <td data-order="<?= e($x['ultima']) ?>"><?= fecha($x['ultima'], true) ?></td>
        <td><?= e(implode(' y ', $x['desde'])) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php if (!$rows): ?><div class="sg-vacio"><i class="bi bi-arrow-left-right"></i><div>Sin flujos con estos filtros.</div></div><?php endif ?>
</div>
<p class="small text-body-secondary mt-2 mb-0"><i class="bi bi-info-circle me-1"></i><b>Visto desde:</b> «origen» = lo vio el servidor que abre la conexión; «destino» = lo vio el que la atiende; «origen y destino» = los dos lados lo confirman.
El proceso solo sale si la corrida se hizo con sudo o si la conexión es del mismo usuario que entra.</p>
