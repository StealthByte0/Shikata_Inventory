<?php
/** @var array $s @var bool $gest @var array $imp @var array $mono @var array $g @var ?array $ult @var int $fotos @var array $hist */
$tab = ''; require __DIR__ . '/_tabs.php';
$fnS = \App\Services\Dependencias::funciones((int) $s['cuenta_id'], array_merge($imp['dependen'], $imp['depende']));
$maxV = max([1, ...array_column(array_merge($imp['dependen'], $imp['depende']), 'vistas')]);
$punto = fn($id) => '<i class="sg-fn" style="background:' . \App\Services\Dependencias::TIPOS[$fnS[$id] ?? 'ext'][1] . '" title="' . e(\App\Services\Dependencias::TIPOS[$fnS[$id] ?? 'ext'][0]) . '"></i>';
$barra = fn($v) => '<span class="sg-pers" title="' . (int) $v . ' foto(s)"><i style="width:' . max(4, round($v / $maxV * 100)) . '%"></i></span>' . (int) $v;
$nodo = fn($id, $nom) => $punto($id) . (str_starts_with($id, 's') ? '<a class="fw-semibold text-decoration-none" href="/dependencias/servidor?id=' . (int) substr($id, 1) . '">' . e($nom) . '</a>' : '<code>' . e($nom) . '</code> <span class="badge text-bg-light border fw-normal">fuera del inventario</span>');
$tabla = function (array $ls, string $lado) use ($nodo, $barra) {
  if (!$ls) return '<div class="p-3 text-body-secondary small">Nada visto.</div>';
  $h = '<table class="table table-sm mb-0 small align-middle"><thead class="table-light"><tr><th>' . ($lado === 'd' ? 'Destino' : 'Origen') . '</th><th>Puerto</th><th>Servicio</th><th>Proceso</th><th>Fotos</th><th>Última vez</th></tr></thead><tbody>';
  foreach ($ls as $x) $h .= '<tr><td>' . $nodo($x[$lado], $x[$lado . '_nombre']) . '</td><td><code>' . $x['puerto'] . '</code></td><td>' . e($x['servicio']) . '</td><td class="text-body-secondary">'
      . e(implode(' → ', array_filter([$x['proc_cli'], $x['proc_srv']]))) . '</td><td class="text-nowrap">' . $barra($x['vistas']) . '</td><td>' . fecha($x['ultima'], true) . '</td></tr>';
  return $h . '</tbody></table>';
};
$srvDep = count(array_unique(array_column($imp['dependen'], 'o')));
?>
<div class="atl-card p-3 mb-3 d-flex flex-wrap align-items-center gap-3">
  <div><h5 class="mb-0"><i class="bi bi-bullseye text-primary me-2"></i><?= e($s['hostname']) ?></h5>
    <small class="text-body-secondary"><?= e((string) $s['ip_acceso']) ?> · <?= $fotos ?> foto(s) tomadas<?= $ult ? ' · última corrida ' . fecha($ult['fecha'], true) . ($ult['estado'] !== 'ok' ? ' (error)' : '') : ' · aún sin fotos de este servidor (solo se ve lo que vieron los demás)' ?></small></div>
  <div class="ms-auto d-flex gap-2 flex-wrap">
    <a class="btn btn-sm btn-outline-primary" href="/dependencias?srv=<?= (int) $s['id'] ?>&saltos=2"><i class="bi bi-diagram-2 me-1"></i>Ver a 2 saltos</a>
    <a class="btn btn-sm btn-outline-secondary" href="/dependencias/servidor?id=<?= (int) $s['id'] ?><?= $gest ? '' : '&gestion=1' ?>"><?= $gest ? 'Ocultar' : 'Incluir' ?> SSH, monitoreo y agentes</a>
  </div>
</div>

<div class="alert <?= $srvDep ? 'alert-warning' : 'alert-light border' ?> small">
  <i class="bi bi-exclamation-triangle me-1"></i><b>Si este servidor se cae o se reinicia:</b>
  <?= $srvDep ? "le pega a <b>$srvDep</b> origen(es) que lo consumen (" . e(implode(', ', array_slice(array_unique(array_column($imp['dependen'], 'o_nombre')), 0, 10))) . ')' : 'no se vio a nadie consumiéndolo' ?>.
  Él depende de <b><?= count(array_unique(array_column($imp['depende'], 'd'))) ?></b> destino(s). Lo que no se vio en las fotos (un batch semanal, por ejemplo) no aparece: programa varias corridas para cubrirlo.
</div>

<?php
use App\Core\I18n;
// Moño de impacto + mosaicos: cuántos lo consumen, de cuántos depende, qué expone y cuánto viene de fuera del inventario
$orig = array_unique(array_column($imp['dependen'], 'o')); $dest = array_unique(array_column($imp['depende'], 'd'));
$expone = array_unique(array_map(fn($x) => $x['puerto'], $imp['dependen']));
$fuera = count(array_filter(array_merge($orig, $dest), fn($i) => !str_starts_with($i, 's')));
$mosS = [
  'mLo' => ['titulo' => 'Lo consumen', 'icono' => 'box-arrow-in-left', 'valor' => count($orig), 'estado' => count($orig) ? 'warn' : 'ok',
    'estadoTxt' => count($orig) ? 'Si se cae, les pega' : 'No se vio a nadie consumiéndolo', 'sub' => I18n::t('orígenes distintos se conectan a él')],
  'mDe' => ['titulo' => 'Depende de', 'icono' => 'box-arrow-right', 'valor' => count($dest), 'estado' => 'info', 'sub' => I18n::t('destinos distintos que necesita')],
  'mEx' => ['titulo' => 'Puertos que atiende', 'icono' => 'door-open', 'valor' => count($expone), 'estado' => 'info', 'sub' => $expone ? implode(', ', array_slice($expone, 0, 6)) . (count($expone) > 6 ? '…' : '') : I18n::t('ninguno visto')],
  'mFu' => ['titulo' => 'Fuera del inventario', 'icono' => 'question-diamond', 'valor' => $fuera, 'estado' => $fuera ? 'warn' : 'ok',
    'estadoTxt' => $fuera ? 'Revisa si deben darse de alta en el inventario' : 'Todo está en el inventario', 'sub' => I18n::t('extremos (IP) que no están en Shikata')],
  'mFo' => ['titulo' => 'Fotos tomadas', 'icono' => 'camera', 'valor' => $fotos, 'estado' => $fotos >= 12 ? 'ok' : ($fotos ? 'warn' : 'serio'),
    'estadoTxt' => $fotos >= 12 ? 'Buena muestra' : 'Pocas fotos: programa más corridas', 'sub' => $ult ? I18n::t('última corrida') . ' ' . fecha($ult['fecha'], true) : I18n::t('aún sin fotos propias')],
];
foreach ($mosS as &$d) foreach (['titulo', 'estadoTxt'] as $c) if (!empty($d[$c])) $d[$c] = I18n::t($d[$c]); unset($d);
foreach ($mono['nodos'] as &$n) if (str_starts_with($n['id'], 'o:') || str_starts_with($n['id'], 'd:')) $n['l'] = I18n::t($n['l']); unset($n);
$chS = ['mMono' => ['sankey', $mono + ['cols' => [I18n::t('Lo consumen'), I18n::t('Entra por'), '', I18n::t('Sale a'), I18n::t('Depende de')], 'unidad' => I18n::t('flujos'), 'titulo' => I18n::t('Moño de impacto'),
  'vacio' => I18n::t('No hay flujos de este servidor todavía.'),
  'leyenda' => array_map(fn($k) => ['nombre' => I18n::t(\App\Services\Dependencias::TIPOS[$k][0]), 'color' => \App\Services\Dependencias::TIPOS[$k][1]], array_values(array_filter(['abap', 'java', 'bd', 'web', 'arch', 'otro', 'ext'], fn($k) => in_array(\App\Services\Dependencias::TIPOS[$k][1], array_column($mono['nodos'], 'c'), true))))]]];
foreach ($mosS as $k => $d) $chS[$k] = ['mosaico', $d];
?>
<div class="sg-tablero">
<div class="row g-3 mb-3"><?php foreach (array_keys($mosS) as $k): ?><div class="col-6 col-md-4 col-xl"><div id="<?= $k ?>" class="h-100"></div></div><?php endforeach ?></div>
<div class="atl-card mb-3"><div class="card-header d-flex align-items-center"><span><i class="bi bi-bezier2 me-2"></i>Moño de impacto <small class="text-body-secondary fw-normal ms-1">quién lo consume y por dónde entra · a la derecha, de qué depende · pasa el mouse para seguir una cadena</small></span>
  <button type="button" class="sg-btn-tabla ms-auto" data-sg-tabla="mMono" title="Ver como tabla" aria-label="Ver como tabla"><i class="bi bi-table"></i></button></div>
  <div class="p-3"><div id="mMono"></div></div></div>
</div>
<?php ob_start() ?>
<script>
(() => { const C = <?= json_encode($chS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  for (const id in C) { const b = document.getElementById(id); if (b) SG.montar(b, C[id][0], C[id][1]); } })();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>

<div class="row g-3 mb-3">
  <div class="col-xl-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-box-arrow-in-left me-2"></i>Quién depende de él <small class="text-body-secondary">(se conectan a sus servicios)</small></div><?= $tabla($imp['dependen'], 'o') ?></div></div>
  <div class="col-xl-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-box-arrow-right me-2"></i>De qué depende <small class="text-body-secondary">(él se conecta a…)</small></div><?= $tabla($imp['depende'], 'd') ?></div></div>
</div>

<?php $alto = '520px'; $tituloGrafo = 'Comunicación directa'; $vacioGrafo = 'No hay flujos de este servidor todavía.'; require __DIR__ . '/_grafo.php'; ?>
